<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Verify;

use Shopify\App\Internal\Utils\Headers;
use Shopify\App\Internal\Utils\Request;
use Shopify\App\Types\ResultForReq;
use Shopify\App\Types\LogWithReq;
use Shopify\App\Types\ResponseInfo;

/**
 * Shared Body HMAC in Header Verification
 *
 * This class provides the core HMAC verification logic used by both
 * webhook and flow action request verification, where the HMAC signature
 * of the request body is provided by the X-Shopify-Hmac-SHA256 or shopify-hmac-sha256 header.
 * The shop domain is provided by the X-Shopify-Shop-Domain or shopify-shop-domain header.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class BodyHmacInHeader
{
    /**
     * Verifies HMAC-signed requests from Shopify (webhooks, flow actions, etc.)
     *
     * @param array $req The request object containing method, headers, and body
     * @param array $config The app configuration with clientSecret
     * @param string $requestType The type of request for log messages (e.g., "Webhook", "Flow action")
     * @param list<string> $hmacHeaderNames Header names to check for HMAC (first present is used)
     * @param list<string> $shopHeaderNames Header names to check for shop domain (first present is used)
     * @return ResultForReq Verification result with ok, shop, log, and response fields
     */
    public static function verify(
        array $req,
        array $config,
        string $requestType,
        array $hmacHeaderNames,
        array $shopHeaderNames
    ): ResultForReq {
        // Validate request object
        $method = $req['method'] ?? null;
        if (!is_string($method) || $method === '') {
            return new ResultForReq(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'configuration_error',
                    detail: 'Expected request.method to be a non-empty string',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 500,
                    body: '',
                    headers: (object)[]
                )
            );
        }

        $headers = $req['headers'] ?? null;
        if (!is_array($headers)) {
            return new ResultForReq(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'configuration_error',
                    detail: 'Expected request.headers to be an object',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 500,
                    body: '',
                    headers: (object)[]
                )
            );
        }

        $body = $req['body'] ?? null;
        if (!is_string($body)) {
            return new ResultForReq(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'configuration_error',
                    detail: 'Expected request.body to be a string',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 500,
                    body: '',
                    headers: (object)[]
                )
            );
        }

        $clientSecret = $config['clientSecret'] ?? '';
        $oldClientSecret = $config['oldClientSecret'] ?? null;

        // Request method validation
        if ($method !== 'POST') {
            return new ResultForReq(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'post_method_expected',
                    detail: "{$requestType} requests are expected to use the POST method. Respond 405 Method Not Allowed using the provided response.",
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 405,
                    body: 'Method not allowed',
                    headers: (object)[]
                )
            );
        }

        // Normalize headers for case-insensitive comparison
        $normalizedHeaders = Headers::normalize($headers);

        // Resolve HMAC and shop from configurable header names (first present wins)
        [$receivedHmac] = self::firstHeaderValueAndName($normalizedHeaders, $hmacHeaderNames);

        // Check for HMAC header first (most important for security)
        if ($receivedHmac === '') {
            return new ResultForReq(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'missing_hmac_header',
                    detail: "Required hmac header is missing. Respond 400 Bad Request using the provided response.",
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 400,
                    body: 'Bad Request',
                    headers: (object)[]
                )
            );
        }

        // HMAC validation. An HMAC header with an invalid value is not a string, and matches no secret.
        $hmacValid = false;
        $secretUsed = 'clientSecret';
        if (is_string($receivedHmac)) {
            // Try current secret first
            $calculatedHmac = base64_encode(hash_hmac('sha256', $body, $clientSecret, true));
            $hmacValid = hash_equals($calculatedHmac, $receivedHmac);

            // If current secret fails and old secret is provided, try old secret
            if (!$hmacValid && $oldClientSecret !== null && $oldClientSecret !== '') {
                $calculatedHmacOld = base64_encode(hash_hmac('sha256', $body, $oldClientSecret, true));
                $hmacValid = hash_equals($calculatedHmacOld, $receivedHmac);
                $secretUsed = 'oldClientSecret';
            }
        }

        if (!$hmacValid) {
            return new ResultForReq(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'invalid_hmac',
                    detail: "hmac header value does not match the body's HMAC. Respond 401 Unauthorized using the provided response.",
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // The shop header is not covered by the HMAC. Only a signed body that is a
        // JSON object is verified.
        if (!self::isJsonObjectBody($body)) {
            return new ResultForReq(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'invalid_body',
                    detail: 'Request body is not a JSON object. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // Extract shop from header (first configured name present)
        [$shopDomain] = self::firstHeaderValueAndName($normalizedHeaders, $shopHeaderNames);
        // A shop header with an invalid value is handled as missing
        if (!is_string($shopDomain)) {
            $shopDomain = '';
        }
        // Extract shop by removing .myshopify.com suffix
        $shop = str_replace('.myshopify.com', '', $shopDomain);

        return new ResultForReq(
            ok: true,
            shop: $shop,
            log: new LogWithReq(
                code: 'verified',
                detail: "{$requestType} request verified successfully. Respond 200 OK using the provided response.",
                req: Request::redactForLog($req),
                secretUsed: $secretUsed
            ),
            response: new ResponseInfo(
                status: 200,
                body: '',
                headers: (object)[]
            )
        );
    }

    /**
     * Whether the body is a JSON object that starts with "{".
     *
     * Shopify sends these bodies as a JSON object with nothing before the "{".
     * The other strings that the client secret signs do not start with "{".
     */
    private static function isJsonObjectBody(string $body): bool
    {
        if (!str_starts_with($body, '{')) {
            return false;
        }
        // Decoding without an assoc flag makes a JSON array an array, not an object.
        return json_decode($body) instanceof \stdClass;
    }

    /**
     * The value of the first header name that is present. The value is not a
     * string when the header value is invalid (see Headers::normalize()).
     *
     * @param array<string, mixed> $normalizedHeaders
     * @param list<string> $names
     * @return array{0: mixed, 1: string} [value, matchedKey]
     */
    private static function firstHeaderValueAndName(array $normalizedHeaders, array $names): array
    {
        foreach ($names as $name) {
            $key = strtolower($name);
            if (array_key_exists($key, $normalizedHeaders)) {
                return [$normalizedHeaders[$key], $key];
            }
        }
        return ['', ''];
    }
}
