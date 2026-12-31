<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

describe('TDD: Formatter Edge Cases (Interpolated Strings, Heredocs, Unary/Binary Signs, ++/--, ?:)', function () {
    test('1. preserves double-quoted interpolated strings, nested curly interpolations, and backtick strings verbatim', function () {
        $dirty = <<<'TPHP'
<?php
class Greeter{
public function greet(User $user,array $arr,string $name):array{
$a="hello $name";
$b="hello {$user->name}!";
$c="nested {$user->format("hi $name")} ok";
$d="idx $arr[0] and $user->name";
$e=`echo $name`;
return [$a,$b,$c,$d,$e];
}
}
TPHP;

        $formatted = Formatter::format($dirty, 'src/Greeter.tphp');

        expect($formatted)->not()->toBe($dirty)
            ->and($formatted)->toContain('$a = "hello $name";')
            ->and($formatted)->toContain('$b = "hello {$user->name}!";')
            ->and($formatted)->toContain('$c = "nested {$user->format("hi $name")} ok";')
            ->and($formatted)->toContain('$d = "idx $arr[0] and $user->name";')
            ->and($formatted)->toContain('$e = `echo $name`;')
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/Greeter.tphp')))->not()->toBeNull()
            ->and(Formatter::format($formatted, 'src/Greeter.tphp'))->toBe($formatted)
        ;
    });

    test('2. preserves heredocs and nowdocs (including interpolated and PHP 7.3+ flexible indented blocks) verbatim', function () {
        $dirty = <<<'TPHP'
<?php
class QueryBuilder{
public function build(User $user):array{
$now=<<<'SQL'
SELECT * FROM users
WHERE active = 1
SQL;
$here=<<<EOT
Hello {$user->name}!
Count: 2
EOT;
$flex=<<<'TXT'
    indented line 1
    indented line 2
    TXT;
return [$now,$here,$flex];
}
}
TPHP;

        $formatted = Formatter::format($dirty, 'src/QueryBuilder.tphp');

        expect($formatted)->not()->toBe($dirty)
            ->and($formatted)->toContain("\$now = <<<'SQL'\nSELECT * FROM users\nWHERE active = 1\nSQL;")
            ->and($formatted)->toContain("\$here = <<<EOT\nHello {\$user->name}!\nCount: 2\nEOT;")
            ->and($formatted)->toContain("\$flex = <<<'TXT'\n    indented line 1\n    indented line 2\n    TXT;")
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/QueryBuilder.tphp')))->not()->toBeNull()
            ->and(Formatter::format($formatted, 'src/QueryBuilder.tphp'))->toBe($formatted)
        ;
    });

    test('3. distinguishes binary subtraction from unary minus and unary plus while keeping type-slot hyphens intact', function () {
        $dirty = <<<'TPHP'
<?php
class MathBox{
public function calc(int<-10,-1> $a,positive-int $b,array{-1:string,sha-256:non-empty-string} $arr):array{
$bin1=$a-1;
$bin2=$a-$b;
$bin3=$a-1.5;
$bin4=10-3;
$bin5=($a+$b)-1;
$bin6=getCount()-1;
$bin7=$arr[0]-$arr[1];
$bin8=\PHP_INT_MAX-1;
$bin9=$a-($b+1);
$bin10=$a--1;
$un1=-10;
$un2=-$a;
$un3=+$a;
$un4=-($a+$b);
$un5=-foo();
$un6=[-1,-$a,+$b];
$un7=(int)-1;
$fn=fn(int $x):int=>-$x;
return [$bin1,$bin2,$bin3,$bin4,$bin5,$bin6,$bin7,$bin8,$bin9,$bin10,$un1,$un2,$un3,$un4,$un5,$un6,$un7,$fn];
}
}
TPHP;

        $dirty = str_replace('$bin10=$a--1;', '$bin10=$a - -1;', $dirty);
        $formatted = Formatter::format($dirty, 'src/MathBox.tphp');

        expect($formatted)->toContain('int<-10, -1> $a, positive-int $b, array{-1: string, sha-256: non-empty-string} $arr')
            ->and($formatted)->toContain('$bin1 = $a - 1;')
            ->and($formatted)->toContain('$bin2 = $a - $b;')
            ->and($formatted)->toContain('$bin3 = $a - 1.5;')
            ->and($formatted)->toContain('$bin4 = 10 - 3;')
            ->and($formatted)->toContain('$bin5 = ($a + $b) - 1;')
            ->and($formatted)->toContain('$bin6 = getCount() - 1;')
            ->and($formatted)->toContain('$bin7 = $arr[0] - $arr[1];')
            ->and($formatted)->toContain('$bin8 = \PHP_INT_MAX - 1;')
            ->and($formatted)->toContain('$bin9 = $a - ($b + 1);')
            ->and($formatted)->toContain('$bin10 = $a - -1;')
            ->and($formatted)->toContain('$un1 = -10;')
            ->and($formatted)->toContain('$un2 = -$a;')
            ->and($formatted)->toContain('$un3 = +$a;')
            ->and($formatted)->toContain('$un4 = -($a + $b);')
            ->and($formatted)->toContain('$un5 = -foo();')
            ->and($formatted)->toContain('$un6 = [-1, -$a, +$b];')
            ->and($formatted)->toContain('$un7 = (int) -1;')
            ->and($formatted)->toContain('$fn = fn(int $x): int => -$x;')
            ->and(Formatter::format($formatted, 'src/MathBox.tphp'))->toBe($formatted)
        ;
    });

    test('4. formats prefix/postfix ++/-- without stray spaces and keeps Elvis ?: intact alongside ternary ? :', function () {
        $dirty = <<<'TPHP'
<?php
function counters(int $i,int $j,?string $input):string{
for($i=0;$i<10;$i++){
++$j;
--$j;
$x=++$i;
$y=$i+++1;
foo(++$i,--$j);
}
$elvis=$input?:'guest';
$ternary=$i>0?$elvis:'none';
return $ternary;
}
TPHP;

        $formatted = Formatter::format($dirty, 'src/Counters.tphp');

        expect($formatted)->toContain('for ($i = 0; $i < 10; $i++) {')
            ->and($formatted)->toContain('++$j;')
            ->and($formatted)->toContain('--$j;')
            ->and($formatted)->toContain('$x = ++$i;')
            ->and($formatted)->toContain('$y = $i++ + 1;')
            ->and($formatted)->toContain('foo(++$i, --$j);')
            ->and($formatted)->toContain("\$elvis = \$input ?: 'guest';")
            ->and($formatted)->toContain("\$ternary = \$i > 0 ? \$elvis : 'none';")
            ->and(Formatter::format($formatted, 'src/Counters.tphp'))->toBe($formatted)
        ;
    });

    test('5. keeps keyword method declarations and calls tight (new, match, print, fn, class, use, declare) and preserves code after class-string', function () {
        $src = <<<'TPHP'
<?php

declare(strict_types=1);

namespace App;

use Foo\Bar;
use Foo\Baz\{Alpha, Beta};

class Registry
{
    public function new(): void {}

    public function print(): void {}

    public function match(): void {}

    public function fn(): void {}

    public function class(): void {}

    public function use(): void {}

    public function lookup(class-string $name, interface-string $iface): string
    {
        $this->new();
        $this->print();
        $this->match();
        self::new();

        try {
            return match ($name) {
                self::class => 'foo',
                default => 'other',
            };
        } catch (\Throwable $e) {
            return 'err';
        }
    }
}

TPHP;

        $formatted = Formatter::format($src, 'src/Registry.tphp');

        expect($formatted)->toBe($src)
            ->and(Formatter::format($formatted, 'src/Registry.tphp'))->toBe($formatted)
        ;
    });

    test('6. aligns with PER-CS 3.1: fn(, multiline params ) {, inline hooks, enum cases, same-line catch/else/while, anonymous classes, clone(), and named args in ternaries', function () {
        $dirty = <<<'TPHP'
<?php
declare(strict_types=1);
namespace App;
use Foo\A;
use Foo\B;

enum Suit: string
{
    case Hearts = 'H';
    case Diamonds = 'D';
    public const Wild = self::Hearts;
}

interface Contract
{
    public non-empty-string $name{get;set;}
}

class Demo
{
    public function multi(
        int $a,
        string $b,
    ): string
    {
        $arrow = fn (int $x): int => $x;
        $staticArrow = static fn (int $x): int => $x;
        $closure = function (int $x) use ($a): int {
            return $x + $a;
        };
        $copy = clone ($this);
        $val = $a > 0 ? foo(bar: 1) : foo(bar: 2);
        $anon = new class extends Base {
            public int $n = 1;
        };
        try {
            do {
                $a--;
            }
            while ($a > 0);
        }
        catch (\Throwable $e) {
            return $b;
        }
        finally {
            echo $val;
        }

        return $b;
    }
}
TPHP;

        $formatted = Formatter::format($dirty, 'src/PerCs.tphp');

        expect($formatted)->toContain("declare(strict_types=1);\n\nnamespace App;\n\nuse Foo\\A;\nuse Foo\\B;\n\nenum Suit: string")
            ->and($formatted)->toContain("    case Hearts = 'H';\n    case Diamonds = 'D';\n\n    public const Wild = self::Hearts;")
            ->and($formatted)->toContain('public non-empty-string $name { get; set; }')
            ->and($formatted)->toContain("    public function multi(\n        int \$a,\n        string \$b,\n    ): string {")
            ->and($formatted)->toContain('$arrow = fn(int $x): int => $x;')
            ->and($formatted)->toContain('$staticArrow = static fn(int $x): int => $x;')
            ->and($formatted)->toContain('$closure = function (int $x) use ($a): int {')
            ->and($formatted)->toContain('$copy = clone($this);')
            ->and($formatted)->toContain('$val = $a > 0 ? foo(bar: 1) : foo(bar: 2);')
            ->and($formatted)->toContain("\$anon = new class extends Base {\n            public int \$n = 1;\n        };")
            ->and($formatted)->toContain('} while ($a > 0);')
            ->and($formatted)->toContain('} catch (\\Throwable $e) {')
            ->and($formatted)->toContain('} finally {')
            ->and(Formatter::format($formatted, 'src/PerCs.tphp'))->toBe($formatted)
        ;
    });

    test('7. indents multiline delimiters inside continuation chains relative to the opener and restores outer continuation on close', function () {
        $src = <<<'TPHP'
<?php

describe('Web Account Settings', function (): void {
    it('redirects guests to login', function (): void {
        $this->actingAs($employee, 'web')
            ->get('/settings/account')
            ->assertOk()
            ->assertInertia(
                fn(Assert $page) => $page
                    ->component('settings/Account')
                    ->where('account.id', $employee->id)
                    ->missing('account.password')
            )
            ->assertHeader('X-Ok', '1');

        $employee = User::factory()
            ->employee($owner)
            ->create([
                'username' => 'emp_settings',
            ]);

        $mapped = $items
            ->map(function (int $n): int {
                return $n + 1;
            })
            ->values();
    });
});

TPHP;

        $formatted = Formatter::format($src, 'src/ChainedIndent.tphp');

        expect($formatted)->toBe($src)
            ->and(Formatter::format($formatted, 'src/ChainedIndent.tphp'))->toBe($formatted)
        ;
    });

    test('fails safe and returns input unchanged (and [] LSP edits) on plain PHP syntax errors', function () {
        $invalidCases = [
            "<?php\nfunction bad(int \$a int \$b):int{return \$a;}\n",
            "<?php\n\$x=1+;\n",
            "<?php\n\$a=1\n\$b=2;\n",
            "<?php\nclass Broken{public function f():int{return}}\n",
        ];

        foreach ($invalidCases as $broken) {
            expect(Formatter::format($broken, 'src/BrokenPhp.tphp'))->toBe($broken)
                ->and(Formatter::formatToEdits($broken, 'src/BrokenPhp.tphp'))->toBe([])
            ;
        }

        $valid = "<?php\nclass Box<T>{\npublic non-empty-string \$name{get=>trim(\$this->name);}\npublic function run():array{id:positive-int}{\$f=fn(int \$x):int{return \$x+1;};return ['id'=>\$f(1)];}\n}\n";
        $formatted = Formatter::format($valid, 'src/ValidGuard.tphp');

        expect($formatted)->not()->toBe($valid)
            ->and($formatted)->toContain('class Box<T>')
            ->and($formatted)->toContain('array{id: positive-int}')
            ->and(Formatter::format($formatted, 'src/ValidGuard.tphp'))->toBe($formatted)
        ;
    });

    test('preserves unspaced static<T>(T $x): T => $x and normalizes spaced static <T>', function () {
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

    test('keeps wildcard * tight in int-mask-of<MY_FLAG_*> and Flags::MODE_* while preserving spaces in array<string, *> and multiplication', function () {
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

    test('keeps comma spacing before negative int shape keys and preserves digit-hyphenated shape keys', function () {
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
});
