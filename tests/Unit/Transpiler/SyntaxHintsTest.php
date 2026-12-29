<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

describe('TDD: Cross-Language Syntax Hints (TranspileError Guidance)', function () {
    test('1. guides TypeScript/Java `extends` and `as` template bounds to `of` across classes, functions, closures, and generic type aliases', function () {
        foreach (
            [
                "<?php\nclass Box<T extends Animal> {}\n",
                "<?php\ninterface Repo<T extends Entity> {}\n",
                "<?php\nfunction pick<T extends Comparable<T>>(T \$a): T { return \$a; }\n",
                "<?php\n\$fn = fn<T extends Animal>(T \$a): T => \$a;\n",
                "<?php\nclass C { type Pair<T extends Animal> = array{0: T, 1: T}; }\n",
                "<?php\ntype BoxRow<T extends Animal> = array{item: T};\n",
            ] as $badExtends
        ) {
            expect(static fn () => Transpiler::transpile($badExtends, 'src/BadExtends.tphp'))
                ->toThrow(TranspileError::class, 'Use `T of Bound` instead of `T extends Bound`')
            ;
        }

        foreach (
            [
                "<?php\nclass Box<T as Animal> {}\n",
                "<?php\nfunction pick<T as Animal>(T \$a): T { return \$a; }\n",
                "<?php\ntype BoxRow<T as Animal> = array{item: T};\n",
            ] as $badAs
        ) {
            expect(static fn () => Transpiler::transpile($badAs, 'src/BadAs.tphp'))
                ->toThrow(TranspileError::class, 'Use `T of Bound` instead of `T as Bound`')
            ;
        }
    });

    test('2. guides Kotlin/TypeScript `in T` variance to `contravariant` without breaking template parameters named `In`', function () {
        expect(static fn () => Transpiler::transpile("<?php\nclass Consumer<in T> {}\n", 'src/BadIn.tphp'))
            ->toThrow(TranspileError::class, 'use `contravariant`')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass Consumer<in T of Animal> {}\n", 'src/BadInBound.tphp'))
            ->toThrow(TranspileError::class, 'use `contravariant`')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfunction f<in T>(T \$x): void {}\n", 'src/BadInFn.tphp'))
            ->toThrow(TranspileError::class, 'use `contravariant`')
        ;

        expect(static fn () => Transpiler::transpile("<?php\ntype Alias<in T> = list<T>;\n", 'src/BadInAlias.tphp'))
            ->toThrow(TranspileError::class, 'Invalid variance keyword `in`')
        ;

        expect(static fn () => Transpiler::transpile("<?php\ntype Alias<out T> = list<T>;\n", 'src/BadOutAlias.tphp'))
            ->toThrow(TranspileError::class, 'Invalid variance keyword `out`')
        ;

        $valid = <<<'TPHP'
<?php

interface Transformer<In, R>
{
    public function transform(In $input): R;
}

class BoundedIn<In of Animal>
{
    public function accept(In $x): void {}
}
TPHP;

        $php = Transpiler::transpile($valid, 'src/ValidInName.tphp');
        expect($php)->toContain('/** @template In @template R */ interface Transformer')
            ->and($php)->toContain('/** @template In of Animal */ class BoundedIn')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('3. guides postfix nullable `Type?` to `?Type` without breaking conditional types, optional shape keys, or PHP ternaries', function () {
        foreach (
            [
                ["<?php\nfunction f(string? \$x): void {}\n", 'Use `?string` instead of postfix `string?`'],
                ["<?php\nfunction f(): positive-int? { return null; }\n", 'Use `?positive-int` instead of postfix `positive-int?`'],
                ["<?php\nclass C { public Box<int>? \$box = null; }\n", 'Use `?Box<int>` instead of postfix `Box<int>?`'],
                ["<?php\nclass C { public int[]? \$nums = null; }\n", 'Use `?int[]` instead of postfix `int[]?`'],
                ["<?php\nclass C { public (int|string)? \$val = null; }\n", 'Use `?(int|string)` instead of postfix `(int|string)?`'],
                ["<?php\nfunction f(array{id: positive-int?} \$row): void {}\n", 'Use `?positive-int` instead of postfix `positive-int?`'],
                ["<?php\nfunction f(Box<User?> \$box): void {}\n", 'Use `?User` instead of postfix `User?`'],
                ["<?php\ntype MaybeId = positive-int?;\n", 'Use `?positive-int` instead of postfix `positive-int?`'],
                ["<?php\n\$b = new Box<string?>();\n", 'Use `?string` instead of postfix `string?`'],
                ["<?php\nemptyBox<string?>();\n", 'Use `?string` instead of postfix `string?`'],
                ["<?php\n\$box->map<int?>(\$fn);\n", 'Use `?int` instead of postfix `int?`'],
            ] as [$badCode, $expectedMsg]
        ) {
            expect(static fn () => Transpiler::transpile($badCode, 'src/PostfixNull.tphp'))
                ->toThrow(TranspileError::class, $expectedMsg)
            ;
        }

        $valid = <<<'TPHP'
<?php

function validUses(
    bool $ok,
    array{id: positive-int, name?: non-empty-string, 0?: int} $shape,
): ($ok is true ? positive-int : null) {
    $a = FOO ? $b = 1 : $c = 2;
    $d = FOO?$e=1:$f=2;
    $g = $ok ? $shape['id'] : null;

    return $g;
}

function compactConditional<T>(T $x): (T is int?string:null)
{
    return null;
}
TPHP;

        $php = Transpiler::transpile($valid, 'src/ValidQuestionMark.tphp');
        expect(substr_count($php, "\n"))->toBe(substr_count($valid, "\n"))
            ->and($php)->toContain('@param array{id: positive-int, name?: non-empty-string, 0?: int} $shape')
            ->and($php)->toContain('@return ($ok is true ? positive-int : null)')
            ->and($php)->toContain('@return (T is int ? string : null)')
            ->and($php)->toContain('$a = FOO ? $b = 1 : $c = 2;')
            ->and($php)->toContain('$d = FOO?$e=1:$f=2;')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('4. guides TypeScript `export type` to plain `type` while allowing normal `export()` calls and tolerant LSP recovery', function () {
        expect(static fn () => Transpiler::transpile("<?php\nexport type UserId = positive-int;\n", 'src/ExportAlias.tphp'))
            ->toThrow(TranspileError::class, 'Remove `export` before `type UserId`')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass C {\n    export type Pair<T> = array{0: T, 1: T};\n}\n", 'src/ExportGeneric.tphp'))
            ->toThrow(TranspileError::class, 'Remove `export` before `type Pair`')
        ;

        $tolerantSrc = <<<'TPHP'
<?php

export type UserId = positive-int;

class Good<T>
{
    public positive-int $count = 1;
}
TPHP;

        $res = Lang::transpileWithMap($tolerantSrc, 'src/TolerantHints.tphp', tolerant: true);
        expect($res->hasErrors())->toBeTrue()
            ->and($res->diagnostics)->toHaveCount(1)
            ->and($res->diagnostics[0]->getMessage())->toContain('Remove `export` before `type UserId`')
            ->and($res->code)->toContain('/** @template T */ class Good')
        ;

        $normalPhp = "<?php\nfunction export(): int { return 1; }\nexport();\n";
        expect(Transpiler::transpile($normalPhp, 'src/NormalExport.tphp'))->toContain('export();');
    });

    test('5. emits pinpoint UTF-16 token ranges and specific error codes in LSP diagnostics and ProxyServer', function () {
        $cases = [
            [
                "<?php\n\nexport type UserId = positive-int;\n",
                'export_type_not_supported',
                ['start' => ['line' => 2, 'character' => 0], 'end' => ['line' => 2, 'character' => 6]],
            ],
            [
                "<?php\n\nclass Box<T extends Animal> {}\n",
                'invalid_template_bound',
                ['start' => ['line' => 2, 'character' => 12], 'end' => ['line' => 2, 'character' => 19]],
            ],
            [
                "<?php\n\n/* café 🚀 */ class Box<T extends Animal> {}\n",
                'invalid_template_bound',
                ['start' => ['line' => 2, 'character' => 26], 'end' => ['line' => 2, 'character' => 33]],
            ],
            [
                "<?php\n\nclass Consumer<in T> {}\n",
                'invalid_template_variance',
                ['start' => ['line' => 2, 'character' => 15], 'end' => ['line' => 2, 'character' => 17]],
            ],
            [
                "<?php\n\ntype Alias<covariant T> = list<T>;\n",
                'invalid_template_variance',
                ['start' => ['line' => 2, 'character' => 11], 'end' => ['line' => 2, 'character' => 20]],
            ],
            [
                "<?php\n\nfunction bad(string? \$x): void {}\n",
                'postfix_nullable_type',
                ['start' => ['line' => 2, 'character' => 19], 'end' => ['line' => 2, 'character' => 20]],
            ],
            [
                "<?php\n\nfunction badBox(Box<User?> \$b): void {}\n",
                'postfix_nullable_type',
                ['start' => ['line' => 2, 'character' => 24], 'end' => ['line' => 2, 'character' => 25]],
            ],
        ];

        foreach ($cases as [$source, $expectedCode, $expectedRange]) {
            $res = Lang::transpileWithMap($source, 'src/HintLsp.tphp', tolerant: true, lspMode: true);
            $merged = DiagnosticFilter::merge(
                $res->diagnostics,
                $source,
                $res->sourceMap,
                [[
                    'range' => ['start' => ['line' => 2, 'character' => 0], 'end' => ['line' => 2, 'character' => 5]],
                    'severity' => 1,
                    'code' => 'syntax_error',
                    'message' => 'Cascading PHP syntax error should be suppressed',
                ]],
            );

            expect($merged)->toHaveCount(1)
                ->and($merged[0]['severity'])->toBe(1)
                ->and($merged[0]['source'])->toBe('tphp')
                ->and($merged[0]['code'])->toBe($expectedCode)
                ->and($merged[0]['range'])->toBe($expectedRange)
            ;
        }

        $tmpDir = sys_get_temp_dir() . '/tphp-hint-lsp-' . bin2hex(random_bytes(4));
        $shadowDir = sys_get_temp_dir() . '/tphp-hint-lsp-shadow-' . bin2hex(random_bytes(4));
        mkdir($tmpDir . '/src', 0777, true);
        $realDir = str_replace('\\', '/', (string) realpath($tmpDir));

        try {
            $file = $realDir . '/src/Box.tphp';
            $src = "<?php\n\nclass Box<T extends Animal> {}\n";
            file_put_contents($file, $src);

            /** @var list<array<string, mixed>> $clientInbox */
            $clientInbox = [];
            $proxy = new ProxyServer(
                sendToClient: static function (array $msg) use (&$clientInbox): void {
                    $clientInbox[] = $msg;
                },
                sendToUpstream: static function (array $msg): void {
                },
                workspace: new ShadowWorkspace($realDir, $shadowDir),
            );

            $uri = UriMapper::pathToUri($file);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($realDir)],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $src],
                ],
            ]);

            $published = end($clientInbox);
            expect($published['method'])->toBe('textDocument/publishDiagnostics')
                ->and($published['params']['diagnostics'])->toHaveCount(1)
                ->and($published['params']['diagnostics'][0]['code'])->toBe('invalid_template_bound')
                ->and($published['params']['diagnostics'][0]['range'])->toBe([
                    'start' => ['line' => 2, 'character' => 12],
                    'end' => ['line' => 2, 'character' => 19],
                ])
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($realDir);
        }
    });

    test('6. guides Scala-style `+T` / `-T` variance to `covariant` / `contravariant` without breaking negative ranges or comparisons', function () {
        foreach (
            [
                ["<?php\nclass Producer<+T> {}\n", 'Invalid variance syntax `+` in `<...>`; use `covariant`'],
                ["<?php\nclass Consumer<-T> {}\n", 'Invalid variance syntax `-` in `<...>`; use `contravariant`'],
                ["<?php\nclass Producer<+T of Animal> {}\n", 'use `covariant`'],
                ["<?php\nclass Pair<T, -U> {}\n", 'use `contravariant`'],
                ["<?php\ninterface Repo<+ T> {}\n", 'use `covariant`'],
                ["<?php\nfunction take(Producer<+Animal> \$p): void {}\n", 'use `covariant`'],
                ["<?php\nfunction take(Consumer<-Dog> \$c): void {}\n", 'use `contravariant`'],
                ["<?php\nProducer<+Animal> \$p = new Producer();\n", 'use `covariant`'],
                ["<?php\n\$b = new Box<+Dog>();\n", 'variance modifiers are not allowed here'],
                ["<?php\nfunction f<+T>(T \$x): void {}\n", 'declaration-site variance is not allowed on function/method templates'],
                ["<?php\nfunction f<-T>(T \$x): void {}\n", 'declaration-site variance is not allowed on function/method templates'],
                ["<?php\ntype Alias<+T> = list<T>;\n", 'declaration-site variance is not allowed on generic `type` aliases'],
                ["<?php\ntype Alias<-T> = list<T>;\n", 'declaration-site variance is not allowed on generic `type` aliases'],
            ] as [$badCode, $expectedMsg]
        ) {
            expect(static fn () => Transpiler::transpile($badCode, 'src/SignVariance.tphp'))
                ->toThrow(TranspileError::class, $expectedMsg)
            ;
        }

        $valid = <<<'TPHP'
<?php

function validSigns(int<-10, -1> $n, float<-0.5, 1.5> $f, int $a, int $b): bool
{
    $cmp = $a < -FOO && $b > 0;
    foo($a < -BAR, $b);

    return $cmp;
}
TPHP;

        $php = Transpiler::transpile($valid, 'src/ValidSigns.tphp');
        expect(substr_count($php, "\n"))->toBe(substr_count($valid, "\n"))
            ->and($php)->toContain('@param int<-10, -1> $n')
            ->and($php)->toContain('@param float<-0.5, 1.5> $f')
            ->and($php)->toContain('$cmp = $a < -FOO && $b > 0;')
            ->and($php)->toContain('foo($a < -BAR, $b);')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $lspCases = [
            [
                "<?php\n\nclass Producer<+T> {}\n",
                ['start' => ['line' => 2, 'character' => 15], 'end' => ['line' => 2, 'character' => 16]],
            ],
            [
                "<?php\n\nclass Consumer<-T> {}\n",
                ['start' => ['line' => 2, 'character' => 15], 'end' => ['line' => 2, 'character' => 16]],
            ],
            [
                "<?php\n\nfunction take(Producer<+Animal> \$p): void {}\n",
                ['start' => ['line' => 2, 'character' => 23], 'end' => ['line' => 2, 'character' => 24]],
            ],
        ];

        foreach ($lspCases as [$source, $expectedRange]) {
            $res = Lang::transpileWithMap($source, 'src/SignVarianceLsp.tphp', tolerant: true, lspMode: true);
            $diags = DiagnosticFilter::fromTranspileErrors($res->diagnostics, $source);

            expect($diags)->toHaveCount(1)
                ->and($diags[0]['severity'])->toBe(1)
                ->and($diags[0]['code'])->toBe('invalid_template_variance')
                ->and($diags[0]['range'])->toBe($expectedRange)
            ;
        }
    });
});
