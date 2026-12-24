<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Autoload\ClassMapScanner;
use TypePHP\Lang\Internal\Autoload\ComposerAutoloadMap;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Lang;

function createTempAutoloadDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-autoload-test-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function removeTempDirRecursive(string $dir): void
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

describe('Composer Autoloading (PSR-4, ClassMapScanner, TphpAutoloader)', function () {
    afterEach(function () {
        Lang::reset();
    });

    test('ClassMapScanner indexes class, interface, trait, and enum while ignoring ::class and anonymous classes', function () {
        $source = <<<'TPHP'
<?php

namespace Demo\Models;

final readonly class Box<T>
{
    public function make(): object
    {
        $cls = Box::class;

        return new class extends Box<int> {};
    }
}

interface Repo<T> {}
trait LogTrait<T> {}
enum Status: string { case Active = 'active'; }
TPHP;

        $symbols = ClassMapScanner::extractDeclaredSymbols($source);

        expect($symbols)->toBe([
            'Demo\Models\Box',
            'Demo\Models\Repo',
            'Demo\Models\LogTrait',
            'Demo\Models\Status',
        ]);
    });

    test('ClassMapScanner preserves current namespace across relative namespace calls and semi-reserved namespace members', function () {
        $source = <<<'TPHP'
<?php

namespace Demo\Models;

class First<T>
{
    public const string namespace = 'const';

    public function namespace(): string
    {
        namespace\helper();
        namespace \helper();
        $this->namespace();

        return self::namespace;
    }
}

class Second<T> {}
TPHP;

        $symbols = ClassMapScanner::extractDeclaredSymbols($source);

        expect($symbols)->toBe([
            'Demo\Models\First',
            'Demo\Models\Second',
        ]);
    });

    test('resolves PSR-4 .tphp files and prefers side-by-side .php when present', function () {
        $tmpDir = createTempAutoloadDir();

        try {
            mkdir($tmpDir . '/src/Sub', 0777, true);
            file_put_contents($tmpDir . '/src/Sub/OnlyTphp.tphp', "<?php\nnamespace Acme\\Sub;\nclass OnlyTphp {}\n");
            file_put_contents($tmpDir . '/src/Sub/Dual.tphp', "<?php\nnamespace Acme\\Sub;\nclass Dual {}\n");
            file_put_contents($tmpDir . '/src/Sub/Dual.php', "<?php\nnamespace Acme\\Sub;\nclass Dual {}\n");

            Lang::addPsr4('Acme\\', $tmpDir . '/src');

            expect(Lang::findFile('Acme\\Sub\\OnlyTphp'))->toBe($tmpDir . '/src/Sub/OnlyTphp.tphp')
                ->and(Lang::findFile('Acme\\Sub\\Dual'))->toBeNull()
                ->and(Lang::findFile('Acme\\Sub\\Missing'))->toBeNull()
            ;
        } finally {
            removeTempDirRecursive($tmpDir);
        }
    });

    test('reads autoload.classmap and autoload-dev.classmap from composer.json and invalidates on mtime change', function () {
        $tmpDir = createTempAutoloadDir();

        try {
            mkdir($tmpDir . '/legacy', 0777, true);
            mkdir($tmpDir . '/dev-fixtures', 0777, true);

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'classmap' => ['legacy'],
                ],
                'autoload-dev' => [
                    'classmap' => ['dev-fixtures/DevHelper.tphp'],
                ],
            ]));

            $legacyFile = $tmpDir . '/legacy/CustomNamedFile.tphp';
            file_put_contents($legacyFile, "<?php\nnamespace Legacy;\nclass FirstClass<T> {}\n");

            $devFile = $tmpDir . '/dev-fixtures/DevHelper.tphp';
            file_put_contents($devFile, "<?php\nnamespace DevFixtures;\nclass DevHelper {}\n");

            ComposerAutoloadMap::setProjectRoot($tmpDir);

            expect(TphpAutoloader::findFile('Legacy\\FirstClass'))->toBe($legacyFile)
                ->and(TphpAutoloader::findFile('DevFixtures\\DevHelper'))->toBe($devFile)
                ->and(TphpAutoloader::findFile('Legacy\\SecondClass'))->toBeNull()
            ;

            file_put_contents($legacyFile, "<?php\nnamespace Legacy;\nclass FirstClass<T> {}\nclass SecondClass {}\n");
            @touch($legacyFile, time() + 5);

            expect(TphpAutoloader::findFile('Legacy\\SecondClass'))->toBe($legacyFile);
        } finally {
            removeTempDirRecursive($tmpDir);
        }
    });

    test('invalidates directory classmap cache when nested subdirectories or zero-class .tphp files receive new classes', function () {
        $tmpDir = createTempAutoloadDir();

        try {
            $subDir = $tmpDir . '/legacy/Nested/Sub';
            mkdir($subDir, 0777, true);

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'classmap' => ['legacy'],
                ],
            ]));

            $emptyFile = $tmpDir . '/legacy/EmptyInitially.tphp';
            file_put_contents($emptyFile, "<?php\n// placeholder\n");

            ComposerAutoloadMap::setProjectRoot($tmpDir);
            expect(TphpAutoloader::findFile('Legacy\\AppearedLater'))->toBeNull()
                ->and(TphpAutoloader::findFile('Legacy\\Nested\\DeepClass'))->toBeNull()
            ;

            file_put_contents($emptyFile, "<?php\nnamespace Legacy;\nclass AppearedLater {}\n");
            @touch($emptyFile, time() + 5);

            $deepFile = $subDir . '/DeepClass.tphp';
            file_put_contents($deepFile, "<?php\nnamespace Legacy\\Nested;\nclass DeepClass {}\n");
            @touch($subDir, time() + 5);

            expect(TphpAutoloader::findFile('Legacy\\AppearedLater'))->toBe($emptyFile)
                ->and(TphpAutoloader::findFile('Legacy\\Nested\\DeepClass'))->toBe($deepFile)
            ;
        } finally {
            removeTempDirRecursive($tmpDir);
        }
    });

    test('TphpAutoloader and ComposerAutoloadMap remain compatible when autoloaders are wrapped like Symfony DebugClassLoader', function () {
        $autoloadPath = realpath(__DIR__ . '/../../../vendor/autoload.php');
        expect($autoloadPath)->not()->toBeFalse();

        $tmpDir = createTempAutoloadDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $tphpFile = $tmpDir . '/src/WrappedBox.tphp';
            file_put_contents($tphpFile, "<?php\nnamespace WrappedTest;\nclass WrappedBox<T> { public int \$v = 42; }\n");

            $autoloadVar = var_export(str_replace('\\', '/', (string) $autoloadPath), true);
            $srcDirVar = var_export($tmpDir . '/src', true);
            $rootDirVar = var_export($tmpDir, true);

            $script = <<<PHP
require {$autoloadVar};
\TypePHP\TypePHP::setConfig(['include' => [{$rootDirVar} . '/**'], 'cache' => false]);
\TypePHP\Lang\Lang::boot();

\$origFunctions = spl_autoload_functions();
foreach (\$origFunctions as \$fn) {
    spl_autoload_unregister(\$fn);
}

foreach (\$origFunctions as \$fn) {
    \$isFinder = is_array(\$fn) && method_exists(\$fn[0], 'findFile');
    if (\$isFinder && is_string(\$fn[0])) {
        fwrite(STDERR, 'Autoloader registered as [class-string, method] with findFile() breaks Symfony DebugClassLoader');
        exit(2);
    }

    \$wrapper = static function (string \$class) use (\$fn): void {
        \$fn(\$class);
    };
    spl_autoload_register(\$wrapper);
}

\TypePHP\Lang\Lang::addPsr4('WrappedTest\\\\', {$srcDirVar});
\$box = new \WrappedTest\WrappedBox();
echo \$box->v;
PHP;

            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open([\PHP_BINARY, '-r', $script], $descriptors, $pipes);
            expect($proc)->not()->toBeFalse();

            if (\is_resource($proc)) {
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($proc);

                expect($exit)->toBe(0, $stderr)
                    ->and($stdout)->toBe('42')
                ;
            }
        } finally {
            removeTempDirRecursive($tmpDir);
        }
    });

    test('resolves absolute and relative classmap paths in composer.json via PathUtil without regexes', function () {
        $projectDir = createTempAutoloadDir();
        $externalDir = createTempAutoloadDir();

        try {
            $extFile = $externalDir . '/AbsClass.tphp';
            file_put_contents($extFile, "<?php\nnamespace AbsNs;\nclass AbsClass {}\n");

            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'classmap' => [$externalDir . '/'],
                ],
            ]));

            ComposerAutoloadMap::setProjectRoot($projectDir);

            expect(TphpAutoloader::findFile('AbsNs\\AbsClass'))->toBe($extFile);
        } finally {
            removeTempDirRecursive($projectDir);
            removeTempDirRecursive($externalDir);
        }
    });
});
