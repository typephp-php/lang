<?php

declare(strict_types=1);

use TypePHP\Internal\Util\Config;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('GenericArityChecker (Tier A LSP Warnings)', function () {
    afterEach(function () {
        Lang::reset();
        GenericArityChecker::reset();
    });

    test('warns when type arguments are supplied to non-generic classes, interfaces, traits, methods, and functions', function () {
        $tphp = <<<'TPHP'
<?php

namespace App\Arity;

class PlainUser
{
    public function __construct(public string $name) {}

    public static function create(string $name): self
    {
        return new self($name);
    }
}

interface PlainContract {}
trait PlainTrait {}

function plainHelper(string $x): string
{
    return $x;
}

class BadChild extends PlainUser<int> implements PlainContract<string>
{
    use PlainTrait<bool>;

    public PlainUser<int> $owner;

    public function run(PlainUser<string> $u, list<PlainUser<int>> $many): PlainUser<bool>
    {
        PlainUser<int> $local = new PlainUser<int>('Ada');
        $a = PlainUser::create<string>('Ada');
        $b = plainHelper<int>('hi');

        return $local;
    }
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/Arity.tphp');

        expect($warnings)->toHaveCount(11);

        foreach ($warnings as $diag) {
            expect($diag['severity'])->toBe(2)
                ->and($diag['source'])->toBe('tphp')
                ->and($diag['code'])->toBe('non_generic_type_arguments')
            ;
        }

        expect($warnings[0]['message'])->toContain('PlainUser')
            ->and($warnings[0]['range']['start']['line'])->toBe(22)
            ->and($warnings[1]['message'])->toContain('PlainContract')
            ->and($warnings[2]['message'])->toContain('PlainTrait')
            ->and($warnings[6]['message'])->toContain('PlainUser')
            ->and($warnings[9]['message'])->toContain('PlainUser::create')
            ->and($warnings[10]['message'])->toContain('plainHelper')
        ;
    });

    test('warns on excess or insufficient type arguments for generic classes and excess type arguments for generic callables', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T>
{
    public function __construct(public T $item) {}

    public static function wrap<R>(R $val): Box<R>
    {
        return new Box<R>($val);
    }
}

class Pair<K, V>
{
    public function __construct(public K $k, public V $v) {}
}

class Map<K, V = mixed> {}

function id<T>(T $v): T
{
    return $v;
}

function demo(): void
{
    $a = new Box<int, string>(1);
    $b = new Pair<int>(1, 'a');
    $c = Box::wrap<int, string>(1);
    $d = id<int, string>(1);

    // Valid generic usages (defaults, exact arity, omitted inference)
    $ok1 = new Box<int>(1);
    $ok2 = new Box(1);
    $ok3 = new Map<string>();
    $ok4 = new Map<string, int>();
    $ok5 = Box::wrap<int>(1);
    $ok6 = id<int>(1);
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/Counts.tphp');

        expect($warnings)->toHaveCount(4)
            ->and($warnings[0]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[0]['message'])->toContain('at most 1')
            ->and($warnings[0]['range']['start']['line'])->toBe(26)
            ->and($warnings[1]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[1]['message'])->toContain('at least 2')
            ->and($warnings[1]['range']['start']['line'])->toBe(27)
            ->and($warnings[2]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[2]['message'])->toContain('at most 1')
            ->and($warnings[2]['range']['start']['line'])->toBe(28)
            ->and($warnings[3]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[3]['message'])->toContain('at most 1')
            ->and($warnings[3]['range']['start']['line'])->toBe(29)
        ;
    });

    test('produces zero false positives on internal SPL/functions, vendor PHPDocs, magic methods, aliases, built-in types, instance calls, and comparisons', function () {
        $tmpDir = TempWorkspace::create('tphp-arity-fp')->root;

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'psr-4' => ['Demo\\' => 'src/'],
                    'files' => ['src/helpers.php'],
                ],
            ]));

            // Plain .php generic class using @template / @psalm-template & magic @method
            file_put_contents($tmpDir . '/src/VendorCollection.php', <<<'PHP'
<?php

namespace Demo;

/**
 * @template TKey of array-key
 * @template TVal
 * @method static VendorCollection<int, TItem> make<TItem>(TItem ...$items)
 */
class VendorCollection
{
    /**
     * @psalm-template TOut
     * @return VendorCollection<int, TOut>
     */
    public static function single(mixed $item): self
    {
        return new self();
    }
}
PHP);

            file_put_contents($tmpDir . '/src/MagicFacade.php', <<<'PHP'
<?php

namespace Demo;

class MagicFacade
{
    public static function __callStatic(string $name, array $args): mixed
    {
        return null;
    }
}
PHP);

            file_put_contents($tmpDir . '/src/NonGenericPhp.php', <<<'PHP'
<?php

namespace Demo;

class NonGenericPhp
{
    public function ping(): void {}
}
PHP);

            file_put_contents($tmpDir . '/src/helpers.php', <<<'PHP'
<?php

namespace Demo;

/**
 * @template T
 * @param T $x
 * @return T
 */
function phpId(mixed $x): mixed
{
    return $x;
}

function phpPlain(int $x): int
{
    return $x;
}
PHP);

            $callerTphp = <<<'TPHP'
<?php

namespace Demo;

use ArrayObject;
use Iterator;
use SplFixedArray;
use WeakMap;

class Caller<T> implements Iterator<int, T>
{
    type Pair<A, B = A> = array{0: A, 1: B};
    import type RemoteAlias from UnknownRemote;

    public function ok(
        array<int, string> $map,
        list<int> $nums,
        int<1, 10> $bounded,
        class-string<Caller<int>> $cls,
        Closure<R>(R): R $cb,
        Pair<int> $p1,
        Pair<int, string> $p2,
        RemoteAlias<int> $remote,
        VendorCollection<string, int> $col,
    ): void {
        $wm = new WeakMap<object, int>();
        $ao = new ArrayObject<string, int>();
        $sf = new SplFixedArray<int>(3);
        $mapped = array_map<int, string>(fn (int $n): string => (string) $n, $nums);
        $vc = VendorCollection::make<int>(1, 2);
        $vs = VendorCollection::single<string>('x');
        $mg = MagicFacade::anything<int>(1);
        $idVal = phpId<int>(42);
        $dyn = $unknownObj->ok<int>($map, $nums, $bounded, $cls, $cb, $p1, $p2, $remote, $col); $genericOk = $this->genericOk<int>(42); $magicVal = (new MagicInstance())->anything<int>(1);
        $unknown = new UnresolvedClass<int>();
        $selfOk = new self<int>();
        $cmp = (1 < 2 && 3 > 1) || ($bounded <> ($nums));
    }

    public function bad(NonGenericPhp<int> $badParam): void
    {
        $x = new NonGenericPhp<string>();
        $y = phpPlain<int>(1);
    }

    public function genericOk<R>(R $value): R
    {
        return $value;
    }

    public function current(): mixed { return null; }
    public function key(): mixed { return 0; }
    public function next(): void {}
    public function rewind(): void {}
    public function valid(): bool { return false; }
}

class MagicInstance
{
    public function __call(string $name, array $args): mixed
    {
        return null;
    }
}
TPHP;

            $callerPath = $tmpDir . '/src/Caller.tphp';
            file_put_contents($callerPath, $callerTphp);

            $warnings = GenericArityChecker::check($callerTphp, $callerPath, $tmpDir);

            expect($warnings)->toHaveCount(3)
                ->and($warnings[0]['message'])->toContain('NonGenericPhp')
                ->and($warnings[0]['range']['start']['line'])->toBe(39)
                ->and($warnings[1]['message'])->toContain('NonGenericPhp')
                ->and($warnings[1]['range']['start']['line'])->toBe(41)
                ->and($warnings[2]['message'])->toContain('phpPlain')
                ->and($warnings[2]['range']['start']['line'])->toBe(42)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('deduplicates PHPDoc @template and .tphp <T> on the same declaration and respects mutates <...>', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T>
{
    /**
     * @template R
     */
    public function map<R>((T) => R $fn): R
    {
        return $fn(1);
    }
}

/**
 * @template T
 */
function emptyBox<T>(): Box<T>
{
    return new Box<T>();
}

class Session<TState of 'guest'|'auth' = 'guest'>
{
    public function login(): $this mutates <'auth'>
    {
        return $this;
    }
}

class PlainSession
{
    public function login(): $this mutates <'auth'>
    {
        return $this;
    }
}

$b = emptyBox<int>();
$res = $b->map<string>(fn (int $n): string => (string) $n);
$tooMany = emptyBox<int, string>();
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/Dedup.tphp');

        expect($warnings)->toHaveCount(2)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['message'])->toContain('PlainSession')
            ->and($warnings[0]['range']['start']['line'])->toBe(31)
            ->and($warnings[1]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[1]['message'])->toContain('at most 1')
            ->and($warnings[1]['range']['start']['line'])->toBe(39)
        ;
    });

    test('validates file-scoped generic type aliases and ignores file-scoped import type aliases', function () {
        $tphp = <<<'TPHP'
<?php

import type RemoteBox from UnknownService;
type Pair<T, U = T> = array{0: T, 1: U};

function ok(Pair<int> $a, Pair<int, string> $b, RemoteBox<int> $c): void {}
function bad(Pair<int, string, bool> $d): void {}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/FileAliasArity.tphp');

        expect($warnings)->toHaveCount(1)
            ->and($warnings[0]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[0]['message'])->toContain('at most 2')
            ->and($warnings[0]['range']['start']['line'])->toBe(6)
        ;
    });

    test('always treats enums as non-generic even if an enum erroneously declares <T> or @template, while allowing generic enum methods', function () {
        $tphp = <<<'TPHP'
<?php

enum Status: string
{
    case Active = 'active';

    public function identity<T>(T $x): T
    {
        return $x;
    }
}

enum BadEnum<T>
{
    case One;
}

/**
 * @template T
 */
enum DocEnum
{
    case One;
}

function demo(Status<int> $a, BadEnum<string> $b, DocEnum<bool> $c): void
{
    $ok = Status::Active->identity<int>(1);
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/EnumArity.tphp');

        expect($warnings)->toHaveCount(3)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['message'])->toBe("Enum 'Status' is not generic and does not accept type arguments")
            ->and($warnings[0]['range']['start']['line'])->toBe(25)
            ->and($warnings[1]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[1]['message'])->toBe("Enum 'BadEnum' is not generic and does not accept type arguments")
            ->and($warnings[2]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[2]['message'])->toBe("Enum 'DocEnum' is not generic and does not accept type arguments")
        ;
    });

    test('allows static methods on generic classes to bind class templates while warning on non-generic instance methods', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T>
{
    public static function pick(T $a, T $b): T
    {
        return $a;
    }

    public static function plain(int $a): int
    {
        return $a;
    }

    public static function combine<U>(T $a, U $b): array
    {
        return [$a, $b];
    }

    public function insert(T $a): T
    {
        return $a;
    }

    public function map<R>((T) => R $fn): R
    {
        return $fn($this);
    }

    public function selfCall(): void
    {
        $this->insert<int>('a');
        $this->map<string>(fn (mixed $x): string => '');
    }
}

class MagicInstance
{
    public function __call(string $name, array $args): mixed
    {
        return null;
    }
}

function demo(Box<int> $typedParam, mixed $unknown, bool $cond): void
{
    Box::pick<string>(1, 'b');
    Box::pick<string, int>(1, 'b');
    Box::plain<string>(1);
    Box::combine<string, int>('a', 1);
    Box::combine<string, int, bool>('a', 1);

    try {
        $box = new Box(1);
        $box->insert<int>('a');
        $box->map<string>(fn (mixed $x): string => '');
        $box->map<string, int>(fn (mixed $x): string => '');
    } catch (\TypeError $e) {
    }

    $typedParam->insert<int>('a');
    (new Box(1))->insert<int>('a');

    $unknown->insert<int>('a');
    $magic = new MagicInstance();
    $magic->anything<int>('a');

    $maybe = new MagicInstance();
    if ($cond) {
        $maybe = new Box(1);
    }
    $maybe->insert<int>('a');
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/StaticVsInstance.tphp');

        $lines = explode("\n", $tphp);
        $lineOf = static function (string $needle) use ($lines): int {
            foreach ($lines as $idx => $text) {
                if (str_contains($text, $needle)) {
                    return $idx;
                }
            }

            throw new RuntimeException("Needle not found: {$needle}");
        };

        expect($warnings)->toHaveCount(8)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['message'])->toContain('Box::insert()')
            ->and($warnings[0]['range']['start']['line'])->toBe($lineOf('$this->insert<int>'))
            ->and($warnings[1]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[1]['message'])->toContain('at most 1')
            ->and($warnings[1]['range']['start']['line'])->toBe($lineOf('Box::pick<string, int>'))
            ->and($warnings[2]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[2]['message'])->toContain('Box::plain()')
            ->and($warnings[2]['range']['start']['line'])->toBe($lineOf('Box::plain<string>'))
            ->and($warnings[3]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[3]['message'])->toContain('at most 2')
            ->and($warnings[3]['range']['start']['line'])->toBe($lineOf('Box::combine<string, int, bool>'))
            ->and($warnings[4]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[4]['message'])->toContain('Box::insert()')
            ->and($warnings[4]['range']['start']['line'])->toBe($lineOf('$box->insert<int>'))
            ->and($warnings[5]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[5]['message'])->toContain('at most 1')
            ->and($warnings[5]['range']['start']['line'])->toBe($lineOf('$box->map<string, int>'))
            ->and($warnings[6]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[6]['message'])->toContain('Box::insert()')
            ->and($warnings[6]['range']['start']['line'])->toBe($lineOf('$typedParam->insert<int>'))
            ->and($warnings[7]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[7]['message'])->toContain('Box::insert()')
            ->and($warnings[7]['range']['start']['line'])->toBe($lineOf('(new Box(1))->insert<int>'))
        ;
    });

    test('resolves unloaded vendor symbols via vendor/composer/installed.json through ComposerProjectIndex', function () {
        $tmpDir = TempWorkspace::create('tphp-arity-vendor')->root;

        try {
            mkdir($tmpDir . '/src', 0777, true);
            mkdir($tmpDir . '/vendor/composer', 0777, true);
            mkdir($tmpDir . '/vendor/acme/client/src', 0777, true);

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
            ]));

            file_put_contents($tmpDir . '/vendor/composer/installed.json', (string) json_encode([
                'packages' => [
                    [
                        'name' => 'acme/client',
                        'install-path' => '../acme/client',
                        'autoload' => [
                            'psr-4' => ['Acme\\Client\\' => 'src/'],
                        ],
                    ],
                ],
            ]));

            file_put_contents($tmpDir . '/vendor/acme/client/src/PlainClient.php', <<<'PHP'
<?php

namespace Acme\Client;

class PlainClient
{
    public function send(string $payload): void {}
}
PHP);

            file_put_contents($tmpDir . '/vendor/acme/client/src/Result.php', <<<'PHP'
<?php

namespace Acme\Client;

/**
 * @template T
 */
class Result
{
    /**
     * @param T $value
     * @return Result<T>
     */
    public static function ok(mixed $value): self
    {
        return new self();
    }

    /**
     * @template R
     * @param callable(T): R $fn
     * @return Result<R>
     */
    public function map(callable $fn): self
    {
        return $this;
    }

    /**
     * @return T
     */
    public function unwrap(): mixed
    {
        return null;
    }
}
PHP);

            $callerTphp = <<<'TPHP'
