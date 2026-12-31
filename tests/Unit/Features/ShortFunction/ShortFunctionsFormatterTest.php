<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Formatter\ClassMethodSorter;
use TypePHP\Lang\Internal\Formatter\ClassPropertySorter;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

describe('Formatter & Sorters: Short Functions (function ... => expr;)', function () {
    test('1. formats top-level and class short functions with blank-line separation, match bodies, and idempotency', function () {
        $src = <<<'TPHP'
<?php
function add(int $a,int $b):int=>$a+$b;
function mul(int $a,int $b):int=>$a*$b;
class Calc
{
    public function zero():int=>0;
    public function describe(int $n):string=>match($n){
        1=>'one',
        default=>'other',
    };
    public function make():(int)=>string=>fn(int $x):string=>(string)$x;
}
TPHP;

        $formatted = Formatter::format($src);
        $reformatted = Formatter::format($formatted);

        expect($formatted)->toBe($reformatted)
            ->and($formatted)->toContain("function add(int \$a, int \$b): int => \$a + \$b;\n\nfunction mul(int \$a, int \$b): int => \$a * \$b;")
            ->and($formatted)->toContain("    public function zero(): int => 0;\n\n    public function describe(int \$n): string => match (\$n) {\n        1 => 'one',\n        default => 'other',\n    };\n\n    public function make(): (int) => string => fn(int \$x): string => (string) \$x;")
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/FmtShortFn.tphp')))->not()->toBeNull()
        ;
    });

    test('2. wraps long short-function parameter lists when exceeding max_line_length', function () {
        $src = "<?php\n\nfunction computeLongTotal(int \$alphaValue, int \$betaValue, int \$gammaValue, int \$deltaValue): int => \$alphaValue + \$betaValue + \$gammaValue + \$deltaValue;\n";
        $opts = new FormatOptions(maxLineLength: 80);

        $formatted = Formatter::format($src, options: $opts);
        expect($formatted)->toBe(Formatter::format($formatted, options: $opts))
            ->and($formatted)->toContain("function computeLongTotal(\n    int \$alphaValue,\n    int \$betaValue,\n    int \$gammaValue,\n    int \$deltaValue,\n): int => \$alphaValue + \$betaValue + \$gammaValue + \$deltaValue;")
        ;
    });

    test('3. ClassMethodSorter sorts short methods alongside block and abstract methods', function () {
        $src = <<<'TPHP'
<?php

abstract class BaseService
{
    private function secret(): int => 1;

    abstract public function run(): int;

    public function label(): string => match ($this->secret()) {
        1 => 'one',
        default => 'other',
    };

    protected function helper(): int
    {
        return 2;
    }
}
TPHP;

        $sorted = ClassMethodSorter::sort($src, ['public', 'protected', 'private']);

        $pubRun = strpos($sorted, 'abstract public function run()');
        $pubLabel = strpos($sorted, 'public function label()');
        $protHelper = strpos($sorted, 'protected function helper()');
        $privSecret = strpos($sorted, 'private function secret()');

        expect($pubRun)->toBeInt()
            ->and($pubLabel)->toBeInt()
            ->and($protHelper)->toBeInt()
            ->and($privSecret)->toBeInt()
            ->and($pubRun)->toBeLessThan($pubLabel)
            ->and($pubLabel)->toBeLessThan($protHelper)
            ->and($protHelper)->toBeLessThan($privSecret)
        ;
    });

    test('4. ClassPropertySorter skips short methods with match bodies and properties initialized with short function closures', function () {
        $src = <<<'TPHP'
<?php

class Repo
{
    public function shortWithMatch(int $x): string => match ($x) {
        1 => 'a',
        default => 'b',
    };

    private \Closure $cb = function (int $n): int => $n + 1;

    public int $count = 0;

    private string $z = 'z';

    public string $a = 'a';
}
TPHP;

        $sorted = ClassPropertySorter::sort($src, ['public', 'private']);

        expect($sorted)->toContain("    public int \$count = 0;\n\n    public string \$a = 'a';\n\n    private \\Closure \$cb = function (int \$n): int => \$n + 1;\n\n    private string \$z = 'z';")
            ->and($sorted)->toContain('public function shortWithMatch(int $x): string => match ($x) {')
        ;
    });

    test('5. ClassMethodSorter sorts short methods containing single-character interpolated string delimiters', function () {
        $src = <<<'TPHP'
<?php

class Exporter
{
    private function formatColon(string $x): string => "{$x}:";

    private function formatSemi(string $x): string => "{$x};";

    public function ok(): int => 1;
}
TPHP;

        $sorted = ClassMethodSorter::sort($src, ['public', 'private']);

        $pubOk = strpos($sorted, 'public function ok()');
        $privColon = strpos($sorted, 'private function formatColon(');
        $privSemi = strpos($sorted, 'private function formatSemi(');

        expect($pubOk)->toBeInt()
            ->and($privColon)->toBeInt()
            ->and($privSemi)->toBeInt()
            ->and($pubOk)->toBeLessThan($privColon)
            ->and($privColon)->toBeLessThan($privSemi)
        ;
    });

    test('6. formats void and never short methods and arrow closures idempotently', function () {
        $src = <<<'TPHP'
<?php
class Logger
{
    public function push(string $item):void=>$this->items[]=$item;
    public function fail(string $msg):never=>throw new \RuntimeException($msg);
    public function wrap():\Closure=>fn(string $m):void=>$this->push($m);
}
TPHP;

        $formatted = Formatter::format($src);
        expect($formatted)->toBe(Formatter::format($formatted))
            ->and($formatted)->toContain('public function push(string $item): void => $this->items[] = $item;')
            ->and($formatted)->toContain('public function fail(string $msg): never => throw new \RuntimeException($msg);')
            ->and($formatted)->toContain('public function wrap(): \Closure => fn(string $m): void => $this->push($m);')
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/VoidFmt.tphp')))->not()->toBeNull()
        ;
    });
});
