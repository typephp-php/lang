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

function propSortTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function propSortRemoveDir(string $dir): void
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

describe('Formatter: Class Property Visibility Sorting (`sort_properties`)', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('stably sorts properties by default true order (public, protected, private) keeping docblocks, attributes, trailing comments, hooks, asymmetric visibility, and promoted params intact', function () {
        $dirty = <<<'TPHP'
<?php

class Account<T>
{
    use AuditTrait<T>;

    type AccountId = positive-int;

    public const int VERSION = 1;

    /** Internal cache. */
    private array<string, mixed> $cache = []; // keep note

    protected int $retries = 0;

    #[Inject]
    public readonly class-string $driver;

    private static-closure $fallback;

    public private(set) non-empty-string $id = 'init' {
        get => $this->id;
        set(non-empty-string $v) {
            $this->id = $v;
        }
    }

    private(set) string $shortAsym = 'ok';

    var $legacy = 1;

    protected array{a: int, b: string} $meta = ['a' => 1, 'b' => 'x'];

    public function __construct(
        private int $promotedPrivate,
        public int $promotedPublic,
    ) {}
}
TPHP;

        $options = FormatOptions::fromConfigArray(
            FormatOptions::normalizeConfigArray(FormatOptions::defaultConfigArray(), ['sort_properties' => true]),
        );

        $formatted = Formatter::format($dirty, 'src/Account.tphp', options: $options);

        $posDriver = (int) strpos($formatted, 'public readonly class-string $driver;');
        $posAttrDriver = (int) strpos($formatted, '#[Inject]');
        $posId = (int) strpos($formatted, 'public private(set) non-empty-string $id');
        $posShortAsym = (int) strpos($formatted, 'private(set) string $shortAsym');
        $posLegacy = (int) strpos($formatted, 'var $legacy = 1;');
        $posRetries = (int) strpos($formatted, 'protected int $retries = 0;');
        $posMeta = (int) strpos($formatted, 'protected array{a: int, b: string} $meta');
        $posCache = (int) strpos($formatted, 'private array<string, mixed> $cache = []; // keep note');
        $posDocCache = (int) strpos($formatted, 'Internal cache.');
        $posFallback = (int) strpos($formatted, 'private static-closure $fallback;');

        expect($posAttrDriver)->toBeLessThan($posDriver)
            ->and($posDriver)->toBeLessThan($posId)
            ->and($posId)->toBeLessThan($posShortAsym)
            ->and($posShortAsym)->toBeLessThan($posLegacy)
            ->and($posLegacy)->toBeLessThan($posRetries)
            ->and($posRetries)->toBeLessThan($posMeta)
            ->and($posMeta)->toBeLessThan($posDocCache)
            ->and($posDocCache)->toBeLessThan($posCache)
            ->and($posCache)->toBeLessThan($posFallback)
            ->and($formatted)->toContain("    public function __construct(\n        private int \$promotedPrivate,\n        public int \$promotedPublic,\n    ) {}")
            ->and(Formatter::format($formatted, 'src/Account.tphp', options: $options))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/Account.tphp')))->not()->toBeNull()
        ;
    });

    test('supports custom static and visibility bucket orders and keeps anonymous/closure/match/hook initializers intact', function () {
        $src = <<<'TPHP'
<?php

class ConfigBag
{
    private string $secret = 's';

    private static int $privStatic = 1;

    public int $instance = 2;

    protected static int $protStatic = 3;

    public static int $pubStatic = 4;

    protected Closure $cb = function (): int {
        return 1;
    };

    public Closure $multiFn = fn(int $x): int {
        return $x + 1;
    };

    public string $matched = match (1) {
        1 => 'one',
        default => 'other',
    };
}
TPHP;

        $custom = new FormatOptions(sortProperties: [
            'public_static',
            'protected_static',
            'private_static',
            'public',
            'protected',
            'private',
        ]);

        $formatted = Formatter::format($src, 'src/ConfigBag.tphp', options: $custom);

        $order = [
            (int) strpos($formatted, 'public static int $pubStatic'),
            (int) strpos($formatted, 'protected static int $protStatic'),
            (int) strpos($formatted, 'private static int $privStatic'),
            (int) strpos($formatted, 'public int $instance'),
            (int) strpos($formatted, 'public Closure $multiFn'),
            (int) strpos($formatted, 'public string $matched'),
            (int) strpos($formatted, 'protected Closure $cb'),
            (int) strpos($formatted, 'private string $secret'),
        ];

        $sortedOrder = $order;
        sort($sortedOrder);

        expect($order)->toBe($sortedOrder)
            ->and(Formatter::format($formatted, 'src/ConfigBag.tphp', options: $custom))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/ConfigBag.tphp')))->not()->toBeNull()
        ;
    });

    test('respects section comment dividers and interleaved methods/constants as barriers and sorts traits, interfaces, and nested anonymous classes', function () {
        $src = <<<'TPHP'
<?php

trait HasState
{
    private int $privTrait = 0;

    public int $pubTrait = 1;
}

class WithBarriersAndAnon
{
    private int $firstPriv = 1;

    public object $firstPub = new class {
        private int $innerPriv = 1;

        public int $innerPub = 2;
    };

    // --- Section 2 ---

    private int $secondPriv = 3;

    public int $secondPub = 4;

    public function divider(): void
    {
        $anon = new class {
            private string $z = 'z';

            public string $a = 'a';
        };
    }

    private int $thirdPriv = 5;

    public int $thirdPub = 6;
}
TPHP;

        $options = new FormatOptions(sortProperties: ['public', 'protected', 'private']);
        $formatted = Formatter::format($src, 'src/PropBarriers.tphp', options: $options);

        expect((int) strpos($formatted, 'public int $pubTrait'))
            ->toBeLessThan((int) strpos($formatted, 'private int $privTrait'))
            ->and((int) strpos($formatted, 'public object $firstPub'))
            ->toBeLessThan((int) strpos($formatted, 'private int $firstPriv'))
            ->and((int) strpos($formatted, 'public int $innerPub'))
            ->toBeLessThan((int) strpos($formatted, 'private int $innerPriv'))
            ->and((int) strpos($formatted, 'private int $firstPriv'))
            ->toBeLessThan((int) strpos($formatted, '// --- Section 2 ---'))
            ->and((int) strpos($formatted, '// --- Section 2 ---'))
            ->toBeLessThan((int) strpos($formatted, 'public int $secondPub'))
            ->and((int) strpos($formatted, 'public int $secondPub'))
            ->toBeLessThan((int) strpos($formatted, 'private int $secondPriv'))
            ->and((int) strpos($formatted, 'private int $secondPriv'))
            ->toBeLessThan((int) strpos($formatted, 'public function divider()'))
            ->and((int) strpos($formatted, 'public string $a'))
            ->toBeLessThan((int) strpos($formatted, 'private string $z'))
            ->and((int) strpos($formatted, 'public function divider()'))
            ->toBeLessThan((int) strpos($formatted, 'public int $thirdPub'))
            ->and((int) strpos($formatted, 'public int $thirdPub'))
            ->toBeLessThan((int) strpos($formatted, 'private int $thirdPriv'))
            ->and(Formatter::format($formatted, 'src/PropBarriers.tphp', options: $options))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/PropBarriers.tphp')))->not()->toBeNull()
        ;
    });

    test('works end-to-end via tphp fmt config and ProxyServer formatting while staying disabled during rangeFormatting', function () {
        $projectDir = propSortTempDir('tphp-psort-proj');
        $shadowDir = propSortTempDir('tphp-psort-shadow');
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
            'sort_properties' => ['public', 'protected', 'private'],
        ],
    ],
];
PHP);

            $src = <<<'TPHP'