<?php

namespace App;

use Acme\Client\PlainClient;
use Acme\Client\Result;

function callVendor(): void
{
    $validRes = Result::ok<int>(1);
    $mapped = $validRes->map<string>(fn (int $n): string => (string) $n);
    $validNew = new Result<int>();

    $badClient = new PlainClient<int>();
    $client = new PlainClient();
    $client->send<string>('hi');
    $tooMany = new Result<int, string>();
    $validRes->unwrap<int>();
    $validRes->map<string, int>(fn (int $n): string => (string) $n);
}
TPHP;

            $callerPath = $tmpDir . '/src/Consumer.tphp';
            file_put_contents($callerPath, $callerTphp);

            $warnings = GenericArityChecker::check($callerTphp, $callerPath, $tmpDir);

            $lines = explode("\n", $callerTphp);
            $lineOf = static function (string $needle) use ($lines): int {
                foreach ($lines as $idx => $text) {
                    if (str_contains($text, $needle)) {
                        return $idx;
                    }
                }

                throw new RuntimeException("Needle not found: {$needle}");
            };

            expect($warnings)->toHaveCount(5)
                ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
                ->and($warnings[0]['message'])->toContain('PlainClient')
                ->and($warnings[0]['range']['start']['line'])->toBe($lineOf('new PlainClient<int>()'))
                ->and($warnings[1]['code'])->toBe('non_generic_type_arguments')
                ->and($warnings[1]['message'])->toContain('PlainClient::send()')
                ->and($warnings[1]['range']['start']['line'])->toBe($lineOf('$client->send<string>'))
                ->and($warnings[2]['code'])->toBe('invalid_type_argument_count')
                ->and($warnings[2]['message'])->toContain('at most 1')
                ->and($warnings[2]['range']['start']['line'])->toBe($lineOf('new Result<int, string>()'))
                ->and($warnings[3]['code'])->toBe('non_generic_type_arguments')
                ->and($warnings[3]['message'])->toContain('Result::unwrap()')
                ->and($warnings[3]['range']['start']['line'])->toBe($lineOf('$validRes->unwrap<int>()'))
                ->and($warnings[4]['code'])->toBe('invalid_type_argument_count')
                ->and($warnings[4]['message'])->toContain('at most 1')
                ->and($warnings[4]['range']['start']['line'])->toBe($lineOf('$validRes->map<string, int>'))
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('uses @template from a stub for a class whose own file has none', function () {
        $tmpDir = TempWorkspace::create('tphp-arity-stubs')->root;

        try {
            mkdir($tmpDir . '/src', 0777, true);
            mkdir($tmpDir . '/stubs', 0777, true);

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['StubDemo\\' => 'src/']],
            ]));
            file_put_contents($tmpDir . '/src/Box.php', <<<'PHP'
<?php

namespace StubDemo;

class Box {}
PHP);
            file_put_contents($tmpDir . '/src/Plain.php', <<<'PHP'
<?php

namespace StubDemo;

class Plain {}
PHP);
            file_put_contents($tmpDir . '/stubs/Box.stubphp', <<<'PHP'
<?php

namespace StubDemo;

/** @template T */
class Box {}
PHP);
            Config::set(['stubs' => [$tmpDir . '/stubs/Box.stubphp']]);

            $callerTphp = <<<'TPHP'
