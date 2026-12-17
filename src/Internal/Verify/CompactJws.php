<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Verify;

/**
 * Shared ID Token Format Check
 *
 * This class provides the format check that every ID token verifier runs
 * before it decodes a token.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class CompactJws
{
    /**
     * Checks that a token has the format of a compact JWS: three base64url
     * segments with no padding, joined by dots.
     *
     * JWT libraries can decode strings that are not in this format, so a
     * signature that verifies does not prove that Shopify issued the string as
     * an ID token.
     *
     * @param mixed $token The ID token from the request
     * @return bool True when the token is a string in compact JWS format
     */
    public static function isValid(mixed $token): bool
    {
        return is_string($token)
            && preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/', $token) === 1;
    }
}
