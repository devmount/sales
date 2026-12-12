<?php

use Illuminate\Support\Number;

it('formats values in thousands of euros with one decimal', function (float $value, string $expected) {
    Number::withLocale('de', function () use ($value, $expected) {
        expect(Number::kiloEuro($value))->toBe($expected);
    });
})->with([
    [49612.03, '49,6 k€'],
    [50000, '50,0 k€'],
    [500, '0,5 k€'],
    [0, '0,0 k€'],
    [-1250, '-1,3 k€'],
]);
