<?php

declare(strict_types=1);

namespace Shopify\App;

use Firebase\JWT\JWT;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;
use Shopify\App\Internal\Utils\ClientAssertionWarning;
use Shopify\App\Internal\Utils\Shop;
use Throwable;

/**
 * Creates a signed client assertion for the `client_credentials` grant.
 *
 * This is a standalone helper, not a method on {@see ShopifyApp}: it needs no
 * app instance, no client secret, no ID token and no HTTP request. The app
 * calls it explicitly and then passes the returned string to
 * `exchangeUsingClientCredentials(clientAssertion: ...)`. The exchange never
 * calls this helper for you, and there is no app wide signing mode.
 *
 * The private key is supplied as an already loaded, native
 * {@see OpenSSLAsymmetricKey}. The app owns the key: this helper never reads,
 * imports, generates, persists, caches, rotates or registers key material, and
 * never returns it in a result, log or error message.
 *
 * Use an ML-DSA-65 key for a new key, or an RSA key of 3072 bits or more.
 * ML-DSA-65 needs PHP 8.4 or later with OpenSSL 3.5 or later.
 */
final class ClientAssertion
{
    /** Assertion lifetime, in seconds, when the caller does not supply one. */
    private const DEFAULT_LIFETIME_SECONDS = 60;
    private const MIN_LIFETIME_SECONDS = 1;
    private const MAX_LIFETIME_SECONDS = 300;

    /** RSASSA-PKCS1-v1_5 with SHA-256 needs a key of at least this size. */
    private const MIN_RSA_BITS = 2048;

    /** Minimum recommended RSA key size; smaller accepted RSA keys emit a deprecation warning. */
    private const MIN_RECOMMENDED_RSA_BITS = 3072;

    /** The JOSE name of ML-DSA-65 (RFC 9964). It is case-sensitive. */
    private const ML_DSA_65 = 'ML-DSA-65';

    /**
     * For each ML-DSA parameter set: the hex DER prefix of its
     * SubjectPublicKeyInfo (RFC 9881), which holds the algorithm OID (NIST
     * CSOR 2.16.840.1.101.3.4.3.17, .18 and .19), and the size of the encoded
     * public key that follows it (FIPS 204, Table 2). PHP reports no type for
     * these keys, so the public key identifies them.
     */
    private const ML_DSA_PUBLIC_KEYS = [
        'ML-DSA-44' => ['30820532300b06096086480165030403110382052100', 1312],
        self::ML_DSA_65 => ['308207b2300b0609608648016503040312038207a100', 1952],
        'ML-DSA-87' => ['30820a32300b060960864801650304031303820a2100', 2592],
    ];

    /**
     * The first PHP version whose openssl_sign() signs with no digest. As a
     * version_compare() operand, '8.4' also accepts 8.4.0 pre-releases, as
     * PHP_VERSION_ID 80400 does.
     */
    private const ML_DSA_MIN_PHP_VERSION = '8.4';

    /**
     * Names OpenSSL reports for the single supported EC curve (NIST P-256).
     */
    private const P256_CURVE_NAMES = ['prime256v1', 'secp256r1'];

    private function __construct()
    {
    }

    /**
     * Suppress or re-enable deprecation warnings emitted when signing with ES256
     * or RSA keys shorter than 3072 bits.
     *
     * Suppressing skips logging without consuming cross-request deduplication
     * state. On request-resetting SAPIs such as PHP-FPM, call this during
     * application bootstrap so it applies to every request.
     */
    public static function suppressDeprecationWarnings(bool $suppress = true): void
    {
        ClientAssertionWarning::setSuppressed($suppress);
    }

