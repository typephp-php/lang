<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function methodSortTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function methodSortRemoveDir(string $dir): void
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

describe('Formatter: Class Method Visibility Sorting (`sort_methods`)', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('stably sorts methods by default true order (construct, magic, public, protected, private) keeping docblocks, attributes, trailing comments, and tphp syntax intact', function () {
        $dirty = <<<'TPHP'
<?php

class OrderService<T>
{
    use AuditTrait<T>;
    use LogTrait {
        LogTrait::log insteadof AuditTrait;
    }

    type OrderId = positive-int;

    public const int MAX = 10;

    public non-empty-string $label = 'init' {
        get => $this->label;
        set(non-empty-string $v) {
            $this->label = $v;
        }
    }

    /** Private helper one. */
    private function helperOne(): void {} // keep note

    protected function hookA(): array{id: OrderId}
    {
        return ['id' => 1];
    }

    #[Override]
    public function firstPublic<R>((T) => R $fn): R mutates <'ready'>
    {
        return $fn($this);
    }

    public function __toString(): string
    {
        return $this->label;
    }

    private function helperTwo(): void {}

    /**
     * Constructor doc.
     */
    #[Inject]
    public function __construct(public T $item) {}

    function implicitPublic(): void {}

    protected function hookB(): void {}
}
TPHP;

        $options = FormatOptions::fromConfigArray(
            FormatOptions::normalizeConfigArray(FormatOptions::defaultConfigArray(), ['sort_methods' => true]),
        );

        $formatted = Formatter::format($dirty, 'src/OrderService.tphp', options: $options);

        $posConstruct = (int) strpos($formatted, 'public function __construct(');
        $posDocConstruct = (int) strpos($formatted, 'Constructor doc.');
        $posToString = (int) strpos($formatted, 'public function __toString(');
        $posFirstPub = (int) strpos($formatted, 'public function firstPublic<R>');
        $posAttrFirstPub = (int) strpos($formatted, '#[Override]');
        $posImplicitPub = (int) strpos($formatted, 'function implicitPublic(');
        $posHookA = (int) strpos($formatted, 'protected function hookA(');
        $posHookB = (int) strpos($formatted, 'protected function hookB(');
        $posHelperOne = (int) strpos($formatted, 'private function helperOne(');
        $posDocHelperOne = (int) strpos($formatted, 'Private helper one.');
        $posHelperTwo = (int) strpos($formatted, 'private function helperTwo(');

        expect($posDocConstruct)->toBeLessThan($posConstruct)
            ->and($posConstruct)->toBeLessThan($posToString)
            ->and($posToString)->toBeLessThan($posAttrFirstPub)
            ->and($posAttrFirstPub)->toBeLessThan($posFirstPub)
            ->and($posFirstPub)->toBeLessThan($posImplicitPub)
            ->and($posImplicitPub)->toBeLessThan($posHookA)
            ->and($posHookA)->toBeLessThan($posHookB)
            ->and($posHookB)->toBeLessThan($posDocHelperOne)
            ->and($posDocHelperOne)->toBeLessThan($posHelperOne)
            ->and($posHelperOne)->toBeLessThan($posHelperTwo)
            ->and($formatted)->toContain('private function helperOne(): void {} // keep note')
            ->and(Formatter::format($formatted, 'src/OrderService.tphp', options: $options))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/OrderService.tphp')))->not()->toBeNull()
        ;
    });

    test('supports custom visibility/static/lifecycle orders including private __construct', function () {
        $src = <<<'TPHP'
<?php

class Factory
{
    private function helper(): void {}

    public function instanceMethod(): void {}

    private function __construct() {}

    public static function create(): self
    {
        return new self();
    }

    protected static function boot(): void {}

    protected function init(): void {}

    public function __destruct() {}
}
TPHP;

        $custom = new FormatOptions(sortMethods: [
            'construct',
            'destruct',
            'public_static',
            'public',
            'protected_static',
            'protected',
            'private',
        ]);

        $formatted = Formatter::format($src, 'src/Factory.tphp', options: $custom);

        $order = [
            (int) strpos($formatted, 'private function __construct()'),
            (int) strpos($formatted, 'public function __destruct()'),
            (int) strpos($formatted, 'public static function create()'),
            (int) strpos($formatted, 'public function instanceMethod()'),
            (int) strpos($formatted, 'protected static function boot()'),
            (int) strpos($formatted, 'protected function init()'),
            (int) strpos($formatted, 'private function helper()'),
        ];

        $sortedOrder = $order;
        sort($sortedOrder);

        expect($order)->toBe($sortedOrder)
            ->and(Formatter::format($formatted, 'src/Factory.tphp', options: $custom))->toBe($formatted)
        ;

        $visOnly = new FormatOptions(sortMethods: ['public', 'protected', 'private']);
        $visFormatted = Formatter::format($src, 'src/Factory.tphp', options: $visOnly);
        expect((int) strpos($visFormatted, 'public function instanceMethod()'))
            ->toBeLessThan((int) strpos($visFormatted, 'private function __construct()'))
        ;
    });

    test('respects section comment dividers and interleaved properties as safe barriers and sorts interfaces, traits, enums, and nested anonymous classes', function () {
        $src = <<<'TPHP'
<?php

enum Status: string
{
    case Active = 'active';
    case Archived = 'archived';

    private function format(): string
    {
        return $this->value;
    }

    public function label(): string
    {
        return $this->format();
    }
}

class WithBarriersAndAnon
{
    private function firstPriv(): void {}

    public function firstPub(): void
    {
        $nested = new class {
            private function innerPriv(): void {}

            public function innerPub(): void {}
        };
    }

    // --- Section 2 ---

    private function secondPriv(): void {}

    public function secondPub(): void {}

    public int $midProp = 1;

    private function thirdPriv(): void {}

    public function thirdPub(): void {}
}
TPHP;

        $options = new FormatOptions(sortMethods: ['public', 'protected', 'private']);
        $formatted = Formatter::format($src, 'src/Barriers.tphp', options: $options);

        expect((int) strpos($formatted, 'public function label()'))
            ->toBeLessThan((int) strpos($formatted, 'private function format()'))
            ->and((int) strpos($formatted, 'public function innerPub()'))
            ->toBeLessThan((int) strpos($formatted, 'private function innerPriv()'))
            ->and((int) strpos($formatted, 'public function firstPub()'))
            ->toBeLessThan((int) strpos($formatted, 'private function firstPriv()'))
            ->and((int) strpos($formatted, 'private function firstPriv()'))
            ->toBeLessThan((int) strpos($formatted, '// --- Section 2 ---'))
            ->and((int) strpos($formatted, '// --- Section 2 ---'))
            ->toBeLessThan((int) strpos($formatted, 'public function secondPub()'))
            ->and((int) strpos($formatted, 'public function secondPub()'))
            ->toBeLessThan((int) strpos($formatted, 'private function secondPriv()'))
            ->and((int) strpos($formatted, 'private function secondPriv()'))
            ->toBeLessThan((int) strpos($formatted, 'public int $midProp = 1;'))
            ->and((int) strpos($formatted, 'public int $midProp = 1;'))
            ->toBeLessThan((int) strpos($formatted, 'public function thirdPub()'))
            ->and((int) strpos($formatted, 'public function thirdPub()'))
            ->toBeLessThan((int) strpos($formatted, 'private function thirdPriv()'))
            ->and(Formatter::format($formatted, 'src/Barriers.tphp', options: $options))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/Barriers.tphp')))->not()->toBeNull()
        ;
    });

    test('works end-to-end via tphp fmt config and ProxyServer formatting while staying disabled during rangeFormatting', function () {
        $projectDir = methodSortTempDir('tphp-msort-proj');
        $shadowDir = methodSortTempDir('tphp-msort-shadow');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/typephp.php', <<<'PHP'
<?php

return [
    'lang' => [
        'paths' => ['src/**'],
        'fmt' => [
            'sort_methods' => ['public', 'protected', 'private'],
        ],
    ],
];
PHP);

            $src = <<<'TPHP'
<?php

class Service
{
    private function b(): int
    {
        $x=1+2;

        return $x;
    }

    public function a(): int
    {
        return 1;
    }
}

TPHP;

            $file = $projectDir . '/src/Service.tphp';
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
                'id' => 60,
                'method' => 'textDocument/rangeFormatting',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => [
                        'start' => ['line' => 6, 'character' => 0],
                        'end' => ['line' => 6, 'character' => 15],
                    ],
                    'options' => ['tabSize' => 4, 'insertSpaces' => true],
                ],
            ]);

            $rangeRes = end($clientInbox);
            expect($rangeRes['result'])->toHaveCount(1)
                ->and($rangeRes['result'][0]['range']['start']['line'])->toBe(6)
                ->and($rangeRes['result'][0]['newText'])->toBe('        $x = 1 + 2;')
            ;

            Config::setProjectRoot($projectDir);
            expect(CommandRunner::run(['fmt', '--no-progress'], $out, $err))->toBe(0);

            $afterCli = (string) file_get_contents($file);
            expect((int) strpos($afterCli, 'public function a()'))
                ->toBeLessThan((int) strpos($afterCli, 'private function b()'))
                ->and($afterCli)->toContain('$x = 1 + 2;')
            ;
        } finally {
            fclose($out);
            fclose($err);
            methodSortRemoveDir($shadowDir);
            methodSortRemoveDir($projectDir);
        }
    });
});
