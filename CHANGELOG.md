# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.3.0]

- `ClientAssertion::create()` signs with an ML-DSA-65 private key as `ML-DSA-65`, the post-quantum algorithm that Shopify verifies. Use it for new keys. It needs PHP 8.4 or later with OpenSSL 3.5 or later, and adds no Composer dependency. On an older PHP it throws `RuntimeException`. ML-DSA-44 and ML-DSA-87 keys throw `InvalidArgumentException`.
- RS256 keys and ES256 keys keep working. For a new key that cannot be ML-DSA-65, use an RSA key of 3072 bits or more.
- Write a warning via `error_log()` once per CLI process, or once per server or worker pool on request-resetting runtimes such as PHP-FPM when the package can record that it already warned (in APCu, or in a private temp-directory state file); when it can't, those runtimes skip the warning rather than log it on every request, when `ShopifyApp` is initialized and the OpenSSL used by Guzzle (`curl_version()['ssl_version']` when Guzzle uses cURL, or `OPENSSL_VERSION_NUMBER` when it falls back to PHP streams) is older than 3.5. With an older OpenSSL, TLS connections to Shopify do not offer post-quantum key exchange (`X25519MLKEM768`). The package continues to work. To silence the warning, pass `opensslVersionWarning: false` to `ShopifyApp` or `AppConfig`. See [Post-quantum TLS and OpenSSL](README.md#post-quantum-tls-and-openssl).
- Write a deprecation warning via `error_log()` for each deprecated key kind once per CLI process, or once per server or worker pool on request-resetting runtimes such as PHP-FPM when the package can record that it already warned (in APCu, or in a private temp-directory state file); when it can't, those runtimes skip the warning rather than log it on every request, when `ClientAssertion::create()` signs with an `ES256` (EC P-256) key or an RSA key shorter than 3072 bits (2048 to 3071 bits). Signing stays non-breaking and returns the same valid JWT while pointing developers to rotate to `ML-DSA-65` or an RSA key of at least 3072 bits. `ML-DSA-65` keys and RSA keys of 3072 bits or more emit no warning. To silence the warning, call `ClientAssertion::suppressDeprecationWarnings()`.

## [1.2.0]

### Minor Changes

- The `log` of every `verify*` result now has a `secretUsed` property. On a verified request it is `'clientSecret'` or `'oldClientSecret'`, whichever secret matched, and `null` otherwise. Use it to see when requests stop using `oldClientSecret` during a secret rotation.

### Patch Changes

Harden request validation:

- `verifyCheckoutUIExtReq` and `verifyCustomerAccountUIExtReq` now return a 401 `invalid_id_token` response for session tokens from other surfaces.
- `verifyWebhookReq` and `verifyFlowActionReq` now return the 401 `invalid_body` response when the body has whitespace before the opening `{`.
- `verifyAppHomeReq`, `verifyAdminUIExtReq`, `verifyPosUIExtReq`, `verifyCheckoutUIExtReq`, and `verifyCustomerAccountUIExtReq` are now stricter when validating ID tokens.
- `verifyAdminUIExtReq`, `verifyPosUIExtReq`, `verifyCheckoutUIExtReq`, and `verifyCustomerAccountUIExtReq` now return `ok: false` for a CORS preflight (`OPTIONS`) request, because the intent is that your app should send back the response returned with the result.
- The patch ID token redirect of `verifyAppHomeReq` now leaves out a `shopify-reload` param that came with the request, and an `id_token` or `shopify-reload` param that has no `=` after its name. When a request repeats `id_token`, it now verifies the first one.
- `appHomePatchIdToken` now returns a 400 response when `shopify-reload` is not a safe root-relative path (matching `appHomeRedirect`), or when the `shop` or `shopify-reload` params are not safe.
- `verifyAppProxyReq` now returns a 401 response when `timestamp` is not a timestamp and when a request's query parameters have more than one place where `logged_in_customer_id=`, `path_prefix=`, `shop=`, and `timestamp=` could start. It also returns a 401 response when `shop` is not a valid shop domain, or when `logged_in_customer_id` is not empty or all digits. A parameter of your own whose name ends in one of those names is accepted unless it sorts where it could be read as that parameter: `customer_timestamp=1` is accepted, and `start_timestamp=1`, which sorts between `shop` and `timestamp`, is not. A `shop=` counts only when a shop domain follows it, so `q=workshop=woodworking` is accepted. If your storefront sends a parameter that is rejected through the App Proxy, rename it.

Improve redaction:

- The requests in `log` and `httpLogs` now redact credentials in nested JSON and form-encoded bodies, sensitive URL params whose names are percent-encoded, and headers that could contain sensitive values. They now replace a JSON body that can't be parsed and may name a credential, such as one that is cut short, with `[REDACTED]`, as do the responses in `httpLogs`. They redact sensitive headers passed as an object that can be iterated, such as a `HeaderBag`. A request whose `headers` is a list now gets a response instead of raising `TypeError`. They also redact sensitive URL params in the URL of a `Referer` header.
- `verifyAppHomeReq` removes sensitive URL params from its patch ID token redirect, and reads the ID token only from a URL param whose decoded name is exactly `id_token`, so a name such as `id.token` no longer counts.
- `print_r()` and `var_dump()` of a `ShopifyApp` or an `AppConfig` no longer show `clientSecret` and `oldClientSecret`, and of an access token or ID token object no longer show its tokens. They show `[REDACTED]` in their place. Read the properties to get the values.

Misc changes:

