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
use TypePHP\Lang\Tests\Support\TempWorkspace;
use TypePHP\TypePHP;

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
        $projectDir = TempWorkspace::create('tphp-msort-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-msort-shadow')->root;
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');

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
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('supports expanded short/long, static_short/long, magic_short/long, abstract, and global short/long buckets with exact specificity and syntactic classification', function () {
        $src = <<<'TPHP'
<?php

abstract class Repo
{
    private function longPriv(): void
    {
        $x = 1;
    }

    /** Short private helper. */
    private function shortPriv(): string => 'p'; // keep trailing

    protected function singleLineBlockProt(): int { return 1; }

    protected function multiLineShortProt(int $code): string => match ($code) {
        1 => 'one',
        default => 'other',
    };

    public function emptyBlockPub(): void {}

    #[Override]
    public function shortPub(): int => 42;

    public function voidShortPub(): void => error_log('ok');

    public static function longPubStatic(): int
    {
        return 2;
    }

    public static function shortPubStatic(): int => 3;

    protected static function longProtStatic(): int
    {
        return 4;
    }

    protected static function shortProtStatic(): int => 5;

    public function __call(string $name, array $args): mixed
    {
        return null;
    }

    public function __toString(): string => 'repo';

    abstract protected function table(): string;

    abstract public function find(int $id): ?object;

    public function __construct(public int $id) {}
}
TPHP;

        // 1. Visibility-first with short before long, magic_short/long, static_short/long, and explicit abstract
        $visFirstOpts = new FormatOptions(sortMethods: [
            'construct',
            'magic_short',
            'magic_long',
            'abstract',
            'public_static_short',
            'public_static_long',
            'protected_static_short',
            'protected_static_long',
            'public_short',
            'public_long',
            'protected_short',
            'protected_long',
            'private_short',
            'private_long',
        ]);

        $visFirst = Formatter::format($src, 'src/RepoVisFirst.tphp', options: $visFirstOpts);
        $visPositions = [
            (int) strpos($visFirst, 'public function __construct('),
            (int) strpos($visFirst, 'public function __toString('),
            (int) strpos($visFirst, 'public function __call('),
            (int) strpos($visFirst, 'abstract protected function table('),
            (int) strpos($visFirst, 'abstract public function find('),
            (int) strpos($visFirst, 'public static function shortPubStatic('),
            (int) strpos($visFirst, 'public static function longPubStatic('),
            (int) strpos($visFirst, 'protected static function shortProtStatic('),
            (int) strpos($visFirst, 'protected static function longProtStatic('),
            (int) strpos($visFirst, '#[Override]'),
            (int) strpos($visFirst, 'public function shortPub('),
            (int) strpos($visFirst, 'public function voidShortPub('),
            (int) strpos($visFirst, 'public function emptyBlockPub('),
            (int) strpos($visFirst, 'protected function multiLineShortProt('),
            (int) strpos($visFirst, 'protected function singleLineBlockProt('),
            (int) strpos($visFirst, 'Short private helper.'),
            (int) strpos($visFirst, 'private function shortPriv('),
            (int) strpos($visFirst, 'private function longPriv('),
        ];
        $expectedVisPositions = $visPositions;
        sort($expectedVisPositions);

        expect($visPositions)->toBe($expectedVisPositions)
            ->and($visFirst)->toContain("private function shortPriv(): string => 'p'; // keep trailing")
            ->and(Formatter::format($visFirst, 'src/RepoVisFirst.tphp', options: $visFirstOpts))->toBe($visFirst)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($visFirst, 'src/RepoVisFirst.tphp')))->not()->toBeNull()
        ;

        // 2. Global short-first across visibilities; abstract falls back to *_short when 'abstract' is omitted
        $globalShortOpts = new FormatOptions(sortMethods: [
            'construct',
            'magic',
            'public_short',
            'protected_short',
            'private_short',
            'public_long',
            'protected_long',
            'private_long',
        ]);

        $globalShort = Formatter::format($src, 'src/RepoGlobalShort.tphp', options: $globalShortOpts);
        $globalPositions = [
            (int) strpos($globalShort, 'public function __construct('),
            (int) strpos($globalShort, 'public function __call('),
            (int) strpos($globalShort, 'public function __toString('),
            (int) strpos($globalShort, 'public function shortPub('),
            (int) strpos($globalShort, 'public function voidShortPub('),
            (int) strpos($globalShort, 'public static function shortPubStatic('),
            (int) strpos($globalShort, 'abstract public function find('),
            (int) strpos($globalShort, 'protected function multiLineShortProt('),
            (int) strpos($globalShort, 'protected static function shortProtStatic('),
            (int) strpos($globalShort, 'abstract protected function table('),
            (int) strpos($globalShort, 'private function shortPriv('),
            (int) strpos($globalShort, 'public function emptyBlockPub('),
            (int) strpos($globalShort, 'public static function longPubStatic('),
            (int) strpos($globalShort, 'protected function singleLineBlockProt('),
            (int) strpos($globalShort, 'protected static function longProtStatic('),
            (int) strpos($globalShort, 'private function longPriv('),
        ];
        $expectedGlobalPositions = $globalPositions;
        sort($expectedGlobalPositions);

        expect($globalPositions)->toBe($expectedGlobalPositions)
            ->and(Formatter::format($globalShort, 'src/RepoGlobalShort.tphp', options: $globalShortOpts))->toBe($globalShort)
        ;

        // 3. Pure body-kind grouping (['construct', 'short', 'long']) + nested anonymous class + specificity
        $pureBodyOpts = new FormatOptions(sortMethods: ['construct', 'short', 'long']);
        $pureBodySrc = <<<'TPHP'
