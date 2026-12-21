<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Internal\Io\CacheManager;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Fixtures\Php84\WidenedSetHook;
use TypePHP\TypePHP;

function edgeTddCreateTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function edgeTddRemoveDir(string $dir): void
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

$fixturesDir = str_replace('\\', '/', (string) realpath(__DIR__ . '/../Fixtures'));

describe('TDD: Transform Cache Preprocessor Versioning & PHP 8.4 Widened Set Hooks', function () use ($fixturesDir) {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('invalidates disk transform cache when the registered preprocessor version changes without source mtime change', function () {
        $tmpDir = edgeTddCreateTempDir('tphp-cache-ver');
        $cacheDir = $tmpDir . '/cache';
        $scriptFile = $tmpDir . '/probe.tphp';

        try {
            mkdir($cacheDir, 0777, true);
            file_put_contents($scriptFile, "<?php\nreturn 'raw';\n");

            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => true,
                'cache_dir' => $cacheDir,
                'cache_check_mtime' => true,
            ]);

            TypePHP::registerPreprocessor('tphp', static fn (string $src, string $file): string => "<?php\nreturn 'v1';\n", '1.0.0');
            TypePHP::boot();

            $keyV1 = CacheManager::getCacheKey($scriptFile);
            $firstResult = require $scriptFile;
            expect($firstResult)->toBe('v1');

            TypePHP::registerPreprocessor('tphp', static fn (string $src, string $file): string => "<?php\nreturn 'v2';\n", '2.0.0');

            $keyV2 = CacheManager::getCacheKey($scriptFile);
            $secondResult = require $scriptFile;

            expect($keyV2)->not()->toBe($keyV1)
                ->and($secondResult)->toBe('v2')
            ;
        } finally {
            edgeTddRemoveDir($tmpDir);
        }
    });

    test('allows PHP 8.4 widened set hook parameters while still enforcing the hook parameter contract and the stored property @var contract', function () use ($fixturesDir) {
        if (\PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('Requires PHP 8.4+ property hooks');
        }

        TypePHP::setConfig([
            'include' => [$fixturesDir . '/**'],
            'cache' => false,
        ]);
        Lang::boot();

        $obj = new WidenedSetHook();

        $obj->age = '42';
        expect($obj->age)->toBe(42);

        $obj->age = -5;
        expect($obj->age)->toBe(1);

        $obj->score = '99';
        expect($obj->score)->toBe(99);

        expect(static function () use ($obj): void {
            $obj->score = 'not-numeric';
        })->toThrow(TypePHPTypeError::class, 'numeric-string');

        $obj->tag = '';
        expect($obj->tag)->toBe('default');

        $obj->tag = '  hello  ';
        expect($obj->tag)->toBe('hello');

        $obj->clamped = '25';
        expect($obj->clamped)->toBe(25);

        expect(static function () use ($obj): void {
            $obj->broken = 5;
        })->toThrow(TypePHPTypeError::class, 'positive-int');
    });

    test('compiles and executes native PHP 8.3+ typed class constants with runtime enforcement', function () {
        $tmpDir = edgeTddCreateTempDir('tphp-typed-const');
        $constFile = $tmpDir . '/ConfigHolder.tphp';
        $ns = 'EdgeTypedConst_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($constFile, <<<TPHP
<?php

namespace {$ns};

class ConfigHolder
{
    public const positive-int MAX_ITEMS = 100;
    public const non-empty-string LABEL = 'active';
}
TPHP);

            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $constFile;

            $fqcn = $ns . '\\ConfigHolder';
            $ref = new ReflectionClass($fqcn);
            $constRef = $ref->getReflectionConstant('MAX_ITEMS');

            expect($fqcn::MAX_ITEMS)->toBe(100)
                ->and($fqcn::LABEL)->toBe('active')
                ->and($constRef)->not()->toBeFalse()
                ->and((string) $constRef->getType())->toBe('int')
            ;
        } finally {
            edgeTddRemoveDir($tmpDir);
        }
    });
});
