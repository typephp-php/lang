<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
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
});