    /**
     * Create one signed client assertion JWT.
     *
     * Every argument is accepted as `mixed` and validated here. Declared scalar
     * types would let a weakly typed caller coerce `123`, `true` or `"60"` into
     * an apparently valid value, which would hide the mistake instead of
     * reporting it.
     *
     * @param mixed $shop            Shop name (e.g. `shop-name`), not a domain or URL.
     * @param mixed $clientId        The app's client ID, used unchanged as `iss` and `sub`.
     * @param mixed $kid             The identifier registered for the public key.
     * @param mixed $privateKey      A native ML-DSA-65, RSA (>= 2048 bit) or EC P-256 private key.
     * @param mixed $lifetimeSeconds Integer seconds from 1 to 300. Defaults to 60.
     *
     * @return string The compact JWT to pass to `exchangeUsingClientCredentials`.
     *
     * @throws InvalidArgumentException When an input or the key is unsupported.
     * @throws RuntimeException         When signing support is unavailable or signing fails.
     */
    public static function create(
        mixed $shop,
        mixed $clientId,
        mixed $kid,
        #[\SensitiveParameter] mixed $privateKey,
        mixed $lifetimeSeconds = self::DEFAULT_LIFETIME_SECONDS
    ): string {
        if (!Shop::isValidShopName($shop)) {
            throw new InvalidArgumentException(
                "Expected shop to be a valid shop domain (e.g., 'shop-name')"
            );
        }

        if (!self::isNonBlankString($clientId)) {
            throw new InvalidArgumentException('Expected clientId to be a non-empty string');
        }

        if (!self::isNonBlankString($kid)) {
            throw new InvalidArgumentException('Expected kid to be a non-empty string');
        }

        // is_int() rejects booleans, floats, numeric strings and null, so an
        // invalid lifetime is never clamped or replaced with the default.
        if (
            !is_int($lifetimeSeconds)
            || $lifetimeSeconds < self::MIN_LIFETIME_SECONDS
            || $lifetimeSeconds > self::MAX_LIFETIME_SECONDS
        ) {
            throw new InvalidArgumentException(sprintf(
                'Expected lifetimeSeconds to be an integer between %d and %d',
                self::MIN_LIFETIME_SECONDS,
                self::MAX_LIFETIME_SECONDS
            ));
        }

        if (!extension_loaded('openssl')) {
            throw new RuntimeException(
                'Client assertion signing requires the OpenSSL extension. Install or enable ext-openssl.'
            );
        }

        [$algorithm, $deprecatedKeyKind] = self::algorithmFor($privateKey);

        // One clock read, as integer Unix seconds, for both time claims.
        $issuedAt = time();

        $claims = [
            'iss' => $clientId,
            'sub' => $clientId,
            'aud' => sprintf(
                'https://%s.myshopify.com/admin/oauth/access_token',
                strtolower($shop)
            ),
            'iat' => $issuedAt,
            'exp' => $issuedAt + $lifetimeSeconds,
            // A fresh, unpredictable identifier for this assertion only.
            'jti' => bin2hex(random_bytes(16)),
        ];

        if ($algorithm === self::ML_DSA_65) {
            return self::signWithMlDsa65($claims, $privateKey, $kid);
        }

        try {
            // JWT::encode writes the `typ`, `alg` and `kid` protected headers,
            // and emits the JOSE (R || S) signature form for ES256.
            $assertion = JWT::encode($claims, $privateKey, $algorithm, $kid);
        } catch (Throwable) {
            // Previous exceptions also appear when an exception is formatted for logging.
            throw new RuntimeException('Unable to sign the client assertion');
        }

        if ($deprecatedKeyKind !== null) {
            try {
                ClientAssertionWarning::warnOnce($deprecatedKeyKind);
            } catch (Throwable) {
                // Emitting a deprecation warning must never break signing.
            }
        }

        return $assertion;
    }

    /**
     * Sign the compact JWT with pure ML-DSA-65 and the empty context (RFC 9964).
     *
     * firebase/php-jwt has no ML-DSA algorithm, so its encoders build the JWT
     * here, with the same protected headers as JWT::encode, and OpenSSL signs
     * it. An entry in JWT::$supported_algs instead would make the package
     * depend on php-jwt's internal signing code in JWT::sign.
     *
     * @param array<string, int|string> $claims
     *
     * @throws RuntimeException When this PHP cannot sign with ML-DSA-65, or signing fails.
     */
    private static function signWithMlDsa65(
        array $claims,
        #[\SensitiveParameter] OpenSSLAsymmetricKey $privateKey,
        string $kid
    ): string {
        // An unqualified version_compare(), so that the test server can set
        // the PHP version that this check reads, as it sets time().
        if (version_compare(PHP_VERSION, self::ML_DSA_MIN_PHP_VERSION, '<')) {
            throw new RuntimeException(
                'Signing with an ML-DSA-65 key needs PHP 8.4 or later, with OpenSSL 3.5 or later'
            );
        }

        try {
            $signingInput = JWT::urlsafeB64Encode(
                JWT::jsonEncode(['typ' => 'JWT', 'alg' => self::ML_DSA_65, 'kid' => $kid])
            ) . '.' . JWT::urlsafeB64Encode(JWT::jsonEncode($claims));

            // Algorithm 0 is no digest: OpenSSL signs the message itself, with
            // the empty context string, which is pure ML-DSA.
            $signature = '';
            if (!openssl_sign($signingInput, $signature, $privateKey, 0)) {
                throw new RuntimeException('OpenSSL could not sign');
            }

            return $signingInput . '.' . JWT::urlsafeB64Encode($signature);
        } catch (Throwable) {
            // Previous exceptions also appear when an exception is formatted for logging.
            throw new RuntimeException('Unable to sign the client assertion');
        }
    }

