<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Utils;

/**
 * @internal This class is not part of the public API and may change without notice.
 *           Use ShopifyApp class instead.
 */
class Shop
{
    /**
     * Hostname labels contain 1-63 ASCII letters, digits or hyphens,
     * with a letter or digit at each end (RFC 1035 §2.3.1, RFC 1123 §2.1).
     */
    private const SHOP_NAME_PATTERN = '[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?';
    private const SHOP_DOMAIN_PATTERN = self::SHOP_NAME_PATTERN . '\.myshopify\.com';

    /**
     * Check that a value is a valid shop name, e.g. "shop-name".
     */
    public static function isValidShopName(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A' . self::SHOP_NAME_PATTERN . '\z/', $value) === 1;
    }

    /**
     * Check that a valid shop domain starts at a position in a text.
     */
    public static function startsWithValidShopDomain(string $text, int $position): bool
    {
        return preg_match('/\G' . self::SHOP_DOMAIN_PATTERN . '/', $text, $matches, 0, $position) === 1;
    }

    /**
     * Check that a value is a valid shop domain, e.g. "shop-name.myshopify.com".
     */
    public static function isValidShopDomain(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A' . self::SHOP_DOMAIN_PATTERN . '\z/', $value) === 1;
    }
}
