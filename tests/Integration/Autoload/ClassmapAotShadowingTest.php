<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Autoload\ComposerAutoloadMap;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('ComposerAutoloadMap: Classmap AOT Shadowing (TDD)', function () {
    afterEach(function () {
        Lang::reset();
    });

    test('prefers side-by-side compiled .php file over classmap .tphp entry', function () {
        $tmpDir = TempWorkspace::create('tphp-classmap-shadow')->root;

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
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });
});
