<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Cli\ConfigInitCommand;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function uxTempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-ux-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function uxRemoveDir(string $dir): void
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

describe('UX Onboarding: Script-Only Quiet Build & Auto composer.json Bridge Registration', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('skips autoload_bridge_not_registered and out_dir_without_autoload warnings on procedural script-only projects', function () {
        $tmpDir = uxTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/script.tphp', "<?php\n\npositive-int \$count = 3;\necho \$count;\n");
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'require-dev' => ['typephp/lang' => '*'],
            ]));

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => 'dist']);

            $res = Builder::build();
            expect($res['compiled'])->toBe(1)
                ->and($res['diagnostics'])->toBe([])
            ;

            $noAuto = Builder::build(force: true, emitAutoloadOverride: false);
            expect($noAuto['diagnostics'])->toBe([]);
        } finally {
            uxRemoveDir($tmpDir);
        }
    });

    test('registerBridgeInComposer preserves 2-space indent, CRLF, empty JSON objects, and is idempotent', function () {
        $tmpDir = uxTempDir();

        try {
            $composerPath = $tmpDir . '/composer.json';
            $raw = "{\r\n  \"name\": \"acme/demo\",\r\n  \"require\": {},\r\n  \"extra\": {},\r\n  \"autoload\": {\r\n    \"psr-4\": {\r\n      \"Acme\\\\\": \"src/\"\r\n    }\r\n  }\r\n}\r\n";
            file_put_contents($composerPath, $raw);

            $bridgePath = $tmpDir . '/tphp_autoload.php';
            file_put_contents($bridgePath, "<?php\n");

            $first = AutoloadGenerator::registerBridgeInComposer($tmpDir, $bridgePath);
            $updated = (string) file_get_contents($composerPath);

            expect($first['status'])->toBe('registered')
                ->and($first['entry'])->toBe('tphp_autoload.php')
                ->and($updated)->toContain("\r\n")
                ->and($updated)->toContain("  \"require\": {},\r\n")
                ->and($updated)->toContain("  \"extra\": {},\r\n")
                ->and($updated)->toContain("    \"files\": [\r\n      \"tphp_autoload.php\"\r\n    ]\r\n")
            ;

            $second = AutoloadGenerator::registerBridgeInComposer($tmpDir, $bridgePath);
            expect($second['status'])->toBe('already_registered')
                ->and((string) file_get_contents($composerPath))->toBe($updated)
            ;
        } finally {
            uxRemoveDir($tmpDir);
        }
    });

    test('tphp build --init-bridge registers composer.json before auditing so the same run has zero warnings, and --no-composer-update opts out', function () {
        $tmpDir = uxTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nnamespace UxBuild;\n\nclass Box<T> {}\n");
            $composerPath = $tmpDir . '/composer.json';
            file_put_contents($composerPath, (string) json_encode([
                'autoload' => ['psr-4' => ['UxBuild\\' => 'src/']],
            ], \JSON_PRETTY_PRINT));

            Config::setProjectRoot($tmpDir);

            $out1 = fopen('php://memory', 'r+');
            $err1 = fopen('php://memory', 'r+');
            /** @var resource $out1 */
            /** @var resource $err1 */

            $noUpdateCode = CommandRunner::run(['build', '--init-bridge', '--no-composer-update'], $out1, $err1);
            rewind($out1);
            $noUpdateText = (string) stream_get_contents($out1);
            $composerAfterNoUpdate = json_decode((string) file_get_contents($composerPath), true);

            expect($noUpdateCode)->toBe(0)
                ->and(is_file($tmpDir . '/tphp_autoload.php'))->toBeTrue()
                ->and(isset($composerAfterNoUpdate['autoload']['files']))->toBeFalse()
                ->and($noUpdateText)->toContain('autoload_bridge_not_registered')
            ;

            $out2 = fopen('php://memory', 'r+');
            $err2 = fopen('php://memory', 'r+');
            /** @var resource $out2 */
            /** @var resource $err2 */

            $autoCode = CommandRunner::run(['build', '--init-bridge', '--strict'], $out2, $err2);
            rewind($out2);
            $autoText = (string) stream_get_contents($out2);
            $composerAfterAuto = json_decode((string) file_get_contents($composerPath), true);

            expect($autoCode)->toBe(0)
                ->and($composerAfterAuto['autoload']['files'])->toBe(['tphp_autoload.php'])
                ->and($autoText)->toContain('Registered "tphp_autoload.php" in composer.json "autoload.files"')
                ->and($autoText)->not()->toContain('autoload_bridge_not_registered')
            ;

            fclose($out1);
            fclose($err1);
            fclose($out2);
            fclose($err2);
        } finally {
            uxRemoveDir($tmpDir);
        }
    });

    test('tphp config:init auto-scaffolds and registers tphp_autoload.php when composer.json exists, respects --no-bridge, and skips when PSR-4 already maps dist/', function () {
        $tmpDir = uxTempDir();
        $noBridgeDir = uxTempDir();
        $psr4Dir = uxTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/User.tphp', "<?php\n\nnamespace UxInit;\n\nclass User {}\n");
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['UxInit\\' => 'src/']],
            ], \JSON_PRETTY_PRINT));

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            expect((new ConfigInitCommand($tmpDir))->execute(['config:init'], $out, $err))->toBe(0)
                ->and(is_file($tmpDir . '/typephp.php'))->toBeTrue()
                ->and(is_file($tmpDir . '/tphp_autoload.php'))->toBeTrue()
            ;

            $decoded = json_decode((string) file_get_contents($tmpDir . '/composer.json'), true);
            expect($decoded['autoload']['files'])->toBe(['tphp_autoload.php']);

            Config::setProjectRoot($tmpDir);
            $buildRes = Builder::build();
            expect($buildRes['diagnostics'])->toBe([]);

            file_put_contents($noBridgeDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
            ]));
            expect((new ConfigInitCommand($noBridgeDir))->execute(['config:init', '--no-bridge'], $out, $err))->toBe(0)
                ->and(is_file($noBridgeDir . '/typephp.php'))->toBeTrue()
                ->and(is_file($noBridgeDir . '/tphp_autoload.php'))->toBeFalse()
            ;

            file_put_contents($psr4Dir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['App\\' => ['dist/src/', 'src/']]],
            ]));
            expect((new ConfigInitCommand($psr4Dir))->execute(['config:init'], $out, $err))->toBe(0)
                ->and(is_file($psr4Dir . '/typephp.php'))->toBeTrue()
                ->and(is_file($psr4Dir . '/tphp_autoload.php'))->toBeFalse()
            ;

            fclose($out);
            fclose($err);
        } finally {
            uxRemoveDir($tmpDir);
            uxRemoveDir($noBridgeDir);
            uxRemoveDir($psr4Dir);
        }
    });
});
