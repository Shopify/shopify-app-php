<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Verify;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Exception;
use TypeError;
use Shopify\App\Internal\Utils\Headers;
use Shopify\App\Internal\Utils\Request;
use Shopify\App\Types\ResultWithExchangeableIdToken;
use Shopify\App\Types\IdToken;
use Shopify\App\Types\LogWithReq;
use Shopify\App\Types\ResponseInfo;

/**
 * @internal This class is not part of the public API and may change without notice.
 *           Use ShopifyApp::verifyAppHomeReq() instead.
 */
class AppHomeReq
{
    /**
     * Remove the id_token and shopify-reload parameters from a raw query string.
     *
     * Operates on the raw query string rather than parsing into native data
     * structures. This avoids the destructive transformations that
     * parse_str() applies (e.g. converting bracket-notation keys like ids[0]
     * into nested arrays) and preserves the original encoding exactly.
     *
     * A pair is removed when its decoded name is one of the two, so a
     * percent-encoded name and a name with no "=" after it are removed too.
     *
     * @param string $query Raw query string without leading '?'
     * @return string Query string with the parameters removed
     */
    private static function removePatchIdTokenParams(string $query): string
    {
        $kept = array_filter(
            explode('&', $query),
            static fn (string $pair): bool => !in_array(
                urldecode(explode('=', $pair, 2)[0]),
                ['id_token', 'shopify-reload'],
                true
            )
        );
        return implode('&', $kept);
    }

