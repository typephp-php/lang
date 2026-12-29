<?php

declare(strict_types=1);

namespace TypePHP\Lang\Tests\Support;

use RuntimeException;

/**
 * Resolves and reads static fixture files and formatter golden pairs under `tests/Fixtures/`.
 */
final class FixtureLoader
{
    public static function root(): string
    {
        $real = realpath(\dirname(__DIR__) . '/Fixtures');
        if ($real === false) {
            throw new RuntimeException('tests/Fixtures directory not found.');
        }

        return str_replace('\\', '/', $real);
    }

    public static function path(string $relative): string
    {
        $trimmed = ltrim(str_replace('\\', '/', $relative), '/');

        return $trimmed === '' ? self::root() : (self::root() . '/' . $trimmed);
    }

    public static function read(string $relative): string
    {
        $file = self::path($relative);
        if (! is_file($file)) {
            throw new RuntimeException("Fixture file does not exist: {$file}");
        }

        $content = file_get_contents($file);
        if (! \is_string($content)) {
            throw new RuntimeException("Failed to read fixture file: {$file}");
        }

        return $content;
    }

    /**
     * Discovers `*.in.tphp` / `*.out.tphp` golden pairs inside a fixture subdirectory,
     * keyed by basename for direct use in Pest `->with(...)` datasets.
     *
     * @return array<string, array{input: string, expected: string}>
     */
    public static function goldenPairs(string $fixtureDir): array
    {
        $dir = self::path($fixtureDir);
        if (! is_dir($dir)) {
            throw new RuntimeException("Golden fixture directory does not exist: {$dir}");
        }

        $files = glob($dir . '/*.in.tphp');
        if ($files === false) {
            return [];
        }
        sort($files);

        /** @var array<string, array{input: string, expected: string}> $pairs */
        $pairs = [];
        foreach ($files as $inFile) {
            $base = basename($inFile, '.in.tphp');
            $outFile = $dir . '/' . $base . '.out.tphp';
            if (! is_file($outFile)) {
                throw new RuntimeException("Missing expected golden file for '{$base}': {$outFile}");
            }

            $pairs[$base] = [
                'input' => (string) file_get_contents($inFile),
                'expected' => (string) file_get_contents($outFile),
            ];
        }

        return $pairs;
    }
}
