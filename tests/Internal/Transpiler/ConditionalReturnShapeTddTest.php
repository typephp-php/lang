<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;
use TypePHP\Lang\Lang;

function parseCondReturnType(string $typeSource): TypeExpression
{
    $stream = TokenStream::fromSource('<?php ' . $typeSource, 'cond_shape.tphp');
    $stream->advance();

    $expr = TypeParser::parse($stream, [], [], isProperty: false, isReturn: true);
    expect($expr)->not()->toBeNull();

    /** @var TypeExpression $expr */
    return $expr;
}

describe('TDD: Conditional Return Shapes & Empty Shapes', function () {
    test('1. parses conditional return types with shapes, empty shapes, callable return shapes, and $this/static lowering', function () {
        $arrShape = parseCondReturnType('($one is true ? array{id: int} : null)');
        $listShape = parseCondReturnType('($one is true ? list{int, string} : null)');
        $nonEmptyArr = parseCondReturnType('($one is true ? non-empty-array{id: positive-int} : null)');
        $objShape = parseCondReturnType('($one is true ? object{id: int} : null)');
        $classShape = parseCondReturnType('($one is true ? stdClass{id: int} : null)');
        $emptyArr = parseCondReturnType('($one is true ? array{} : null)');
        $emptyBoth = parseCondReturnType('($one is true ? list{} : object{})');
        $arrowEmpty = parseCondReturnType('($one is true ? (int) => array{} : null)');
        $closureEmpty = parseCondReturnType('($one is true ? Closure(int): array{} : null)');
        $nestedCond = parseCondReturnType('($a is true ? ($b is true ? array{id: int} : list{}) : object{ok: bool})');
        $thisCond = parseCondReturnType('($ok is true ? $this : array{})');
        $coalesce = parseCondReturnType('($one is true??string:?int)');

        expect($arrShape->phpDocType)->toBe('($one is true ? array{id: int} : null)')
            ->and($arrShape->nativePhpType)->toBe('array|null')
            ->and($listShape->phpDocType)->toBe('($one is true ? list{int, string} : null)')
            ->and($listShape->nativePhpType)->toBe('array|null')
            ->and($nonEmptyArr->phpDocType)->toBe('($one is true ? non-empty-array{id: positive-int} : null)')
            ->and($nonEmptyArr->nativePhpType)->toBe('array|null')
            ->and($objShape->phpDocType)->toBe('($one is true ? object{id: int} : null)')
            ->and($objShape->nativePhpType)->toBe('object|null')
            ->and($classShape->phpDocType)->toBe('($one is true ? stdClass{id: int} : null)')
            ->and($classShape->nativePhpType)->toBe('stdClass|null')
            ->and($emptyArr->phpDocType)->toBe('($one is true ? array{} : null)')
            ->and($emptyArr->nativePhpType)->toBe('array|null')
            ->and($emptyBoth->phpDocType)->toBe('($one is true ? list{} : object{})')
            ->and($emptyBoth->nativePhpType)->toBe('array|object')
            ->and($arrowEmpty->phpDocType)->toBe('($one is true ? \Closure(int): array{} : null)')
            ->and($arrowEmpty->nativePhpType)->toBe('\Closure|null')
            ->and($closureEmpty->phpDocType)->toBe('($one is true ? Closure(int): array{} : null)')
            ->and($closureEmpty->nativePhpType)->toBe('\Closure|null')
            ->and($nestedCond->phpDocType)->toBe('($a is true ? ($b is true ? array{id: int} : list{}) : object{ok: bool})')
            ->and($nestedCond->nativePhpType)->toBe('array|object')
            ->and($thisCond->phpDocType)->toBe('($ok is true ? $this : array{})')
            ->and($thisCond->nativePhpType)->toBe('static|array')
            ->and($coalesce->phpDocType)->toBe('($one is true ? ?string : ?int)')
            ->and($coalesce->nativePhpType)->toBe('null|string|int')
        ;
    });

    test('2. transpiles conditional return shapes and mutates conditionals cleanly with exact 1:1 lines and valid PHP AST', function () {
        $tphp = <<<'TPHP'
<?php

function find(bool $one): ($one is true ? array{id: positive-int} : null)
{
    return $one ? ['id' => 1] : null;
}

function findEmpty(bool $one): ($one is true ? array{} : null)
{
    return $one ? [] : null;
}

function findParenEmpty(): (array{})
{
    return [];
}

class Session<TState>
{
    public function transition(bool $ok): void mutates ($ok is true ? array{state: 'ready'} : array{}) {}
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/CondReturn.tphp');
        $lsp = Lang::transpileWithMap($tphp, 'src/CondReturn.tphp', tolerant: true, lspMode: true);

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($lsp->hasErrors())->toBeFalse()
            ->and($php)->toContain('/** @return ($one is true ? array{id: positive-int} : null) */ function find(bool $one): array|null')
            ->and($php)->toContain('/** @return ($one is true ? array{} : null) */ function findEmpty(bool $one): array|null')
            ->and($php)->toContain('/** @return (array{}) */ function findParenEmpty(): array')
            ->and($php)->toContain('/** @phpstan-self-out ($ok is true ? array{state: \'ready\'} : array{}) */ public function transition(bool $ok): void {}')
        ;
    });

    test('3. preserves empty and non-empty closure/function bodies inside ternary expressions and bare return types', function () {
        $tphp = <<<'TPHP'
<?php

function choose(bool $a): mixed
{
    $emptyInTernary = $a ? function (): array {} : null;
    $nonEmptyInTernary = $a ? function (): array { return ['id' => 1]; } : null;

    return $emptyInTernary ?? $nonEmptyInTernary;
}

function bareEmptyBody(): array {}

function arrowEmptyBody(): (int) => array {}

function closureEmptyBody(): Closure(int): array {}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/TernaryClosureGuard.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('$emptyInTernary = $a ? function (): array {} : null;')
            ->and($php)->toContain("\$nonEmptyInTernary = \$a ? function (): array { return ['id' => 1]; } : null;")
            ->and($php)->toContain('function bareEmptyBody(): array {}')
            ->and($php)->toContain('/** @return \Closure(int): array */ function arrowEmptyBody(): \Closure {}')
            ->and($php)->toContain('/** @return Closure(int): array */ function closureEmptyBody(): \Closure {}')
        ;
    });

    test('4. Formatter formats conditional return shapes, nullables, and nested callables idempotently', function () {
        $dirty = <<<'TPHP'
<?php

function find(bool $one):($one is true?array{id:int}:null){
return $one?['id'=>1]:null;
}

function findNullable(bool $one):($one is true??string:?int){
return $one?'ok':1;
}

function findNullableTarget($x):($x is ?Foo?array{}:Closure(int):array{}){
return null;
}

function findTruthyCallable($x):($x is ?Foo?Closure(int):array{}:null){
return null;
}
TPHP;

        $formatted = Formatter::format($dirty, 'src/CondFmt.tphp');

        expect($formatted)->not()->toBe($dirty)
            ->and($formatted)->toContain('function find(bool $one): ($one is true ? array{id: int} : null)')
            ->and($formatted)->toContain('function findNullable(bool $one): ($one is true ? ?string : ?int)')
            ->and($formatted)->toContain('function findNullableTarget($x): ($x is ?Foo ? array{} : Closure(int): array{})')
            ->and($formatted)->toContain('function findTruthyCallable($x): ($x is ?Foo ? Closure(int): array{} : null)')
            ->and(Formatter::format($formatted, 'src/CondFmt.tphp'))->toBe($formatted)
        ;
    });
});
