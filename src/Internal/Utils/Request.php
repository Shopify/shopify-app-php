<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Utils;

/**
 * @internal This class is not part of the public API and may change without notice.
 *           Use ShopifyApp class instead.
 */
class Request
{
    private const REDACTED = '[REDACTED]';
    private const SENSITIVE_BODY_FIELDS = [
        'client_secret',
        'subject_token',
        'refresh_token',
        'access_token',
        'client_assertion',
    ];
    /**
     * Fields an OAuth token endpoint returns that are reusable credentials. A
     * debug log is a lower-trust sink than the app runtime, so these must never
     * reach it.
     */
    private const SENSITIVE_RESPONSE_BODY_FIELDS = [
        'access_token',
        'refresh_token',
        'client_secret',
    ];
    private const SENSITIVE_HEADER_FIELDS = [
        'x-shopify-access-token',
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-shopify-hmac-sha256',
        'shopify-hmac-sha256',
        'shopify-storefront-private-token',
        'x-shopify-storefront-access-token',
    ];
    private const URL_HEADER_FIELDS = ['referer', 'location'];
    private const SENSITIVE_URL_PARAMS = ['signature', 'id_token', 'hmac'];

    /**
     * Redact sensitive values from a request object for logging.
     *
     * Redacts sensitive headers, URL parameters, and body fields, then converts
     * empty header arrays to objects to match expected JSON format (PHP's
     * json_encode() converts empty arrays to [] instead of {}).
     *
     * @param array $req Request object with method, headers, url, body
     * @return array Redacted request object safe for logging
     */
    public static function redactForLog(array $req): array
    {
        $result = $req;

        // Frameworks pass headers as objects that can be iterated, such as a HeaderBag
        if (isset($result['headers']) && $result['headers'] instanceof \Traversable) {
            $result['headers'] = iterator_to_array($result['headers']);
        }

        // Redact sensitive headers (case-insensitive key match)
        if (isset($result['headers']) && is_array($result['headers'])) {
            $result['headers'] = self::redactHeadersForLog($result['headers']);
        }

        // Redact sensitive URL query parameters
        if (isset($result['url']) && is_string($result['url'])) {
            $result['url'] = self::sanitizeUrl($result['url']);
        }

        // Redact sensitive fields in a JSON or form-encoded body
        if (isset($result['body']) && is_string($result['body'])) {
            $body = json_decode($result['body'], true);
            if (is_array($body)) {
                $result['body'] = json_encode(self::redactBodyFields($body));
            } else {
                $result['body'] = self::redactTextBody($result['body']);
            }
        }

        return $result;
    }

    /**
     * Redact sensitive headers and URL-carrying headers for logging.
     *
     * Converts an empty header array to an object so json_encode() produces {}
     * instead of [].
     *
     * @param array $headers Header map (string or list values)
     * @return array|object Redacted headers safe for logging
     */
    public static function redactHeadersForLog(array $headers): array|object
    {
        foreach ($headers as $key => $value) {
            // A list has integer keys
            $name = strtolower((string) $key);
            if (in_array($name, self::SENSITIVE_HEADER_FIELDS, true)) {
                $headers[$key] = self::REDACTED;
            } elseif (in_array($name, self::URL_HEADER_FIELDS, true)) {
                // Embedded app URLs and redirects can carry sensitive query parameters
                $headers[$key] = self::redactUrlHeader($value);
            }
        }
        // Ensure headers is an object, not an array, when empty
        return empty($headers) ? (object)[] : $headers;
    }

