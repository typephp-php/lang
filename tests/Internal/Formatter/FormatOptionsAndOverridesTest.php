<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Formatter\ImportSorter;
use TypePHP\Lang\Internal\Formatter\NewParenSimplifier;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function fmtOptTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function fmtOptRemoveDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (! ($item instanceof SplFileInfo)) {
            continue;
        }
        $path = $item->getPathname();
        $useRmdir = \DIRECTORY_SEPARATOR === '\\'
            ? ($item->isDir() || ($item->isLink() && ! is_file($path)))
            : (! $item->isLink() && $item->isDir());

        if ($useRmdir) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

describe('Formatter Config (`lang.fmt`), Memoization & Opinionated Overrides', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('Config exposes PER-CS defaults, memoizes FormatOptions, merges partial overrides, and blocks extension overrides', function () {
        $tmpDir = fmtOptTempDir('tphp-fmt-cfg');

        try {
            $extClass = 'TestFmtExt_' . bin2hex(random_bytes(4));
            eval(<<<PHP
final class {$extClass} implements \\TypePHP\\Extension\\ExtensionInterface
{
    public function getConfig(): array
    {
        return [
            'lang' => [
                'paths' => ['vendor/acme/lib/src/**'],
                'fmt' => [
                    'indent_size' => 2,
                    'short_closure_space' => true,
                    'sort_imports' => 'alpha',
                ],
            ],
        ];
    }
}
PHP);

            file_put_contents($tmpDir . '/typephp.php', <<<PHP
<?php

return [
    'extensions' => ['{$extClass}'],
    'lang' => [
        'paths' => ['src/**'],
    ],
];
PHP);

            Config::setProjectRoot($tmpDir);

            expect(Config::getFmt())->toBe([
                'indent_size' => 4,
                'use_tabs' => false,
                'max_line_length' => 120,
                'multiline_semicolon' => 'same_line',
                'short_closure_space' => false,
                'not_operator_space' => true,
                'blank_line_between_enum_cases' => false,
                'blank_line_between_constants' => true,
                'blank_line_between_properties' => true,
                'multiline_docblocks' => false,
                'sort_imports' => false,
                'new_without_parentheses' => false,
                'sort_methods' => false,
                'sort_properties' => false,
                'exclude' => [],
            ]);

            $opts1 = Config::getFormatOptions();
            $opts2 = Config::getFormatOptions();
            expect($opts1)->toBe($opts2);

            Lang::setConfig([
                'fmt' => [
                    'indent_size' => 2,
                    'short_closure_space' => true,
                    'sort_imports' => true,
                ],
            ]);

            $opts3 = Config::getFormatOptions();
            expect($opts3)->not()->toBe($opts1)
                ->and($opts3->tabSize)->toBe(2)
                ->and($opts3->shortClosureSpace)->toBeTrue()
                ->and($opts3->sortImports)->toBe('alpha')
                ->and($opts3->blankLineBetweenEnumCases)->toBeFalse()
                ->and(Config::getFormatOptions())->toBe($opts3)
            ;

            Lang::setConfig([
                'fmt' => [
                    'blank_line_between_enum_cases' => true,
                    'new_without_parentheses' => 'auto',
                ],
            ]);

            $opts4 = Config::getFormatOptions();
            expect($opts4->tabSize)->toBe(2)
                ->and($opts4->shortClosureSpace)->toBeTrue()
                ->and($opts4->sortImports)->toBe('alpha')
                ->and($opts4->blankLineBetweenEnumCases)->toBeTrue()
                ->and($opts4->newWithoutParentheses)->toBe('auto')
                ->and($opts4->shouldRemoveNewParentheses(80300))->toBeFalse()
                ->and($opts4->shouldRemoveNewParentheses(80400))->toBeTrue()
            ;

            $alwaysOn = new FormatOptions(newWithoutParentheses: true);
            $alwaysOff = new FormatOptions(newWithoutParentheses: false);
            expect($alwaysOn->shouldRemoveNewParentheses(80300))->toBeTrue()
                ->and($alwaysOff->shouldRemoveNewParentheses(80500))->toBeFalse()
            ;
        } finally {
            fmtOptRemoveDir($tmpDir);
        }
    });

    test('FormatOptions::forProjectRoot() memoizes by mtime, reloads live edits, and balances explicit indent config vs editor fallbacks', function () {
        $tmpDir = fmtOptTempDir('tphp-fmt-memo');

        try {
            $configFile = $tmpDir . '/typephp.php';
            file_put_contents($configFile, <<<'PHP'
<?php

return [
    'lang' => [
        'fmt' => [
            'short_closure_space' => true,
        ],
    ],
];
PHP);
            touch($configFile, time() - 60);

            $withEditorFallback = FormatOptions::forProjectRoot($tmpDir, fallbackTabSize: 2, fallbackInsertSpaces: false);
            expect($withEditorFallback->shortClosureSpace)->toBeTrue()
                ->and($withEditorFallback->tabSize)->toBe(2)
                ->and($withEditorFallback->insertSpaces)->toBeFalse()
            ;

            $sameMemo = FormatOptions::forProjectRoot($tmpDir);
            expect($sameMemo)->toBe(FormatOptions::forProjectRoot($tmpDir));

            file_put_contents($configFile, <<<'PHP'
<?php

return [
    'lang' => [
        'fmt' => [
            'indent_size' => 2,
            'use_tabs' => true,
            'multiline_docblocks' => true,
        ],
    ],
];
PHP);
            touch($configFile, time() + 10);

            $reloaded = FormatOptions::forProjectRoot($tmpDir, fallbackTabSize: 8, fallbackInsertSpaces: true);
            expect($reloaded->shortClosureSpace)->toBeFalse()
                ->and($reloaded->multilineDocblocks)->toBeTrue()
                ->and($reloaded->tabSize)->toBe(2)
                ->and($reloaded->insertSpaces)->toBeFalse()
            ;
        } finally {
            fmtOptRemoveDir($tmpDir);
        }
    });

    test('applies short_closure_space, not_operator_space, blank_line_between_enum_cases, and multiline_docblocks cleanly and idempotently', function () {
        $src = <<<'TPHP'
<?php

/** Short class summary. */
enum Status: string
{
    case Draft = 'draft';
    case Paid = 'paid';
    case Void = 'void';

    /** @return bool */
    public function fn(): bool
    {
        $arrow = fn(int $x): int => $x;
        $staticArrow = static fn(int $x): int => $x;
        $genericArrow = fn<T>(T $x): T => $x;
        $multi = fn(int $x): int {
            return $x;
        };
        $inline = /** @var int */ $arrow(1);
        $this->fn();

        return ! $inline;
    }
}
TPHP;

        $options = new FormatOptions(
            shortClosureSpace: true,
            notOperatorSpace: false,
            blankLineBetweenEnumCases: true,
            multilineDocblocks: true,
        );

        $formatted = Formatter::format($src, 'src/Overrides.tphp', options: $options);

        $expected = <<<'TPHP'
<?php

/**
 * Short class summary.
 */
enum Status: string
{
    case Draft = 'draft';

    case Paid = 'paid';

    case Void = 'void';

    /**
     * @return bool
     */
    public function fn(): bool
    {
        $arrow = fn (int $x): int => $x;
        $staticArrow = static fn (int $x): int => $x;
        $genericArrow = fn<T>(T $x): T => $x;
        $multi = fn (int $x): int {
            return $x;
        };
        $inline = /** @var int */ $arrow(1);
        $this->fn();

        return !$inline;
    }
}

TPHP;

        expect($formatted)->toBe($expected)
            ->and(Formatter::format($formatted, 'src/Overrides.tphp', options: $options))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/Overrides.tphp')))->not()->toBeNull()
        ;
    });

    test('ImportSorter sorts class/function/const imports alphabetically or by length, handles group use, braced namespaces, comments, and leaves closure/trait use untouched', function () {
        $dirty = <<<'TPHP'
<?php

namespace App\Demo;

use function Foo\zebra;
use const Foo\Z_LIMIT;
use Zoo\Service; // keep with Zoo
use \DateTimeImmutable;
use App\Alpha;
use Foo\Group\{Zeta, Beta, function zFn, function aFn, const Z_C, const A_C};
use const Foo\A_LIMIT;
use function Foo\alpha;

// Separate section
use Second\Beta;
use Second\Alpha;

class Worker
{
    use ZTrait;
    use ATrait;

    public function run(int $b, int $a): Closure
    {
        return function () use ($b, $a): int {
            return $b + $a;
        };
    }
}
TPHP;

        $alpha = Formatter::format($dirty, 'src/Imports.tphp', options: new FormatOptions(sortImports: 'alpha'));

        expect($alpha)->toContain(<<<'PHP'
use App\Alpha;
use \DateTimeImmutable;
use Foo\Group\{Beta, Zeta, function aFn, function zFn, const A_C, const Z_C};
use Zoo\Service; // keep with Zoo

use function Foo\alpha;
use function Foo\zebra;

use const Foo\A_LIMIT;
use const Foo\Z_LIMIT;

// Separate section
use Second\Alpha;
use Second\Beta;
PHP)
            ->and($alpha)->toContain("    use ZTrait;\n    use ATrait;")
            ->and($alpha)->toContain('return function () use ($b, $a): int {')
            ->and(Formatter::format($alpha, 'src/Imports.tphp', options: new FormatOptions(sortImports: 'alpha')))->toBe($alpha)
        ;

        $byLenInput = "<?php\n\nuse VeryLong\\Namespace\\Service;\nuse App\\A;\nuse Mid\\Box;\n";
        $byLen = ImportSorter::sort($byLenInput, 'length');
        expect($byLen)->toBe("<?php\n\nuse App\\A;\nuse Mid\\Box;\nuse VeryLong\\Namespace\\Service;\n");

        $braced = <<<'TPHP'
<?php

namespace First {
    use Zoo\Z;
    use Alpha\A;
}

namespace Second {
    use Beta\B;
    use Alpha\A;
}
TPHP;

        $bracedSorted = ImportSorter::sort($braced, 'alpha');
        expect($bracedSorted)->toContain("namespace First {\n    use Alpha\\A;\n    use Zoo\\Z;\n}")
            ->and($bracedSorted)->toContain("namespace Second {\n    use Alpha\\A;\n    use Beta\\B;\n}")
        ;
    });

    test('NewParenSimplifier unwraps dereferenced new expressions (inserting () when omitted) while preserving unsafe or non-dereferenced forms', function () {
        $dirty = <<<'TPHP'
<?php

class Demo
{
    public function run(string $cls, object $obj, ?object $other): array
    {
        $a = (new Foo())->bar();
        $b = (new Foo)->bar();
        $c = (new Foo)->prop;
        $d = (new Foo)[0];
        $e = (new Foo)(42);
        $f = (new Foo)::CONST_VAL;
        $g = (new Foo)?->bar();
        $h = (new Box<int>(1))->get();
        $i = (new Box<int>)->get();
        $j = (new $cls)->run();
        $k = (new ($cls))->run();
        $l = (new Outer((new Inner)->val()))->run();
        $m = (new class {
            public function hi(): int
            {
                return 1;
            }
        })->hi();

        // Must remain untouched:
        $keepCall = foo(new Bar())->baz();
        $keepClone = clone(new Bar())->baz();
        $keepPropCls = (new $obj->cls())->run();
        $keepBare = (new Foo());
        $keepDoc = (/** @var Box<int> */ new Box(1))->get();
        $keepCompound = (new Foo() ?? $other)->run();

        return(new Foo)->items();
    }
}
TPHP;

        $options = new FormatOptions(newWithoutParentheses: true);
        $formatted = Formatter::format($dirty, 'src/NewNoParens.tphp', options: $options);

        expect($formatted)->toContain('$a = new Foo()->bar();')
            ->and($formatted)->toContain('$b = new Foo()->bar();')
            ->and($formatted)->toContain('$c = new Foo()->prop;')
            ->and($formatted)->toContain('$d = new Foo()[0];')
            ->and($formatted)->toContain('$e = new Foo()(42);')
            ->and($formatted)->toContain('$f = new Foo()::CONST_VAL;')
            ->and($formatted)->toContain('$g = new Foo()?->bar();')
            ->and($formatted)->toContain('$h = new Box<int>(1)->get();')
            ->and($formatted)->toContain('$i = new Box<int>()->get();')
            ->and($formatted)->toContain('$j = new $cls()->run();')
            ->and($formatted)->toContain('$k = new ($cls)()->run();')
            ->and($formatted)->toContain('$l = new Outer(new Inner()->val())->run();')
            ->and($formatted)->toContain("        \$m = new class {\n            public function hi(): int\n            {\n                return 1;\n            }\n        }->hi();")
            ->and($formatted)->toContain('$keepCall = foo(new Bar())->baz();')
            ->and($formatted)->toContain('$keepClone = clone(new Bar())->baz();')
            ->and($formatted)->toContain('$keepPropCls = (new $obj->cls())->run();')
            ->and($formatted)->toContain('$keepBare = (new Foo());')
            ->and($formatted)->toContain('$keepDoc = (/** @var Box<int> */ new Box(1))->get();')
            ->and($formatted)->toContain('$keepCompound = (new Foo() ?? $other)->run();')
            ->and($formatted)->toContain('return new Foo()->items();')
            ->and(Formatter::format($formatted, 'src/NewNoParens.tphp', options: $options))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/NewNoParens.tphp')))->not()->toBeNull()
        ;

        expect(NewParenSimplifier::simplify("<?php\nreturn(new Foo)->bar();\n"))
            ->toBe("<?php\nreturn new Foo()->bar();\n")
        ;
    });

    test('FmtCommand honors typephp.php lang.fmt and lets CLI --tab-size / --tabs override configured indentation', function () {
        $tmpDir = fmtOptTempDir('tphp-fmt-cmd-cfg');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php

return [
    'lang' => [
        'paths' => ['src/**'],
        'fmt' => [
            'indent_size' => 2,
            'short_closure_space' => true,
            'sort_imports' => 'alpha',
            'new_without_parentheses' => true,
        ],
    ],
];
PHP);

            $file = $tmpDir . '/src/App.tphp';
            file_put_contents($file, "<?php\nuse Zoo\\Z;\nuse Alpha\\A;\nfunction demo(): mixed{\n\$f=fn(int \$x):int=>\$x;\nreturn (new Box)->get();\n}\n");

            Config::setProjectRoot($tmpDir);

            expect(CommandRunner::run(['fmt', '--no-progress'], $out, $err))->toBe(0);
            $afterConfigFmt = (string) file_get_contents($file);

            expect($afterConfigFmt)->toContain("use Alpha\\A;\nuse Zoo\\Z;")
                ->and($afterConfigFmt)->toContain('  $f = fn (int $x): int => $x;')
                ->and($afterConfigFmt)->toContain('  return new Box()->get();')
            ;

            expect(CommandRunner::run(['fmt', '--no-progress', '--tabs'], $out, $err))->toBe(0);
            $afterTabsOverride = (string) file_get_contents($file);

            expect($afterTabsOverride)->toContain("\t\$f = fn (int \$x): int => \$x;");
        } finally {
            fclose($out);
            fclose($err);
            fmtOptRemoveDir($tmpDir);
        }
    });

    test('ProxyServer applies project lang.fmt on full formatting and disables sort_imports during rangeFormatting', function () {
        $projectDir = fmtOptTempDir('tphp-fmt-lsp-proj');
        $shadowDir = fmtOptTempDir('tphp-fmt-lsp-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/typephp.php', <<<'PHP'
<?php

return [
    'lang' => [
        'fmt' => [
            'short_closure_space' => true,
            'sort_imports' => 'alpha',
        ],
    ],
];
PHP);

            $file = $projectDir . '/src/Sample.tphp';
            $src = "<?php\n\nuse Zoo\\Z;\nuse Alpha\\A;\n\nfunction demo(): Closure\n{\n    return fn(int \$x): int => \$x;\n}\n";
            file_put_contents($file, $src);

            /** @var list<array<string, mixed>> $clientInbox */
            $clientInbox = [];
            $proxy = new ProxyServer(
                sendToClient: static function (array $msg) use (&$clientInbox): void {
                    $clientInbox[] = $msg;
                },
                sendToUpstream: static function (array $msg): void {
                },
                workspace: new ShadowWorkspace($projectDir, $shadowDir),
            );

            $uri = UriMapper::pathToUri($file);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($projectDir)],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $src],
                ],
            ]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 50,
                'method' => 'textDocument/rangeFormatting',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => [
                        'start' => ['line' => 7, 'character' => 0],
                        'end' => ['line' => 7, 'character' => 33],
                    ],
                    'options' => ['tabSize' => 4, 'insertSpaces' => true],
                ],
            ]);

            $rangeRes = end($clientInbox);
            expect($rangeRes['id'])->toBe(50)
                ->and($rangeRes['result'])->toHaveCount(1)
                ->and($rangeRes['result'][0]['range']['start']['line'])->toBe(7)
                ->and($rangeRes['result'][0]['newText'])->toBe('    return fn (int $x): int => $x;')
            ;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 51,
                'method' => 'textDocument/formatting',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'options' => ['tabSize' => 4, 'insertSpaces' => true],
                ],
            ]);

            $fullRes = end($clientInbox);
            expect($fullRes['id'])->toBe(51)
                ->and($fullRes['result'])->toHaveCount(1)
                ->and($fullRes['result'][0]['newText'])->toContain("use Alpha\\A;\nuse Zoo\\Z;")
                ->and($fullRes['result'][0]['newText'])->toContain('return fn (int $x): int => $x;')
            ;
        } finally {
            fmtOptRemoveDir($shadowDir);
            fmtOptRemoveDir($projectDir);
        }
    });

    test('lang.fmt.exclude skips matching files in CLI and LSP formatting without affecting Builder::build() or cacheHash()', function () {
        $projectDir = fmtOptTempDir('tphp-fmt-excl-proj');
        $shadowDir = fmtOptTempDir('tphp-fmt-excl-shadow');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            $optsWithout = new FormatOptions(exclude: []);
            $optsWith = new FormatOptions(exclude: ['src/Generated/**']);
            expect($optsWith->cacheHash())->toBe($optsWithout->cacheHash());

            mkdir($projectDir . '/src/Generated', 0777, true);
            file_put_contents($projectDir . '/typephp.php', <<<'PHP'
<?php

return [
    'lang' => [
        'paths' => ['src/**'],
        'out_dir' => 'dist',
        'fmt' => [
            'exclude' => ['src/Generated/**'],
        ],
    ],
];
PHP);

            $dirtyKeep = $projectDir . '/src/App.tphp';
            $dirtySkip = $projectDir . '/src/Generated/Skip.tphp';
            $uglyKeep = "<?php\n\$a=1;\n";
            $uglySkip = "<?php\n\$b=2;\n";

            file_put_contents($dirtyKeep, $uglyKeep);
            file_put_contents($dirtySkip, $uglySkip);

            Config::setProjectRoot($projectDir);

            // Project-wide format formats App.tphp and skips Generated/Skip.tphp
            expect(CommandRunner::run(['fmt', '--no-cache', '--no-progress'], $out, $err))->toBe(0)
                ->and((string) file_get_contents($dirtyKeep))->toBe("<?php\n\n\$a = 1;\n")
                ->and((string) file_get_contents($dirtySkip))->toBe($uglySkip)
            ;

            // Directory check and explicit single-file target still respect lang.fmt.exclude
            expect(CommandRunner::run(['fmt', '--check', '--no-cache', '--no-progress', $projectDir . '/src'], $out, $err))->toBe(0)
                ->and(CommandRunner::run(['fmt', '--no-cache', '--no-progress', $dirtySkip], $out, $err))->toBe(0)
                ->and((string) file_get_contents($dirtySkip))->toBe($uglySkip)
            ;

            // Builder::build() is unaffected by lang.fmt.exclude
            $build = Builder::build(incremental: false, runHooks: false);
            expect($build['compiled'])->toBe(2)
                ->and(is_file($projectDir . '/dist/src/Generated/Skip.php'))->toBeTrue()
            ;

            // ProxyServer returns [] edits for excluded files on formatting and rangeFormatting
            /** @var list<array<string, mixed>> $clientInbox */
            $clientInbox = [];
            $proxy = new ProxyServer(
                sendToClient: static function (array $msg) use (&$clientInbox): void {
                    $clientInbox[] = $msg;
                },
                sendToUpstream: static function (array $msg): void {
                },
                workspace: new ShadowWorkspace($projectDir, $shadowDir),
            );

            $uri = UriMapper::pathToUri($dirtySkip);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($projectDir)],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $uglySkip],
                ],
            ]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 60,
                'method' => 'textDocument/formatting',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'options' => ['tabSize' => 4, 'insertSpaces' => true],
                ],
            ]);
            $fullRes = end($clientInbox);
            expect($fullRes['id'])->toBe(60)
                ->and($fullRes['result'])->toBe([])
            ;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 61,
                'method' => 'textDocument/rangeFormatting',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => [
                        'start' => ['line' => 1, 'character' => 0],
                        'end' => ['line' => 1, 'character' => 5],
                    ],
                    'options' => ['tabSize' => 4, 'insertSpaces' => true],
                ],
            ]);
            $rangeRes = end($clientInbox);
            expect($rangeRes['id'])->toBe(61)
                ->and($rangeRes['result'])->toBe([])
            ;
        } finally {
            fclose($out);
            fclose($err);
            fmtOptRemoveDir($shadowDir);
            fmtOptRemoveDir($projectDir);
        }
    });

    test('supports blank_line_between_constants and blank_line_between_properties (default true, false collapses consecutive bare members)', function () {
        $src = <<<'TPHP'
<?php

class ConfigModel
{
    public const int A = 1;

    private const positive-int B = 2; // note

    const C = 3;

    /** Separate doc. */
    public const D = 4;

    private int $z = 1;

    public class-string $driver;

    var $legacy = 2; // keep

    public private(set) string $id = 'x';

    /** Separate prop doc. */
    public static-closure $cb;

    public string $hooked { get => $this->id; }

    public int $afterHook = 3;

    public function run(): void {}
}
TPHP;

        $defaultFmt = Formatter::format($src, 'src/ConfigModel.tphp');
        expect($defaultFmt)->toContain("public const int A = 1;\n\n    private const positive-int B = 2; // note\n\n    const C = 3;")
            ->and($defaultFmt)->toContain("private int \$z = 1;\n\n    public class-string \$driver;\n\n    var \$legacy = 2; // keep")
        ;

        $compactOpts = new FormatOptions(
            blankLineBetweenConstants: false,
            blankLineBetweenProperties: false,
            sortProperties: ['public', 'protected', 'private'],
        );
        $compact = Formatter::format($src, 'src/ConfigModel.tphp', options: $compactOpts);

        expect($compact)->toContain("    public const int A = 1;\n    private const positive-int B = 2; // note\n    const C = 3;\n\n    /** Separate doc. */\n    public const D = 4;")
            ->and($compact)->toContain("    public class-string \$driver;\n    var \$legacy = 2; // keep\n    public private(set) string \$id = 'x';\n\n    /** Separate prop doc. */\n    public static-closure \$cb;\n    public string \$hooked { get => \$this->id; }\n\n    public int \$afterHook = 3;\n    private int \$z = 1;")
            ->and($compact)->toContain("    private int \$z = 1;\n\n    public function run(): void {}")
            ->and(Formatter::format($compact, 'src/ConfigModel.tphp', options: $compactOpts))->toBe($compact)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($compact, 'src/ConfigModel.tphp')))->not()->toBeNull()
            ->and((new FormatOptions())->cacheHash())->not()->toBe($compactOpts->cacheHash())
        ;
    });
});