    /**
     * Read a query parameter from a raw query string.
     *
     * Compares the decoded name, as removePatchIdTokenParams() does. parse_str() also
     * rewrites names such as "id.token" to "id_token".
     *
     * @param string $query Raw query string without leading '?'
     * @param string $param Parameter name to read
     * @return string The decoded value of the first matching parameter, or '' when there is none
     */
    private static function queryParam(string $query, string $param): string
    {
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            if (urldecode($parts[0]) === $param) {
                return urldecode($parts[1] ?? '');
            }
        }
        return '';
    }

    /**
     * Build app home patch id token page redirect response.
     *
     * @param array $urlParts Parsed URL components from parse_url()
     * @param string $path Request path
     * @param string $rawQuery Raw query string (without leading '?')
     * @param string $appHomePatchIdTokenPath Path to the patch id token page
     * @return ResultWithExchangeableIdToken Redirect response with 302 status and Location header
     */
    private static function buildPatchIdTokenRedirect(array $urlParts, string $path, string $rawQuery, string $appHomePatchIdTokenPath, array $req): ResultWithExchangeableIdToken
    {
        $cleanQuery = self::removePatchIdTokenParams($rawQuery);
        $reloadPath = $path . ($cleanQuery ? '?' . $cleanQuery : '');

        // Build patch id token URL with shopify-reload parameter
        $shopifyReload = 'shopify-reload=' . rawurlencode($reloadPath);
        $patchIdTokenQuery = $cleanQuery ? $cleanQuery . '&' . $shopifyReload : $shopifyReload;

        $patchIdTokenLocation = $urlParts['scheme'] . '://' . $urlParts['host'] . $appHomePatchIdTokenPath . '?' . $patchIdTokenQuery;

        return new ResultWithExchangeableIdToken(
            ok: false,
            shop: null,
            idToken: null,
            userId: null,
            invalidTokenResponse: null,
            log: new LogWithReq(
                code: 'redirect_to_patch_id_token_page',
                detail: 'Embedded app without id_token. Redirect to the patch ID token page to obtain a new token using the provided response.',
                req: Request::redactForLog($req)
            ),
            response: new ResponseInfo(
                status: 302,
                body: '',
                headers: ['Location' => $patchIdTokenLocation]
            )
        );
    }

    public static function verify(array $req, array $config, mixed $appHomePatchIdTokenPath): ResultWithExchangeableIdToken
    {
        // Validate appHomePatchIdTokenPath
        if (!is_string($appHomePatchIdTokenPath)) {
            return new ResultWithExchangeableIdToken(
                ok: false,
                shop: null,
                idToken: null,
                userId: null,
                invalidTokenResponse: null,
                log: new LogWithReq(
                    code: 'configuration_error',
                    detail: 'Expected appHomePatchIdTokenPath to be a non-empty string',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 500,
                    body: '',
                    headers: (object)[]
                )
            );
        }

        if ($appHomePatchIdTokenPath === '') {
            return new ResultWithExchangeableIdToken(
                ok: false,
                shop: null,
                idToken: null,
                userId: null,
                invalidTokenResponse: null,
                log: new LogWithReq(
                    code: 'configuration_error',
                    detail: "Expected appHomePatchIdTokenPath to be a non-empty string, but got ''",
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 500,
                    body: '',
                    headers: (object)[]
                )
            );
        }

        // Validate request object
        $url = $req['url'] ?? null;
        if (!is_string($url) || $url === '') {
            return new ResultWithExchangeableIdToken(
                ok: false,
                shop: null,
                idToken: null,
                userId: null,
                invalidTokenResponse: null,
                log: new LogWithReq(
                    code: 'configuration_error',
                    detail: 'Expected request.url to be a non-empty string',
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
            return new ResultWithExchangeableIdToken(
                ok: false,
                shop: null,
                idToken: null,
                userId: null,
                invalidTokenResponse: null,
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

        $clientSecret = $config['clientSecret'] ?? '';
        $oldClientSecret = $config['oldClientSecret'] ?? null;
        $clientId = $config['clientId'] ?? '';

        // Normalize headers for case-insensitive comparison
        $normalizedHeaders = Headers::normalize($headers);

        // Parse URL for query parameters
        $urlParts = parse_url($url);
        $path = $urlParts['path'] ?? '';
        $query = $urlParts['query'] ?? '';

        // A present Authorization header decides the request type, whatever its value.
        // An empty or invalid value fails the Bearer check below.
        $hasAuthorizationHeader = array_key_exists('authorization', $normalizedHeaders);
        $authHeader = $hasAuthorizationHeader ? $normalizedHeaders['authorization'] : null;

        $idToken = null;

        // If no Authorization header, check if this is a document request
        if (!$hasAuthorizationHeader) {
            // Document request - check for id_token
            $idTokenParam = self::queryParam($query, 'id_token');

            // If no id_token, redirect to patch ID token page
            if (empty($idTokenParam)) {
                return self::buildPatchIdTokenRedirect($urlParts, $path, $query, $appHomePatchIdTokenPath, $req);
            }

            $idToken = $idTokenParam;
        } else {
            if (!is_string($authHeader) || strpos($authHeader, 'Bearer ') !== 0) {
                return new ResultWithExchangeableIdToken(
                    ok: false,
                    shop: null,
                    idToken: null,
                    userId: null,
                    invalidTokenResponse: null,
                    log: new LogWithReq(
                        code: 'invalid_id_token',
                        detail: 'ID token verification failed. Respond 401 Unauthorized using the provided response.',
                        req: Request::redactForLog($req)
                    ),
                    response: new ResponseInfo(
                        status: 401,
                        body: 'Unauthorized',
                        headers: [
                            'X-Shopify-Retry-Invalid-Session-Request' => '1'
                        ]
                    )
                );
            }
            $idToken = substr($authHeader, 7); // Remove "Bearer " prefix
        }

        if (empty($idToken)) {
            return new ResultWithExchangeableIdToken(
                ok: false,
                shop: null,
                idToken: null,
                userId: null,
                invalidTokenResponse: null,
                log: new LogWithReq(
                    code: 'missing_authorization_and_id_token',
                    detail: 'Neither Authorization header nor id_token query parameter present. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        $payload = null;
        $matchedSecret = null;
        $verificationError = null;

        $secretsToTry = [];
        if ($oldClientSecret !== null && $oldClientSecret !== '') {
            $secretsToTry[] = $oldClientSecret;
        }
        $secretsToTry[] = $clientSecret;

        foreach ($secretsToTry as $secret) {
            try {
                if (!CompactJws::isValid($idToken)) {
                    throw new Exception('ID token is not a compact JWS');
                }
                // Set leeway for clock tolerance (10 seconds)
                JWT::$leeway = 10;
                $payload = JWT::decode($idToken, new Key($secret, 'HS256'));
                $payload = json_decode(json_encode($payload), true);
                $matchedSecret = $secret;
                break;
            } catch (Exception | TypeError $e) {
                $verificationError = $e;
                continue; // Try next secret
            }
        }

        if ($payload === null) {
            // For document requests with invalid/stale tokens, redirect to patch ID token page
            if (!$hasAuthorizationHeader) {
                return self::buildPatchIdTokenRedirect($urlParts, $path, $query, $appHomePatchIdTokenPath, $req);
            }

            $errorCode = 'invalid_id_token';
            $detailMsg = 'ID token verification failed. Respond 401 Unauthorized using the provided response.';

            if ($verificationError && stripos($verificationError->getMessage(), 'expired') !== false) {
                $errorCode = 'expired_id_token';
                $detailMsg = 'ID token has expired. Respond 401 Unauthorized using the provided response.';
            }

            return new ResultWithExchangeableIdToken(
                ok: false,
                shop: null,
                idToken: null,
                userId: null,
                invalidTokenResponse: null,
                log: new LogWithReq(
                    code: $errorCode,
                    detail: $detailMsg,
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: [
                        'X-Shopify-Retry-Invalid-Session-Request' => '1'
                    ]
                )
            );
        }

        // Verify the audience (aud) matches the clientId
        $tokenAud = $payload['aud'] ?? '';
        if ($tokenAud !== $clientId) {
            // For Authorization header requests, include retry header
            $responseHeaders = (object)[];
            if ($hasAuthorizationHeader) {
                $responseHeaders = [
                    'X-Shopify-Retry-Invalid-Session-Request' => '1'
                ];
            }

            return new ResultWithExchangeableIdToken(
                ok: false,
                shop: null,
                idToken: null,
                userId: null,
                invalidTokenResponse: null,
                log: new LogWithReq(
                    code: 'invalid_aud',
                    detail: 'ID token audience (aud) claim does not match clientId. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: $responseHeaders
                )
            );
        }

        // Verify the ID token was issued by the shop's admin
        $adminIssued = AdminIssuedIdToken::fromPayload($payload);
        if ($adminIssued === null) {
            // For document requests with a token issued elsewhere, redirect to the patch ID token page
            if (!$hasAuthorizationHeader) {
                return self::buildPatchIdTokenRedirect($urlParts, $path, $query, $appHomePatchIdTokenPath, $req);
            }

            // For fetch requests, return 401 with retry header
            return new ResultWithExchangeableIdToken(
                ok: false,
                shop: null,
                idToken: null,
                userId: null,
                invalidTokenResponse: null,
                log: new LogWithReq(
                    code: 'invalid_id_token',
                    detail: 'ID token verification failed. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: [
                        'X-Shopify-Retry-Invalid-Session-Request' => '1'
                    ]
                )
            );
        }

        $shopHostname = $adminIssued->host;
        $shop = $adminIssued->shop;

        // Extract userId from sub claim
        $userId = $payload['sub'] ?? null;

        // For document requests, add security and preload headers
        $responseHeaders = [];
        if (!$hasAuthorizationHeader) {
            $responseHeaders = [
                'Content-Security-Policy' => "frame-ancestors https://{$shopHostname} https://admin.shopify.com;",
                'Link' => '<https://cdn.shopify.com>; rel="preconnect", <https://cdn.shopify.com/shopifycloud/app-bridge.js>; rel="preload"; as="script", <https://cdn.shopify.com/shopifycloud/polaris.js>; rel="preload"; as="script"'
            ];
        }

        // Build invalidTokenResponse
        $invalidTokenResponse = null;
        if (!$hasAuthorizationHeader) {
            // Document request - build patch ID token URL
            $cleanQuery = self::removePatchIdTokenParams($query);
            $reloadPath = $path . ($cleanQuery ? '?' . $cleanQuery : '');

            $shopifyReload = 'shopify-reload=' . rawurlencode($reloadPath);
            $patchIdTokenQuery = $cleanQuery ? $cleanQuery . '&' . $shopifyReload : $shopifyReload;

            $patchIdTokenLocation = $urlParts['scheme'] . '://' . $urlParts['host'] . $appHomePatchIdTokenPath . '?' . $patchIdTokenQuery;

            $invalidTokenResponse = [
                'status' => 302,
                'body' => '',
                'headers' => [
                    'Location' => $patchIdTokenLocation
                ]
            ];
        } else {
            // Fetch request
            $invalidTokenResponse = [
                'status' => 401,
                'body' => '',
                'headers' => [
                    'X-Shopify-Retry-Invalid-Session-Request' => '1'
                ]
            ];
        }

        return new ResultWithExchangeableIdToken(
            ok: true,
            shop: $shop,
            idToken: new IdToken(
                exchangeable: true,
                token: $idToken,
                claims: $payload
            ),
            userId: $userId,
            invalidTokenResponse: $invalidTokenResponse,
            log: new LogWithReq(
                code: 'verified',
                detail: 'App Home request verified. Proceed with business logic.' . (!$hasAuthorizationHeader ? '  Include the headers in the provided response.' : ''),
                req: Request::redactForLog($req),
                secretUsed: $matchedSecret === $clientSecret ? 'clientSecret' : 'oldClientSecret'
            ),
            response: new ResponseInfo(
                status: 200,
                body: '',
                headers: empty($responseHeaders) ? (object)[] : $responseHeaders
            )
        );
    }
}
