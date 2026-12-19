<?php

declare(strict_types=1);

use TypePHP\Lang\Lang;

describe('Bootstrap Parallel & Tooling Mode Resolution', function () {
    test('skips booting for static analysis, linting, and composer binaries', function () {
        expect(Lang::resolveBootMode(['vendor/bin/phpstan', 'analyse'], []))->toBe('skip')
            ->and(Lang::resolveBootMode(['vendor/bin/pint', '--parallel'], []))->toBe('skip')
            ->and(Lang::resolveBootMode(['php', 'vendor/bin/psalm'], []))->toBe('skip')
            ->and(Lang::resolveBootMode(['composer', 'dump-autoload'], []))->toBe('skip')
        ;
    });

    test('uses preprocessor-only mode for parallel parent coordinators without worker env vars', function () {
        expect(Lang::resolveBootMode(['vendor/bin/pest', '--parallel'], []))->toBe('preprocessor')
            ->and(Lang::resolveBootMode(['vendor/bin/pest', '-p'], []))->toBe('preprocessor')
            ->and(Lang::resolveBootMode(['vendor/bin/pest', '-p4'], []))->toBe('preprocessor')
            ->and(Lang::resolveBootMode(['vendor/bin/pest', '--processes=4'], []))->toBe('preprocessor')
            ->and(Lang::resolveBootMode(['php', 'vendor/bin/pest', '--parallel', '--compact'], []))->toBe('preprocessor')
            ->and(Lang::resolveBootMode(['vendor/bin/paratest', '-p', '4'], []))->toBe('preprocessor')
            ->and(Lang::resolveBootMode(['vendor/bin/paratest'], ['TEST_TOKEN' => '']))->toBe('preprocessor')
        ;
    });

    test('boots in full mode for serial tests and parallel worker processes', function () {
        expect(Lang::resolveBootMode(['vendor/bin/pest', '--compact'], []))->toBe('full')
            ->and(Lang::resolveBootMode(['vendor/bin/phpunit'], []))->toBe('full')
            ->and(Lang::resolveBootMode(['vendor/pestphp/pest/bin/worker.php'], ['TEST_TOKEN' => '1', 'PARATEST' => '1']))->toBe('full')
            ->and(Lang::resolveBootMode(['vendor/brianium/paratest/bin/phpunit-wrapper.php'], ['TEST_TOKEN' => '2']))->toBe('full')
            ->and(Lang::resolveBootMode(['vendor/bin/pest', '--parallel'], ['PEST_PARALLEL_WORKER_ID' => '1']))->toBe('full')
            ->and(Lang::resolveBootMode(['vendor/bin/paratest'], ['TEST_TOKEN' => '1']))->toBe('full')
        ;
    });
});
