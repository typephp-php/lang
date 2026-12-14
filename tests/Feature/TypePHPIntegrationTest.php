<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function createIntegrationFixtureDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-integration-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function removeIntegrationDir(string $dir): void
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

describe('TypePHP Runtime Integration (.tphp <-> .php)', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('enforces reified generics, covariance, call-site binds, refinements, shapes, out params, and .php <-> .tphp interop', function () {
        $tmpDir = createIntegrationFixtureDir();
        $ns = 'TphpInt_' . bin2hex(random_bytes(3));

        try {
            // Plain PHP classes
            file_put_contents($tmpDir . '/Animal.php', "<?php\ndeclare(strict_types=1);\nnamespace {$ns};\nclass Animal { public function __construct(public string \$name) {} }\n");
            file_put_contents($tmpDir . '/Dog.php', "<?php\ndeclare(strict_types=1);\nnamespace {$ns};\nclass Dog extends Animal {}\n");
            file_put_contents($tmpDir . '/Cat.php', "<?php\ndeclare(strict_types=1);\nnamespace {$ns};\nclass Cat extends Animal {}\n");

            // Generic .tphp class using bounds, variance, arrow callables, shapes, and out params
            file_put_contents($tmpDir . '/Box.tphp', <<<TPHP
<?php

namespace {$ns};

class Box<covariant T of Animal>
{
    public function __construct(
        private T \$item,
    ) {}

    public function get(): T
    {
        return \$this->item;
    }

    public function map<R>((T) => R \$fn): R
    {
        return \$fn(\$this->item);
    }
}
TPHP);

            // .tphp consumer testing call-site generics, typed locals, out params, shapes, and calling .php classes
            file_put_contents($tmpDir . '/Runner.tphp', <<<TPHP
<?php

namespace {$ns};

class Runner
{
    public static function makeDogBox(): Box<Dog>
    {
        \$box = new Box<Dog>(new Dog('Rex'));

        return \$box;
    }

    public static function acceptAnimalBox(Box<Animal> \$box): non-empty-string
    {
        return \$box->map<non-empty-string>(fn (Animal \$a): string => \$a->name);
    }

    public static function acceptDogBox(Box<Dog> \$box): string
    {
        return \$box->get()->name;
    }

    public static function parsePositive(non-empty-string \$raw, out positive-int &\$outId): array{id: positive-int, raw: non-empty-string}
    {
        positive-int \$parsed = (int) \$raw;
        \$outId = \$parsed;

        return ['id' => \$parsed, 'raw' => \$raw];
    }
}
TPHP);

            // Register autoloader for both .php (simple loader for test) and .tphp
            $phpLoader = static function (string $class) use ($ns, $tmpDir): void {
                $prefix = $ns . '\\';
                if (str_starts_with($class, $prefix)) {
                    $file = $tmpDir . '/' . substr($class, \strlen($prefix)) . '.php';
                    if (is_file($file)) {
                        require_once $file;
                    }
                }
            };
            spl_autoload_register($phpLoader);

            try {
                Lang::addPsr4($ns . '\\', $tmpDir);
                TypePHP::setConfig([
                    'include' => [$tmpDir . '/**'],
                    'cache' => false,
                ]);
                Lang::boot();

                /** @var class-string $runnerClass */
                $runnerClass = $ns . '\\Runner';
                /** @var class-string $boxClass */
                $boxClass = $ns . '\\Box';
                /** @var class-string $catClass */
                $catClass = $ns . '\\Cat';

                // Reified generic creation + TypePHP::getGenericType()
                $dogBox = $runnerClass::makeDogBox();
                expect(TypePHP::getGenericType($dogBox))->toBe($ns . '\\Dog');

                // Covariance: Box<Dog> accepted as Box<Animal> + call-site map<non-empty-string>()
                expect($runnerClass::acceptAnimalBox($dogBox))->toBe('Rex');

                // Reified generic mismatch: Box<Cat> rejected where Box<Dog> is expected
                $catBox = new $boxClass(new $catClass('Mittens'));
                expect(TypePHP::getGenericType($catBox))->toBe($ns . '\\Cat');
                expect(static fn () => $runnerClass::acceptDogBox($catBox))
                    ->toThrow(TypePHPTypeError::class)
                ;

                // Shapes + out parameter + typed local
                $id = null;
                $res = $runnerClass::parsePositive('42', $id);
                expect($res)->toBe(['id' => 42, 'raw' => '42'])
                    ->and($id)->toBe(42)
                ;

                // Runtime TypeError line number points to exact .tphp line (line 27: `positive-int $parsed = (int) $raw;`)
                try {
                    $badId = null;
                    $runnerClass::parsePositive('-5', $badId);
                    expect(false)->toBeTrue('Expected TypePHPTypeError on negative parsed int');
                } catch (TypePHPTypeError $e) {
                    expect(str_replace('\\', '/', $e->getFile()))->toBe($tmpDir . '/Runner.tphp')
                        ->and($e->getLine())->toBe(26)
                    ;
                }
            } finally {
                spl_autoload_unregister($phpLoader);
            }
        } finally {
            removeIntegrationDir($tmpDir);
        }
    });

    test('enforces typestate transitions (mutates) and cross-file import type between .tphp files', function () {
        $tmpDir = createIntegrationFixtureDir();
        $ns = 'TphpState_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($tmpDir . '/Session.tphp', <<<TPHP
<?php

namespace {$ns};

class Session<TState of 'guest'|'auth' = 'guest'>
{
    public function login(): \$this mutates <'auth'>
    {
        return \$this;
    }

    public static function requireAuth(Session<'auth'> \$session): string
    {
        return 'authorized';
    }
}
TPHP);

            file_put_contents($tmpDir . '/UserTypes.tphp', <<<TPHP
<?php

namespace {$ns};

class UserTypes
{
    type UserId = positive-int;
    type UserRow = array{id: UserId, name: non-empty-string};
}
TPHP);

            file_put_contents($tmpDir . '/UserService.tphp', <<<TPHP
<?php

namespace {$ns};

class UserService
{
    import type { UserId, UserRow } from UserTypes;

    public static function build(UserId \$id, non-empty-string \$name): UserRow
    {
        return ['id' => \$id, 'name' => \$name];
    }
}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir);
            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            /** @var class-string $sessionClass */
            $sessionClass = $ns . '\\Session';
            $session = new $sessionClass();

            // Initially defaults to 'guest' -> rejected by requireAuth(Session<'auth'>)
            expect(static fn () => $sessionClass::requireAuth($session))
                ->toThrow(TypePHPTypeError::class)
            ;

            // After `login()` (`mutates <'auth'>`), runtime generic state transitions to `'auth'`
            $session->login();
            expect(TypePHP::getGenericType($session))->toBe("'auth'")
                ->and($sessionClass::requireAuth($session))->toBe('authorized')
            ;

            // Cross-file `import type` (UserTypes.tphp was NOT loaded before UserService.tphp!)
            /** @var class-string $serviceClass */
            $serviceClass = $ns . '\\UserService';
            expect($serviceClass::build(7, 'Ada'))->toBe(['id' => 7, 'name' => 'Ada']);
            expect(static fn () => $serviceClass::build(0, 'Ada'))
                ->toThrow(TypePHPTypeError::class)
            ;
        } finally {
            removeIntegrationDir($tmpDir);
        }
    });

    test('supports requiring standalone .tphp files (autoload.files) and Phase 1-only execution when TypePHP is disabled', function () {
        $tmpDir = createIntegrationFixtureDir();
        $fnNs = 'TphpFn_' . bin2hex(random_bytes(3));
        $disabledNs = 'TphpDis_' . bin2hex(random_bytes(3));

        try {
            $helpersFile = $tmpDir . '/helpers.tphp';
            file_put_contents($helpersFile, <<<TPHP
<?php

namespace {$fnNs};

function doublePositive(positive-int \$n): positive-int
{
    return \$n * 2;
}
TPHP);

            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $helpersFile;

            $fn = $fnNs . '\\doublePositive';
            expect($fn(5))->toBe(10);
            expect(static fn () => $fn(-1))->toThrow(TypePHPTypeError::class);

            // Now disable TypePHP (Phase 2 off): .tphp must STILL transpile (Phase 1) and enforce native PHP types only
            $disabledFile = $tmpDir . '/disabled_helper.tphp';
            file_put_contents($disabledFile, <<<TPHP
<?php

namespace {$disabledNs};

function acceptPositive(positive-int \$n): int
{
    return \$n;
}
TPHP);

            TypePHP::setConfig([
                'enabled' => false,
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $disabledFile;

            $disabledFn = $disabledNs . '\\acceptPositive';
            // Phase 2 refinement (`positive-int`) is skipped when disabled
            expect($disabledFn(-5))->toBe(-5);
            // Native PHP `int` + `strict_types=1` from Phase 1 is STILL enforced by Zend Engine
            expect(static fn () => $disabledFn('not-an-int'))->toThrow(TypeError::class);
        } finally {
            removeIntegrationDir($tmpDir);
        }
    });
});
