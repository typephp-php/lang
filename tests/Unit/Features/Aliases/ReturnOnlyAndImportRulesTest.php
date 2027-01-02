<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\TphpStructureChecker;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Transpiler\TypeParser;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('Transpiler & TypeParser: Return-Only void/never & import type Rules', function () {
    test('1. rejects void/never (and aliases) in params, properties, typed locals, constants, hooks, callable params, nullables, unions, and intersections', function () {
        $cases = [
            "<?php\nfunction f(void \$x): void {}\n",
            "<?php\nfunction f(never \$x): void {}\n",
            "<?php\nfunction f(never-return \$x): void {}\n",
            "<?php\nfunction f(never-returns \$x): void {}\n",
            "<?php\nfunction f(no-return \$x): void {}\n",
            "<?php\nfunction f(out void &\$x): void {}\n",
            "<?php\nclass C { public void \$x; }\n",
            "<?php\nclass C { public never \$x; }\n",
            "<?php\nclass C(public void \$x) {}\n",
            "<?php\nclass C { public int \$x { set(void \$v) {} } }\n",
            "<?php\nfunction f(): void { void \$x = 1; }\n",
            "<?php\nfunction f(): void { never \$x; }\n",
            "<?php\nclass C { public const void X = 1; }\n",
            "<?php\nconst never X = 1;\n",
            "<?php\nfunction f(): ?void {}\n",
            "<?php\nfunction f(): ?never {}\n",
            "<?php\nfunction f(): ?(void) {}\n",
            "<?php\nfunction f(): int|void {}\n",
            "<?php\nfunction f(): void|int {}\n",
            "<?php\nfunction f(): string|never {}\n",
            "<?php\nfunction f(): never|null {}\n",
            "<?php\nfunction f(): void&Foo {}\n",
            "<?php\nfunction f(): Foo&never {}\n",
            "<?php\nfunction f(int|void \$x): void {}\n",
            "<?php\nfunction f(Closure(void): void \$cb): void {}\n",
            "<?php\nfunction f(callable(void): void \$cb): void {}\n",
            "<?php\nfunction f(Closure<T>(void): T \$cb): void {}\n",
            "<?php\nfunction f((void) => void \$cb): void {}\n",
            "<?php\nfunction f((never) => void \$cb): void {}\n",
            "<?php\ntype Bad = int|void;\n",
            "<?php\ntype Bad = ?never;\n",
            "<?php\nfunction f(Box<int|void> \$b): void {}\n",
            "<?php\nfunction f(bool \$ok): (\$ok is int|void ? int : string) {}\n",
        ];

        foreach ($cases as $code) {
            try {
                Transpiler::transpile($code, 'src/BadVoidNever.tphp');
                expect(false)->toBeTrue("Expected invalid_return_only_type for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('invalid_return_only_type', "Wrong code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }
    });

    test('2. keeps standalone return types, callable return types, conditional return branches, and generic/shape void/never usages valid', function () {
        $valid = <<<'TPHP'
<?php

type VoidReturn = void;

function doNothing(): void {}

function failNow(): never
{
    throw new \RuntimeException('boom');
}

function legacyNever(): never-return
{
    throw new \RuntimeException('boom');
}

function acceptsCallbacks(
    Closure(): void $onDone,
    callable(): never $onFail,
    (int) => void $onItem,
    (int) => (string) => never $nested,
): void {
    $arrow = fn (): void => null;
    $cond = fn (bool $ok): ($ok is true ? int : never) => 1;
}

function genericAndShapeUsages(
    Promise<void> $p,
    Generator<int, string, mixed, void> $gen,
    list<never> $empty,
    array{error?: never} $shape,
): VoidReturn {}
TPHP;

        $php = Transpiler::transpile($valid, 'src/ValidVoidNever.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($valid, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $stream = TokenStream::fromSource('<?php Closure(): void');
        $stream->advance();
        $expr = TypeParser::parse($stream);
        expect($expr?->phpDocType)->toBe('Closure(): void');
    });

    test('3. rejects reserved keywords and built-in types as local alias names in import type without poisoning surrounding native types', function () {
        $cases = [
            ["<?php\nimport type int from UserTypes;\n", 'int'],
            ["<?php\nimport type string from UserTypes;\n", 'string'],
            ["<?php\nimport type array from UserTypes;\n", 'array'],
            ["<?php\nimport type { UserId as string } from UserTypes;\n", 'string'],
            ["<?php\nimport type UserId as void from UserTypes;\n", 'void'],
            ["<?php\nimport type { UserId as return } from UserTypes;\n", 'return'],
            ["<?php\nclass C {\n    import type int from UserTypes;\n}\n", 'int'],
            ["<?php\nclass C {\n    import type { UserId as bool } from UserTypes;\n}\n", 'bool'],
        ];

        foreach ($cases as [$code, $badName]) {
            try {
                Transpiler::transpile($code, 'src/BadImportName.tphp');
                expect(false)->toBeTrue("Expected invalid_type_alias_name for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('invalid_type_alias_name', "Wrong code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->getMessage())->toContain("Invalid type alias name '{$badName}'")
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }

        $tolerantSrc = <<<'TPHP'
<?php

import type int from UserTypes;

function keepInt(int $n): int
{
    return $n;
}

class Holder
{
    import type { UserId as string } from UserTypes;

    public function keepString(string $s): string
    {
        return $s;
    }
}
TPHP;

        $res = Lang::transpileWithMap($tolerantSrc, 'src/NoPoison.tphp', tolerant: true);
        expect($res->diagnostics)->toHaveCount(2)
            ->and($res->diagnostics[0]->errorCode)->toBe('invalid_type_alias_name')
            ->and($res->diagnostics[1]->errorCode)->toBe('invalid_type_alias_name')
            ->and($res->code)->toContain('function keepInt(int $n): int')
            ->and($res->code)->toContain('public function keepString(string $s): string')
        ;

        $safeRename = "<?php\nclass C {\n    import type { int as CustomInt } from UserTypes;\n}\n";
        expect(Transpiler::transpile($safeRename, 'src/SafeImportRename.tphp'))
            ->toContain('@phpstan-import-type int from UserTypes as CustomInt')
        ;
    });

    test('4. rejects empty import type {} declarations with pinpoint UTF-16 ranges', function () {
        $cases = [
            "<?php\nimport type {} from UserTypes;\n",
            "<?php\nimport type {   } from UserTypes;\n",
            "<?php\nclass C {\n    import type {} from UserTypes;\n}\n",
        ];

        foreach ($cases as $code) {
            try {
                Transpiler::transpile($code, 'src/EmptyImport.tphp');
                expect(false)->toBeTrue("Expected empty_import_type for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('empty_import_type', "Wrong code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->getMessage())->toContain('at least one type alias')
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }
    });

    test('5. emits pinpoint UTF-16 LSP ranges across all 3 rules', function () {
        $cases = [
            [
                "<?php\n\nfunction f(void \$x): void {}\n",
                'invalid_return_only_type',
                ['start' => ['line' => 2, 'character' => 11], 'end' => ['line' => 2, 'character' => 15]],
            ],
            [
                "<?php\n\nfunction f(): ?void {}\n",
                'invalid_return_only_type',
                ['start' => ['line' => 2, 'character' => 14], 'end' => ['line' => 2, 'character' => 19]],
            ],
            [
                "<?php\n\nfunction f(): int|never {}\n",
                'invalid_return_only_type',
                ['start' => ['line' => 2, 'character' => 18], 'end' => ['line' => 2, 'character' => 23]],
            ],
            [
                "<?php\n\nimport type { UserId as string } from UserTypes;\n",
                'invalid_type_alias_name',
                ['start' => ['line' => 2, 'character' => 24], 'end' => ['line' => 2, 'character' => 30]],
            ],
            [
                "<?php\n\nimport type {  } from UserTypes;\n",
                'empty_import_type',
                ['start' => ['line' => 2, 'character' => 12], 'end' => ['line' => 2, 'character' => 16]],
            ],
        ];

        foreach ($cases as [$source, $expectedCode, $expectedRange]) {
            $res = Lang::transpileWithMap($source, 'src/Tier3Lsp.tphp', tolerant: true, lspMode: true);
            $diags = DiagnosticFilter::fromTranspileErrors($res->diagnostics, $source);

            expect($diags)->toHaveCount(1)
                ->and($diags[0]['severity'])->toBe(1)
                ->and($diags[0]['source'])->toBe('tphp')
                ->and($diags[0]['code'])->toBe($expectedCode)
                ->and($diags[0]['range'])->toBe($expectedRange)
            ;
        }
    });

    test('6. TphpStructureChecker warns with relative_import_type_target for unprefixed root FQCNs and suggests existing use alias or leading backslash', function () {
        $tmpDir = TempWorkspace::create('tphp-rel-import')->root;

        try {
            mkdir($tmpDir . '/app/Services', 0777, true);
            mkdir($tmpDir . '/app/Http/Controllers/Api', 0777, true);
            mkdir($tmpDir . '/app/Http/Controllers/Sub', 0777, true);
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['App\\' => 'app/']],
            ]));
            file_put_contents(
                $tmpDir . '/app/Services/TaskService.tphp',
                "<?php\n\nnamespace App\\Services;\n\nclass TaskService\n{\n    type CreateTaskData = array{title: string};\n}\n",
            );
            file_put_contents(
                $tmpDir . '/app/Http/Controllers/Sub/LocalTypes.tphp',
                "<?php\n\nnamespace App\\Http\\Controllers\\Sub;\n\nclass LocalTypes\n{\n    type LocalRow = array{id: int};\n}\n",
            );

            $file = $tmpDir . '/app/Http/Controllers/Api/TaskController.tphp';

            $withUse = <<<'TPHP'
<?php

namespace App\Http\Controllers\Api;

use App\Services\TaskService;

import type CreateTaskData from App\Services\TaskService;
TPHP;
            $withUseDiags = TphpStructureChecker::check($withUse, $file, $tmpDir);
            expect($withUseDiags)->toHaveCount(1)
                ->and($withUseDiags[0]['code'])->toBe('relative_import_type_target')
                ->and($withUseDiags[0]['severity'])->toBe(2)
                ->and($withUseDiags[0]['message'])->toContain('App\\Http\\Controllers\\Api\\App\\Services\\TaskService')
                ->and($withUseDiags[0]['message'])->toContain('`TaskService` (already imported via `use`)')
                ->and($withUseDiags[0]['message'])->toContain('`\App\Services\TaskService`')
                ->and($withUseDiags[0]['range'])->toBe([
                    'start' => ['line' => 6, 'character' => 32],
                    'end' => ['line' => 6, 'character' => 56],
                ])
            ;

            $withoutUse = <<<'TPHP'
<?php

namespace App\Http\Controllers\Api;

import type CreateTaskData from App\Services\TaskService;
TPHP;
            $withoutUseDiags = TphpStructureChecker::check($withoutUse, $file, $tmpDir);
            expect($withoutUseDiags)->toHaveCount(1)
                ->and($withoutUseDiags[0]['code'])->toBe('relative_import_type_target')
                ->and($withoutUseDiags[0]['message'])->toContain('`\App\Services\TaskService`')
                ->and($withoutUseDiags[0]['message'])->not()->toContain('already imported via `use`')
            ;

            $withAliasedUse = <<<'TPHP'
<?php

namespace App\Http\Controllers\Api;

use App\Services\TaskService as Tasks;

import type CreateTaskData from App\Services\TaskService;
TPHP;
            $aliasedDiags = TphpStructureChecker::check($withAliasedUse, $file, $tmpDir);
            expect($aliasedDiags)->toHaveCount(1)
                ->and($aliasedDiags[0]['code'])->toBe('relative_import_type_target')
                ->and($aliasedDiags[0]['message'])->toContain('`Tasks` (already imported via `use`)')
            ;

            $validShort = <<<'TPHP'
<?php

namespace App\Http\Controllers\Api;

use App\Services\TaskService;

import type CreateTaskData from TaskService;
TPHP;
            $validFqcn = <<<'TPHP'
<?php

namespace App\Http\Controllers\Api;

import type CreateTaskData from \App\Services\TaskService;
TPHP;
            $validSubNs = <<<'TPHP'
<?php

namespace App\Http\Controllers;

import type LocalRow from Sub\LocalTypes;
TPHP;
            expect(TphpStructureChecker::check($validShort, $file, $tmpDir))->toBe([])
                ->and(TphpStructureChecker::check($validFqcn, $file, $tmpDir))->toBe([])
                ->and(TphpStructureChecker::check($validSubNs, $tmpDir . '/app/Http/Controllers/HomeController.tphp', $tmpDir))->toBe([])
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });
});
