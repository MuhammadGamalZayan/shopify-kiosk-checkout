<?php

use App\Support\Money;

it('converts Shopify decimals to piastres without float rounding', function (string $decimal, int $minor) {
    expect(Money::fromDecimal($decimal))->toBe($minor);
})->with([
    ['100', 10000],
    ['100.5', 10050],
    ['100.50', 10050],
    ['0.07', 7],
    ['19.99', 1999],
]);

it('refuses malformed amounts', function (string $decimal) {
    Money::fromDecimal($decimal);
})->throws(InvalidArgumentException::class)->with(['-1', '1.234', 'abc', '']);

it('formats amounts for Shopify and for people', function () {
    expect(Money::toDecimal(48500))->toBe('485.00')
        ->and(Money::toDecimal(7))->toBe('0.07')
        ->and(Money::format(48500))->toBe('485 EGP')
        ->and(Money::format(5956))->toBe('59.56 EGP')
        ->and(Money::format(123456700))->toBe('1,234,567 EGP');
});
