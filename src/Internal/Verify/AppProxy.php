<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Verify;

use Shopify\App\Internal\Utils\Request;
use Shopify\App\Internal\Utils\Shop;
use Shopify\App\Types\ResultWithLoggedInCustomerId;
use Shopify\App\Types\LogWithReq;
use Shopify\App\Types\ResponseInfo;

/**
 * @internal This class is not part of the public API and may change without notice.
 *           Use ShopifyApp::verifyAppProxyReq() instead.
 */
class AppProxy
{
    // Shopify adds these to every App Proxy request, each one time
    private const SHOPIFY_PARAMS = ['logged_in_customer_id', 'path_prefix', 'shop', 'timestamp'];

    public static function verify(array $req, array $config): ResultWithLoggedInCustomerId
    {
        // Validate request object
        $url = $req['url'] ?? null;
        if (!is_string($url) || $url === '') {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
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

        $clientSecret = $config['clientSecret'] ?? '';
        $oldClientSecret = $config['oldClientSecret'] ?? null;

        // Parse query parameters from URL
        $parsedUrl = parse_url($url);
        $queryString = $parsedUrl['query'] ?? '';

        // Manual parsing to preserve original parameter names (e.g., "extra[]" not "extra")
        $params = [];
        if ($queryString !== '') {
            $pairs = explode('&', $queryString);
            foreach ($pairs as $pair) {
                if ($pair === '') {
                    continue;
                }

                // Bare params without "=" (e.g. a second `&shop`) are kept as
                // empty-valued params so that duplicate keys are still detected,
                // matching parse_qs(keep_blank_values=True) in the Python package.
                if (strpos($pair, '=') !== false) {
                    [$key, $value] = explode('=', $pair, 2);
                    $key = urldecode($key);
                    $value = urldecode($value);
                } else {
                    $key = urldecode($pair);
                    $value = '';
                }

                // Check if this key already exists (for multiple values with same key)
                if (isset($params[$key])) {
                    // Convert to array if not already
                    if (!is_array($params[$key])) {
                        $params[$key] = [$params[$key]];
                    }
                    $params[$key][] = $value;
                } else {
                    $params[$key] = $value;
                }
            }
        }

        // Reject requests with multiple shop URL params
        if (isset($params['shop']) && is_array($params['shop'])) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'multiple_shop_parameters',
                    detail: 'Request has multiple `shop` query parameters. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // Reject requests that repeat a param that Shopify adds one time
        foreach (self::SHOPIFY_PARAMS as $name) {
            if (is_array($params[$name] ?? null)) {
                return new ResultWithLoggedInCustomerId(
                    ok: false,
                    shop: null,
                    loggedInCustomerId: null,
                    log: new LogWithReq(
                        code: 'repeated_parameter',
                        detail: 'Request repeats a query parameter that Shopify adds one time. Respond 401 Unauthorized using the provided response.',
                        req: Request::redactForLog($req)
                    ),
                    response: new ResponseInfo(
                        status: 401,
                        body: 'Unauthorized',
                        headers: (object)[]
                    )
                );
            }
        }

        // Check for missing timestamp
        if (!isset($params['timestamp'])) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'missing_timestamp',
                    detail: 'Required `timestamp` query parameter is missing. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // Check timestamp is valid and not too old (prevents replay attacks)
        // Shopify sends the timestamp as ASCII digits. is_numeric also accepts
        // a sign, a decimal point, an exponent and surrounding whitespace.
        if (preg_match('/^[0-9]+$/D', $params['timestamp']) !== 1) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'invalid_timestamp',
                    detail: 'The `timestamp` query parameter is not a valid integer. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        $timestamp = intval($params['timestamp']);
        $currentTime = time();
        $timeDiff = abs($currentTime - $timestamp);

        if ($timeDiff > 90) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'timestamp_too_old',
                    detail: 'The `timestamp` query parameter is more than 90 seconds old. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // Check for missing signature
        if (!isset($params['signature']) || !is_string($params['signature'])) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'missing_signature',
                    detail: 'Required `signature` query parameter is missing. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // Extract and remove signature from params
        $receivedSignature = $params['signature'];
        unset($params['signature']);

        // Generate param string
        $paramString = self::generateParamString($params);

        // The signed string joins the key=value entries with no separator, so text
        // in other params can stand in for a param that Shopify adds.
        if (!self::shopifyParamsUnambiguous($paramString, $params)) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'ambiguous_parameter',
                    detail: 'The signed string can be split into query parameters in more than one way. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // Try current secret first
        $calculatedHmac = hash_hmac('sha256', $paramString, $clientSecret);
        $signatureValid = hash_equals($calculatedHmac, $receivedSignature);
        $secretUsed = 'clientSecret';

        // If current secret fails and old secret is provided, try old secret
        if (!$signatureValid && $oldClientSecret !== null && $oldClientSecret !== '') {
            $calculatedHmacOld = hash_hmac('sha256', $paramString, $oldClientSecret);
            $signatureValid = hash_equals($calculatedHmacOld, $receivedSignature);
            $secretUsed = 'oldClientSecret';
        }

        if (!$signatureValid) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'invalid_signature',
                    detail: '`signature` query parameter does not match the expected HMAC. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // The signed string does not mark where a value ends, so reject a shop
        // that is not exactly a shop domain
        if (isset($params['shop']) && !Shop::isValidShopDomain($params['shop'])) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'invalid_shop',
                    detail: 'The `shop` query parameter is not a valid shop domain. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // Extract shop by removing .myshopify.com suffix from shop param
        $shopDomain = $params['shop'] ?? '';
        $shop = str_replace('.myshopify.com', '', $shopDomain);
        if (empty($shop)) {
            $shop = null;
        }

        // For the same reason, reject a customer ID that is not empty or all digits
        if (preg_match('/^[0-9]*$/D', $params['logged_in_customer_id'] ?? '') !== 1) {
            return new ResultWithLoggedInCustomerId(
                ok: false,
                shop: null,
                loggedInCustomerId: null,
                log: new LogWithReq(
                    code: 'invalid_logged_in_customer_id',
                    detail: 'The `logged_in_customer_id` query parameter is not empty or all digits. Respond 401 Unauthorized using the provided response.',
                    req: Request::redactForLog($req)
                ),
                response: new ResponseInfo(
                    status: 401,
                    body: 'Unauthorized',
                    headers: (object)[]
                )
            );
        }

        // Extract logged in customer ID
        $loggedInCustomerId = $params['logged_in_customer_id'] ?? null;

        return new ResultWithLoggedInCustomerId(
            ok: true,
            shop: $shop,
            loggedInCustomerId: $loggedInCustomerId,
            log: new LogWithReq(
                code: 'verified',
                detail: 'App Proxy request verified successfully. Proceed with business logic.',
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
     * Generate the param string for HMAC calculation.
     *
     * Stringifies and sorts params according to Shopify's spec:
     * - Separate key & value using =
     * - No separators between key-value pairs
     * - Array values are comma-separated
     * - The complete key=value entries are sorted by their UTF-8 bytes
     */
    /**
     * Whether the names of the params that Shopify adds can be found in the
     * signed string in only one way.
     *
     * Sorting puts those params in the order of SHOPIFY_PARAMS. A name that the
     * request does not have must not occur at all. The names that it has must
     * occur, in that order, in exactly one way.
     */
    private static function shopifyParamsUnambiguous(string $paramString, array $params): bool
    {
        $present = [];
        foreach (self::SHOPIFY_PARAMS as $name) {
            if (isset($params[$name])) {
                $present[] = $name;
            } elseif (str_contains($paramString, $name . '=')) {
                return false;
            }
        }

        if ($present === []) {
            return true;
        }

        // $ways[$i] counts the ways to find the first $i names, in order, in the
        // part of the string scanned so far. Two is enough to know the answer.
        $ways = array_fill(0, count($present) + 1, 0);
        $ways[0] = 1;

        // A `shop=` that no valid shop domain follows cannot be the shop of a
        // request that passes the shop check, so it is not counted. When the
        // request's own shop is not a valid shop domain, every `shop=` is
        // counted: that request is rejected in any case.
        $onlyShopsWithADomain = Shop::isValidShopDomain($params['shop'] ?? null);

        $pattern = '/(?=(' . implode('|', $present) . ')=)/';
        if (preg_match_all($pattern, $paramString, $matches, PREG_OFFSET_CAPTURE) === false) {
            return false;
        }

        foreach ($matches[1] as [$name, $offset]) {
            if (
                $name === 'shop'
                && $onlyShopsWithADomain
                && !Shop::startsWithValidShopDomain($paramString, $offset + strlen('shop='))
            ) {
                continue;
            }
            $index = array_search($name, $present, true);
            $ways[$index + 1] = min($ways[$index + 1] + $ways[$index], 2);
        }

        return $ways[count($present)] === 1;
    }

    private static function generateParamString(array $params): string
    {
        // Build the entries first: a sort of the keys alone puts `a=1` before
        // `a-b=2`, but Shopify signs `a-b=2a=1`
        $entries = [];
        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $entries[] = $key . '=' . implode(',', $value);
            } else {
                $entries[] = $key . '=' . $value;
            }
        }

        // strcmp compares bytes, so the order does not depend on the locale
        usort($entries, 'strcmp');

        return implode('', $entries);
    }
}
