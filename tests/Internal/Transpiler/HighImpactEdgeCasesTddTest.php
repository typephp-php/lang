<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

describe('Transpiler High-Impact Edge Cases (TDD)', function () {
    test('1. emits anonymous class docblocks before class so PHP Reflection and nikic/php-parser attach them', function () {
        $tphp = <<<'TPHP'
<?php

return new class extends \ArrayObject<int, string> {
    type Id = positive-int;

    public function accept(Id $id): Id
    {
        return $id;
    }
};
TPHP;

        $php = Transpiler::transpile($tphp, 'src/AnonDoc.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('new /** @extends \ArrayObject<int, string> @phpstan-type Id positive-int */ class extends \ArrayObject')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $codeWithoutTag = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        $instance = eval($codeWithoutTag);
        expect($instance)->toBeObject();

        $doc = (new ReflectionClass($instance))->getDocComment();
        expect($doc)->toBeString()
            ->and((string) $doc)->toContain('@extends \ArrayObject<int, string>')
            ->and((string) $doc)->toContain('@phpstan-type Id positive-int')
        ;
    });

    test('2a. transpiles anonymous classes with leading #[Attributes] and readonly modifiers', function () {
        $tphp = <<<'TPHP'
<?php

$a = new #[MyAttr] class extends Box<Dog> {};
$b = new #[AttrA] #[AttrB] readonly class extends Box<Dog> {};
TPHP;

        $php = Transpiler::transpile($tphp, 'src/AnonAttr.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('new /** @extends Box<Dog> */ #[MyAttr] class extends Box {};')
            ->and($php)->toContain('new /** @extends Box<Dog> */ #[AttrA] #[AttrB] readonly class extends Box {};')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('2b. transpiles generic new and call expressions inside anonymous class constructor arguments', function () {
        $tphp = <<<'TPHP'
<?php

$a = new class(new Box<int>(1), emptyBox<Dog>()) extends Base<string> {};
TPHP;

        $php = Transpiler::transpile($tphp, 'src/AnonCtorArgs.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('new /** @extends Base<string> */ class(/** @var Box<int> */ new Box(1), /** @template-bind <Dog> */ emptyBox()) extends Base {};')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('3. transpiles PHP 8.4 property hooks on untyped properties with $this scope and rejects hook-scoped aliases', function () {
        $tphp = <<<'TPHP'
<?php

class HookedUntyped
{
    public $age {
        set(positive-int $v) {
            positive-int $clean = $v;
            $this->age = $clean;
        }
    }

    public $mapper {
        get => $this->transform<string>(...);
    }

    private function transform<R>(mixed $x): R
    {
        return $x;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/UntypedHook.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param positive-int $v */ set(int $v) {')
            ->and($php)->toContain('/** @var positive-int $clean */ $clean = $v;')
            ->and($php)->toContain('(fn (mixed ...$__tphpArgs): mixed => $this-> /** @template-bind <string> */ transform(...$__tphpArgs))')
            ->and($php)->not()->toContain('static fn (mixed ...$__tphpArgs)')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        expect(static fn () => Transpiler::transpile(
            "<?php\nclass Bad { public \$x { get { type Local = int; return 1; } } }\n",
            'src/BadUntypedHook.tphp',
        ))->toThrow(TranspileError::class, 'not allowed inside property hooks');
    });

    test('4. enforces property invariance on promoted constructor properties overriding mixed/template and untyped ancestors', function () {
        $tphp = <<<'TPHP'
<?php

class BaseGeneric<T>
{
    public T $value;
}

class PromotedFromGeneric extends BaseGeneric<int>
{
    public function __construct(public int $value, int $other) {}
}

class UntypedBase
{
    public $item;
}

class PromotedFromUntyped extends UntypedBase
{
    public function __construct(public positive-int $item, positive-int $count) {}
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/PromotedOverride.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param int $value */ public function __construct(public mixed $value, int $other) {}')
            ->and($php)->toContain('/** @param positive-int $item @param positive-int $count */ public function __construct(public $item, int $count) {}')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('5. keeps space between static and fn on unspaced static<T>(T $x): T => $x', function () {
        $tphp = <<<'TPHP'
<?php

$unspaced = static<T>(T $x): T => $x;
$spaced = static <T>(T $x): T => $x;
TPHP;

        $php = Transpiler::transpile($tphp, 'src/StaticArrow.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('$unspaced = /** @template T @param T $x @return T */ static fn (mixed $x): mixed => $x;')
            ->and($php)->toContain('$spaced = /** @template T @param T $x @return T */ static fn (mixed $x): mixed => $x;')
            ->and($php)->not()->toContain('staticfn')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });
});
