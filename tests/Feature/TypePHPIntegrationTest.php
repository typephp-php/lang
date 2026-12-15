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

    test('enforces nested >>/>>> generics, F-bounded polymorphism, mutually recursive generics, and late static binding with clone', function () {
        $tmpDir = createIntegrationFixtureDir();
        $ns = 'TphpFbound_' . bin2hex(random_bytes(3));

        try {
            $scriptFile = $tmpDir . '/fbounds_suite.tphp';
            file_put_contents($scriptFile, <<<TPHP
<?php

namespace {$ns};

use TypePHP\TypePHP;

class Collection<T>
{
    public list<T> \$items = [];

    public function add(T \$item): void
    {
        \$this->items[] = \$item;
    }

    public function first(): T
    {
        return \$this->items[0];
    }
}

function acceptNestedInts(Collection<Collection<int>> \$matrix): Collection<Collection<int>>
{
    return \$matrix;
}

function acceptTripleInts(Collection<Collection<Collection<positive-int>>> \$cube): Collection<Collection<Collection<positive-int>>>
{
    return \$cube;
}

interface Comparable<T of Comparable<T>>
{
    public function compareTo(T \$other): int;
}

class User implements Comparable<User>
{
    public function __construct(public string \$name, public int \$score) {}

    public function compareTo(User \$other): int
    {
        return \$this->score <=> \$other->score;
    }
}

class Product implements Comparable<Product>
{
    public function __construct(public int \$price) {}

    public function compareTo(Product \$other): int
    {
        return \$this->price <=> \$other->price;
    }
}

class Imposter implements Comparable<User>
{
    public function compareTo(User \$other): int
    {
        return 0;
    }
}

class Car {}

class SortedBox<T of Comparable<T>>
{
    public list<T> \$items = [];

    public function add(T \$item): void
    {
        \$this->items[] = \$item;
    }
}

function pickMax<T of Comparable<T>>(T \$a, T \$b): T
{
    return \$a->compareTo(\$b) >= 0 ? \$a : \$b;
}

abstract class Node<N of Node<N, E>, E of Edge<N, E>>
{
    public list<E> \$edges = [];

    public function connect(E \$edge): void
    {
        \$this->edges[] = \$edge;
    }
}

abstract class Edge<N of Node<N, E>, E of Edge<N, E>>
{
    public function __construct(public N \$from, public N \$to) {}
}

class CityNode extends Node<CityNode, RoadEdge>
{
    public function __construct(public string \$name) {}
}

class RoadEdge extends Edge<CityNode, RoadEdge> {}

class RouterNode extends Node<RouterNode, FiberEdge>
{
    public function __construct(public string \$ip) {}
}

class FiberEdge extends Edge<RouterNode, FiberEdge> {}

class Graph<N of Node<N, E>, E of Edge<N, E>>
{
    public list<N> \$nodes = [];
    public list<E> \$edges = [];

    public function addNode(N \$node): void
    {
        \$this->nodes[] = \$node;
    }

    public function addEdge(E \$edge): void
    {
        \$this->edges[] = \$edge;
    }
}

abstract class FluentEntity<T of FluentEntity<T>>
{
    public list<T> \$related = [];

    public static function create(): static
    {
        return new static();
    }

    public function link(T \$peer): static
    {
        \$this->related[] = \$peer;

        return \$this;
    }

    public function duplicate(): static
    {
        return clone \$this;
    }
}

final class Order extends FluentEntity<Order> {}
final class Invoice extends FluentEntity<Invoice> {}

class SuiteRunner
{
    public static function runAssertions(): void
    {
        // 1a. Bitwise >> stays intact
        if ((32 >> 2) !== 8) {
            throw new \RuntimeException('Bitwise shift corrupted');
        }

        // 1b. Double nested Collection<Collection<int>>
        \$inner = new Collection<int>();
        \$inner->add(42);
        \$outer = new Collection<Collection<int>>();
        \$outer->add(\$inner);
        \$returned = acceptNestedInts(\$outer);
        if (TypePHP::getGenericType(\$returned) !== '{$ns}\\\\Collection<int>' || \$returned->first()->first() !== 42) {
            throw new \RuntimeException('Unexpected nested generic type: ' . (string) TypePHP::getGenericType(\$returned));
        }

        // 1d. Triple nested Collection<Collection<Collection<positive-int>>>
        \$l1 = new Collection<positive-int>();
        \$l1->add(7);
        \$l2 = new Collection<Collection<positive-int>>();
        \$l2->add(\$l1);
        \$l3 = new Collection<Collection<Collection<positive-int>>>();
        \$l3->add(\$l2);
        acceptTripleInts(\$l3);

        // 2a & 2c. F-bound pickMax & SortedBox<User>
        \$best = pickMax(new User('Alice', 10), new User('Bob', 25));
        if (\$best->name !== 'Bob') {
            throw new \RuntimeException('Unexpected winner');
        }
        \$box = new SortedBox<User>();
        \$box->add(new User('Alice', 10));

        // 3a. Mutually recursive CityNode <-> RoadEdge & Graph
        \$manila = new CityNode('Manila');
        \$cebu = new CityNode('Cebu');
        \$road = new RoadEdge(\$manila, \$cebu);
        \$manila->connect(\$road);
        \$graph = new Graph<CityNode, RoadEdge>();
        \$graph->addNode(\$manila);
        \$graph->addEdge(\$road);

        // 4a. FluentEntity static + clone
        \$cloned = Order::create()->link(Order::create())->duplicate();
        if (! (\$cloned instanceof Order)) {
            throw new \RuntimeException('Expected Order');
        }
    }

    public static function failNestedStringInIntMatrix(): void
    {
        \$outer = new Collection<Collection<int>>();
        \$outer->add(new Collection<string>());
    }

    public static function failTripleNegativeInt(): void
    {
        \$l1 = new Collection<positive-int>();
        \$l1->add(-5);
    }

    public static function failTripleMiddleInt(): void
    {
        \$l3 = new Collection<Collection<Collection<positive-int>>>();
        \$l3->add(new Collection<Collection<int>>());
    }

    public static function failPickMaxMismatched(): void
    {
        pickMax(new User('Alice', 10), new Product(50));
    }

    public static function failSortedBoxWrongItem(): void
    {
        \$box = new SortedBox<User>();
        \$box->add(new Product(10));
    }

    public static function failSortedBoxCar(): void
    {
        new SortedBox<Car>();
    }

    public static function failSortedBoxImposter(): void
    {
        new SortedBox<Imposter>();
    }

    public static function failForeignEdge(): void
    {
        \$manila = new CityNode('Manila');
        \$manila->connect(new FiberEdge(new RouterNode('10.0.0.1'), new RouterNode('10.0.0.2')));
    }

    public static function failWrongTargetNode(): void
    {
        new RoadEdge(new CityNode('Manila'), new RouterNode('10.0.0.1'));
    }

    public static function failMismatchedGraphPair(): void
    {
        new Graph<CityNode, FiberEdge>();
    }

    public static function failClonedOrderLinkInvoice(): void
    {
        \$cloned = Order::create()->duplicate();
        \$cloned->link(Invoice::create());
    }
}
TPHP);

            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $scriptFile;

            /** @var class-string $suiteClass */
            $suiteClass = $ns . '\\SuiteRunner';

            // All valid cases pass
            $suiteClass::runAssertions();

            // All invalid cases throw TypePHP\Exception\TypeError
            expect(static fn () => $suiteClass::failNestedStringInIntMatrix())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failTripleNegativeInt())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failTripleMiddleInt())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failPickMaxMismatched())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failSortedBoxWrongItem())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failSortedBoxCar())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failSortedBoxImposter())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failForeignEdge())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failWrongTargetNode())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failMismatchedGraphPair())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $suiteClass::failClonedOrderLinkInvoice())->toThrow(TypePHPTypeError::class);
        } finally {
            removeIntegrationDir($tmpDir);
        }
    });

    test('enforces chained new Box<T>()->..., chained fn<T>()->..., and multi-file multi-level subclass overrides at runtime', function () {
        $tmpDir = createIntegrationFixtureDir();
        $ns = 'TphpChain_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($tmpDir . '/Chainables.tphp', <<<TPHP
<?php

namespace {$ns};

class Dog {}
class Car {}

class Box<T>
{
    public list<T> \$items = [];

    public function __construct(?T \$initial = null)
    {
        if (\$initial !== null) {
            \$this->items[] = \$initial;
        }
    }

    public function add(T \$item): void
    {
        \$this->items[] = \$item;
    }

    public function get(): ?T
    {
        return \$this->items[0] ?? null;
    }
}

/**
 * @template T
 * @return Box<T>
 */
function emptyBox<T>(): Box<T>
{
    return new Box<T>();
}

class ChainedRunner
{
    public static function validChainedNew(): ?Dog
    {
        return new Box<Dog>(new Dog())->get();
    }

    public static function failChainedNewWrongItem(): void
    {
        new Box<Dog>()->add(new Car());
    }

    public static function failChainedEmptyBoxWrongItem(): void
    {
        emptyBox<Dog>()->add(new Car());
    }
}
TPHP);

            // Multi-file Comparable<T> -> User -> AdminUser
            file_put_contents($tmpDir . '/Comparable.tphp', <<<TPHP
<?php

namespace {$ns};

interface Comparable<T of Comparable<T>>
{
    public function compareTo(T \$other): int;
}
TPHP);

            file_put_contents($tmpDir . '/User.tphp', <<<TPHP
<?php

namespace {$ns};

class User implements Comparable<User>
{
    public function __construct(public int \$score) {}

    public function compareTo(User \$other): int
    {
        return \$this->score <=> \$other->score;
    }
}
TPHP);

            file_put_contents($tmpDir . '/AdminUser.tphp', <<<TPHP
<?php

namespace {$ns};

class AdminUser extends User
{
    public function compareTo(User \$other): int
    {
        return (\$this->score <=> \$other->score) * 2;
    }

    public function setLevel(positive-int \$level): int
    {
        return \$level;
    }
}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir);
            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $tmpDir . '/Chainables.tphp';

            /** @var class-string $runnerClass */
            $runnerClass = $ns . '\\ChainedRunner';
            /** @var class-string $dogClass */
            $dogClass = $ns . '\\Dog';
            /** @var class-string $adminClass */
            $adminClass = $ns . '\\AdminUser';
            /** @var class-string $userClass */
            $userClass = $ns . '\\User';

            expect($runnerClass::validChainedNew())->toBeInstanceOf($dogClass);
            expect(static fn () => $runnerClass::failChainedNewWrongItem())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $runnerClass::failChainedEmptyBoxWrongItem())->toThrow(TypePHPTypeError::class);

            $admin = new $adminClass(10);
            $user = new $userClass(5);
            expect($admin->compareTo($user))->toBe(2)
                ->and($admin->setLevel(3))->toBe(3)
            ;
            expect(static fn () => $admin->setLevel(-1))->toThrow(TypePHPTypeError::class);
        } finally {
            removeIntegrationDir($tmpDir);
        }
    });

    test('enforces PHP 8.4 class property hooks, interface { get; set; } properties, and generic invariance at runtime', function () {
        if (\PHP_VERSION_ID < 80400) {
            expect(true)->toBeTrue();

            return;
        }

        $tmpDir = createIntegrationFixtureDir();
        $ns = 'TphpHooks84_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($tmpDir . '/NamedContract.tphp', <<<TPHP
<?php

namespace {$ns};

interface NamedContract
{
    public non-empty-string \$name { get; set; }
}
TPHP);

            file_put_contents($tmpDir . '/MutableBox.tphp', <<<TPHP
<?php

namespace {$ns};

interface MutableBox<T>
{
    public T \$value { get; set; }
}
TPHP);

            file_put_contents($tmpDir . '/Account.tphp', <<<TPHP
<?php

namespace {$ns};

class Account implements NamedContract
{
    private string \$rawName = 'Anon';

    public string \$name {
        get => \$this->rawName;
        set(string \$v) {
            \$this->rawName = trim(\$v);
        }
    }
}
TPHP);

            file_put_contents($tmpDir . '/IntCell.tphp', <<<TPHP
<?php

namespace {$ns};

class IntCell implements MutableBox<int>
{
    private int \$raw = 0;

    public int \$value {
        get => \$this->raw;
        set(int \$v) {
            \$this->raw = \$v;
        }
    }
}
TPHP);

            file_put_contents($tmpDir . '/PositiveCell.tphp', <<<TPHP
<?php

namespace {$ns};

class PositiveCell extends IntCell
{
    private int \$posRaw = 1;

    public positive-int \$value {
        get => \$this->posRaw;
        set(positive-int \$v) {
            \$this->posRaw = \$v;
        }
    }
}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir);
            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            /** @var class-string $accountClass */
            $accountClass = $ns . '\\Account';
            expect(Lang::findFile($accountClass))->toBe($tmpDir . '/Account.tphp');

            $account = new $accountClass();

            $account->name = '  Ada  ';
            expect($account->name)->toBe('Ada');

            // Empty string after trim or direct empty write violates NamedContract::$name (@var non-empty-string)
            expect(static function () use ($account): void {
                $account->name = '';
            })->toThrow(TypePHPTypeError::class);

            /** @var class-string $intCellClass */
            $intCellClass = $ns . '\\IntCell';
            $cell = new $intCellClass();
            $cell->value = 42;
            expect($cell->value)->toBe(42);
            expect(static function () use ($cell): void {
                $cell->value = 'wrong';
            })->toThrow(TypePHPTypeError::class);

            /** @var class-string $posCellClass */
            $posCellClass = $ns . '\\PositiveCell';
            $posCell = new $posCellClass();
            $posCell->value = 7;
            expect($posCell->value)->toBe(7);
            expect(static function () use ($posCell): void {
                $posCell->value = -3;
            })->toThrow(TypePHPTypeError::class);
        } finally {
            removeIntegrationDir($tmpDir);
        }
    });

    test('enforces generic first-class callables and one-shot receiver evaluation at runtime (plus PHP 8.5 pipe operator)', function () {
        $tmpDir = createIntegrationFixtureDir();
        $ns = 'TphpFcc_' . bin2hex(random_bytes(3));

        try {
            $script = $tmpDir . '/fcc.tphp';
            file_put_contents($script, <<<TPHP
<?php

namespace {$ns};

class Box<T>
{
    public function __construct(public T \$value) {}

    /**
     * @template R
     * @param callable(T): R \$fn
     * @return R
     */
    public function map<R>((T) => R \$fn): R
    {
        return \$fn(\$this->value);
    }

    public static function create<U>(U \$v): Box<U>
    {
        return new Box<U>(\$v);
    }
}

function id<T>(T \$x): T
{
    return \$x;
}

class FactoryCounter
{
    public static int \$calls = 0;

    /**
     * @template T
     * @param T \$val
     * @return Box<T>
     */
    public static function makeBox<T>(T \$val): Box<T>
    {
        self::\$calls++;

        return new Box<T>(\$val);
    }
}

class FccRunner
{
    public static function run(): void
    {
        // Direct FCC & typed Closure local FCC
        \Closure \$idPos = id<positive-int>(...);
        if (\$idPos(42) !== 42) {
            throw new \RuntimeException('Expected 42');
        }

        // Static method FCC
        \$makeStrBox = Box::create<non-empty-string>(...);
        \$strBox = \$makeStrBox('hello');
        if (\$strBox->value !== 'hello') {
            throw new \RuntimeException('Expected hello');
        }

        // Complex receiver FCC evaluates makeBox() only ONCE at FCC creation time
        \$mapFn = FactoryCounter::makeBox<int>(10)->map<non-empty-string>(...);
        if (FactoryCounter::\$calls !== 1) {
            throw new \RuntimeException('Receiver should be evaluated once');
        }
        \$res1 = \$mapFn(fn (int \$n): string => 'n=' . \$n);
        \$res2 = \$mapFn(fn (int \$n): string => 'm=' . \$n);
        if (\$res1 !== 'n=10' || \$res2 !== 'm=10' || FactoryCounter::\$calls !== 1) {
            throw new \RuntimeException('Receiver re-evaluated on invocation');
        }

        \$instanceRes = (new self())->runInstanceFcc();
        if (\$instanceRes !== 'ok!') {
            throw new \RuntimeException('Expected ok!');
        }
    }

    private function formatStep<R>(non-empty-string \$prefix, (non-empty-string) => R \$fn): R
    {
        return \$fn(\$prefix);
    }

    public function runInstanceFcc(): string
    {
        \$f = \$this->formatStep<non-empty-string>(...);

        return \$f('ok', fn (string \$s): string => \$s . '!');
    }

    public static function failDirectFccNegativeInt(): void
    {
        \$idPos = id<positive-int>(...);
        \$idPos(-5);
    }

    public static function failDirectFccWrongType(): void
    {
        \$idPos = id<positive-int>(...);
        \$idPos('abc');
    }

    public static function failStaticFccEmptyString(): void
    {
        \$makeStrBox = Box::create<non-empty-string>(...);
        \$makeStrBox('');
    }

    public static function failComplexReceiverFccEmptyReturn(): void
    {
        \$mapFn = FactoryCounter::makeBox<int>(10)->map<non-empty-string>(...);
        \$mapFn(fn (int \$n): string => '');
    }
}
TPHP);

            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $script;

            /** @var class-string $runner */
            $runner = $ns . '\\FccRunner';
            $runner::run();

            expect(static fn () => $runner::failDirectFccNegativeInt())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $runner::failDirectFccWrongType())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $runner::failStaticFccEmptyString())->toThrow(TypePHPTypeError::class);
            expect(static fn () => $runner::failComplexReceiverFccEmptyReturn())->toThrow(TypePHPTypeError::class);

            if (\PHP_VERSION_ID >= 80500) {
                $pipeScript = $tmpDir . '/pipe85.tphp';
                file_put_contents($pipeScript, <<<TPHP
<?php

namespace {$ns};

function toPositiveInt(string \$raw): positive-int
{
    return (int) \$raw;
}

function consumeBox(Box<positive-int> \$box): positive-int
{
    return \$box->value;
}

class PipeRunner
{
    public static function runValid(): int
    {
        \$v = ' 42 '
            |> trim(...)
            |> toPositiveInt(...)
            |> id<positive-int>(...);

        return new Box<positive-int>(\$v) |> consumeBox(...);
    }

    public static function failInvalidPipe(): int
    {
        return '-7'
            |> toPositiveInt(...)
            |> id<positive-int>(...);
    }
}
TPHP);
                require_once $pipeScript;

                /** @var class-string $pipeRunner */
                $pipeRunner = $ns . '\\PipeRunner';
                expect($pipeRunner::runValid())->toBe(42);
                expect(static fn () => $pipeRunner::failInvalidPipe())->toThrow(TypePHPTypeError::class);
            }
        } finally {
            removeIntegrationDir($tmpDir);
        }
    });
});
