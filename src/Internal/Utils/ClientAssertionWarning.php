<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Utils;

/**
 * @internal This class is not part of the public API and may change without notice.
 */
final class ClientAssertionWarning
{
    public const KIND_ES256 = 'es256';
    public const KIND_RSA_BELOW_3072 = 'rsa_below_3072';

    private const NAMESPACE = 'client_assertion';

    private const MESSAGES = [
        self::KIND_ES256 =>
            'Signing Shopify client assertions with ES256 is deprecated. '
            . 'Rotate to an ML-DSA-65 key or an RSA key of at least 3072 bits. '
            . 'To silence this warning, call Shopify\\App\\ClientAssertion::suppressDeprecationWarnings().',
        self::KIND_RSA_BELOW_3072 =>
            'Signing Shopify client assertions with an RSA key shorter than 3072 bits is deprecated. '
            . 'Rotate to an ML-DSA-65 key or an RSA key of at least 3072 bits. '
            . 'To silence this warning, call Shopify\\App\\ClientAssertion::suppressDeprecationWarnings().',
    ];

    private static bool $suppressed = false;

    /**
     * Suppress or re-enable deprecation warnings without touching deduplication state.
     */
    public static function setSuppressed(bool $suppressed): void
    {
        self::$suppressed = $suppressed;
    }

    /**
     * Warn once per process (or once per server/worker pool on request-resetting SAPIs such
     * as PHP-FPM) for each deprecated client-assertion key kind.
     */
    public static function warnOnce(string $keyKind): void
    {
        if (self::$suppressed) {
            return;
        }

        $warning = self::MESSAGES[$keyKind] ?? null;
        if ($warning === null) {
            return;
        }

        ProcessWarning::emitOnce(self::NAMESPACE, $keyKind, $warning);
    }
}