- The CodeIgniter `requestToShopifyReq` example in the README now passes header values as strings and the query string as Shopify sent it. With the earlier example, every request failed verification. If you copied it, update your copy.
- `adminGraphQLRequest` now returns a 400 `invalid_api_version` response, and sends no request, unless `apiVersion` is four digits, a hyphen, and two digits (e.g., `2025-01`), or `unstable`.
- `appHomeRedirect` and `appHomeParentRedirect` now return a 400 `invalid_shop` response when `shop` is not a valid shop name. Pass the shop value directly from `verifyAppHomeReq()`.
- `exchangeUsingTokenExchange`, `refreshTokenExchangedAccessToken`, and `adminGraphQLRequest` no longer follow HTTP redirects. Unsuccessful `exchangeUsingTokenExchange` and `refreshTokenExchangedAccessToken` responses whose bodies are empty, HTML, or non-object JSON now return the documented error result instead of raising `TypeError`.

## [1.1.1]

- Strengthen request verification for App Home, Admin and POS UI extensions, webhooks, and Flow actions.
- `verifyAppProxyReq` builds the signed string from the complete `key=value` entries and sorts them by UTF-8 bytes, as Shopify does. Before this, the package sorted the keys only, so the package returned the `invalid_signature` response for a valid request whose param names sort differently, such as `a` and `a-b`. A signature over the key order is now rejected, and nothing else about verification changes.
- Accept request header values that are lists of strings, as Laravel and Symfony's `$request->headers->all()` returns them. The verify methods use a list that contains one string as that string, and no longer raise `TypeError` for these headers. An `Authorization` or HMAC header with more than one value, an empty list, or a value that is not a string fails verification with the documented 401 response. The package never uses one of its values. A shop or `Origin` header with such a value is handled as a missing header.
- `verifyAppHomeReq` now uses the `Authorization` header whenever it is present, as the docs say. An empty value, a list that contains one empty string, or `"0"` returns the 401 `invalid_id_token` response, instead of falling back to the `id_token` URL param.

## [1.1.0]

- Add an optional `clientAssertion` argument to `exchangeUsingClientCredentials`. Pass an app-created JWT to authenticate one request with a client assertion; omit it, or pass `null`, to keep client-secret authentication. An assertion request makes a single attempt, sends no other authentication credential, and never falls back to the client secret.
- `exchangeUsingClientCredentials` now rejects redirects for both authentication methods, preventing credentials from being forwarded through 307/308 responses. This changes client-secret calls that relied on redirect following. Injected-client defaults and other operations are unchanged.
- Return the documented exchange error, instead of raising `TypeError`, when an unsuccessful client-credentials response body is not JSON, such as an HTML error page or an empty redirect body.
- Add `Shopify\App\ClientAssertion::create()`, a standalone signer for one client assertion. It takes an already-loaded RSA (`RS256`) or EC P-256 (`ES256`) private key, and needs no `ShopifyApp` instance, client secret or network access.
- Redact `client_assertion` in logged request bodies.
- Return the documented `network_error` result, instead of throwing Guzzle's `ConnectException`, when the connection times out, the DNS lookup fails, or the connection is refused. This applies to `exchangeUsingClientCredentials`, `exchangeUsingTokenExchange`, `refreshTokenExchangedAccessToken` and `adminGraphQLRequest`.

## [1.0.3]

- Treat an empty `oldClientSecret` as not set. Verify methods now use only `clientSecret` when `oldClientSecret` is an empty string.
- Validate the shop before building request URLs. `exchangeUsingClientCredentials`, `refreshTokenExchangedAccessToken` and `adminGraphQLRequest` return an error when `shop` is not a valid shop name (e.g., `shop-name`). `exchangeUsingTokenExchange` builds the request URL from the validated shop name.
- `appHomePatchIdToken` returns a 400 response when the `shop` query parameter is not a valid shop domain (e.g., `shop-name.myshopify.com`).

## [1.0.2]

- Harden App Home Redirect URL handling.

## [1.0.1]

- Redact log response for exchange and refresh methods.

## [1.0.0]

- **Breaking:** rename the verify result field `newIdTokenResponse` to `invalidTokenResponse`, matching the `exchangeUsingTokenExchange` and `adminGraphQLRequest` parameters. Update any code that reads this field:

  ```diff
  - $result->newIdTokenResponse
  + $result->invalidTokenResponse
  ```

- Widen the `guzzlehttp/guzzle` constraint to `^7.0 || ^8.0` so installs on projects that pull Guzzle 8 (such as Laravel 13) resolve without error.

## [0.1.5]

- Verify the dest property is not a malicious URL before making a token exchange request
- Reject App Proxy requests with multiple `shop` query parameters with a 401 response.
- Refreshing a non-expiring token now returns a no-refresh-needed result instead of an error
- Checkout UI and Customer Account UI Extension requests now return `shop` without the `https://` prefix
- Update the README for the package

## [0.1.4]

- Add optional `expiring` parameter to `exchangeUsingTokenExchange`. Defaults to `true`. Pass `false` to request a non-expiring token.  If `false`, `refreshToken` and `refreshTokenExpires` will be null in result.

## [0.1.3]

- Redact sensitive information in `log` and `httpLogs`

## [0.1.2]

- Upgrade `firebase/php-jwt` to `^7.0`

## [0.1.1]

- Update encoding of appHomeRedirectUrl.
- Verify webhooks now accepts multiple header formats.
- Fix bug where Array URL params would cause an exception in verify_app_home.

## [0.1.0]

Initial release
