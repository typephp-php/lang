<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

describe('TypeParser & NativeTypeLowerer', function () {
    test('keeps plain native PHP types non-rich so no redundant docblocks are emitted', function () {
        $int = parseType('int');
        $nullableUser = parseType('?App\\Models\\User');
        $union = parseType('int|string|null');

        expect($int->phpDocType)->toBe('int')
            ->and($int->nativePhpType)->toBe('int')
            ->and($int->isRich)->toBeFalse()
            ->and($nullableUser->phpDocType)->toBe('?App\\Models\\User')
            ->and($nullableUser->nativePhpType)->toBe('?App\\Models\\User')
            ->and($nullableUser->isRich)->toBeFalse()
            ->and($union->phpDocType)->toBe('int|string|null')
            ->and($union->nativePhpType)->toBe('int|string|null')
            ->and($union->isRich)->toBeFalse()
        ;
    });

    test('parses hyphenated scalar refinements and lowers them to native PHP types', function () {
        $posInt = parseType('positive-int');
        $nonEmpty = parseType('non-empty-string');
        $nonEmptyList = parseType('non-empty-list<positive-int>');
        $classStr = parseType('class-string<Animal>');
        $arrayKey = parseType('array-key');
        $resource = parseType('open-resource');

        expect($posInt->phpDocType)->toBe('positive-int')->and($posInt->nativePhpType)->toBe('int')->and($posInt->isRich)->toBeTrue()
            ->and($nonEmpty->phpDocType)->toBe('non-empty-string')->and($nonEmpty->nativePhpType)->toBe('string')->and($nonEmpty->isRich)->toBeTrue()
            ->and($nonEmptyList->phpDocType)->toBe('non-empty-list<positive-int>')->and($nonEmptyList->nativePhpType)->toBe('array')
            ->and($classStr->phpDocType)->toBe('class-string<Animal>')->and($classStr->nativePhpType)->toBe('string')
            ->and($arrayKey->phpDocType)->toBe('array-key')->and($arrayKey->nativePhpType)->toBe('int|string')
            ->and($resource->phpDocType)->toBe('open-resource')->and($resource->nativePhpType)->toBe('mixed')
        ;
    });

    test('parses nested generics splitting T_SR (>>) cleanly across multiple depths and sibling arguments', function () {
        $nested3 = parseType('Box<List<Map<string, positive-int>>>');
        $nested4 = parseType('Box<List<Map<string, Set<positive-int>>>>');
        $siblings = parseType('Pair<Box<List<int>>, Map<string, Box<Dog>>>');
        $range = parseType('int<-10, max>');
        $floatRange = parseType('float<-0.5, 1.5>');
        $dependent = parseType('array<K of array-key, list<K>>');
        $variance = parseType('Producer<covariant Animal>');
        $wildcard = parseType('Dictionary<string, *>');

        expect($nested3->phpDocType)->toBe('Box<List<Map<string, positive-int>>>')
            ->and($nested3->nativePhpType)->toBe('Box')
            ->and($nested4->phpDocType)->toBe('Box<List<Map<string, Set<positive-int>>>>')
            ->and($nested4->nativePhpType)->toBe('Box')
            ->and($siblings->phpDocType)->toBe('Pair<Box<List<int>>, Map<string, Box<Dog>>>')
            ->and($siblings->nativePhpType)->toBe('Pair')
            ->and($range->phpDocType)->toBe('int<-10, max>')
            ->and($range->nativePhpType)->toBe('int')
            ->and($floatRange->phpDocType)->toBe('float<-0.5, 1.5>')
            ->and($floatRange->nativePhpType)->toBe('float')
            ->and($dependent->phpDocType)->toBe('array<K of array-key, list<K>>')
            ->and($dependent->nativePhpType)->toBe('array')
            ->and($variance->phpDocType)->toBe('Producer<covariant Animal>')
            ->and($variance->nativePhpType)->toBe('Producer')
            ->and($wildcard->phpDocType)->toBe('Dictionary<string, *>')
            ->and($wildcard->nativePhpType)->toBe('Dictionary')
        ;
    });

    test('parses array shapes, nested shapes, quoted/constant/keyword keys, unsealed shapes, tuples, and class shapes', function () {
        $shape = parseType('array{id: positive-int, name?: non-empty-string, class: string, list: int[], ...<string, mixed>}');
        $nestedShape = parseType("array{'content-type': non-empty-string, 0: int, 1?: string, Status::KEY: bool, meta: object{created: int, active?: bool}, handler: (int) => bool}");
        $classShape = parseType('stdClass{id: positive-int}');
        $tuple = parseType('list{int, non-empty-string}');

        expect($shape->phpDocType)->toBe('array{id: positive-int, name?: non-empty-string, class: string, list: int[], ...<string, mixed>}')
            ->and($shape->nativePhpType)->toBe('array')
            ->and($nestedShape->phpDocType)->toBe("array{'content-type': non-empty-string, 0: int, 1?: string, Status::KEY: bool, meta: object{created: int, active?: bool}, handler: \Closure(int): bool}")
            ->and($nestedShape->nativePhpType)->toBe('array')
            ->and($classShape->phpDocType)->toBe('stdClass{id: positive-int}')
            ->and($classShape->nativePhpType)->toBe('stdClass')
            ->and($tuple->phpDocType)->toBe('list{int, non-empty-string}')
            ->and($tuple->nativePhpType)->toBe('array')
        ;

        $stream = TokenStream::fromSource('<?php array { return []; }');
        $stream->advance();
        $ret = TypeParser::parse($stream);
        expect($ret?->phpDocType)->toBe('array')
            ->and($ret?->isRich)->toBeFalse()
            ->and($stream->peekSignificant()?->text)->toBe('{')
        ;
    });

    test('parses arrow callables (T) => R, cast-token callables, variadic/by-ref/optional callable params, and Closure/callable signatures', function () {
        $arrow = parseType('(positive-int, non-empty-string) => bool');
        $nestedArrow = parseType('(int) => (string) => (bool) => positive-int');
        $spacedCastArrow = parseType('( int ) => ( array ) => void');
        $variadicRefCallable = parseType('Closure(int $a, string &$b, bool ...$rest): void');
        $optionalCallable = parseType('callable(int=, string=): ?positive-int');
        $callableParam = parseType('callable(int): void');
        $callableProp = parseType('callable(int): void', isProperty: true);
        $arrayOfArrows = parseType('((int) => string)[]');

        expect($arrow->phpDocType)->toBe('\Closure(positive-int, non-empty-string): bool')
            ->and($arrow->nativePhpType)->toBe('\Closure')
            ->and($nestedArrow->phpDocType)->toBe('\Closure(int): (\Closure(string): (\Closure(bool): positive-int))')
            ->and($nestedArrow->nativePhpType)->toBe('\Closure')
            ->and($spacedCastArrow->phpDocType)->toBe('\Closure(int): (\Closure(array): void)')
            ->and($spacedCastArrow->nativePhpType)->toBe('\Closure')
            ->and($variadicRefCallable->phpDocType)->toBe('Closure(int $a, string &$b, bool ...$rest): void')
            ->and($variadicRefCallable->nativePhpType)->toBe('\Closure')
            ->and($optionalCallable->phpDocType)->toBe('callable(int=, string=): ?positive-int')
            ->and($optionalCallable->nativePhpType)->toBe('callable')
            ->and($callableParam->phpDocType)->toBe('callable(int): void')
            ->and($callableParam->nativePhpType)->toBe('callable')
            ->and($callableProp->nativePhpType)->toBe('mixed')
            ->and($arrayOfArrows->phpDocType)->toBe('(\Closure(int): string)[]')
            ->and($arrayOfArrows->nativePhpType)->toBe('array')
        ;
    });

    test('deduplicates literal unions, collapses mixed/bool/iterable, and preserves PHP 8.2 DNF and custom class intersections', function () {
        $strLiterals = parseType("'paid'|'pending'|'failed'");
        $intLiterals = parseType('-1|0|1|2');
        $boolLiterals = parseType('true|false');
        $iterableArray = parseType('iterable<int>|list<int>|Traversable<int>');
        $dnf = parseType('(Countable&ArrayAccess)|null');
        $dnfTwoClusters = parseType('(Countable&ArrayAccess)|(Iterator&Stringable)');
        $classShapeIntersection = parseType('stdClass&object{id: positive-int}');
        $scalarIntersection = parseType('int&positive-int');
        $nullableTemplate = parseType('?T', templates: ['T' => true]);
        $localAlias = parseType('UserId', aliasNativeTypes: ['UserId' => 'int']);
        $importedAlias = parseType('RemoteRow', aliasNativeTypes: ['RemoteRow' => 'mixed']);

        expect($strLiterals->nativePhpType)->toBe('string')
            ->and($intLiterals->nativePhpType)->toBe('int')
            ->and($boolLiterals->nativePhpType)->toBe('bool')
            ->and($iterableArray->nativePhpType)->toBe('iterable')
            ->and($dnf->nativePhpType)->toBe('(Countable&ArrayAccess)|null')
            ->and($dnfTwoClusters->nativePhpType)->toBe('(Countable&ArrayAccess)|(Iterator&Stringable)')
            ->and($classShapeIntersection->nativePhpType)->toBe('stdClass')
            ->and($scalarIntersection->nativePhpType)->toBe('mixed')
            ->and($nullableTemplate->nativePhpType)->toBe('mixed')
            ->and($nullableTemplate->isRich)->toBeTrue()
            ->and($localAlias->nativePhpType)->toBe('int')
            ->and($localAlias->isRich)->toBeTrue()
            ->and($importedAlias->nativePhpType)->toBe('mixed')
            ->and($importedAlias->isRich)->toBeTrue()
        ;
    });

    test('stops cleanly before parameter names, by-ref &, variadic ..., and &...$var', function () {
        foreach (
            [
                ['positive-int &$id', 'positive-int', '&'],
                ['list<string> ...$tags', 'list<string>', '...'],
                ['non-empty-string &...$refs', 'non-empty-string', '&'],
                ['Box<int> $box = null', 'Box<int>', '$box'],
            ] as [$src, $expectedDoc, $expectedNext]
        ) {
            $stream = TokenStream::fromSource('<?php ' . $src);
            $stream->advance();
            $type = TypeParser::parse($stream);
            $stream->skipTrivia();

            expect($type?->phpDocType)->toBe($expectedDoc)
                ->and($stream->currentText())->toBe($expectedNext)
            ;
        }
    });

    test('parses postfix [] arrays, chained offset access types, class constants/wildcards, $this, and negated conditionals', function () {
        $arr = parseType('positive-int[][]');
        $castArr = parseType('(int)[]');
        $offset = parseType("UserRow['roles'][0][]");
        $wildcardConst = parseType('Flags::MODE_*');
        $classConst = parseType('Dog::class');
        $thisRet = parseType('$this', isReturn: true);
        $thisParam = parseType('$this', isReturn: false);
        $cond = parseType('($ok is true ? positive-int : null)', isReturn: true);
        $negCond = parseType('(T is not null ? non-empty-string : int)', templates: ['T' => true]);

        expect($arr->phpDocType)->toBe('positive-int[][]')->and($arr->nativePhpType)->toBe('array')
            ->and($castArr->phpDocType)->toBe('(int)[]')->and($castArr->nativePhpType)->toBe('array')
            ->and($offset->phpDocType)->toBe("UserRow['roles'][0][]")->and($offset->nativePhpType)->toBe('array')
            ->and($wildcardConst->phpDocType)->toBe('Flags::MODE_*')->and($wildcardConst->nativePhpType)->toBe('mixed')
            ->and($classConst->phpDocType)->toBe('Dog::class')->and($classConst->nativePhpType)->toBe('string')
            ->and($thisRet->phpDocType)->toBe('$this')->and($thisRet->nativePhpType)->toBe('static')
            ->and($thisParam->phpDocType)->toBe('$this')->and($thisParam->nativePhpType)->toBe('self')
            ->and($cond->phpDocType)->toBe('($ok is true ? positive-int : null)')->and($cond->nativePhpType)->toBe('int|null')
            ->and($negCond->phpDocType)->toBe('(T is not null ? non-empty-string : int)')->and($negCond->nativePhpType)->toBe('string|int')
        ;
    });

    test('throws TranspileError (extends ParseError) with exact line on malformed structural syntax', function () {
        expect(static fn () => parseType('Box<>'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => parseType('Box<   >'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => parseType('Box<int'))
            ->toThrow(ParseError::class, 'Unclosed generic argument list')
        ;

        expect(static fn () => parseType('Box<List<int>'))
            ->toThrow(TranspileError::class, 'Unclosed generic argument list')
        ;

        expect(static fn () => parseType('Box<,int>'))
            ->toThrow(TranspileError::class, 'Expected type argument inside `<...>`')
        ;

        expect(static fn () => parseType('array{id: int'))
            ->toThrow(ParseError::class, 'Unclosed `array{...}` shape')
        ;

        expect(static fn () => parseType('array{id:}'))
            ->toThrow(TranspileError::class, 'Expected value type for shape key `id:`')
        ;

        expect(static fn () => parseType('(int, string => bool'))
            ->toThrow(TranspileError::class, 'Unclosed `(`')
        ;

        expect(static fn () => parseType('(int) =>'))
            ->toThrow(TranspileError::class, 'Expected return type after `=>`')
        ;

        expect(static fn () => parseType('Flags::'))
            ->toThrow(TranspileError::class, 'Expected constant name after `Flags::`')
        ;

        expect(static fn () => parseType('int|'))
            ->toThrow(TranspileError::class, 'Expected type after `|`')
        ;

        expect(static fn () => parseType('Countable&'))
            ->toThrow(TranspileError::class, 'Expected type after `&`')
        ;

        expect(static fn () => parseType('?'))
            ->toThrow(TranspileError::class, 'Expected type after `?`')
        ;

        expect(static fn () => parseType('UserRow['))
            ->toThrow(TranspileError::class, 'Expected offset type or `]` after `[`')
        ;

        expect(static fn () => parseType("UserRow['id'"))
            ->toThrow(TranspileError::class, 'Unclosed `[` in offset access type')
        ;
    });

    test('parses generic Closure/callable signatures and deduplicates \\Closure|Closure unions', function () {
        $genClosure = parseType('Closure<T of Animal>(T): list<T>');
        $genCallableProp = parseType('callable<T>(T): T', isProperty: true);
        $dedupClosure = parseType('((int) => void)|Closure');
        $plainClosure = parseType('Closure|null');

        expect($genClosure->phpDocType)->toBe('Closure<T of Animal>(T): list<T>')
            ->and($genClosure->nativePhpType)->toBe('\Closure')
            ->and($genCallableProp->phpDocType)->toBe('callable<T>(T): T')
            ->and($genCallableProp->nativePhpType)->toBe('mixed')
            ->and($dedupClosure->nativePhpType)->toBe('\Closure')
            ->and($plainClosure->nativePhpType)->toBe('Closure|null')
            ->and($plainClosure->isRich)->toBeFalse()
        ;
    });

    test('rejects unknown hyphenated type keywords with helpful suggestions', function () {
        expect(static fn () => parseType('class-strin<stdClass>'))
            ->toThrow(TranspileError::class, "Unknown type 'class-strin'; did you mean 'class-string'?")
        ;

        expect(static fn () => parseType('positive-innt'))
            ->toThrow(TranspileError::class, "Unknown type 'positive-innt'; did you mean 'positive-int'?")
        ;

        expect(static fn () => parseType('foo-bar'))
            ->toThrow(TranspileError::class, "Unknown type 'foo-bar'")
        ;
    });

    test('strips invalid outer parentheses from unions and standalone intersections while preserving valid PHP 8.2 DNF', function () {
        $parenUnion = parseType('(positive-int|non-empty-string)');
        $nullableParenUnion = parseType('?(positive-int|non-empty-string)');
        $parenUnionNull = parseType('(int|string)|null');
        $standaloneIntersection = parseType('(Countable&ArrayAccess)');
        $nullableIntersection = parseType('?(Countable&ArrayAccess)');
        $nestedDnfUnion = parseType('((Countable&ArrayAccess)|null)|string');
        $validDnf = parseType('(Countable&ArrayAccess)|null');

        expect($parenUnion->nativePhpType)->toBe('int|string')
            ->and($parenUnion->isRich)->toBeTrue()
            ->and($nullableParenUnion->nativePhpType)->toBe('int|string|null')
            ->and($nullableParenUnion->isRich)->toBeTrue()
            ->and($parenUnionNull->nativePhpType)->toBe('int|string|null')
            ->and($parenUnionNull->isRich)->toBeTrue()
            ->and($standaloneIntersection->nativePhpType)->toBe('Countable&ArrayAccess')
            ->and($standaloneIntersection->isRich)->toBeTrue()
            ->and($nullableIntersection->nativePhpType)->toBe('(Countable&ArrayAccess)|null')
            ->and($nullableIntersection->isRich)->toBeTrue()
            ->and($nestedDnfUnion->nativePhpType)->toBe('(Countable&ArrayAccess)|null|string')
            ->and($nestedDnfUnion->isRich)->toBeTrue()
            ->and($validDnf->nativePhpType)->toBe('(Countable&ArrayAccess)|null')
            ->and($validDnf->isRich)->toBeFalse()
        ;
    });

    test('lowers self/static/parent/$this intersections and union/nullable callable property aliases to mixed', function () {
        $selfInt = parseType('self&Countable');
        $staticInt = parseType('static&Countable', isReturn: true);
        $parentInt = parseType('parent&Countable');
        $thisInt = parseType('$this&Countable', isReturn: true);

        $aliases = [
            'MaybeCb' => '?callable',
            'CbOrInt' => 'callable|int',
        ];
        $maybeCbProp = parseType('MaybeCb', aliasNativeTypes: $aliases, isProperty: true);
        $cbOrIntProp = parseType('CbOrInt', aliasNativeTypes: $aliases, isProperty: true);
        $maybeCbParam = parseType('MaybeCb', aliasNativeTypes: $aliases, isProperty: false);

        expect($selfInt->nativePhpType)->toBe('mixed')
            ->and($selfInt->isRich)->toBeTrue()
            ->and($staticInt->nativePhpType)->toBe('mixed')
            ->and($staticInt->isRich)->toBeTrue()
            ->and($parentInt->nativePhpType)->toBe('mixed')
            ->and($parentInt->isRich)->toBeTrue()
            ->and($thisInt->nativePhpType)->toBe('mixed')
            ->and($thisInt->isRich)->toBeTrue()
            ->and($maybeCbProp->nativePhpType)->toBe('mixed')
            ->and($cbOrIntProp->nativePhpType)->toBe('mixed')
            ->and($maybeCbParam->nativePhpType)->toBe('?callable')
        ;
    });

    test('rejects standalone PHP keywords as type names while preserving valid type keywords, hyphenated types, shape keys, and new<...>', function () {
        foreach (['return', 'echo', 'if', 'class', 'function', 'public', 'yield', 'throw', 'match', 'readonly', 'new'] as $badKeyword) {
            expect(static fn () => parseType($badKeyword))
                ->toThrow(TranspileError::class, "Invalid type keyword '{$badKeyword}'")
            ;
        }

        expect(parseType('class-string<Animal>')->nativePhpType)->toBe('string')
            ->and(parseType('static-closure')->nativePhpType)->toBe('\Closure')
            ->and(parseType('callable-string')->nativePhpType)->toBe('string')
            ->and(parseType('list<int>')->nativePhpType)->toBe('array')
            ->and(parseType('array{class: string, return: int, default: bool}')->nativePhpType)->toBe('array')
            ->and(parseType('new<stdClass>')->nativePhpType)->toBe('object')
            ->and(parseType('static', isReturn: true)->nativePhpType)->toBe('static')
            ->and(parseType('static::MODE')->nativePhpType)->toBe('mixed')
        ;
    });

    test('parses global wildcard constants in int-mask-of<MY_FLAG_*> without breaking spaced multiplication', function () {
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

    test('parses array shapes with negative int keys, digit-hyphenated keys, and spaced or non-angle unsealed rest types', function () {
        $negKeys = parseType('array{-1: string, 0: int, -2?: bool}');
        $digitKeys = parseType('array{sha-256: non-empty-string, http-2?: bool, x-v1-beta-2: int}');
        $spacedRest = parseType('array{id: int, ... <string, positive-int>}');
        $bracketRest = parseType('array{id: int, ...string[]}');
        $arrayRest = parseType('array{id: int, ...array<string, positive-int>}');
        $listRest = parseType('array{id: int, ...list<positive-int>}');
        $bareRest = parseType('array{id: int, ...}');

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

    test('lowers PHPStan Closure/callable intersection return types without intersecting the outer Closure', function () {
        $closureInter = parseType('Closure(int): Countable&ArrayAccess');
        $callableInter = parseType('callable(int): Countable&ArrayAccess');
        $callablePropInter = parseType('callable(int): Countable&ArrayAccess', isProperty: true);
        $closureUnion = parseType('Closure(int): string|null');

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

    test('deduplicates reordered DNF intersection clusters in native unions while keeping namespaced DateTime|\DateTime distinct', function () {
        $reorderedDnf = parseType('(Countable&Box<int>)|(Box<string>&Countable)');
        $nullableReorderedDnf = parseType('(Countable&Box<int>)|(Box<string>&Countable)|null');
        $namespacedPair = parseType('DateTime|\DateTime');

        expect($reorderedDnf->nativePhpType)->toBe('Countable&Box')
            ->and($nullableReorderedDnf->nativePhpType)->toBe('(Countable&Box)|null')
            ->and($namespacedPair->nativePhpType)->toBe('DateTime|\DateTime')
        ;
    });
});
