<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

function assertPerCsFormatted(string $input, string $expected, string $file = 'src/PerCs.tphp'): void
{
    $formatted = Formatter::format($input, $file);

    expect($formatted)->toBe($expected)
        ->and(Formatter::format($formatted, $file))->toBe($formatted)
        ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, $file)))->not()->toBeNull()
    ;
}

describe('Formatter: PER Coding Style 3.1 Compliance', function () {
    test('Section 2 (Files & Compound Types): normalizes CRLF, trailing spaces, single trailing LF, and tight compound types', function () {
        $dirty = "<?php\r\n\r\nfunction check(int | string | null \$a, (Countable & ArrayAccess) | null \$b, ? (int | string) \$c): void   \r\n{\r\n}\r\n\r\n";

        $expected = <<<'TPHP'
<?php

function check(int|string|null $a, (Countable&ArrayAccess)|null $b, ?(int|string) $c): void {}

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection2.tphp');
    });

    test('Section 3 (Declare, Namespace & Imports): separates header blocks with single blank lines and preserves group use', function () {
        $dirty = <<<'TPHP'
<?php
declare( strict_types = 1 );
namespace Vendor\Package;
use Foo\ClassA;
use Foo\ClassB as B;
use Foo\Group\{ClassC,ClassD as D};
use function Foo\helperA;
use const Foo\CONST_A;
class Example{}
TPHP;

        $expected = <<<'TPHP'
<?php

declare(strict_types=1);

namespace Vendor\Package;

use Foo\ClassA;
use Foo\ClassB as B;
use Foo\Group\{ClassC, ClassD as D};
use function Foo\helperA;
use const Foo\CONST_A;

class Example {}

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection3.tphp');
    });

    test('Section 4 (Classes, Traits, Modifiers, Empty Bodies & Multiline Parameters): enforces Allman vs same-line braces and asymmetric visibility', function () {
        $dirty = <<<'TPHP'
<?php

class EmptyException extends \RuntimeException{}

final readonly class Order extends BaseOrder implements Countable,Stringable{
use AuditTrait;
use LogTrait;
public private (set) int $count=0;
public function __construct(
public readonly string $id,
public readonly int $total=0,
){}
public function compute(
int $a,
string $b,
):string
{
return $b.$a;
}
public function simple():int{
return $this->total;
}
}
TPHP;

        $expected = <<<'TPHP'
<?php

class EmptyException extends \RuntimeException {}

final readonly class Order extends BaseOrder implements Countable, Stringable
{
    use AuditTrait;
    use LogTrait;

    public private(set) int $count = 0;

    public function __construct(
        public readonly string $id,
        public readonly int $total = 0,
    ) {}

    public function compute(
        int $a,
        string $b,
    ): string {
        return $b . $a;
    }

    public function simple(): int
    {
        return $this->total;
    }
}

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection4.tphp');
    });

    test('Section 4.4, 4.7 & 4.8 (Methods, Keyword Names, Calls, Named Args, clone & FCC): keeps method/call names tight and separates named args cleanly', function () {
        $dirty = <<<'TPHP'
<?php

class KeywordMethods
{
    public function new (): void {}

    public function &print (): void {}

    public function match (): void {}

    public function fn (): void {}

    public function class (): void {}

    public function use (): void {}

    public function declare (): void {}

    public function return (): void {}

    public function default (): void {}

    public function static (): void {}

    public function mutates (): bool
    {
        return true;
    }

    public function run(bool $flag, object $obj): array
    {
        $this->new ();
        $this->print ();
        $this->match ();
        $this->fn ();
        $this->class ();
        $this->declare ($a=1);
        self::new ();
        self::match ();
        $obj?->print ();

        $copied = clone ($obj);
        $cloned = clone ($obj, ['x' => 1]);
        $legacy = clone $obj;
        $fn = trim(...);
        $picked = $flag ? foo(first: 1, second: 2) : foo(first: 3, second: 4);

        return [$copied, $cloned, $legacy, $fn, $picked];
    }
}
TPHP;

        $expected = <<<'TPHP'
<?php

class KeywordMethods
{
    public function new(): void {}

    public function &print(): void {}

    public function match(): void {}

    public function fn(): void {}

    public function class(): void {}

    public function use(): void {}

    public function declare(): void {}

    public function return(): void {}

    public function default(): void {}

    public function static(): void {}

    public function mutates(): bool
    {
        return true;
    }

    public function run(bool $flag, object $obj): array
    {
        $this->new();
        $this->print();
        $this->match();
        $this->fn();
        $this->class();
        $this->declare($a = 1);
        self::new();
        self::match();
        $obj?->print();

        $copied = clone($obj);
        $cloned = clone($obj, ['x' => 1]);
        $legacy = clone $obj;
        $fn = trim(...);
        $picked = $flag ? foo(first: 1, second: 2) : foo(first: 3, second: 4);

        return [$copied, $cloned, $legacy, $fn, $picked];
    }
}

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection4Calls.tphp');
    });

    test('Section 4.9 & 4.10 (Property Hooks): preserves inline bodyless and short hooks while indenting multiline hook bodies', function () {
        $dirty = <<<'TPHP'
<?php

interface UserContract
{
    public non-empty-string $readable{get;}

    public non-empty-string $both{get;set;}
}

class UserModel
{
    private string $raw = '';

    public string $inline{get=>trim($this->raw);}

    public string $full{
        get=>trim($this->raw);
        set(string $value){
            $this->raw=$value;
        }
    }
}
TPHP;

        $expected = <<<'TPHP'
<?php

interface UserContract
{
    public non-empty-string $readable { get; }

    public non-empty-string $both { get; set; }
}

class UserModel
{
    private string $raw = '';

    public string $inline { get => trim($this->raw); }

    public string $full {
        get => trim($this->raw);
        set(string $value) {
            $this->raw = $value;
        }
    }
}

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection4Hooks.tphp');
    });

    test('Section 5 (Control Structures): enforces same-line elseif/else/catch/finally/do-while at both method and top-level scope and preserves comments', function () {
        $dirty = <<<'TPHP'
<?php

if($a){
    foo();
}
elseif($b){
    bar();
}
else{
    baz();
}

try{
    do{
        $a--;
    }
    while($a>0);
}
catch(FirstException|SecondException $e){
    handle($e);
}
finally{
    cleanup();
}

if($a){
    stepOne();
}
while($b){
    stepTwo();
}

try{
    risky();
}
// preserve comment before catch
catch(\Throwable $e){
    recover($e);
}

$label = match($x){
    1=>'one',
    default=>$a?'a':'b',
};
TPHP;

        $expected = <<<'TPHP'
<?php

if ($a) {
    foo();
} elseif ($b) {
    bar();
} else {
    baz();
}

try {
    do {
        $a--;
    } while ($a > 0);
} catch (FirstException | SecondException $e) {
    handle($e);
} finally {
    cleanup();
}

if ($a) {
    stepOne();
}
while ($b) {
    stepTwo();
}

try {
    risky();
}
// preserve comment before catch
catch (\Throwable $e) {
    recover($e);
}

$label = match ($x) {
    1 => 'one',
    default => $a ? 'a' : 'b',
};

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection5.tphp');
    });

    test('Section 7 & 7.1 (Closures & Short Closures): formats function () with space and fn() without space across arrow, static, generic, and multiline forms', function () {
        $dirty = <<<'TPHP'
<?php

$empty = function(){};
$long = function(int $a,int $b)use($c):int{
    return $a+$b+$c;
};
$staticLong = static function(int $a):int{
    return $a;
};
$short = fn (int $x,int $y):int=>$x+$y;
$staticShort = static fn (int $x):int=>$x;
$genericShort = fn <T>(T $x):T=>$x;
$multilineShort = fn (int $x):int{
    $doubled=$x*2;

    return $doubled;
};
$staticMultiline = static fn (int $x):int{
    return $x;
};
TPHP;

        $expected = <<<'TPHP'
<?php

$empty = function () {};
$long = function (int $a, int $b) use ($c): int {
    return $a + $b + $c;
};
$staticLong = static function (int $a): int {
    return $a;
};
$short = fn(int $x, int $y): int => $x + $y;
$staticShort = static fn(int $x): int => $x;
$genericShort = fn<T>(T $x): T => $x;
$multilineShort = fn(int $x): int {
    $doubled = $x * 2;

    return $doubled;
};
$staticMultiline = static fn(int $x): int {
    return $x;
};

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection7.tphp');
    });

    test('Section 8 & 9 (Anonymous Classes & Enums): keeps anonymous class braces inline with attached }; and groups consecutive enum cases', function () {
        $dirty = <<<'TPHP'
<?php

$empty = new class{};
$anon = new class extends Base implements Countable{
    public int $count=1;
};
$attrAnon = new #[MyAttr] readonly class extends Base{
    public int $count=2;
};

enum Suit:string implements Countable{
    case Hearts='H';
    case Diamonds='D';
    case Spades='S';
    case Clubs='C';
    public const Wild=self::Spades;
    public function count():int{
        return 4;
    }
}
TPHP;

        $expected = <<<'TPHP'
<?php

$empty = new class {};
$anon = new class extends Base implements Countable {
    public int $count = 1;
};
$attrAnon = new #[MyAttr] readonly class extends Base {
    public int $count = 2;
};

enum Suit: string implements Countable
{
    case Hearts = 'H';
    case Diamonds = 'D';
    case Spades = 'S';
    case Clubs = 'C';

    public const Wild = self::Spades;

    public function count(): int
    {
        return 4;
    }
}

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection8And9.tphp');
    });

    test('TypePHP Superset + PER-CS: hyphenated keyword types and shape keyword keys never corrupt enclosing method/block/match/catch framing', function () {
        $dirty = <<<'TPHP'
<?php

class Resolver
{
    public class-string $defaultClass = self::class;

    public array{class:class-string,interface:interface-string,trait:trait-string,enum:enum-string,function:string,fn:string} $meta;

    public Closure $cb = function(){
        return 1;
    };

    public function resolve(class-string $cls,interface-string $iface,trait-string $tr,enum-string $en):class-string{
        class-string $local = $cls;

        try{
            return match($local){
                self::class=>self::class,
                default=>$local,
            };
        }
        catch(\Throwable $e){
            return self::class;
        }
    }
}
TPHP;

        $expected = <<<'TPHP'
<?php

class Resolver
{
    public class-string $defaultClass = self::class;

    public array{class: class-string, interface: interface-string, trait: trait-string, enum: enum-string, function: string, fn: string} $meta;

    public Closure $cb = function () {
        return 1;
    };

    public function resolve(class-string $cls, interface-string $iface, trait-string $tr, enum-string $en): class-string
    {
        class-string $local = $cls;

        try {
            return match ($local) {
                self::class => self::class,
                default => $local,
            };
        } catch (\Throwable $e) {
            return self::class;
        }
    }
}

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSuperset.tphp');
    });

    test('Section 5.1 & 6.4 (Multiline Ternaries, Elvis, Coalesce & Binary Operators): indents operator continuation lines and keeps callable return colons tight', function () {
        $dirty = <<<'TPHP'
<?php

$useDouble = true;
$handler = $useDouble
? fn<T of int>(T $x) : T => $x * 2
: fn<T of int>(T $x): T => $x + 1;

$shorthand = $useDouble
? <T of int>(T $x): T => $x * 2
: <T of int>(T $x): T => $x + 1;

$closures = $useDouble
? function (int $x) use ($useDouble): positive-int|null {
return $x * 2;
}
: function (int $x) use ($useDouble): int {
return $x + 1;
};

$elvis = $a
?: 'fallback';

$coalesce = $a
?? $b
?? 'default';

$concat = 'hello'
. ' '
. 'world';

$math = $a
+$b
-$c;

$nested = $a
? ($b
? 'b'
: 'c')
: 'd';

$chainedBranch = $useDouble
? $obj
->foo()
->bar()
: $other
->baz();

$inArray = [
'k' => $useDouble
? 'yes'
: 'no',
'neg' => [
-1,
-2,
],
];

if (
$a
&& $b
|| $c
) {
$ok = $a
&& (
$b
|| $c
);
}
TPHP;

        $expected = <<<'TPHP'
<?php

$useDouble = true;
$handler = $useDouble
    ? fn<T of int>(T $x): T => $x * 2
    : fn<T of int>(T $x): T => $x + 1;

$shorthand = $useDouble
    ? <T of int>(T $x): T => $x * 2
    : <T of int>(T $x): T => $x + 1;

$closures = $useDouble
    ? function (int $x) use ($useDouble): positive-int|null {
        return $x * 2;
    }
    : function (int $x) use ($useDouble): int {
        return $x + 1;
    };

$elvis = $a
    ?: 'fallback';

$coalesce = $a
    ?? $b
    ?? 'default';

$concat = 'hello'
    . ' '
    . 'world';

$math = $a
    + $b
    - $c;

$nested = $a
    ? ($b
        ? 'b'
        : 'c')
    : 'd';

$chainedBranch = $useDouble
    ? $obj
        ->foo()
        ->bar()
    : $other
        ->baz();

$inArray = [
    'k' => $useDouble
        ? 'yes'
        : 'no',
    'neg' => [
        -1,
        -2,
    ],
];

if (
    $a
    && $b
    || $c
) {
    $ok = $a
        && (
            $b
            || $c
        );
}

TPHP;

        assertPerCsFormatted($dirty, $expected, 'src/PerCsSection6Operators.tphp');
    });
});