<?php

class PureBody
{
    private function longA(): void
    {
        $anon = new class {
            public function innerLong(): void {}

            private function innerShort(): int => 1;
        };
    }

    private function shortA(): int => 1;

    public function shortB(): int => 2;

    public function __construct() {}
}
TPHP;

        $pureBodyFmt = Formatter::format($pureBodySrc, 'src/PureBody.tphp', options: $pureBodyOpts);
        expect((int) strpos($pureBodyFmt, 'public function __construct()'))
            ->toBeLessThan((int) strpos($pureBodyFmt, 'private function shortA()'))
            ->and((int) strpos($pureBodyFmt, 'private function shortA()'))
            ->toBeLessThan((int) strpos($pureBodyFmt, 'public function shortB()'))
            ->and((int) strpos($pureBodyFmt, 'public function shortB()'))
            ->toBeLessThan((int) strpos($pureBodyFmt, 'private function longA()'))
            ->and((int) strpos($pureBodyFmt, 'private function innerShort()'))
            ->toBeLessThan((int) strpos($pureBodyFmt, 'public function innerLong()'))
        ;

        // 4. Specificity: public_static beats public_short; static_short beats static
        $specOpts = new FormatOptions(sortMethods: [
            'public_static',
            'static_short',
            'static_long',
            'public_short',
            'public_long',
        ]);
        $specSrc = <<<'TPHP'
<?php

class Specificity
{
    public function pubLong(): void {}

    protected static function protStaticLong(): void {}

    public function pubShort(): int => 1;

    protected static function protStaticShort(): int => 2;

    public static function pubStaticShort(): int => 3;
}
TPHP;
        $specFmt = Formatter::format($specSrc, 'src/Specificity.tphp', options: $specOpts);
        $specPositions = [
            (int) strpos($specFmt, 'public static function pubStaticShort('),
            (int) strpos($specFmt, 'protected static function protStaticShort('),
            (int) strpos($specFmt, 'protected static function protStaticLong('),
            (int) strpos($specFmt, 'public function pubShort('),
            (int) strpos($specFmt, 'public function pubLong('),
        ];
        $expectedSpec = $specPositions;
        sort($expectedSpec);
        expect($specPositions)->toBe($expectedSpec);

        // 5. Normalization (case-insensitive, trimmed, invalid dropped) & cacheHash differentiation
        $defaults = FormatOptions::defaultConfigArray();
        $normalized = FormatOptions::normalizeConfigArray($defaults, [
            'sort_methods' => [' PUBLIC_SHORT ', 'invalid_bucket', 'private_long', 'magic_short', 'abstract', 'public_short'],
        ]);
        expect($normalized['sort_methods'])->toBe(['public_short', 'private_long', 'magic_short', 'abstract'])
            ->and((new FormatOptions(sortMethods: ['public_short', 'public_long']))->cacheHash())
            ->not()->toBe((new FormatOptions(sortMethods: ['public', 'private']))->cacheHash())
        ;
    });
});
