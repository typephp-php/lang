<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Autoload\ComposerAutoloadMap;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Lang;

function classmapShadowCreateDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-classmap-shadow-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function classmapShadowRemoveDir(string $dir): void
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
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('ComposerAutoloadMap: Classmap AOT Shadowing (TDD)', function () {
    afterEach(function () {
        Lang::reset();
    });

    // Edge Case #5: Side-by-side .php must take precedence over classmap .tphp just like PSR-4
    test('prefers side-by-side compiled .php file over classmap .tphp entry', function () {
        $tmpDir = classmapShadowCreateDir();

        try {
            mkdir($tmpDir . '/legacy', 0777, true);

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'classmap' => ['legacy'],
                ],
            ]));

            $onlyTphp = $tmpDir . '/legacy/OnlyTphp.tphp';
            $dualTphp = $tmpDir . '/legacy/DualLegacy.tphp';
            $dualPhp = $tmpDir . '/legacy/DualLegacy.php';

            file_put_contents($onlyTphp, "<?php\nnamespace LegacyShadow;\nclass OnlyTphp {}\n");
            file_put_contents($dualTphp, "<?php\nnamespace LegacyShadow;\nclass DualLegacy {}\n");
            file_put_contents($dualPhp, "<?php\ndeclare(strict_types=1);\nnamespace LegacyShadow;\nclass DualLegacy {}\n");

            ComposerAutoloadMap::setProjectRoot($tmpDir);

            expect(TphpAutoloader::findFile('LegacyShadow\\OnlyTphp'))->toBe($onlyTphp)
                ->and(TphpAutoloader::findFile('LegacyShadow\\DualLegacy'))->toBeNull()
            ;
        } finally {
            classmapShadowRemoveDir($tmpDir);
        }
    });
});
