<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;

describe('CompletionEnricher', function () {
    test('CompletionEnricher virtually closes unclosed generics and detects type positions', function () {
        $src1 = "<?php\n\n\$b = new Box<Do\n";
        $prep1 = CompletionEnricher::prepareForCompletion($src1, 2, 15);
        expect($prep1['source'])->toBe("<?php\n\n\$b = new Box<Do>\n")
            ->and($prep1['insertedLength'])->toBe(1)
            ->and($prep1['inTypePosition'])->toBeTrue()
        ;

        $src2 = "<?php\n\n\$b = new Box<();\n";
        $prep2 = CompletionEnricher::prepareForCompletion($src2, 2, 13);
        expect($prep2['source'])->toBe("<?php\n\n\$b = new Box<mixed>();\n")
            ->and($prep2['insertedLength'])->toBe(6)
            ->and($prep2['inTypePosition'])->toBeTrue()
        ;

        $src3 = "<?php\n\n\$b = new Box<Do>();\n";
        $prep3 = CompletionEnricher::prepareForCompletion($src3, 2, 15);
        expect($prep3['source'])->toBe($src3)
            ->and($prep3['insertedLength'])->toBe(0)
            ->and($prep3['inTypePosition'])->toBeTrue()
        ;

        $posItems = CompletionEnricher::builtinTypeCompletionItems('pos');
        $labels = array_column($posItems, 'label');
        expect($labels)->toContain('positive-int')
            ->and($labels)->toContain('positive-float')
            ->and($labels)->not()->toContain('class-string')
        ;
    });

    test('CompletionEnricher detects parameter, union, intersection, shape, multi-line generic, and statement-start type alias contexts without value-expression false positives', function () {
        $paramSrc = "<?php\nclass Svc { public function build(UserI";
        $prepParam = CompletionEnricher::prepareForCompletion($paramSrc, 1, 39);
        expect($prepParam['inTypePosition'])->toBeTrue();

        $secondParamSrc = "<?php\nfunction run(int \$a, UserI";
        $prepSecond = CompletionEnricher::prepareForCompletion($secondParamSrc, 1, 26);
        expect($prepSecond['inTypePosition'])->toBeTrue();

        $defaultExprSrc = "<?php\nfunction run(int \$a = UserI";
        $prepDefault = CompletionEnricher::prepareForCompletion($defaultExprSrc, 1, 26);
        expect($prepDefault['inTypePosition'])->toBeFalse();

        $unionRet = "<?php\nfunction run(): int|UserI";
        expect(CompletionEnricher::prepareForCompletion($unionRet, 1, 25)['inTypePosition'])->toBeTrue();

        $intersectProp = "<?php\nclass C { public Countable&UserI";
        expect(CompletionEnricher::prepareForCompletion($intersectProp, 1, 32)['inTypePosition'])->toBeTrue();

        $shapeSrc = "<?php\nclass C { public array{id: UserI";
        expect(CompletionEnricher::prepareForCompletion($shapeSrc, 1, 32)['inTypePosition'])->toBeTrue();

        $bitwiseSrc = "<?php\nfunction run(): void { \$m = FLAG_A | FLAG_B";
        expect(CompletionEnricher::prepareForCompletion($bitwiseSrc, 1, 44)['inTypePosition'])->toBeFalse();

        $multiLineGeneric = "<?php\n\$b = new Box<\n    UserI\n";
        $prepMulti = CompletionEnricher::prepareForCompletion($multiLineGeneric, 2, 9);
        expect($prepMulti['inTypePosition'])->toBeTrue()
            ->and($prepMulti['insertedLength'])->toBe(1)
            ->and($prepMulti['source'])->toBe("<?php\n\$b = new Box<\n    UserI>\n")
        ;

        $stmtSrc = "<?php\nfunction run(): void {\n    UserI";
        $prepStmt = CompletionEnricher::prepareForCompletion($stmtSrc, 2, 9);
        expect($prepStmt['inTypePosition'])->toBeFalse()
            ->and($prepStmt['includeLocalSymbols'])->toBeTrue()
        ;
    });

    test('CompletionEnricher scopes templates and type aliases strictly while resolving forward-declared class aliases', function () {
        $src = <<<'TPHP'
<?php

class ClosedFirst<TClosed>
{
    type SecretId = positive-int;
}

function closedHelper<TFunc>(): void {}

class OrderService<TState>
{
    type OrderId = positive-int;
    import type RemoteRow from VendorRepo;

    public function pay<R>(
        
    ): void {
        type LocalRow = array{ok: bool};
    }

    type ForwardId = positive-int;
}
TPHP;

        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($src, 15, 8);
        $items = CompletionEnricher::localTypeSymbolCompletions($src, $cursorOffset);
        $labels = array_column($items, 'label');

        expect($labels)->toContain('TState')
            ->and($labels)->toContain('R')
            ->and($labels)->toContain('OrderId')
            ->and($labels)->toContain('RemoteRow')
            ->and($labels)->toContain('ForwardId')
            ->and($labels)->not()->toContain('TClosed')
            ->and($labels)->not()->toContain('SecretId')
            ->and($labels)->not()->toContain('TFunc')
        ;
    });

    test('CompletionEnricher suggests file-scoped top-level and forward-declared file aliases across functions and classes without leaking across namespaces', function () {
        $src = <<<'TPHP'
<?php

namespace Alpha {
    type AlphaId = positive-int;
}

namespace Beta {
    import type RemoteId from UserTypes;
    type BetaId = positive-int;

    function run(
        
    ): void {}

    type ForwardBeta = non-empty-string;
}
TPHP;

        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($src, 11, 8);
        $items = CompletionEnricher::localTypeSymbolCompletions($src, $cursorOffset);
        $labels = array_column($items, 'label');

        expect($labels)->toContain('RemoteId')
            ->and($labels)->toContain('BetaId')
            ->and($labels)->toContain('ForwardBeta')
            ->and($labels)->not()->toContain('AlphaId')
        ;
    });

    test('CompletionEnricher suggests contextual .tphp keywords (type, import type, from, as, covariant, contravariant, of, mutates) only in valid positions', function () {
        $fileStart = "<?php\n\nty";
        $fileItems = CompletionEnricher::contextualKeywordCompletions($fileStart, \strlen($fileStart), 'ty');
        expect(array_column($fileItems, 'label'))->toContain('type');

        $classStart = "<?php\nclass Box {\n    imp";
        $classItems = CompletionEnricher::contextualKeywordCompletions($classStart, \strlen($classStart), 'imp');
        expect(array_column($classItems, 'label'))->toContain('import type');

        $afterImport = "<?php\nclass Box {\n    import t";
        $afterImportItems = CompletionEnricher::contextualKeywordCompletions($afterImport, \strlen($afterImport), 't');
        expect(array_column($afterImportItems, 'label'))->toContain('type');

        $importFrom = "<?php\nclass Box {\n    import type UserId f";
        $importFromItems = CompletionEnricher::contextualKeywordCompletions($importFrom, \strlen($importFrom), 'f');
        expect(array_column($importFromItems, 'label'))->toContain('from');

        $importAs = "<?php\nclass Box {\n    import type { UserId a";
        $importAsItems = CompletionEnricher::contextualKeywordCompletions($importAs, \strlen($importAs), 'a');
        expect(array_column($importAsItems, 'label'))->toContain('as');

        $inHook = "<?php\nclass Box { public int \$x { get {\n    ty";
        expect(CompletionEnricher::contextualKeywordCompletions($inHook, \strlen($inHook), 'ty'))->toBe([]);

        $inExpr = "<?php\nfunction f(): void { \$x = ty";
        expect(CompletionEnricher::contextualKeywordCompletions($inExpr, \strlen($inExpr), 'ty'))->toBe([]);

        $classTplStart = "<?php\nclass Box<co";
        $classTplLabels = array_column(CompletionEnricher::contextualKeywordCompletions($classTplStart, \strlen($classTplStart), 'co'), 'label');
        expect($classTplLabels)->toContain('covariant')
            ->and($classTplLabels)->toContain('contravariant')
        ;

        $fnTplStart = "<?php\nfunction foo<co";
        $fnTplLabels = array_column(CompletionEnricher::contextualKeywordCompletions($fnTplStart, \strlen($fnTplStart), 'co'), 'label');
        expect($fnTplLabels)->not()->toContain('covariant')
            ->and($fnTplLabels)->not()->toContain('contravariant')
        ;

        $fnTplBound = "<?php\nfunction foo<T o";
        expect(array_column(CompletionEnricher::contextualKeywordCompletions($fnTplBound, \strlen($fnTplBound), 'o'), 'label'))
            ->toContain('of')
        ;

        $methodMut = "<?php\nclass S { public function logout() mut";
        expect(array_column(CompletionEnricher::contextualKeywordCompletions($methodMut, \strlen($methodMut), 'mut'), 'label'))
            ->toContain('mutates')
        ;

        $staticMut = "<?php\nclass S { public static function boot() mut";
        expect(CompletionEnricher::contextualKeywordCompletions($staticMut, \strlen($staticMut), 'mut'))->toBe([]);

        $fnMut = "<?php\nfunction standalone() mut";
        expect(CompletionEnricher::contextualKeywordCompletions($fnMut, \strlen($fnMut), 'mut'))->toBe([]);
    });

    test('CompletionEnricher suggests auto-capturable outer variables inside multi-line fn () { ... } closures without leaking into long function closures', function () {
        $src = <<<'TPHP'
<?php

$name = 'John Doe';
$age = 20;

$func = fn () {
    echo $n
};
TPHP;

        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($src, 6, 11);
        $items = CompletionEnricher::shortClosureOuterVariableCompletions($src, $cursorOffset, 6, 11);

        expect($items)->toHaveCount(1)
            ->and($items[0]['label'])->toBe('$name')
            ->and($items[0]['kind'])->toBe(6)
            ->and($items[0]['textEdit'])->toBe([
                'range' => [
                    'start' => ['line' => 6, 'character' => 9],
                    'end' => ['line' => 6, 'character' => 11],
                ],
                'newText' => '$name',
            ])
        ;

        $dollarOnly = str_replace('echo $n', 'echo $', $src);
        $allItems = CompletionEnricher::shortClosureOuterVariableCompletions(
            $dollarOnly,
            CompletionEnricher::utf16PositionToByteOffset($dollarOnly, 6, 10),
            6,
            10,
        );
        expect(array_column($allItems, 'label'))->toBe(['$name', '$age']);

        $nestedLong = "<?php\n\$name = 'Ada';\n\$f = fn () {\n    \$g = function () {\n        echo \$n\n    };\n};\n";
        expect(CompletionEnricher::shortClosureOuterVariableCompletions(
            $nestedLong,
            CompletionEnricher::utf16PositionToByteOffset($nestedLong, 4, 15),
            4,
            15,
        ))->toBe([]);

        $nestedShort = "<?php\nfunction outer(string \$prefix): Closure {\n    return fn (string \$mid) {\n        \$local = '!';\n        return fn () {\n            echo \$\n        };\n    };\n}\n";
        $nestedItems = CompletionEnricher::shortClosureOuterVariableCompletions(
            $nestedShort,
            CompletionEnricher::utf16PositionToByteOffset($nestedShort, 5, 18),
            5,
            18,
        );
        expect(array_column($nestedItems, 'label'))->toBe(['$prefix', '$mid', '$local']);
    });
});
