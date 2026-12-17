<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Utils;

/**
 * @internal This class is not part of the public API and may change without notice.
 *           Use ShopifyApp class instead.
 */
class Headers
{
    /**
     * Normalize HTTP headers for case-insensitive lookup of exactly one value.
     *
     * HTTP headers are case-insensitive per RFC 2616, but different frameworks
     * and clients may send them with different casing. This function normalizes
     * all header names to lowercase to ensure consistent access.
     *
     * Frameworks give each header value as a string, or as a list of strings
     * (for example Symfony's and Laravel's HeaderBag::all()). A header with
     * exactly one string value maps to that string. Every other header maps to
     * a value that is not a string: a list with several values, an empty list,
     * a value that is not a string, or a name that is present more than once
     * with different casing. Callers must treat a value that is not a string as
     * an invalid header value, and must never use one of its values.
     *
     * @param array $headers Associative array of headers
     * @return array<string, mixed> Lowercase header names, each mapped to its
     *                              string value, or to a non-string value when
     *                              the header value is invalid
     */
    public static function normalize(array $headers): array
    {
        $valuesByName = [];
        foreach ($headers as $key => $value) {
            // A list has integer keys
            $valuesByName[strtolower((string) $key)][] = $value;
        }

        $normalized = [];
        foreach ($valuesByName as $name => $values) {
            $normalized[$name] = count($values) === 1 ? self::singleValue($values[0]) : $values;
        }
        return $normalized;
    }

    /**
     * Unwrap a list that contains exactly one string. Return any other value unchanged.
     */
    private static function singleValue(mixed $value): mixed
    {
        if (is_array($value) && array_is_list($value) && count($value) === 1 && is_string($value[0])) {
            return $value[0];
        }
        return $value;
    }
}
