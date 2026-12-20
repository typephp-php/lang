<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Lsp\UnusedTemplateChecker;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

describe('Transpiler: Multi-Line Auto-Capturing Short Closures (fn (...) { ... })', function () {
    test('captures outer variables by value with zero line drift, respecting return types, generics, static, and by-ref', function () {
        $tphp = <<<'TPHP'
<?php

function run(string $prefix, int $base): array
{
    $greet = fn (non-empty-string $name): non-empty-string {
        $msg = $prefix . $name;

        return $msg;
    };

    $add = static fn (int $n): int {
        return $n + $base;
    };

    $pure = fn (int $x): int {
        $double = $x * 2;

        return $double;
    };

    $id = fn<T>(T $v): T {
        return $v;
    };

    $shape = fn (int $x): array{val: int} {
        return ['val' => $x + $base];
    };

    return [$greet('Ada'), $add(5), $pure(3), $id('ok'), $shape(1)];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/MultiFn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param non-empty-string $name @return non-empty-string */ function (string $name) use ($prefix): string {')
            ->and($php)->toContain('static function (int $n) use ($base): int {')
            ->and($php)->toContain('function (int $x): int {')
            ->and($php)->not()->toContain('use ($double)')
            ->and($php)->toContain('/** @template T @param T $v @return T */ function(mixed $v): mixed {')
            ->and($php)->toContain('/** @return array{val: int} */ function (int $x) use ($base): array {')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);
        expect(run('Hi, ', 10))->toBe(['Hi, Ada', 15, 6, 'ok', ['val' => 11]]);
    });

    test('handles nested fn bubbling, nested long function isolation, $this, superglobals, foreach, catch, destructuring, and interpolation', function () {
        $tphp = <<<'TPHP'
<?php

class CaptureHost
{
    public string $tag = 'host';

    public function build(int $a, int $b, string $prop): Closure
    {
        $items = [1, 2];

        return fn (int $c): Closure {
            return fn (int $d): array {
                $local = $a + $b + $c + $d;
                $sum = 0;
                foreach ($items as $item) {
                    $sum += $item;
                }
                try {
                    [$first, $second] = [$local, $sum];
                } catch (\Throwable $e) {
                    $first = 0;
                    $second = 0;
                }

                $isolated = function () {
                    return $_SERVER['REQUEST_METHOD'] ?? '';
                };

                $text = "{$this->tag}:{$this->$prop}";

                return ['first' => $first, 'second' => $second, 'text' => $text];
            };
        };
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/NestedFn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('function (int $c) use ($a, $b, $items, $prop): Closure {')
            ->and($php)->toContain('function (int $d) use ($a, $b, $c, $items, $prop): array {')
            ->and(substr_count($php, ' use ('))->toBe(2)
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);
        $host = new CaptureHost();
        $res = ($host->build(1, 2, 'tag')(3))(4);
        expect($res)->toBe(['first' => 10, 'second' => 3, 'text' => 'host:host']);
    });

    test('does not emit spurious use() for conditional locals or undefined typos, supports body type aliases, and rejects explicit use()', function () {
        $tphp = <<<'TPHP'
<?php

function safeCond(bool $ok, string $prefix): ?string
{
    $fn = fn (Row $row): ?string {
        type Row = array{name: non-empty-string};
        if ($ok) {
            $result = $prefix . $row['name'];

            return $result;
        }

        return null;
    };

    return $fn(['name' => 'Ada']);
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/SafeCond.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param Row $row @phpstan-type Row array{name: non-empty-string} */ function (array $row) use ($ok, $prefix): ?string {')
            ->and(substr_count($php, ' use ('))->toBe(1)
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        expect(static fn () => Transpiler::transpile(
            "<?php\n\$f = fn (int \$x) use (\$y): int { return \$x; };\n",
            'src/BadUse.tphp',
        ))->toThrow(TranspileError::class, 'Explicit `use (...)` is not allowed');
    });

    test('maintains parity across Formatter, GenericArityChecker, and UnusedTemplateChecker', function () {
        $src = <<<'TPHP'
<?php

class Plain {}

$f = fn<T>(Plain<int> $x): int {
    return 1;
};
TPHP;

        $formatted = Formatter::format($src, 'src/ParityFn.tphp');
        expect($formatted)->toContain('$f = fn<T>(Plain<int> $x): int {')
            ->and(Formatter::format($formatted, 'src/ParityFn.tphp'))->toBe($formatted)
        ;

        expect(GenericArityChecker::check($src, 'src/ParityFn.tphp'))->toHaveCount(1)
            ->and(UnusedTemplateChecker::check($src))->toHaveCount(1)
        ;
    });
});
