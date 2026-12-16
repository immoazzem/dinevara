<?php

use App\Support\Money;

test('decimal strings parse into minor units without floats', function () {
    expect(Money::parseDecimal('280')->minor)->toBe(28000)
        ->and(Money::parseDecimal('280.5')->minor)->toBe(28050)
        ->and(Money::parseDecimal('280.55')->minor)->toBe(28055)
        ->and(Money::parseDecimal('0.01')->minor)->toBe(1)
        ->and(Money::parseDecimal('1,250.50')->minor)->toBe(125050)
        ->and(Money::parseDecimal(' 99.9 ')->minor)->toBe(9990)
        ->and(Money::parseDecimal('0')->minor)->toBe(0);
});

test('invalid money input is rejected, never silently rounded', function () {
    foreach (['280.555', 'abc', '', '-5', '12.34.56', '1e3', '৳500'] as $bad) {
        expect(fn () => Money::parseDecimal($bad))->toThrow(InvalidArgumentException::class);
    }
});

test('parsed money round-trips through formatting', function () {
    expect(Money::parseDecimal('1250.50')->format())->toBe('৳1,250.50')
        ->and(Money::parseDecimal('99.9')->format())->toBe('৳99.90');
});
