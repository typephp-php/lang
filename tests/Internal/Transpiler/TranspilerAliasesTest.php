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

    test('forbids type and import type declarations at bare top-level scope', function () {
        expect(static fn () => Transpiler::transpile("<?php\n\ntype GlobalId = positive-int;\n", 'index.tphp'))
            ->toThrow(TranspileError::class, 'only allowed inside classes')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\nimport type Foo from Bar;\n", 'index.tphp'))
            ->toThrow(TranspileError::class, 'only allowed inside classes')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nnamespace App;\ntype NsId = int;\n", 'ns.tphp'))
            ->toThrow(TranspileError::class, 'only allowed inside classes')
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
});
