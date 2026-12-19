<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

function mediumParseType(string $typeSource, bool $isProperty = false): TypeExpression
{
    $stream = TokenStream::fromSource('<?php ' . $typeSource, 'medium.tphp');
    $stream->advance();

    $expr = TypeParser::parse($stream, [], [], $isProperty);
    expect($expr)->not()->toBeNull();

    /** @var TypeExpression $expr */
    return $expr;
}

describe('Transpiler Medium-Impact Edge Cases (TDD)', function () {
    test('6. parses global wildcard constants in int-mask-of<MY_FLAG_*> without breaking spaced multiplication', function () {
        $tphp = <<<'TPHP'
<?php

function checkMask(int-mask-of<MY_FLAG_*> $mask, int $n): int
{
    return MY_CONST * $n;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/GlobalMask.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param int-mask-of<MY_FLAG_*> $mask */ function checkMask(int $mask, int $n): int')
            ->and($php)->toContain('return MY_CONST * $n;')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('7. parses array shapes with negative int keys, digit-hyphenated keys, and spaced or non-angle unsealed rest types', function () {
        $negKeys = mediumParseType('array{-1: string, 0: int, -2?: bool}');
        $digitKeys = mediumParseType('array{sha-256: non-empty-string, http-2?: bool, x-v1-beta-2: int}');
        $spacedRest = mediumParseType('array{id: int, ... <string, positive-int>}');
        $bracketRest = mediumParseType('array{id: int, ...string[]}');
        $arrayRest = mediumParseType('array{id: int, ...array<string, positive-int>}');
        $listRest = mediumParseType('array{id: int, ...list<positive-int>}');
        $bareRest = mediumParseType('array{id: int, ...}');

        expect($negKeys->phpDocType)->toBe('array{-1: string, 0: int, -2?: bool}')
            ->and($negKeys->nativePhpType)->toBe('array')
            ->and($digitKeys->phpDocType)->toBe('array{sha-256: non-empty-string, http-2?: bool, x-v1-beta-2: int}')
            ->and($digitKeys->nativePhpType)->toBe('array')
            ->and($spacedRest->phpDocType)->toBe('array{id: int, ...<string, positive-int>}')
            ->and($spacedRest->nativePhpType)->toBe('array')
            ->and($bracketRest->phpDocType)->toBe('array{id: int, ...<string>}')
            ->and($bracketRest->nativePhpType)->toBe('array')
            ->and($arrayRest->phpDocType)->toBe('array{id: int, ...<string, positive-int>}')
            ->and($arrayRest->nativePhpType)->toBe('array')
            ->and($listRest->phpDocType)->toBe('array{id: int, ...<positive-int>}')
            ->and($listRest->nativePhpType)->toBe('array')
            ->and($bareRest->phpDocType)->toBe('array{id: int, ...}')
            ->and($bareRest->nativePhpType)->toBe('array')
        ;
    });

    test('8. isolates generic arrow template scope at ternary colon while keeping inner ternaries inside arrow bodies', function () {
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

    test('9. lowers PHPStan Closure/callable intersection return types without intersecting the outer Closure', function () {
        $closureInter = mediumParseType('Closure(int): Countable&ArrayAccess');
        $callableInter = mediumParseType('callable(int): Countable&ArrayAccess');
        $callablePropInter = mediumParseType('callable(int): Countable&ArrayAccess', isProperty: true);
        $closureUnion = mediumParseType('Closure(int): string|null');

        expect($closureInter->phpDocType)->toBe('Closure(int): (Countable&ArrayAccess)')
            ->and($closureInter->nativePhpType)->toBe('\Closure')
            ->and($callableInter->phpDocType)->toBe('callable(int): (Countable&ArrayAccess)')
            ->and($callableInter->nativePhpType)->toBe('callable')
            ->and($callablePropInter->phpDocType)->toBe('callable(int): (Countable&ArrayAccess)')
            ->and($callablePropInter->nativePhpType)->toBe('mixed')
            ->and($closureUnion->phpDocType)->toBe('Closure(int): string|null')
            ->and($closureUnion->nativePhpType)->toBe('\Closure|null')
        ;
    });

    test('10. deduplicates reordered DNF intersection clusters in native unions while keeping namespaced DateTime|\DateTime distinct', function () {
        $reorderedDnf = mediumParseType('(Countable&Box<int>)|(Box<string>&Countable)');
        $nullableReorderedDnf = mediumParseType('(Countable&Box<int>)|(Box<string>&Countable)|null');
        $namespacedPair = mediumParseType('DateTime|\DateTime');

        expect($reorderedDnf->nativePhpType)->toBe('Countable&Box')
            ->and($nullableReorderedDnf->nativePhpType)->toBe('(Countable&Box)|null')
            ->and($namespacedPair->nativePhpType)->toBe('DateTime|\DateTime')
        ;
    });
});
