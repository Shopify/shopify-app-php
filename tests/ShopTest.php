<?php

declare(strict_types=1);

use Shopify\App\Internal\Utils\Shop;

require_once __DIR__ . '/../src/Internal/Utils/Shop.php';

$failures = 0;
$check = static function (bool $actual, bool $expected, string $case) use (&$failures): void {
    if ($actual !== $expected) {
        fwrite(STDERR, "Failed: $case\n");
        ++$failures;
    }
};

$prefix = 'path=/shop=';
$cases = [
    ['a', true],
    ['1', true],
    ['123', true],
    ['My--shop2', true],
    [str_repeat('a', 63), true],
    ['a' . str_repeat('-', 61) . '9', true],
    [str_repeat('a', 64), false],
    ['', false],
    ['-shop', false],
    ['shop-', false],
    ['shop---', false],
    ['shop_name', false],
    ['shop.name', false],
    ["shop\n", false],
];

foreach ($cases as [$name, $expected]) {
    $domain = $name . '.myshopify.com';
    $check(Shop::isValidShopName($name), $expected, "name $name");
    $check(Shop::isValidShopDomain($domain), $expected, "domain $domain");
    $check(
        Shop::startsWithValidShopDomain($prefix . $domain . 'timestamp=123', strlen($prefix)),
        $expected,
        "prefix $domain"
    );
}

$check(Shop::isValidShopDomain("shop.myshopify.com\n"), false, 'final newline');
$check(Shop::isValidShopDomain('shop.MYSHOPIFY.COM'), false, 'uppercase suffix');
$check(Shop::isValidShopDomain('shop.myshopify.com.evil'), false, 'extra suffix');
$check(Shop::startsWithValidShopDomain('!shop.myshopify.com', 0), false, 'wrong offset');
$check(Shop::isValidShopName(123), false, 'integer name');
$check(Shop::isValidShopDomain(null), false, 'null domain');

exit($failures === 0 ? 0 : 1);
