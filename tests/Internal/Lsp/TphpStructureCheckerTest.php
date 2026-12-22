<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Internal\Lsp\TphpStructureChecker;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

function structTestCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function structTestRemoveDir(string $dir): void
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
        if ($item->isLink() || ! $item->isDir()) {
            @unlink($item->getPathname());
        } else {
            @rmdir($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('TphpStructureChecker (Tier A Structural Diagnostics)', function () {
    afterEach(function () {
        Lang::reset();
    });

    test('throws TranspileError on duplicate template parameters in strict mode, emits exact-range single LSP error in tolerant mode, and warns on shadowed outer templates', function () {
        foreach (
            [
                "<?php\nclass Box<T, T> {}\n",
                "<?php\nfunction dupFn<A, B, A>(A \$a, B \$b): A { return \$a; }\n",
                "<?php\n\$fn = <T, T>(T \$x): T => \$x;\n",
                "<?php\nclass C { type Pair<U, U> = array{0: U, 1: U}; }\n",
            ] as $invalid
        ) {
            expect(static fn () => Transpiler::transpile($invalid, 'src/DupTpl.tphp'))
                ->toThrow(TranspileError::class, 'Duplicate generic type parameter')
            ;
        }

        $dupBox = <<<'TPHP'
<?php

class Box<T, T>
{
    public static function pick(T $a, T $b): T
    {
        return $a;
    }
}
TPHP;

        $tolerant = Lang::transpileWithMap($dupBox, 'src/Box.tphp', tolerant: true, lspMode: true);
        $merged = DiagnosticFilter::merge($tolerant->diagnostics, $dupBox, $tolerant->sourceMap, []);

        expect($merged)->toHaveCount(1)
            ->and($merged[0]['severity'])->toBe(1)
            ->and($merged[0]['code'])->toBe('duplicate_template_parameter')
            ->and($merged[0]['message'])->toContain("'T'")
            ->and($merged[0]['range'])->toBe([
                'start' => ['line' => 2, 'character' => 13],
                'end' => ['line' => 2, 'character' => 14],
            ])
            ->and(StreamWrapper::getParser()->parse($tolerant->code))->not()->toBeNull()
            ->and($tolerant->code)->toContain('public static function pick(mixed $a, mixed $b): mixed')
        ;

        $shadowTphp = <<<'TPHP'
<?php

class Box<T>
{
    type ShadowAlias<T> = list<T>;

    public function map<T>(T $x): T
    {
        return $x;
    }

    public function siblingA<R>(R $x): R
    {
        return $x;
    }

    public function siblingB<R>(R $x): R
    {
        $anon = new class {
            public function inner<T>(T $v): T
            {
                return $v;
            }
        };

        return $x;
    }
}

function outer<T>(): Closure
{
    return fn<T>(T $x): T => $x;
}
TPHP;

        expect(StreamWrapper::getParser()->parse(Transpiler::transpile($shadowTphp, 'src/Shadow.tphp')))->not()->toBeNull();

        $warnings = TphpStructureChecker::check($shadowTphp, 'src/Shadow.tphp');
        expect($warnings)->toHaveCount(3);
        foreach ($warnings as $w) {
            expect($w['severity'])->toBe(2)
                ->and($w['code'])->toBe('shadowed_template_parameter')
                ->and($w['message'])->toContain("'T'")
            ;
        }
    });

    test('throws TranspileError on duplicate same-scope aliases and degenerate unguarded cycles while allowing productive recursive TypePHP aliases and cross-scope shadowing', function () {
        expect(static fn () => Transpiler::transpile("<?php\ntype FileId = positive-int;\ntype FileId = non-empty-string;\n", 'src/DupFile.tphp'))
            ->toThrow(TranspileError::class, "Duplicate type alias 'FileId'")
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass C {\n    type Row = array{id: int};\n    import type { SomeRow as Row } from Source;\n}\n", 'src/DupImport.tphp'))
            ->toThrow(TranspileError::class, "Duplicate type alias 'Row'")
        ;

        expect(static fn () => Transpiler::transpile("<?php\ntype Loop = Loop;\n", 'src/Loop.tphp'))
            ->toThrow(TranspileError::class, "Cyclic type alias 'Loop'")
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass C {\n    type MutualA = ?MutualB|int;\n    type MutualB = (MutualA);\n}\n", 'src/Mutual.tphp'))
            ->toThrow(TranspileError::class, 'Cyclic type alias')
        ;

        $allBroken = <<<'TPHP'
<?php

type FileId = positive-int;
type FileId = non-empty-string;

type SelfCycle = SelfCycle;
type MutualA = ?MutualB|int;
type MutualB = (MutualA);
type DependsOnCycle = MutualA;

class DupClassAliases
{
    type Row = array{id: int};
    import type { SomeRow as Row } from UnresolvedSource;
}
TPHP;

        $tolerant = Lang::transpileWithMap($allBroken, 'src/BrokenAliases.tphp', tolerant: true, lspMode: true);
        $diags = DiagnosticFilter::fromTranspileErrors($tolerant->diagnostics, $allBroken);

        expect($diags)->toHaveCount(5)
            ->and(array_column($diags, 'code'))->toBe([
                'duplicate_type_alias',
                'cyclic_type_alias',
                'cyclic_type_alias',
                'cyclic_type_alias',
                'duplicate_type_alias',
            ])
        ;
        foreach ($diags as $diag) {
            expect($diag['severity'])->toBe(1);
        }

        $validRecursive = <<<'TPHP'
<?php

type FileId = positive-int;
type JsonValue = int|float|string|bool|null|array<array-key, JsonValue>;
type Category = array{name: non-empty-string, items: list<Entry>};
type Entry = array{title: non-empty-string, subcategory?: Category};
type TreeNode<T> = array{value: T, children: list<TreeNode<T>>};
type NestedArr = NestedArr[];
type Handler = (Handler) => void;
type CallableRec = Closure(CallableRec): CallableRec;

class ValidShadow
{
    type FileId = non-empty-string;

    public function m1(JsonValue $j, Category $c, TreeNode<int> $tree): void
    {
        type Local = int;
    }

    public function m2(): void
    {
        type Local = string;
    }
}
TPHP;

        $res = Lang::transpileWithMap($validRecursive, 'src/ValidRecursive.tphp', tolerant: true, lspMode: true);
        expect($res->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($res->code))->not()->toBeNull()
        ;
    });

    test('warns on missing import type targets for resolvable classes, methods, functions, and open buffers while bailing out on unresolved targets and respecting re-exports', function () {
        $tmpDir = structTestCreateDir('tphp-struct-import');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'psr-4' => ['Demo\\' => 'src/'],
                    'files' => ['src/helpers.tphp'],
                ],
            ]));

            file_put_contents($tmpDir . '/src/UserTypes.tphp', <<<'TPHP'
<?php

namespace Demo;

class UserTypes
{
    type UserId = positive-int;
    type UserRow = array{id: UserId};

    public function build(): void
    {
        type MethodRow = array{ok: bool};
    }
}
TPHP);

            file_put_contents($tmpDir . '/src/ReExporter.tphp', <<<'TPHP'
<?php

namespace Demo;

class ReExporter
{
    import type UserId from UserTypes;
}
TPHP);

            file_put_contents($tmpDir . '/src/helpers.tphp', <<<'TPHP'
<?php

namespace Demo;

function parseHeader(): void
{
    type Token = non-empty-string;
}
TPHP);

            $consumerTphp = <<<'TPHP'
<?php

namespace Demo;

class Consumer
{
    import type { UserId, MissingOne, UserRow as Row } from UserTypes;
    import type { UserId as ReExportedId } from ReExporter;
    import type { MethodRow, MissingMethodAlias } from UserTypes::build;
    import type { Token, MissingFnAlias } from function parseHeader;
    import type AnyAlias from UnresolvedClass;
    import type AnyFnAlias from function unresolvedHelper;
}
TPHP;

            $consumerPath = $tmpDir . '/src/Consumer.tphp';
            file_put_contents($consumerPath, $consumerTphp);

            $diags = TphpStructureChecker::check($consumerTphp, $consumerPath, $tmpDir);

            expect($diags)->toHaveCount(3)
                ->and($diags[0]['code'])->toBe('unknown_imported_type_alias')
                ->and($diags[0]['severity'])->toBe(2)
                ->and($diags[0]['message'])->toContain("'MissingOne'")
                ->and($diags[0]['message'])->toContain("'UserTypes'")
                ->and($diags[1]['code'])->toBe('unknown_imported_type_alias')
                ->and($diags[1]['message'])->toContain("'MissingMethodAlias'")
                ->and($diags[1]['message'])->toContain("'UserTypes::build()'")
                ->and($diags[2]['code'])->toBe('unknown_imported_type_alias')
                ->and($diags[2]['message'])->toContain("'MissingFnAlias'")
                ->and($diags[2]['message'])->toContain("function 'parseHeader'")
            ;

            $unsavedUserTypes = <<<'TPHP'
<?php

namespace Demo;

class UserTypes
{
    type UserId = positive-int;
    type MissingOne = string;
    type UserRow = array{id: UserId};

    public function build(): void
    {
        type MethodRow = array{ok: bool};
    }
}
TPHP;

            $withBuffer = TphpStructureChecker::check(
                $consumerTphp,
                $consumerPath,
                $tmpDir,
                [$tmpDir . '/src/UserTypes.tphp' => $unsavedUserTypes],
            );

            expect($withBuffer)->toHaveCount(2)
                ->and($withBuffer[0]['message'])->toContain("'MissingMethodAlias'")
                ->and($withBuffer[1]['message'])->toContain("'MissingFnAlias'")
            ;
        } finally {
            structTestRemoveDir($tmpDir);
        }
    });
});