<?php

class Dto
{
    private int $secret=1+2;

    public int $id = 1;
}

TPHP;

            $file = $projectDir . '/src/Dto.tphp';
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
                'id' => 70,
                'method' => 'textDocument/rangeFormatting',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => [
                        'start' => ['line' => 4, 'character' => 0],
                        'end' => ['line' => 4, 'character' => 28],
                    ],
                    'options' => ['tabSize' => 4, 'insertSpaces' => true],
                ],
            ]);

            $rangeRes = end($clientInbox);
            expect($rangeRes['result'])->toHaveCount(1)
                ->and($rangeRes['result'][0]['range']['start']['line'])->toBe(4)
                ->and($rangeRes['result'][0]['newText'])->toBe('    private int $secret = 1 + 2;')
            ;

            Config::setProjectRoot($projectDir);
            expect(CommandRunner::run(['fmt', '--no-progress'], $out, $err))->toBe(0);

            $afterCli = (string) file_get_contents($file);
            expect((int) strpos($afterCli, 'public int $id = 1;'))
                ->toBeLessThan((int) strpos($afterCli, 'private int $secret = 1 + 2;'))
            ;
        } finally {
            fclose($out);
            fclose($err);
            propSortRemoveDir($shadowDir);
            propSortRemoveDir($projectDir);
        }
    });
});