<?php

namespace StubDemo;

class Caller
{
    public function valid(Box<int> $box): void {}

    public function tooMany(Box<int, int> $box): void {}

    public function notStubbed(Plain<int> $plain): void {}
}
TPHP;
            $callerPath = $tmpDir . '/src/Caller.tphp';
            file_put_contents($callerPath, $callerTphp);

            $warnings = GenericArityChecker::check($callerTphp, $callerPath, $tmpDir);

            expect($warnings)->toHaveCount(2)
                ->and($warnings[0]['code'])->toBe('invalid_type_argument_count')
                ->and($warnings[0]['message'])->toContain('at most 1')
                ->and($warnings[0]['range']['start']['line'])->toBe(8)
                ->and($warnings[1]['code'])->toBe('non_generic_type_arguments')
                ->and($warnings[1]['message'])->toContain('Plain')
                ->and($warnings[1]['range']['start']['line'])->toBe(10)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('checks attributed anonymous classes and untyped PHP 8.4 property hooks', function () {
        $tphp = <<<'TPHP'
<?php

class PlainUser {}

class Host
{
    public $hooked {
        set(PlainUser<int> $v) {
            $this->hooked = $v;
        }
    }

    public function make(): object
    {
        return new #[MyAttr] class extends PlainUser<string> {};
    }
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/ParityArity.tphp');

        expect($warnings)->toHaveCount(2)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['range']['start']['line'])->toBe(7)
            ->and($warnings[1]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[1]['range']['start']['line'])->toBe(14)
        ;
    });
});
