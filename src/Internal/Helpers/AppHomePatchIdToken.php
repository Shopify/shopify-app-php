<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Helpers;

use Shopify\App\Internal\Utils\Request;
use Shopify\App\Internal\Utils\Shop;
use Shopify\App\Types\AppHomePatchIdTokenResult;
use Shopify\App\Types\LogWithReq;
use Shopify\App\Types\ResponseInfo;

/**
 * @internal This class is not part of the public API and may change without notice.
 *           Use ShopifyApp::appHomePatchIdToken() instead.
 */
class AppHomePatchIdToken
{
    /**
     * Renders the App Home Patch ID Token page HTML.
     *
     * Generates a lightweight HTML page that loads the App Bridge script to obtain
     * fresh session tokens for embedded apps.
     *
     * @param array $request Request object with method, headers, url, and body
     * @param array $config App configuration with clientId
     * @return AppHomePatchIdTokenResult Result with ok, shop, log, and response containing HTML and headers
     */
    public static function render(array $request, array $config): AppHomePatchIdTokenResult
    {
        $clientId = $config['clientId'] ?? '';

        // Check for missing client ID
        if (empty($clientId)) {
            return new AppHomePatchIdTokenResult(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'missing_client_id',
                    detail: 'Client ID is required but was not provided. Check configuration and respond 500 Internal Server Error using the provided response.'
                ),
                response: new ResponseInfo(
                    status: 500,
                    body: 'Internal Server Error',
                    headers: (object)[]
                )
            );
        }

        // Extract shop and shopify-reload from request query parameters
        $url = $request['url'] ?? '';

        if (empty($url)) {
            return new AppHomePatchIdTokenResult(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'missing_request_url',
                    detail: 'Request URL is required but was not provided.'
                ),
                response: new ResponseInfo(
                    status: 400,
                    body: 'Bad Request',
                    headers: (object)[]
                )
            );
        }

        $urlParts = parse_url($url);
        $query = is_array($urlParts) ? ($urlParts['query'] ?? '') : '';

        // Parse raw query pairs so exact decoded names, blank values, and duplicates
        // are preserved without parse_str() key rewriting or last-wins overwriting.
        $queryParams = [];
        if ($query !== '') {
            foreach (explode('&', $query) as $pair) {
                if ($pair === '') {
                    continue;
                }

                if (strpos($pair, '=') !== false) {
                    [$key, $value] = explode('=', $pair, 2);
                    $key = urldecode($key);
                    $value = urldecode($value);
                } else {
                    $key = urldecode($pair);
                    $value = '';
                }

                $queryParams[$key][] = $value;
            }
        }

        $shopValues = $queryParams['shop'] ?? [];
        if (count($shopValues) > 1) {
            return new AppHomePatchIdTokenResult(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'invalid_shop',
                    detail: 'Shop parameter in request URL query string must appear only once. Respond 400 Bad Request using the provided response.',
                    req: Request::redactForLog($request)
                ),
                response: new ResponseInfo(
                    status: 400,
                    body: 'Bad Request',
                    headers: (object)[]
                )
            );
        }

        $shop = $shopValues[0] ?? '';

        // Check for missing shop
        if ($shop === '') {
            return new AppHomePatchIdTokenResult(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'missing_shop',
                    detail: 'Shop parameter is required in request URL query string but was not provided. Respond 400 Bad Request using the provided response.',
                    req: Request::redactForLog($request)
                ),
                response: new ResponseInfo(
                    status: 400,
                    body: 'Bad Request',
                    headers: (object)[]
                )
            );
        }

        if (!Shop::isValidShopDomain($shop)) {
            return new AppHomePatchIdTokenResult(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'invalid_shop',
                    detail: 'Shop parameter in request URL query string is not a valid shop domain. Respond 400 Bad Request using the provided response.',
                    req: Request::redactForLog($request)
                ),
                response: new ResponseInfo(
                    status: 400,
                    body: 'Bad Request',
                    headers: (object)[]
                )
            );
        }

        $shopifyReloadValues = $queryParams['shopify-reload'] ?? [];
        if (count($shopifyReloadValues) > 1) {
            return new AppHomePatchIdTokenResult(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'invalid_shopify_reload',
                    detail: 'shopify-reload parameter in request URL query string must appear only once. Respond 400 Bad Request using the provided response.',
                    req: Request::redactForLog($request)
                ),
                response: new ResponseInfo(
                    status: 400,
                    body: 'Bad Request',
                    headers: (object)[]
                )
            );
        }

        $shopifyReload = $shopifyReloadValues[0] ?? '';

        // Check for missing shopify-reload
        if ($shopifyReload === '') {
            return new AppHomePatchIdTokenResult(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'missing_shopify_reload',
                    detail: 'shopify-reload parameter is required in request URL query string but was not provided. Respond 400 Bad Request using the provided response.',
                    req: Request::redactForLog($request)
                ),
                response: new ResponseInfo(
                    status: 400,
                    body: 'Bad Request',
                    headers: (object)[]
                )
            );
        }

        if (!AppHomeRedirect::isValidRelativeUrl($shopifyReload)) {
            return new AppHomePatchIdTokenResult(
                ok: false,
                shop: null,
                log: new LogWithReq(
                    code: 'invalid_shopify_reload',
                    detail: 'shopify-reload parameter in request URL query string is not a safe root-relative path. Respond 400 Bad Request using the provided response.',
                    req: Request::redactForLog($request)
                ),
                response: new ResponseInfo(
                    status: 400,
                    body: 'Bad Request',
                    headers: (object)[]
                )
            );
        }

        // Generate HTML with client ID from configuration
        $html = '<script data-api-key="' . $clientId . '" src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>';

        return new AppHomePatchIdTokenResult(
            ok: true,
            shop: $shop,
            log: new LogWithReq(
                code: 'patch_id_token_page_success',
                detail: 'App Home Patch ID Token page Response constructed. Respond with the provided response and App Bridge will obtain an id token.',
                req: Request::redactForLog($request)
            ),
            response: new ResponseInfo(
                status: 200,
                body: $html,
                headers: [
                    'Content-Type' => 'text/html',
                    'Link' => '<https://cdn.shopify.com/shopifycloud/app-bridge.js>; rel="preload"; as="script";',
                    'Content-Security-Policy' => "frame-ancestors https://{$shop} https://admin.shopify.com;"
                ]
            )
        );
    }
}
