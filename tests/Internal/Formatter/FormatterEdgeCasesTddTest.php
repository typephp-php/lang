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
            ->and($formatted)->toContain('$fn = fn (int $x): int => -$x;')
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
});
