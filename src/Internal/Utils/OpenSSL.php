<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Utils;

/**
 * @internal This class is not part of the public API and may change without notice.
 */
final class OpenSSL
{
    /** OpenSSL 3.5 is the first release whose default TLS groups offer X25519MLKEM768. */
    private const POST_QUANTUM_MAJOR = 3;
    private const POST_QUANTUM_MINOR = 5;

    private const NAMESPACE = 'openssl_version';

    /**
     * Warn once per process (or once per server/worker pool on request-resetting SAPIs such
     * as PHP-FPM) when the OpenSSL used for TLS is older than 3.5.
     */
    public static function warnIfOlderThanPostQuantumFloor(): void
    {
        try {
            $warning = self::detectWarningMessage();
        } catch (\Throwable) {
            return;
        }

        if ($warning !== null) {
            ProcessWarning::emitOnce(self::NAMESPACE, $warning, $warning);
        }
    }

    private static function detectWarningMessage(): ?string
    {
        $curlTls = self::readCurlTlsLibrary();
        if ($curlTls !== null) {
            return self::warningForCurlSslVersion($curlTls);
        }

        return self::warningForOpensslExtension();
    }

    /**
     * Returns curl's ssl_version string when Guzzle will use cURL for HTTPS,
     * or null when Guzzle falls back to PHP streams (ext-openssl).
     */
    private static function readCurlTlsLibrary(): ?string
    {
        $hasCurlExec = function_exists('curl_exec') || function_exists('curl_multi_exec');
        if (!$hasCurlExec || !function_exists('curl_version')) {
            return null;
        }

        $curlInfo = curl_version();
        if (!is_array($curlInfo)) {
            return null;
        }

        if (
            defined('CURL_VERSION_SSL')
            && array_key_exists('features', $curlInfo)
            && (!is_int($curlInfo['features']) || ($curlInfo['features'] & constant('CURL_VERSION_SSL')) === 0)
        ) {
            return null;
        }

        return isset($curlInfo['ssl_version']) && is_string($curlInfo['ssl_version'])
            ? $curlInfo['ssl_version']
            : '';
    }

    private static function warningForCurlSslVersion(string $sslVersion): ?string
    {
        // Only OpenSSL is checked. Other libraries (such as LibreSSL,
        // BoringSSL, AWS-LC, GnuTLS, NSS, Schannel, and SecureTransport)
        // number their releases differently.
        if (!preg_match('/^OpenSSL\/(\d+)\.(\d+)/', $sslVersion, $matches)) {
            return null;
        }

        if (!self::isOlderThanPostQuantumFloor((int) $matches[1], (int) $matches[2])) {
            return null;
        }

        return "PHP's cURL extension uses {$sslVersion} for TLS. "
            . 'With OpenSSL older than 3.5, TLS connections to Shopify do not use '
            . 'post-quantum key exchange (X25519MLKEM768). '
            . 'To fix this, use PHP and libcurl linked with OpenSSL 3.5 or newer. '
            . 'To silence this warning, pass opensslVersionWarning: false to ShopifyApp.';
    }

    private static function warningForOpensslExtension(): ?string
    {
        if (!defined('OPENSSL_VERSION_NUMBER')) {
            return null;
        }

        $versionNumber = constant('OPENSSL_VERSION_NUMBER');
        if (!is_int($versionNumber) || $versionNumber < 0) {
            return null;
        }

        $versionText = defined('OPENSSL_VERSION_TEXT') ? constant('OPENSSL_VERSION_TEXT') : null;
        if (!is_string($versionText) || !str_starts_with($versionText, 'OpenSSL ')) {
            return null;
        }

        $major = ($versionNumber >> 28) & 0xF;
        $minor = ($versionNumber >> 20) & 0xFF;
        if (!self::isOlderThanPostQuantumFloor($major, $minor)) {
            return null;
        }

        return "PHP's OpenSSL extension uses {$versionText} for TLS. "
            . 'With OpenSSL older than 3.5, TLS connections to Shopify do not use '
            . 'post-quantum key exchange (X25519MLKEM768). '
            . 'To fix this, use PHP linked with OpenSSL 3.5 or newer. '
            . 'To silence this warning, pass opensslVersionWarning: false to ShopifyApp.';
    }

    private static function isOlderThanPostQuantumFloor(int $major, int $minor): bool
    {
        return $major < self::POST_QUANTUM_MAJOR
            || ($major === self::POST_QUANTUM_MAJOR && $minor < self::POST_QUANTUM_MINOR);
    }
}
