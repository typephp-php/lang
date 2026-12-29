<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Tests\Support\FixtureLoader;

describe('Formatter Golden Fixtures', function () {
    test('formats golden .in.tphp/.out.tphp fixture pairs idempotently', function (string $input, string $expected) {
        $formatted = Formatter::format($input, 'src/GoldenFixture.tphp');

        expect($formatted)->toBe($expected)
            ->and(Formatter::format($formatted, 'src/GoldenFixture.tphp'))->toBe($formatted)
        ;
    })->with(static fn (): array => FixtureLoader::goldenPairs('Formatter'));
});
