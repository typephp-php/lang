<?php

declare(strict_types=1);

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

describe('Transpiler: Scoped Type Aliases & Imports', function () {
    test('hoists class-scoped type, generic type, recursive type, and import type into class docblock with zero line drift', function () {
        $tphp = <<<'TPHP'
<?php

namespace App\Services;

use Acme\Repo\UserRepository;

class OrderService
{
    type OrderId = positive-int;
    type Pair<T, U = T> = array{0: T, 1: U};
    type Tree = int|list<Tree>;
    type MultiLineRow = array{
        id: OrderId,
        label: non-empty-string,
    };

    import type UserRow from UserRepository;
    import type { Money as Cents, Currency } from MoneyTypes;
    import type Token from function parseHeader;
    import type Result from Pipeline::run;

    public function getOrder(OrderId $id, MultiLineRow $row): ?UserRow
    {
        return null;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/OrderService.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('@phpstan-type OrderId positive-int')
            ->and($php)->toContain('@phpstan-type Pair<T, U = T> array{0: T, 1: U}')
            ->and($php)->toContain('@phpstan-type Tree int|list<Tree>')
            ->and($php)->toContain('@phpstan-type MultiLineRow array{id: OrderId, label: non-empty-string}')
            ->and($php)->toContain('@phpstan-import-type UserRow from UserRepository')
            ->and($php)->toContain('@phpstan-import-type Money from MoneyTypes as Cents')
            ->and($php)->toContain('@phpstan-import-type Currency from MoneyTypes')
            ->and($php)->toContain('@phpstan-import-type Token from function parseHeader')
            ->and($php)->toContain('@phpstan-import-type Result from Pipeline::run')
            ->and($php)->toContain('/** @param OrderId $id @param MultiLineRow $row @return ?UserRow */ public function getOrder(int $id, array $row): mixed')
        ;

        $origLines = explode("\n", $tphp);
        $transLines = explode("\n", $php);
        $origMethodLine = array_search('    public function getOrder(OrderId $id, MultiLineRow $row): ?UserRow', $origLines, true);
        $transMethodLine = null;
        foreach ($transLines as $idx => $l) {
            if (str_contains($l, 'public function getOrder(')) {
                $transMethodLine = $idx;

                break;
            }
        }
        expect($transMethodLine)->toBe($origMethodLine);
    });

    test('hoists function-scoped type aliases cleanly with zero line drift', function () {
        $tphp = <<<'TPHP'
<?php

function run(mixed $raw): int
{
    type Id = positive-int;
    return 1;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/FnAlias.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @phpstan-type Id positive-int */ function run(mixed $raw): int')
        ;
    });

    test('resolves forward-referenced class type aliases declared after methods', function () {
        $tphp = <<<'TPHP'
<?php

class ForwardRef
{
    public function accept(UserId $id): void {}

    type UserId = positive-int;
}
TPHP;

        $php = Transpiler::transpile($tphp);

        expect($php)->toContain('/** @param UserId $id */ public function accept(int $id): void {}')
            ->and($php)->toContain('@phpstan-type UserId positive-int')
        ;
    });

    test('hoists file-scoped top-level type and import type onto referencing classes, functions, closures, and arrows with transitive deps, shadowing, and zero unused bloat', function () {
        $tphp = <<<'TPHP'
<?php

namespace App\FileScope;

import type StringOrInt from UserTypes;
type UserRow = array{id: UserId, label: StringOrInt};
type UserId = positive-int;
type Pair<T, U = T> = array{0: T, 1: U};
type UnusedAlias = non-empty-string;

function foo(UserRow $row): Pair<UserId>
{
    return [$row['id'], $row['id']];
}

function untouched(int $x): int
{
    return $x;
}

class ModernService
{
    public function show(UserId $id): StringOrInt
    {
        return $id;
    }
}

class ShadowService
{
    type UserId = non-empty-string;

    public function show(UserId $id): UserId
    {
        return $id;
    }
}

$cb = fn (UserId $id): StringOrInt => $id;
TPHP;

        $php = Transpiler::transpile($tphp, 'src/FileScope.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            // `foo()` gets transitive deps (`StringOrInt`, `UserRow`, `UserId`, `Pair`) and NOT `UnusedAlias`
            ->and($php)->toContain('function foo(array $row): mixed')
            ->and($php)->toContain('@phpstan-import-type StringOrInt from UserTypes')
            ->and($php)->toContain('@phpstan-type UserRow array{id: UserId, label: StringOrInt}')
            ->and($php)->toContain('@phpstan-type UserId positive-int')
            ->and($php)->toContain('@phpstan-type Pair<T, U = T> array{0: T, 1: U}')
            ->and($php)->not()->toContain('UnusedAlias')
            // `untouched()` receives zero docblock bloat
            ->and($php)->toContain("\nfunction untouched(int \$x): int")
            // `ModernService` hoists `UserId` + `StringOrInt` onto the class (not duplicated onto methods)
            ->and($php)->toContain('class ModernService')
            ->and($php)->toContain('/** @param UserId $id @return StringOrInt */ public function show(int $id): mixed')
            // `ShadowService` uses its own `UserId = non-empty-string` (`string`) and does NOT hoist file-level `UserId = positive-int`
            ->and($php)->toContain('/** @phpstan-type UserId non-empty-string */ class ShadowService')
            ->and($php)->toContain('/** @param UserId $id @return UserId */ public function show(string $id): string')
            // Top-level arrow function hoists its referenced file aliases
            ->and($php)->toContain('$cb = /** @param UserId $id @return StringOrInt @phpstan-import-type StringOrInt from UserTypes @phpstan-type UserId positive-int */ fn (int $id): mixed => $id;')
        ;
    });

    test('expands non-recursive file-level aliases in bare top-level statements and rejects bare top-level imported, recursive, or generic aliases', function () {
        $validScript = <<<'TPHP'
<?php

type UserId = positive-int;
type StringOrInt = int|string;
type UserRow = array{id: UserId, tag: StringOrInt};

UserId $id = 42;
StringOrInt[] $list = ['a', 1];
?StringOrInt $maybe = null;
$box = new Box<UserRow>(['id' => $id, 'tag' => 'ok']);
emptyBox<UserId>();
TPHP;

        $php = Transpiler::transpile($validScript, 'index.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($validScript, "\n"))
            ->and($php)->toContain('/** @var positive-int $id */ $id = 42;')
            ->and($php)->toContain('/** @var (int|string)[] $list */ $list = [\'a\', 1];')
            ->and($php)->toContain('/** @var ?(int|string) $maybe */ $maybe = null;')
            ->and($php)->toContain('/** @var Box<array{id: positive-int, tag: int|string}> $box */ $box = new Box([\'id\' => $id, \'tag\' => \'ok\']);')
            ->and($php)->toContain('/** @template-bind <positive-int> */ emptyBox();')
        ;

        expect(static fn () => Transpiler::transpile(
            "<?php\nimport type StringOrInt from UserTypes;\nStringOrInt \$x = 1;\n",
            'index.tphp',
        ))->toThrow(TranspileError::class, 'bare top-level statement');

        expect(static fn () => Transpiler::transpile(
            "<?php\ntype Tree = int|list<Tree>;\nTree \$t = 1;\n",
            'index.tphp',
        ))->toThrow(TranspileError::class, 'bare top-level statement');

        expect(static fn () => Transpiler::transpile(
            "<?php\ntype Pair<T> = array{0: T, 1: T};\nPair<int> \$p = [1, 2];\n",
            'index.tphp',
        ))->toThrow(TranspileError::class, 'bare top-level statement');
    });

    test('isolates file-scoped aliases across braced namespaces', function () {
        $tphp = <<<'TPHP'
<?php

namespace First {
    type Id = positive-int;

    function a(Id $x): int { return $x; }
}

namespace Second {
    function b(Id $x): Id { return $x; }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/MultiNs.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param Id $x @phpstan-type Id positive-int */ function a(int $x): int')
            ->and($php)->toContain('function b(Id $x): Id')
        ;
    });

    test('lowers function-scoped aliases used in the function own signature and forward-chained aliases', function () {
        $tphp = <<<'TPHP'
<?php

function buildRow(Row $input): Row
{
    type Row = array{id: PositiveId};
    type PositiveId = RawId;
    type RawId = positive-int;

    return $input;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/SelfAlias.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param Row $input @return Row @phpstan-type Row array{id: PositiveId} @phpstan-type PositiveId RawId @phpstan-type RawId positive-int */ function buildRow(array $input): array')
        ;
    });

    test('rejects PHP keywords and built-in types as type alias names and template parameter names', function () {
        foreach (['int', 'string', 'array', 'list', 'callable', 'self', 'static', 'parent', 'mixed', 'return', 'class', 'true', 'null'] as $badName) {
            expect(static fn () => Transpiler::transpile("<?php\ntype {$badName} = int|string;\n", 'bad_alias.tphp'))
                ->toThrow(TranspileError::class, "Invalid type alias name '{$badName}'")
            ;
        }

        expect(static fn () => Transpiler::transpile("<?php\nclass Box<int> {}\n", 'bad_tpl.tphp'))
            ->toThrow(TranspileError::class, "Invalid template parameter name 'int'")
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfunction foo<return>(\$x): void {}\n", 'bad_tpl.tphp'))
            ->toThrow(TranspileError::class, "Invalid template parameter name 'return'")
        ;

        expect(static fn () => Transpiler::transpile("<?php\ntype GenericBad<string> = array{0: string};\n", 'bad_alias_tpl.tphp'))
            ->toThrow(TranspileError::class, "Invalid template parameter name 'string'")
        ;
    });

    test('rejects PHP keywords, standalone wildcard *, and out-of-scope $this on type alias RHS while keeping literals, constants, and valid types', function () {
        foreach (
            [
                "<?php\ntype Bad = return;\n",
                "<?php\ntype Bad = echo;\n",
                "<?php\ntype Bad = new Dog();\n",
                "<?php\ntype Bad = function () {};\n",
                "<?php\ntype Bad = fn () => 1;\n",
                "<?php\ntype Bad = 1 + 2;\n",
                "<?php\ntype Bad = \$x;\n",
            ] as $badRhs
        ) {
            expect(static fn () => Transpiler::transpile($badRhs, 'bad_rhs.tphp'))
                ->toThrow(TranspileError::class)
            ;
        }

        expect(static fn () => Transpiler::transpile("<?php\ntype Bad = *;\n", 'bad_wild.tphp'))
            ->toThrow(TranspileError::class, "Wildcard '*' is only valid inside generic type arguments")
        ;

        expect(static fn () => Transpiler::transpile("<?php\ntype Bad = (*);\n", 'bad_wild_paren.tphp'))
            ->toThrow(TranspileError::class, "Wildcard '*' is only valid inside generic type arguments")
        ;

        expect(static fn () => Transpiler::transpile("<?php\ntype Bad = \$this;\n", 'bad_this_file.tphp'))
            ->toThrow(TranspileError::class, "'\$this' cannot be used in a type alias outside a class or instance method scope")
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfunction f(): void { type Bad = array{me: \$this}; }\n", 'bad_this_fn.tphp'))
            ->toThrow(TranspileError::class, "'\$this' cannot be used in a type alias outside a class or instance method scope")
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass C { public static function f(): void { type Bad = \$this; } }\n", 'bad_this_static.tphp'))
            ->toThrow(TranspileError::class, "'\$this' cannot be used in a type alias outside a class or instance method scope")
        ;

        // Valid literals, class constants, wildcard inside generics, and `$this` inside class/instance method
        $valid = <<<'TPHP'
<?php

type OrderState = 'draft'|'paid'|Status::ARCHIVED;
type Code = -1|0|1|3.14|true|false|null;
type AnyMap = array<string, *>;

class Builder
{
    type SelfRef = $this;

    public function run(OrderState $state, Code $code, AnyMap $map): void
    {
        type MethodSelf = $this;
    }
}
TPHP;

        $php = Transpiler::transpile($valid, 'valid_alias.tphp');
        expect($php)->toContain("@phpstan-type OrderState 'draft'|'paid'|Status::ARCHIVED")
            ->and($php)->toContain('@phpstan-type Code -1|0|1|3.14|true|false|null')
            ->and($php)->toContain('@phpstan-type AnyMap array<string, *>')
            ->and($php)->toContain('@phpstan-type SelfRef $this')
            ->and($php)->toContain('@phpstan-type MethodSelf $this')
        ;
    });
});