    /**
     * Redact sensitive query parameters in the value of a URL-carrying header
     * such as Referer or Location.
     *
     * Frameworks give a header value as a string or as a list of strings.
     *
     * @param mixed $value The header value
     * @return mixed The value with each URL redacted. A value that is not a
     *               string, in or out of a list, is returned unchanged
     */
    private static function redactUrlHeader(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::sanitizeUrl($value);
        }
        if (is_array($value)) {
            return array_map(
                static fn (mixed $item): mixed => is_string($item) ? self::sanitizeUrl($item) : $item,
                $value
            );
        }
        return $value;
    }

    /**
     * Whether a body that did not decode starts like JSON and may name a field.
     *
     * A JSON string can write any character as an escape, so a backslash
     * counts as a name.
     *
     * @param string $body The raw body
     * @param string[] $names The field names to look for
     */
    private static function undecodedJsonMayName(string $body, array $names): bool
    {
        if (!in_array(substr(ltrim($body, "\xEF\xBB\xBF \t\r\n"), 0, 1), ['{', '['], true)) {
            return false;
        }
        foreach ([...$names, '\\'] as $name) {
            if (str_contains($body, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Redact a body that did not decode as JSON.
     *
     * JSON that is cut short or too deeply nested to decode can't be redacted
     * field by field, so none of it is logged when it may name a sensitive
     * field. Any other body is redacted as form-encoded, and so is any
     * "name":"value" in it.
     *
     * @param string $body The raw body
     * @return string The body with sensitive field values replaced by
     *                [REDACTED], or [REDACTED] alone
     */
    private static function redactTextBody(string $body): string
    {
        if (self::undecodedJsonMayName($body, self::SENSITIVE_BODY_FIELDS)) {
            return self::REDACTED;
        }

        $names = implode('|', array_map(
            static fn (string $name): string => preg_quote($name, '/'),
            self::SENSITIVE_BODY_FIELDS
        ));
        $body = preg_replace(
            '/("(?:' . $names . ')"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"?/s',
            '${1}"' . self::REDACTED . '"',
            $body
        );

        // Fail closed: never fall back to the unredacted body.
        return $body === null ? self::REDACTED : self::redactParams($body, self::SENSITIVE_BODY_FIELDS, '(?:^|&)');
    }

    /**
     * Redact sensitive fields at any depth of a decoded JSON body.
     *
     * @param array $body The decoded JSON body
     * @return array The body with sensitive field values replaced by [REDACTED]
     */
    private static function redactBodyFields(array $body): array
    {
        $modified = false;
        return self::redactFields($body, self::SENSITIVE_BODY_FIELDS, $modified);
    }

    /**
     * Redact named fields at any depth of a decoded JSON structure.
     *
     * @param array $data The decoded JSON array or object
     * @param string[] $fields Field names to redact
     * @param bool $modified Set to true when at least one field is replaced
     * @return array The structure with matching field values replaced by [REDACTED]
     */
    private static function redactFields(array $data, array $fields, bool &$modified): array
    {
        foreach ($data as $key => $value) {
            if (in_array($key, $fields, true)) {
                $data[$key] = self::REDACTED;
                $modified = true;
            } elseif (is_array($value)) {
                $data[$key] = self::redactFields($value, $fields, $modified);
            }
        }
        return $data;
    }

    /**
     * Redact issued OAuth credentials from a response body before logging it.
     *
     * A 200 from the OAuth token endpoint carries the access_token and
     * refresh_token that were just issued. Both are reusable credentials, so
     * logging the response verbatim would let anyone with log access replay
     * them. Every other field is preserved so the log stays useful for
     * debugging.
     *
     * The body is only re-encoded when something was actually redacted, so a
     * body that carries no credentials keeps its original formatting.
     *
     * @param string $body The raw response body
     * @return string The response body safe for logging
     */
    public static function redactResponseBodyForLog(string $body): string
    {
        $parsed = json_decode($body, true);

        if (!is_array($parsed)) {
            // JSON that can't be decoded can't be redacted field by field.
            return $parsed === null && self::undecodedJsonMayName($body, self::SENSITIVE_RESPONSE_BODY_FIELDS)
                ? self::REDACTED
                : $body;
        }

        $modified = false;
        $parsed = self::redactFields($parsed, self::SENSITIVE_RESPONSE_BODY_FIELDS, $modified);

        if (!$modified) {
            return $body;
        }

        $encoded = json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Fail closed: never fall back to the unredacted body.
        return $encoded === false ? self::REDACTED : $encoded;
    }

    /**
     * Redact sensitive query parameter values in a URL string.
     *
     * @param string $url The URL to sanitize
     * @return string The URL with sensitive query parameter values replaced by [REDACTED]
     */
    private static function sanitizeUrl(string $url): string
    {
        return self::redactParams($url, self::SENSITIVE_URL_PARAMS, '[?&]');
    }

    /**
     * Redact the values of the named params in a query or form-encoded string.
     *
     * @param string $text The query or form-encoded string
     * @param array $names Names of the params to redact
     * @param string $start Pattern for the text that comes before a param name
     * @return string The text with the values of the named params replaced by [REDACTED]
     */
    private static function redactParams(string $text, array $names, string $start): string
    {
        foreach ($names as $name) {
            $text = preg_replace(
                '/(' . $start . self::encodedName($name) . '=)[^&]*/i',
                '${1}' . self::REDACTED,
                $text
            ) ?? $text;
        }
        return $text;
    }

    /**
     * Build a pattern for a param name with any of its characters percent-encoded.
     *
     * @param string $name The param name
     * @return string The pattern, for use between "/" delimiters
     */
    private static function encodedName(string $name): string
    {
        $pattern = '';
        foreach (str_split($name) as $char) {
            $pattern .= '(?:' . preg_quote($char, '/')
                . '|%' . bin2hex($char) . '|%' . bin2hex(strtoupper($char)) . ')';
        }
        return $pattern;
    }
}
