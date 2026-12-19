<?php

declare(strict_types=1);

use TypePHP\Internal\Util\Config as TypePHPConfig;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function proxyCliCreateTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function proxyCliRemoveTempDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (! ($item instanceof SplFileInfo)) {
            continue;
        }
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('CLI Proxied TypePHP Commands (cache:* and report:*)', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('prints clearly grouped help separating AOT build, JIT cache, and violation reports', function () {
        $out = fopen('php://memory', 'r+');
        /** @var resource $out */
        CommandRunner::printHelp($out);
        rewind($out);
        $help = (string) stream_get_contents($out);
        fclose($out);

        expect($help)->toContain('EXECUTION & TOOLING')
            ->and($help)->toContain('AOT BUILD (.tphp -> .php files)')
            ->and($help)->toContain('JIT TRANSFORM CACHE (TypePHP runtime)')
            ->and($help)->toContain('VIOLATION REPORTS (TypePHP runtime)')
            ->and($help)->toContain('cache:warm')
            ->and($help)->toContain('cache:clear')
            ->and($help)->toContain('cache:rebuild')
            ->and($help)->toContain('report:show')
            ->and($help)->toContain('report:merge')
            ->and($help)->toContain('report:clear')
        ;
    });

    test('proxies cache:warm, cache:clear, and cache:rebuild for .tphp files', function () {
        $tmpDir = proxyCliCreateTempDir('tphp-proxy-cache');
        $srcDir = $tmpDir . '/src';
        $cacheDir = $tmpDir . '/cache';

        try {
            mkdir($srcDir, 0777, true);
            mkdir($cacheDir, 0777, true);
            file_put_contents($srcDir . '/Box.tphp', "<?php\nnamespace App;\nclass Box<T> { public function get(T \$v): T { return \$v; } }\n");

            TypePHP::setConfig([
                'include' => [$srcDir . '/**'],
                'cache' => true,
                'cache_dir' => $cacheDir,
            ]);
            Lang::boot();

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            expect(CommandRunner::run(['cache:warm'], $out, $err))->toBe(0);
            rewind($out);
            $warmOut = (string) stream_get_contents($out);
            $cachedFiles = glob($cacheDir . '/*.php') ?: [];

            expect($warmOut)->toContain('Cache warm-up complete')
                ->and($cachedFiles)->toHaveCount(1)
                ->and((string) file_get_contents($cachedFiles[0]))->toContain('@template T')
            ;

            $out2 = fopen('php://memory', 'r+');
            /** @var resource $out2 */
            expect(CommandRunner::run(['cache:clear'], $out2, $err))->toBe(0);
            expect(glob($cacheDir . '/*.php') ?: [])->toBe([]);

            $out3 = fopen('php://memory', 'r+');
            /** @var resource $out3 */
            expect(CommandRunner::run(['cache:rebuild'], $out3, $err))->toBe(0);
            expect(glob($cacheDir . '/*.php') ?: [])->toHaveCount(1);

            fclose($out);
            fclose($out2);
            fclose($out3);
            fclose($err);
        } finally {
            proxyCliRemoveTempDir($tmpDir);
        }
    });

    test('warms cache cleanly after bootPreprocessorOnly() (auto_boot => false) while respecting explicit enabled => false', function () {
        $tmpDir = proxyCliCreateTempDir('tphp-proxy-autoboot');
        $srcDir = $tmpDir . '/src';
        $cacheDir = $tmpDir . '/cache';

        try {
            mkdir($srcDir, 0777, true);
            mkdir($cacheDir, 0777, true);
            file_put_contents($srcDir . '/Sample.tphp', "<?php\nfunction inc(positive-int \$n): positive-int { return \$n + 1; }\n");

            TypePHP::setConfig([
                'enabled' => true,
                'auto_boot' => false,
                'include' => [$srcDir . '/**'],
                'cache' => true,
                'cache_dir' => $cacheDir,
            ]);
            Lang::bootPreprocessorOnly();
            expect(TypePHPConfig::isEnabled())->toBeFalse();

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            expect(CommandRunner::run(['cache:warm'], $out, $err))->toBe(0)
                ->and(glob($cacheDir . '/*.php') ?: [])->toHaveCount(1)
            ;

            expect(CommandRunner::run(['cache:clear'], $out, $err))->toBe(0);

            TypePHP::setConfig([
                'enabled' => false,
                'auto_boot' => false,
                'include' => [$srcDir . '/**'],
                'cache' => true,
                'cache_dir' => $cacheDir,
            ]);
            Lang::bootPreprocessorOnly();

            expect(CommandRunner::run(['cache:warm'], $out, $err))->toBe(0)
                ->and(glob($cacheDir . '/*.php') ?: [])->toBe([])
            ;

            fclose($out);
            fclose($err);
        } finally {
            proxyCliRemoveTempDir($tmpDir);
        }
    });

    test('proxies report:merge, report:show, report, and report:clear with tphp usage text', function () {
        $tmpDir = proxyCliCreateTempDir('tphp-proxy-report');
        $r1 = $tmpDir . '/r1.json';
        $r2 = $tmpDir . '/r2.json';
        $merged = $tmpDir . '/merged.json';

        try {
            $violation = [
                'file' => 'src/Box.tphp',
                'line' => 12,
                'function' => 'App\\Box::add',
                'kind' => 'parameter',
                'target' => '$item',
                'expected' => 'positive-int',
                'given' => 'int (-1)',
                'count' => 1,
                'message' => 'App\\Box::add(): Argument $item must be of type positive-int, int (-1) given',
            ];

            file_put_contents($r1, (string) json_encode(['violations' => [$violation]]));
            file_put_contents($r2, (string) json_encode(['violations' => [$violation]]));

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            expect(CommandRunner::run(['report:merge'], $out, $err))->toBe(1);
            rewind($err);
            $errOut = (string) stream_get_contents($err);
            expect($errOut)->toContain('tphp report:merge')
                ->and($errOut)->not()->toContain('vendor/bin/typephp')
            ;

            expect(CommandRunner::run(['report:merge', $r1, $r2, '--output=' . $merged], $out, $err))->toBe(0)
                ->and(is_file($merged))->toBeTrue()
            ;

            TypePHP::setConfig(['report_file' => $merged]);

            $showOut = fopen('php://memory', 'r+');
            /** @var resource $showOut */
            expect(CommandRunner::run(['report:show'], $showOut, $err))->toBe(1);
            rewind($showOut);
            $showText = (string) stream_get_contents($showOut);
            expect($showText)->toContain('src/Box.tphp')
                ->and($showText)->toContain('(x2)')
            ;

            $aliasOut = fopen('php://memory', 'r+');
            /** @var resource $aliasOut */
            expect(CommandRunner::run(['report'], $aliasOut, $err))->toBe(1);

            $clearOut = fopen('php://memory', 'r+');
            /** @var resource $clearOut */
            expect(CommandRunner::run(['report:clear'], $clearOut, $err))->toBe(0)
                ->and(is_file($merged))->toBeFalse()
            ;

            fclose($out);
            fclose($err);
            fclose($showOut);
            fclose($aliasOut);
            fclose($clearOut);
        } finally {
            proxyCliRemoveTempDir($tmpDir);
        }
    });
});
