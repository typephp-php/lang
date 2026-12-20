<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Formatter\Formatter;

describe('Formatter (.tphp Token-Based Formatter)', function () {
    test('formats generics, bounds, refinements, shapes, arrow callables, aliases, imports, mutates, out, pipes, and typed locals idempotently', function () {
        $dirty = <<<'TPHP'
<?php
namespace App;
import type {UserId,UserRow   as   Row}  from  UserTypes;
type   LocalId=positive-int;
class  Box < covariant  T  of  Animal = Dog >  extends  BaseBox < T >  implements  Countable{
public  readonly  array { id : UserId , name ?: non-empty-string }  $meta;
public function  __construct(public  list < T >  $items=[]){}
public function   map < R > ( ( T , int ) => R  $fn , out  positive-int  &$count ) :  list < R >  mutates < 'ready' >{
UserId  $id=1;
$neg=-10;
$res=$this -> get ( ) -> map < string > ( fn ( $x ) => ( string ) $x );
$piped=' 42 '
|>trim(...)
|>id < positive-int > (...);
return   $res;
}
}
TPHP;

        $expected = <<<'TPHP'
<?php

namespace App;

import type {UserId, UserRow as Row} from UserTypes;
type LocalId = positive-int;

class Box<covariant T of Animal = Dog> extends BaseBox<T> implements Countable
{
    public readonly array{id: UserId, name?: non-empty-string} $meta;

    public function __construct(public list<T> $items = []) {}

    public function map<R>((T, int) => R $fn, out positive-int &$count): list<R> mutates <'ready'>
    {
        UserId $id = 1;
        $neg = -10;
        $res = $this->get()->map<string>(fn ($x) => (string) $x);
        $piped = ' 42 '
            |> trim(...)
            |> id<positive-int>(...);

        return $res;
    }
}

TPHP;

        $formatted = Formatter::format($dirty, 'src/Box.tphp');

        expect($formatted)->toBe($expected)
            ->and(Formatter::format($formatted, 'src/Box.tphp'))->toBe($formatted)
        ;
    });

    test('preserves comparisons, bitwise operators, ternary spacing, nested >> generics, casts, and PHP 8.4 hooks', function () {
        $dirty = <<<'TPHP'
<?php
class Demo{
public  non-empty-string  $name{
get=>trim($this->name);
set(non-empty-string  $v){
$this->name=$v;
}
}
public function calc(int $a,int $b):bool{
$shift=$a>>2;
$cmp=($a<$b)&&($b>$a);
$bit=($a|$b)&$b;
$t=$a>0?$a:$b;
$cast=(int)$a;
$nested=new Box<List<int>>();
return $cmp&&($shift>0||$bit===0);
}
}
TPHP;

        $formatted = Formatter::format($dirty, 'src/Demo.tphp');

        expect($formatted)->toContain('public non-empty-string $name {')
            ->and($formatted)->toContain('get => trim($this->name);')
            ->and($formatted)->toContain('set(non-empty-string $v) {')
            ->and($formatted)->toContain('$shift = $a >> 2;')
            ->and($formatted)->toContain('$cmp = ($a < $b) && ($b > $a);')
            ->and($formatted)->toContain('$bit = ($a | $b) & $b;')
            ->and($formatted)->toContain('$t = $a > 0 ? $a : $b;')
            ->and($formatted)->toContain('$cast = (int) $a;')
            ->and($formatted)->toContain('$nested = new Box<List<int>>();')
            ->and($formatted)->toContain('return $cmp && ($shift > 0 || $bit === 0);')
            ->and(Formatter::format($formatted, 'src/Demo.tphp'))->toBe($formatted)
        ;
    });

    test('respects tabSize/insertSpaces options, re-indents docblocks, and bails out safely on syntax errors or HTML templates', function () {
        $src = "<?php\nclass A{\n/**\n* Doc line\n*/\npublic function f():int{return 1;}\n}\n";
        $tabs = Formatter::format($src, 'src/A.tphp', tabSize: 4, insertSpaces: false);
        expect($tabs)->toContain("\t/**\n\t * Doc line\n\t */\n\tpublic function f(): int");

        $twoSpaces = Formatter::format($src, 'src/A.tphp', tabSize: 2, insertSpaces: true);
        expect($twoSpaces)->toContain('  public function f(): int');

        $brokenGeneric = "<?php\n\$b = new Box<int\n";
        expect(Formatter::format($brokenGeneric, 'src/Broken.tphp'))->toBe($brokenGeneric);

        $brokenBrace = "<?php\nclass A {\npublic function f() {\n}\n";
        expect(Formatter::format($brokenBrace, 'src/Unbalanced.tphp'))->toBe($brokenBrace);

        $html = "<div>\n  <?php echo 1; ?>\n</div>\n";
        expect(Formatter::format($html, 'src/View.tphp'))->toBe($html);
    });

    test('produces minimal LSP TextEdits for full-document and range formatting', function () {
        $src = "<?php\n\n\$a=1;\n\$b=2;\n\$c=3;\n";

        $fullEdits = Formatter::formatToEdits($src, 'src/Edits.tphp');
        expect($fullEdits)->not()->toBeEmpty()
            ->and($fullEdits[0]['newText'])->toContain('$a = 1;')
        ;

        $rangeEdits = Formatter::formatRangeToEdits($src, 3, 3, 'src/Edits.tphp');
        expect($rangeEdits)->toHaveCount(1)
            ->and($rangeEdits[0]['range']['start']['line'])->toBe(3)
            ->and($rangeEdits[0]['range']['end']['line'])->toBe(3)
            ->and($rangeEdits[0]['newText'])->toBe('$b = 2;')
        ;

        $clean = "<?php\n\n\$a = 1;\n";
        expect(Formatter::formatToEdits($clean, 'src/Clean.tphp'))->toBe([]);
    });

    test('formats large files with many statement-start candidates and return shapes in linear time', function () {
        $lines = ["<?php\n\nclass LargeBench\n{"];
        for ($i = 0; $i < 400; $i++) {
            $lines[] = "    public function m{$i}():array{id:positive-int}{positive-int \$v{$i}={$i};\$x=\$v{$i}+1;return ['id'=>\$x];}";
        }
        $lines[] = "}\n";
        $bigSource = implode("\n", $lines);

        $start = microtime(true);
        $formatted = Formatter::format($bigSource, 'src/LargeBench.tphp');
        $elapsed = microtime(true) - $start;

        expect($formatted)->toContain('public function m0(): array{id: positive-int}')
            ->and($formatted)->toContain('positive-int $v399 = 399;')
            ->and($elapsed)->toBeLessThan(2.0)
            ->and(Formatter::format($formatted, 'src/LargeBench.tphp'))->toBe($formatted)
        ;
    });

    test('keeps closing punctuation attached to closure blocks (};, },, }), }])', function () {
        $src = <<<'TPHP'
<?php

$func = fn(int $num1, $num2) {
    echo $num1 + $num2 . PHP_EOL;
};

$long = function (int $a): int {
    return $a;
};

foo(fn (int $x) {
    return $x;
}, $func);

$arr = [fn () {
    return 1;
}];

$func(1, 3);
TPHP;

        $formatted = Formatter::format($src, 'src/ClosureBlockFmt.tphp');

        expect($formatted)->toContain("\$func = fn (int \$num1, \$num2) {\n    echo \$num1 + \$num2 . PHP_EOL;\n};")
            ->and($formatted)->toContain("\$long = function (int \$a): int {\n    return \$a;\n};")
            ->and($formatted)->toContain('}, $func);')
            ->and($formatted)->toContain('}];')
            ->and($formatted)->not()->toContain("}\n\n;")
            ->and(Formatter::format($formatted, 'src/ClosureBlockFmt.tphp'))->toBe($formatted)
        ;
    });
});
