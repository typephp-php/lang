<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

describe('Transpiler: Generics, Inheritance, Functions, Properties & Closures', function () {
    test('transpiles generic classes, bounds, defaults, variance, extends/implements/use, and properties with zero line drift', function () {
        $tphp = <<<'TPHP'
<?php

namespace App\Collections;

class Box<covariant T of Animal = Dog> extends BaseContainer<T> implements Countable, Map<string, T>
{
    use LogTrait<T>;

    public readonly positive-int $id;
    public list<T> $items = [];

    public function __construct(
        public positive-int $capacity,
        public array{label: non-empty-string} $meta,
    ) {}
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Box.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('<?php declare(strict_types=1);')
            ->and($php)->toContain('/** @template-covariant T of Animal = Dog @extends BaseContainer<T> @implements Map<string, T> */ class Box extends BaseContainer implements Countable, Map')
            ->and($php)->toContain('/** @use LogTrait<T> */ use LogTrait;')
            ->and($php)->toContain('/** @var positive-int */ public readonly int $id;')
            ->and($php)->toContain('/** @var list<T> */ public array $items = [];')
            ->and($php)->toContain('/** @param positive-int $capacity @param array{label: non-empty-string} $meta */ public function __construct(')
            ->and($php)->toContain('public int $capacity,')
            ->and($php)->toContain('public array $meta,')
        ;
    });

    test('transpiles functions, variadics, out parameters, arrow callables, and closures cleanly', function () {
        $tphp = <<<'TPHP'
<?php

function mapItems<T, R>(list<T> $items, (T) => R $fn): list<R>
{
    return [];
}

function tryParse(non-empty-string $raw, out positive-int &$id, positive-int &$counter): bool
{
    $id = 1;
    return true;
}

$fn = <T>(T $x): T => $x;
$closure = static function<T of Animal>(T $a, mixed ...$rest): ?T {
    return $a;
};
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Funcs.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @template T @template R @param list<T> $items @param \Closure(T): R $fn @return list<R> */ function mapItems(array $items, \Closure $fn): array')
            ->and($php)->toContain('/** @param non-empty-string $raw @param-out positive-int $id @param positive-int $counter */ function tryParse(string $raw, mixed &$id, int &$counter): bool')
            ->and($php)->toContain('$fn = /** @template T @param T $x @return T */ fn (mixed $x): mixed => $x;')
            ->and($php)->toContain('/** @template T of Animal @param T $a @return ?T */ static function(mixed $a, mixed ...$rest): mixed')
        ;
    });

    test('preserves existing IDE descriptions and skips redundant PHPDocs on plain native types', function () {
        $tphp = <<<'TPHP'
<?php

/**
 * Adds two ints.
 *
 * @param int $a First number
 */
function addPlain(int $a, int $b): int
{
    return $a + $b;
}

/**
 * @param positive-int $id User primary key
 */
function loadUser(positive-int $id): ?User
{
    return null;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/DropIn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->not()->toContain('@param int $b')
            ->and($php)->not()->toContain('@return int')
            ->and($php)->toContain("* @param positive-int \$id User primary key\n */")
            ->and($php)->not()->toContain('@return ?User')
        ;
    });

    test('handles typed class constants, PHP 8.4 property hooks, and anonymous classes without breaking', function () {
        $tphp = <<<'TPHP'
<?php

class ConfigBox
{
    public const positive-int MAX_SIZE = 100;

    public non-empty-string $name {
        get => $this->name;
    }
}

$anon = new class extends Box<Dog> implements Stringable {
    public function __toString(): string { return 'box'; }
};
TPHP;

        $php = Transpiler::transpile($tphp);

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var positive-int */ public const int MAX_SIZE = 100;')
            ->and($php)->toContain('/** @var non-empty-string */ public string $name {')
            ->and($php)->toContain('new /** @extends Box<Dog> */ class extends Box implements Stringable {')
        ;
    });

    test('rejects forbidden declaration syntax: out in variance, colon bounds, variance on functions, and non-ref out params', function () {
        expect(static fn () => Transpiler::transpile("<?php\nclass Box<out T> {}"))
            ->toThrow(TranspileError::class, 'use `covariant`')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass Box<T: int> {}"))
            ->toThrow(TranspileError::class, 'Use `T of Bound`')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfunction f<covariant T>(): void {}"))
            ->toThrow(TranspileError::class, 'not allowed on function/method templates')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfunction f(out int \$x): void {}"))
            ->toThrow(TranspileError::class, 'must be passed by reference')
        ;
    });

    test('inserts generated docblocks before #[Attributes], lowers promoted callables, and handles global const & property hooks', function () {
        $tphp = <<<'TPHP'
<?php

const positive-int GLOBAL_LIMIT = 10;

#[Entity]
class Repo<T>
{
    #[Inject]
    public function __construct(
        public callable(int): void $onSave,
    ) {}

    public non-empty-string $label {
        set(non-empty-string $v) {
            $id = <U>(U $x): U => $x;
            $this->label = $v;
        }
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Repo.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var positive-int */ const GLOBAL_LIMIT = 10;')
            ->and($php)->toContain('/** @template T */ #[Entity]')
            ->and($php)->toContain('/** @param callable(int): void $onSave */ #[Inject]')
            ->and($php)->toContain('public mixed $onSave,')
            ->and($php)->toContain('set(string $v)')
            ->and($php)->toContain('/** @template U @param U $x @return U */ fn (mixed $x): mixed => $x;')
        ;
    });

    test('preserves exact line numbers across multi-line types, arrow bodies inherit templates, and avoids array-key false positives', function () {
        $tphp = <<<'TPHP'
<?php

class MultiLineBox<
    covariant T of Animal
> extends BaseBox<
    T
> {
    public array{
        id: positive-int,
        name: non-empty-string,
    } $payload;

    public function build(): Closure
    {
        $curried = <U>(U $a): Closure => fn (U $b): U => $b;
        $cmpMap = [$a < Foo > ($x) => 1];

        return $curried;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/MultiLineBox.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('fn (mixed $b): mixed => $b;')
            ->and($php)->toContain('$cmpMap = [$a < Foo > ($x) => 1];')
        ;

        $origLines = explode("\n", $tphp);
        $transLines = explode("\n", $php);
        $origReturnIdx = array_search('        return $curried;', $origLines, true);
        $transReturnIdx = array_search('        return $curried;', $transLines, true);

        expect($transReturnIdx)->toBe($origReturnIdx);
    });

    test('rejects empty <> on class, function, closure, and type alias declarations', function () {
        expect(static fn () => Transpiler::transpile("<?php\nclass Box<> {}"))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfunction f<>(): void {}"))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\$c = function<>(): void {};"))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass C { type P<> = int; }"))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;
    });

    test('erases specialized parameter types to mixed on classes with generic extends/implements to satisfy PHP contravariance while keeping constructor and return types native', function () {
        $tphp = <<<'TPHP'
<?php

interface Comparable<T of Comparable<T>>
{
    public function compareTo(T $other): int;
}

class User implements Comparable<User>
{
    public function __construct(public string $name, public User $friend) {}

    public function compareTo(User $other): int
    {
        return 0;
    }

    public function selfUser(): User
    {
        return $this;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/ComparableUser.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @template T of Comparable<T> */ interface Comparable')
            ->and($php)->toContain('/** @param T $other */ public function compareTo(mixed $other): int;')
            ->and($php)->toContain('/** @implements Comparable<User> */ class User implements Comparable')
            ->and($php)->toContain('public function __construct(public string $name, public User $friend) {}')
            ->and($php)->toContain('/** @param User $other */ public function compareTo(mixed $other): int')
            ->and($php)->toContain('public function selfUser(): User')
        ;
    });

    test('transpiles class-string, interface-string, and static-closure properties correctly', function () {
        $tphp = <<<'TPHP'
<?php

class Holder
{
    public class-string $cls;
    public interface-string $iface;
    public static-closure $cb;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Holder.tphp');

        expect($php)->toContain('/** @var class-string */ public string $cls;')
            ->and($php)->toContain('/** @var interface-string */ public string $iface;')
            ->and($php)->toContain('/** @var static-closure */ public \Closure $cb;')
        ;
    });

    test('transpiles non-promoted typed property defaults including new Box<T>(), anonymous classes, and backed hooks', function () {
        $tphp = <<<'TPHP'
<?php

class Container
{
    public Box<int> $box = new Box<int>(1);
    public object $anon = new class extends Box<Dog> {};
    public non-empty-string $label = 'init' {
        set(non-empty-string $v) {
            $this->label = $v;
        }
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/PropDefaults.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var Box<int> */ public Box $box = /** @var Box<int> */ new Box(1);')
            ->and($php)->toContain('new /** @extends Box<Dog> */ class extends Box {};')
            ->and($php)->toContain('/** @var non-empty-string */ public string $label = \'init\' {')
            ->and($php)->toContain('set(string $v)')
        ;
    });

    test('erases parameter types on multi-level subclasses overriding generic methods while keeping non-overriding methods native', function () {
        $tphp = <<<'TPHP'
<?php

interface Comparable<T of Comparable<T>>
{
    public function compareTo(T $other): int;
}

class User implements Comparable<User>
{
    public function compareTo(User $other): int
    {
        return 0;
    }

    public function addFriend(User $friend): void {}
}

class AdminUser extends User
{
    public function compareTo(User $other): int
    {
        return 1;
    }

    public function setRole(non-empty-string $role): void {}
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/MultiLevel.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('class User implements Comparable')
            ->and($php)->toContain('public function addFriend(User $friend): void {}')
            ->and($php)->toContain('/** @param User $other */ public function compareTo(mixed $other): int')
            ->and($php)->toContain('/** @param non-empty-string $role */ public function setRole(string $role): void {}')
        ;

        expect(substr_count($php, '/** @param User $other */ public function compareTo(mixed $other): int'))->toBe(2);
    });

    test('transpiles PHP 8.4 interface properties, abstract hooks, generic hooks, and asymmetric visibility', function () {
        $tphp = <<<'TPHP'
<?php

interface UserContract
{
    public non-empty-string $name { get; set; }
    public positive-int $id { get; }
    public callable(int): void $onSave { set; }
    public positive-int $score { set(positive-int $v); }
}

abstract class BaseEntity
{
    abstract public non-empty-string $slug { get; set; }
    public private(set) positive-int $version = 1;
}

class GenericBox<T>
{
    private mixed $raw = null;

    public T $value {
        &get => $this->raw;
        final set(T $v) {
            $this->raw = $v;
        }
    }

    public non-empty-string $label = 'init' {
        set {
            $this->label = trim($value);
        }
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Php84Hooks.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var non-empty-string */ public string $name { get; set; }')
            ->and($php)->toContain('/** @var positive-int */ public int $id { get; }')
            ->and($php)->toContain('/** @var callable(int): void */ public mixed $onSave { set; }')
            ->and($php)->toContain('/** @var positive-int */ public int $score { /** @param positive-int $v */ set(int $v); }')
            ->and($php)->toContain('/** @var non-empty-string */ abstract public string $slug { get; set; }')
            ->and($php)->toContain('/** @var positive-int */ public private(set) int $version = 1;')
            ->and($php)->toContain('/** @var T */ public mixed $value {')
            ->and($php)->toContain('/** @param T $v */ final set(mixed $v)')
            ->and($php)->toContain('/** @var non-empty-string */ public string $label = \'init\' {')
        ;
    });

    test('erases invariant { get; set; } property overrides on generic implementations while preserving covariant { get; } properties', function () {
        $tphp = <<<'TPHP'
<?php

interface ReadOnlyBox<T>
{
    public T $item { get; }
}

interface MutableBox<T>
{
    public T $value { get; set; }
}

class IntReadBox implements ReadOnlyBox<int>
{
    public int $item {
        get => 42;
    }
}

class IntMutableBox implements MutableBox<int>
{
    private int $raw = 0;

    public int $value {
        get => $this->raw;
        set(int $v) {
            $this->raw = $v;
        }
    }
}

class PositiveMutableBox extends IntMutableBox
{
    public positive-int $value {
        get => 1;
        set(positive-int $v) {}
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/PropVariance.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('class IntReadBox implements ReadOnlyBox')
            ->and($php)->toContain('public int $item {')
            ->and($php)->toContain('/** @var int */ public mixed $value {')
            ->and($php)->toContain('/** @param int $v */ set(mixed $v)')
            ->and($php)->toContain('/** @var positive-int */ public mixed $value {')
            ->and($php)->toContain('/** @param positive-int $v */ set(mixed $v)')
        ;
    });

    test('supports class-level type aliases inside property hooks and rejects scoped type inside hooks', function () {
        $valid = <<<'TPHP'
<?php

class Box
{
    type Pos = positive-int;

    public Pos $count {
        get {
            Pos $x = 1;

            return $x;
        }
    }
}
TPHP;

        $php = Transpiler::transpile($valid, 'src/HookAlias.tphp');
        expect(substr_count($php, "\n"))->toBe(substr_count($valid, "\n"))
            ->and($php)->toContain('@phpstan-type Pos positive-int')
            ->and($php)->toContain('/** @var Pos */ public int $count {')
            ->and($php)->toContain('/** @var Pos $x */ $x = 1;')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass Bad { public int \$x { get { type L = int; return 1; } } }", 'Bad.tphp'))
            ->toThrow(TranspileError::class, 'not allowed inside property hooks')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass Bad { public int \$x { get { import type L from Foo; return 1; } } }", 'Bad.tphp'))
            ->toThrow(TranspileError::class, 'not allowed inside property hooks')
        ;
    });

    test('erases overridden method params and invariant properties on anonymous classes at top-level and inside functions', function () {
        $tphp = <<<'TPHP'
<?php

namespace App\Anon;

interface Comparable<T of Comparable<T>>
{
    public function compareTo(T $other): int;
}

interface MutableBox<T>
{
    public T $value { get; set; }
}

class User implements Comparable<User>
{
    public function compareTo(User $other): int
    {
        return 0;
    }
}

$direct = new class implements Comparable<User>, MutableBox<int> {
    public int $value {
        get => 1;
        set(int $v) {}
    }

    public function __construct(public User $owner) {}

    public function compareTo(User $other): int
    {
        return 0;
    }

    public function keepNative(User $friend): User
    {
        return $friend;
    }
};

function makeSub(): object
{
    return new class extends User {
        public function compareTo(User $other): int
        {
            return 1;
        }
    };
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/AnonOverrides.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var int */ public mixed $value {')
            ->and($php)->toContain('/** @param int $v */ set(mixed $v)')
            ->and($php)->toContain('public function __construct(public User $owner) {}')
            ->and($php)->toContain('public function keepNative(User $friend): User')
            ->and(substr_count($php, '/** @param User $other */ public function compareTo(mixed $other): int'))->toBe(3)
        ;
    });

    test('transpiles PHP 8.4 promoted constructor property hooks with rich types, templates, and typed locals', function () {
        $tphp = <<<'TPHP'
<?php

class UserBox<T>
{
    public function __construct(
        public positive-int $age = 1 {
            set(positive-int $v) {
                positive-int $clamped = $v;
                $this->age = $clamped;
            }
        },
        public T $payload {
            get => $this->payload;
            set(T $v) {
                $this->payload = $v;
            }
        },
        public Box<int> $box = new Box<int>(1) {
            get => $this->box;
        },
    ) {}
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/PromotedHooks.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('public int $age = 1 {')
            ->and($php)->toContain('/** @param positive-int $v */ set(int $v) {')
            ->and($php)->toContain('/** @var positive-int $clamped */ $clamped = $v;')
            ->and($php)->toContain('public mixed $payload {')
            ->and($php)->toContain('/** @param T $v */ set(mixed $v) {')
            ->and($php)->toContain('public Box $box = /** @var Box<int> */ new Box(1) {')
        ;
    });

    test('preserves namespace and use imports across relative namespace calls and namespace member accesses in Transpiler and HierarchySymbolScanner', function () {
        $sameFile = <<<'TPHP'
<?php

namespace App\NsTest;

interface Comparable<T of Comparable<T>>
{
    public function compareTo(T $other): int;
}

class User implements Comparable<User>
{
    public function compareTo(User $other): int
    {
        return 0;
    }
}

namespace \helper();
$obj->namespace;

class AdminUser extends User
{
    public function compareTo(User $other): int
    {
        return 1;
    }
}
TPHP;

        $php = Transpiler::transpile($sameFile, 'src/NsTest.tphp');
        expect(substr_count($php, '/** @param User $other */ public function compareTo(mixed $other): int'))->toBe(2);

        $tmpDir = sys_get_temp_dir() . '/tphp-ns-scan-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $ns = 'TphpExtNs_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($tmpDir . '/MidUser.tphp', <<<TPHP
<?php

namespace {$ns};

interface Comparable<T of Comparable<T>>
{
    public function compareTo(T \$other): int;
}

class BaseUser implements Comparable<BaseUser>
{
    public function compareTo(BaseUser \$other): int
    {
        return 0;
    }
}

function touchNs(object \$x): void
{
    namespace \helper();
    \$x->namespace;
}

class MidUser extends BaseUser {}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir);
            HierarchySymbolScanner::reset();

            $leafSource = <<<TPHP
<?php

namespace {$ns};

class LeafUser extends MidUser
{
    public function compareTo(BaseUser \$other): int
    {
        return 2;
    }
}
TPHP;

            $leafPhp = Transpiler::transpile($leafSource, $tmpDir . '/LeafUser.tphp');
            expect($leafPhp)->toContain('/** @param BaseUser $other */ public function compareTo(mixed $other): int');
        } finally {
            Lang::reset();
            HierarchySymbolScanner::reset();
            @unlink($tmpDir . '/MidUser.tphp');
            @rmdir($tmpDir);
        }
    });

    test('parses unspaced return types immediately before function/method/closure bodies without confusing them with shapes', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T>
{
    public function intVal():int{return 1;}
    public function strVal():positive-int{return 1;}
    public function get():T{return $this->item;}
    public function arr():array{return [];}
    public function emptyArr():array{}
    public function commentedArr():array{/* todo */}
    public function emptyUser():User{}
    public function shapeRet():array{id: positive-int}{return ['id' => 1];}
    public function closureRet(): Closure
    {
        return function ():array{};
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/UnspacedReturn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('public function intVal():int{return 1;}')
            ->and($php)->toContain('/** @return positive-int */ public function strVal():int{return 1;}')
            ->and($php)->toContain('/** @return T */ public function get():mixed{return $this->item;}')
            ->and($php)->toContain('public function arr():array{return [];}')
            ->and($php)->toContain('public function emptyArr():array{}')
            ->and($php)->toContain('public function commentedArr():array{/* todo */}')
            ->and($php)->toContain('public function emptyUser():User{}')
            ->and($php)->toContain('/** @return array{id: positive-int} */ public function shapeRet():array{return [\'id\' => 1];}')
            ->and($php)->toContain('return function ():array{};')
        ;
    });

    test('rejects generic type parameters on enum declarations while allowing generic implements, trait use, and methods', function () {
        foreach (
            [
                "<?php\nenum Status<T> { case Active; }\n",
                "<?php\nenum Status<T>: string { case Active = 'active'; }\n",
                "<?php\nenum Status<covariant T of int> { case One; }\n",
                "<?php\nenum Status<> { case Active; }\n",
            ] as $badEnum
        ) {
            expect(static fn () => Transpiler::transpile($badEnum, 'src/BadEnum.tphp'))
                ->toThrow(TranspileError::class, 'Enums cannot declare generic type parameters')
            ;
        }

        $tolerantSource = <<<'TPHP'
<?php

enum BadStatus<T>: string
{
    case Active = 'active';
}

class AfterBad<U>
{
    public U $value;
}
TPHP;

        $res = Lang::transpileWithMap($tolerantSource, 'src/TolerantEnum.tphp', tolerant: true, lspMode: true);
        expect($res->hasErrors())->toBeTrue()
            ->and($res->diagnostics)->toHaveCount(1)
            ->and($res->diagnostics[0]->getLine())->toBe(3)
            ->and($res->diagnostics[0]->getMessage())->toContain('Enums cannot declare generic type parameters')
            ->and($res->code)->toContain('@template U')
        ;

        $validEnum = <<<'TPHP'
<?php

enum Status: string implements Comparable<Status>
{
    use LabelTrait<string>;

    case Active = 'active';

    public function compareTo(Status $other): int
    {
        return $this->value <=> $other->value;
    }

    public function identity<T>(T $value): T
    {
        return $value;
    }
}
TPHP;

        $php = Transpiler::transpile($validEnum, 'src/ValidEnum.tphp');
        expect(substr_count($php, "\n"))->toBe(substr_count($validEnum, "\n"))
            ->and($php)->toContain('/** @implements Comparable<Status> */ enum Status: string implements Comparable')
            ->and($php)->toContain('/** @use LabelTrait<string> */ use LabelTrait;')
            ->and($php)->toContain('/** @template T @param T $value @return T */ public function identity(mixed $value): mixed')
        ;
    });

    test('isolates generic arrow template scope at ternary colon while keeping inner ternaries inside arrow bodies', function () {
        $tphp = <<<'TPHP'
<?php

class T {}

function pick(bool $cond): Closure
{
    $a = $cond ? fn<T>(T $x): T => $x : fn (T $y): T => $y;
    $b = $cond ? <T>(T $x): T => $x : fn (T $y): T => $y;
    $inner = fn<T>(bool $ok, T $left, T $right): Box<T> => $ok ? new Box<T>($left) : new Box<T>($right);

    return $a;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/TernaryArrow.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('$a = $cond ? /** @template T @param T $x @return T */ fn(mixed $x): mixed => $x : fn (T $y): T => $y;')
            ->and($php)->toContain('$b = $cond ? /** @template T @param T $x @return T */ fn (mixed $x): mixed => $x : fn (T $y): T => $y;')
            ->and($php)->toContain('$inner = /** @template T @param T $left @param T $right @return Box<T> */ fn(bool $ok, mixed $left, mixed $right): Box => $ok ? /** @var Box<T> */ new Box($left) : /** @var Box<T> */ new Box($right);')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });
});