    /**
     * Select the JWT algorithm and optional deprecation warning key kind for a
     * supported native private key.
     *
     * PHP's key objects expose no signing-usage or algorithm restrictions, so
     * key type, ML-DSA parameter set, RSA size and EC curve are the available
     * checks.
     *
     * @return array{0: string, 1: ?string}
     * @throws InvalidArgumentException When the key is not a supported private signing key.
     */
    private static function algorithmFor(#[\SensitiveParameter] mixed $privateKey): array
    {
        if (!$privateKey instanceof OpenSSLAsymmetricKey) {
            throw new InvalidArgumentException(
                'Expected privateKey to be a native OpenSSL private key object, '
                . 'such as the result of openssl_pkey_get_private()'
            );
        }

        $details = openssl_pkey_get_details($privateKey);
        if (!is_array($details)) {
            throw new InvalidArgumentException('Expected privateKey to be a readable private key');
        }

        $type = $details['type'] ?? null;

        if ($type === OPENSSL_KEYTYPE_RSA) {
            if (!isset($details['rsa']['d'])) {
                throw new InvalidArgumentException(
                    'Expected privateKey to be a private key, but got a public key'
                );
            }
            $bits = $details['bits'] ?? 0;
            if ($bits < self::MIN_RSA_BITS) {
                throw new InvalidArgumentException(sprintf(
                    'Expected an RSA private key of at least %d bits',
                    self::MIN_RSA_BITS
                ));
            }
            $deprecatedKind = $bits < self::MIN_RECOMMENDED_RSA_BITS
                ? ClientAssertionWarning::KIND_RSA_BELOW_3072
                : null;
            return ['RS256', $deprecatedKind];
        }

        if ($type === OPENSSL_KEYTYPE_EC) {
            if (!isset($details['ec']['d'])) {
                throw new InvalidArgumentException(
                    'Expected privateKey to be a private key, but got a public key'
                );
            }
            $curve = strtolower((string)($details['ec']['curve_name'] ?? ''));
            if (!in_array($curve, self::P256_CURVE_NAMES, true)) {
                throw new InvalidArgumentException(
                    'Expected an EC private key on the P-256 curve'
                );
            }
            return ['ES256', ClientAssertionWarning::KIND_ES256];
        }

        $parameterSet = self::mlDsaParameterSet($details);
        if ($parameterSet !== null) {
            // A public key object cannot be used as a private key.
            if (@openssl_pkey_get_private($privateKey) === false) {
                throw new InvalidArgumentException(
                    'Expected privateKey to be a private key, but got a public key'
                );
            }
            if ($parameterSet !== self::ML_DSA_65) {
                throw new InvalidArgumentException(
                    'Expected an ML-DSA private key to use the ML-DSA-65 parameter set'
                );
            }
            return [self::ML_DSA_65, null];
        }

        throw new InvalidArgumentException(
            'Expected privateKey to be an ML-DSA-65, RSA or EC P-256 private key'
        );
    }

    /**
     * The ML-DSA parameter set of a key that OpenSSL loaded, or null for any
     * other key. OpenSSL loads ML-DSA keys from version 3.5.
     *
     * @param array<string, mixed> $details The result of openssl_pkey_get_details().
     */
    private static function mlDsaParameterSet(array $details): ?string
    {
        $publicKeyPem = $details['key'] ?? null;
        if (!is_string($publicKeyPem)) {
            return null;
        }

        $body = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $publicKeyPem);
        $publicKeyInfo = is_string($body) ? base64_decode($body, true) : false;
        if ($publicKeyInfo === false) {
            return null;
        }

        foreach (self::ML_DSA_PUBLIC_KEYS as $parameterSet => [$prefixHex, $publicKeyBytes]) {
            $prefix = hex2bin($prefixHex);
            if (
                strlen($publicKeyInfo) === strlen($prefix) + $publicKeyBytes
                && str_starts_with($publicKeyInfo, $prefix)
            ) {
                return $parameterSet;
            }
        }

        return null;
    }

    private static function isNonBlankString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
