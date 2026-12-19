<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Lsp\UnusedTemplateChecker;

describe('Formatter & LSP Parity with Transpiler (TDD)', function () {
    test('Formatter preserves unspaced static<T>(T $x): T => $x and normalizes spaced static <T>', function () {
        $src = <<<'TPHP'
<?php

$a=static<T>(T $x):T=>$x;
$b=static <T>(T $x):T=>$x;
TPHP;

        $formatted = Formatter::format($src, 'src/StaticArrowFmt.tphp');

        expect($formatted)->toContain('$a = static<T>(T $x): T => $x;')
            ->and($formatted)->toContain('$b = static<T>(T $x): T => $x;')
            ->and($formatted)->not()->toContain('static < T >')
            ->and(Formatter::format($formatted, 'src/StaticArrowFmt.tphp'))->toBe($formatted)
        ;
    });

    test('Formatter keeps wildcard * tight in int-mask-of<MY_FLAG_*> and Flags::MODE_* while preserving spaces in array<string, *> and multiplication', function () {
        $src = <<<'TPHP'
<?php

function check(int-mask-of<MY_FLAG_*> $m,Flags::MODE_* $f,array<string,*> $map,int $n):int
{
    return MY_CONST*$n;
}
TPHP;

        $formatted = Formatter::format($src, 'src/WildcardFmt.tphp');

        expect($formatted)->toContain('int-mask-of<MY_FLAG_*> $m,')
            ->and($formatted)->toContain('Flags::MODE_* $f,')
            ->and($formatted)->toContain('array<string, *> $map,')
            ->and($formatted)->toContain('return MY_CONST * $n;')
            ->and($formatted)->not()->toContain('MY_FLAG_ *')
            ->and($formatted)->not()->toContain('MODE_ *')
            ->and(Formatter::format($formatted, 'src/WildcardFmt.tphp'))->toBe($formatted)
        ;
    });

    test('Formatter keeps comma spacing before negative int shape keys and preserves digit-hyphenated shape keys', function () {
        $src = <<<'TPHP'
<?php

function shapes(array{0:int,-1:string,sha-256:non-empty-string} $s):int
{
    return 0;
}
TPHP;

        $formatted = Formatter::format($src, 'src/ShapeKeysFmt.tphp');

        expect($formatted)->toContain('array{0: int, -1: string, sha-256: non-empty-string} $s')
            ->and(Formatter::format($formatted, 'src/ShapeKeysFmt.tphp'))->toBe($formatted)
        ;
    });

    test('GenericArityChecker checks attributed anonymous classes and untyped PHP 8.4 property hooks', function () {
        $tphp = <<<'TPHP'
<?php

class PlainUser {}

class Host
{
    public $hooked {
        set(PlainUser<int> $v) {
            $this->hooked = $v;
        }
    }

    public function make(): object
    {
        return new #[MyAttr] class extends PlainUser<string> {};
    }
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/ParityArity.tphp');

        expect($warnings)->toHaveCount(2)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['range']['start']['line'])->toBe(7)
            ->and($warnings[1]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[1]['range']['start']['line'])->toBe(14)
        ;
    });

    test('UnusedTemplateChecker recognizes template usages inside attributed anonymous classes and untyped PHP 8.4 property hooks', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T> {}

class WithAnon<T>
{
    public function make(): object
    {
        return new #[MyAttr] class extends Box<T> {};
    }
}

class WithUntypedHook<T>
{
    public $value {
        set(T $v) {
            $this->value = $v;
        }
    }
}
TPHP;

        expect(UnusedTemplateChecker::check($tphp))->toBe([]);
    });
});
