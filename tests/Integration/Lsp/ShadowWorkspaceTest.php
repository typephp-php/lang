<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('ShadowWorkspace', function () {
    test('skips project-root storage/, var/, cache/, and .tphp-check while syncing nested src/Storage/ and src/cache/', function () {
        $project = TempWorkspace::create('tphp-shadow-proj');
        $shadow = TempWorkspace::create('tphp-shadow-dir');

        try {
            $project->writeFile('src/Storage/Driver.tphp', "<?php\n\nnamespace App\\Storage;\n\nclass Driver<T> {}\n");
            $project->writeFile('src/cache/Store.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Cache;\n\nclass Store {}\n");
            $project->writeFile('storage/framework/views/compiled.php', "<?php\necho 'cached view';\n");
            $project->writeFile('storage/temp.tphp', "<?php\nclass TempStorage {}\n");
            $project->writeFile('var/cache/AppKernel.php', "<?php\nclass CachedKernel {}\n");
            $project->writeFile('cache/routes.php', "<?php\nreturn [];\n");
            $project->writeFile('.tphp-check/stale.php', "<?php\nclass StaleCheck {}\n");

            $workspace = new ShadowWorkspace($project->root, $shadow->root);
            $workspace->syncAll();

            expect(is_file($shadow->path('src/Storage/Driver.php')))->toBeTrue()
                ->and(is_file($shadow->path('src/cache/Store.php')))->toBeTrue()
                ->and(is_file($shadow->path('storage/framework/views/compiled.php')))->toBeFalse()
                ->and(is_file($shadow->path('storage/temp.php')))->toBeFalse()
                ->and(is_file($shadow->path('var/cache/AppKernel.php')))->toBeFalse()
                ->and(is_file($shadow->path('cache/routes.php')))->toBeFalse()
                ->and(is_file($shadow->path('.tphp-check/stale.php')))->toBeFalse()
            ;

            $watchedStorage = $project->writeFile('storage/framework/views/watched.php', "<?php\necho 'v2';\n");
            $watchedVar = $project->writeFile('var/cache/watched.php', "<?php\nclass WatchedVar {}\n");
            $watchedCache = $project->writeFile('cache/watched.php', "<?php\nreturn [];\n");
            $watchedNested = $project->writeFile('src/cache/WatchedStore.php', "<?php\n\nnamespace App\\Cache;\n\nclass WatchedStore {}\n");

            $workspace->syncPhpFile($watchedStorage, 1);
            $workspace->syncPhpFile($watchedVar, 1);
            $workspace->syncPhpFile($watchedCache, 1);
            $workspace->syncPhpFile($watchedNested, 1);

            expect(is_file($shadow->path('src/cache/WatchedStore.php')))->toBeTrue()
                ->and(is_file($shadow->path('storage/framework/views/watched.php')))->toBeFalse()
                ->and(is_file($shadow->path('var/cache/watched.php')))->toBeFalse()
                ->and(is_file($shadow->path('cache/watched.php')))->toBeFalse()
            ;
        } finally {
            $shadow->cleanup();
            $project->cleanup();
        }
    });

    test('UriMapper and ShadowWorkspace never overwrite real .tphp files on Windows drive-case mismatches or out-of-root opens', function () {
        $winMapper = new UriMapper('C:/PHP/test-project', 'C:/Users/dev/AppData/Local/Temp/tphp-lsp-win');
        $lowerUri = 'file:///c%3A/PHP/test-project/src/Collection/GenericCollection.tphp';
        $lowerPath = (string) UriMapper::uriToPath($lowerUri);

        expect($winMapper->toShadowPath($lowerPath))
            ->toBe('C:/Users/dev/AppData/Local/Temp/tphp-lsp-win/src/Collection/GenericCollection.php')
            ->and($winMapper->toShadowPath('c:/php/test-project/src/Box.tphp'))
            ->toBe('C:/Users/dev/AppData/Local/Temp/tphp-lsp-win/src/Box.php')
            ->and($winMapper->toShadowPath('D:/outside/Standalone.tphp'))
            ->toStartWith('C:/Users/dev/AppData/Local/Temp/tphp-lsp-win/_external/')
            ->and($winMapper->toShadowPath('D:/outside/Standalone.tphp'))
            ->toEndWith('.php')
        ;

        $projectDir = TempWorkspace::create('tphp-save-proj')->root;
        $outsideDir = TempWorkspace::create('tphp-save-outside')->root;
        $shadowDir = TempWorkspace::create('tphp-save-shadow')->root;

        try {
            $outsideTphp = $outsideDir . '/Outside.tphp';
            $originalSource = "<?php\n\nclass Outside<T> {}\n";
            file_put_contents($outsideTphp, $originalSource);

            $workspace = new ShadowWorkspace($projectDir, $shadowDir);
            $writtenShadow = $workspace->writeShadowFile($outsideTphp, "<?php\n/** @template T */\nclass Outside {}\n");

            expect($writtenShadow)->toStartWith($shadowDir . '/_external/')
                ->and($writtenShadow)->toEndWith('.php')
                ->and((string) file_get_contents($outsideTphp))->toBe($originalSource)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
            ShadowWorkspace::deleteDirectorySafe($outsideDir);
        }
    });
});
