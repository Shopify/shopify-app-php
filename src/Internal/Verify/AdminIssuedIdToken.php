<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Verify;

/**
 * Shared Admin-Issued ID Token Check
 *
 * This class provides the check used by the request types that only accept an
 * ID token issued by the shop's admin: App Home, Admin UI Extension and POS UI
 * Extension requests.
 *
 * Shopify signs Checkout and Customer Account UI Extension ID tokens with the
 * same client secret and the same `aud` as admin ID tokens, so only the issuer
 * tells them apart.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
readonly class AdminIssuedIdToken
{
    public string $shop;
    public string $host;

    private function __construct(string $host)
    {
        $this->host = $host;
        $this->shop = str_replace('.myshopify.com', '', $host);
    }

    /**
     * Reads the shop from an ID token, or returns null when the shop's admin did
     * not issue it.
     *
     * `dest` must be an absolute `https://` URL that is nothing but its origin:
     * no path, query string, fragment, user name, password or port. `iss` must
     * be that origin with `/admin` appended.
     *
     * @param array<string, mixed> $payload The decoded ID token claims
     */
    public static function fromPayload(array $payload): ?self
    {
        $dest = $payload['dest'] ?? null;
        if (!is_string($dest)) {
            return null;
        }

        $parts = parse_url($dest);
        if ($parts === false) {
            return null;
        }

        if (strtolower($parts['scheme'] ?? '') !== 'https') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $path = $parts['path'] ?? '';
        if ($path !== '' && $path !== '/') {
            return null;
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $host = $parts['host'] ?? '';
        // Shopify issues lowercase hosts; parse_url keeps case, so reject any other form.
        if ($host === '' || $host !== strtolower($host)) {
            return null;
        }

        $origin = 'https://' . $host;
        if ($dest !== $origin && $dest !== $origin . '/') {
            return null;
        }

        $issuer = $payload['iss'] ?? null;
        if (!is_string($issuer)) {
            return null;
        }

        if ($issuer !== $origin . '/admin' && $issuer !== $host . '/admin') {
            return null;
        }

        return new self($host);
    }
}
