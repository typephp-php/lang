<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\HoverEnricher;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;

function hoverTestCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function hoverTestRemoveDir(string $dir): void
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
        if ($item->isLink() || ! $item->isDir()) {
            @unlink($item->getPathname());
        } else {
            @rmdir($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('HoverEnricher (LSP Generic Signatures & Docblocks)', function () {
    afterEach(function () {
        HoverEnricher::reset();
    });

    test('renders vendor .php @template class, @implements, constructor @param, class docblock prose, and preserves package badge', function () {
        $tmpDir = hoverTestCreateDir('tphp-hover-vendor');

        try {
            mkdir($tmpDir . '/vendor/composer', 0777, true);
            mkdir($tmpDir . '/vendor/noctud/collection/src/List/ArrayList', 0777, true);

            file_put_contents($tmpDir . '/vendor/composer/installed.json', (string) json_encode([
                'packages' => [
                    [
                        'name' => 'noctud/collection',
                        'install-path' => '../noctud/collection',
                        'autoload' => [
                            'psr-4' => [
                                'Noctud\\Collection\\' => 'src/',
                            ],
                        ],
                    ],
                ],
            ]));

            file_put_contents($tmpDir . '/vendor/noctud/collection/src/List/MutableListLogic.php', <<<'PHP'
<?php

namespace Noctud\Collection\List;

/**
 * Shared mutable list operations.
 *
 * @template E
 */
trait MutableListLogic
{
    /**
     * Appends an element to the end of the list.
     *
     * @param E $element The element to append
     * @return bool True when modified
     */
    public function add(mixed $element): bool
    {
        return true;
    }
}
PHP);

            file_put_contents($tmpDir . '/vendor/noctud/collection/src/List/ArrayList/MutableArrayList.php', <<<'PHP'
<?php

namespace Noctud\Collection\List\ArrayList;

use Closure;
use Noctud\Collection\List\MutableListLogic;

/**
 * Mutable array list preserving insertion order.
 * If the given data is Closure, the list will be lazily initialized when first accessed.
 *
 * The class only adds a constructor.
 *
 * @template E
 * @implements MutableList<E>
 * @use CollectionLogic<E>
 */
class MutableArrayList implements MutableList
{
    /** @use MutableListLogic<E> */
    use MutableListLogic;

    /**
     * @param iterable<E>|Closure():iterable<E> $data
     */
    public function __construct(iterable|Closure $data = []) {}
}
PHP);

            $upstreamCtorHover = [
                'kind' => 'markdown',
                'value' => "**\$data** `iterable<E>|(Closure(): iterable<E>)`\n\n```php\n<?php\nnamespace Noctud\\Collection\\List\\ArrayList;\nclass MutableArrayList {\n    public function __construct(iterable|Closure \$data = []);\n}\n```\n\nnoctud/collection *(transitive)*",
            ];

            $enriched = HoverEnricher::enrich($upstreamCtorHover, '', $tmpDir . '/index.tphp', $tmpDir);

            expect($enriched)->toBeArray()
                ->and($enriched['value'])->toContain('class MutableArrayList<E> implements MutableList<E> {')
                ->and($enriched['value'])->toContain('public function __construct(iterable<E>|Closure():iterable<E> $data = []);')
                ->and($enriched['value'])->toContain('Mutable array list preserving insertion order.')
                ->and($enriched['value'])->toContain('The class only adds a constructor.')
                ->and($enriched['value'])->toContain('noctud/collection *(transitive)*')
                ->and($enriched['value'])->not()->toContain('**$data** `iterable<E>')
            ;

            $upstreamMethodHover = [
                'kind' => 'markdown',
                'value' => "```php\n<?php\nnamespace Noctud\\Collection\\List\\ArrayList;\nclass MutableArrayList {\n    public function add(mixed \$element): bool;\n}\n```",
            ];

            $enrichedMethod = HoverEnricher::enrich($upstreamMethodHover, '', $tmpDir . '/index.tphp', $tmpDir);

            expect($enrichedMethod['value'])->toContain('class MutableArrayList<E> {')
                ->and($enrichedMethod['value'])->toContain('public function add(E $element): bool;')
                ->and($enrichedMethod['value'])->toContain('Appends an element to the end of the list.')
                ->and($enrichedMethod['value'])->toContain('- `$element` — The element to append')
                ->and($enrichedMethod['value'])->toContain('**Returns:** True when modified')
            ;
        } finally {
            hoverTestRemoveDir($tmpDir);
        }
    });

    test('renders .tphp classes, methods, mutates, properties, promoted properties, constants, and functions with full docblocks', function () {
        $tphp = <<<'TPHP'
<?php

namespace Demo;

/**
 * Strongly-typed covariant container.
 */
class Box<covariant T of Animal = Dog> extends BaseBox<T>
{
    /**
     * Maximum supported capacity.
     */
    public const positive-int MAX_ITEMS = 100;

    /**
     * Stored list of elements.
     */
    public list<T> $items = [];

    /**
     * @param T $primary Primary element stored in this box
     */
    public function __construct(
        public T $primary,
    ) {}

    /**
     * Transforms the primary element.
     *
     * @param (T) => R $fn Mapper callback
     * @throws \RuntimeException If mapping fails
     */
    public function map<R>((T) => R $fn): R mutates <'mapped'>
    {
        return $fn($this->primary);
    }
}

/**
 * Picks the larger value.
 */
function pickMax<T of Comparable<T>>(T $a, T $b): T
{
    return $a;
}
TPHP;

        $classHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nclass Box extends BaseBox\n```",
        ], $tphp, 'src/Box.tphp');

        expect($classHover['value'])->toContain('class Box<covariant T of Animal = Dog> extends BaseBox<T>')
            ->and($classHover['value'])->toContain('Strongly-typed covariant container.')
        ;

        $methodHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nclass Box {\n    public function map(\\Closure \$fn): mixed;\n}\n```",
        ], $tphp, 'src/Box.tphp');

        expect($methodHover['value'])->toContain('class Box<covariant T of Animal = Dog> {')
            ->and($methodHover['value'])->toContain('public function map<R>((T) => R $fn): R mutates <\'mapped\'>;')
            ->and($methodHover['value'])->toContain('Transforms the primary element.')
            ->and($methodHover['value'])->toContain('- `$fn` — Mapper callback')
            ->and($methodHover['value'])->toContain('**Throws:** `\RuntimeException` — If mapping fails')
        ;

        $propHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nclass Box {\n    public array \$items;\n}\n```",
        ], $tphp, 'src/Box.tphp');

        expect($propHover['value'])->toContain('public list<T> $items = [];')
            ->and($propHover['value'])->toContain('Stored list of elements.')
        ;

        $promotedHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nclass Box {\n    public mixed \$primary;\n}\n```",
        ], $tphp, 'src/Box.tphp');

        expect($promotedHover['value'])->toContain('public T $primary;')
            ->and($promotedHover['value'])->toContain('Primary element stored in this box')
        ;

        $constHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nclass Box {\n    public const int MAX_ITEMS = 100;\n}\n```",
        ], $tphp, 'src/Box.tphp');

        expect($constHover['value'])->toContain('public const positive-int MAX_ITEMS = 100;')
            ->and($constHover['value'])->toContain('Maximum supported capacity.')
        ;

        $fnHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nfunction pickMax(mixed \$a, mixed \$b): mixed\n```",
        ], $tphp, 'src/Box.tphp');

        expect($fnHover['value'])->toContain('function pickMax<T of Comparable<T>>(T $a, T $b): T;')
            ->and($fnHover['value'])->toContain('Picks the larger value.')
        ;
    });

    test('passes through local variable, internal symbol, and non-codeblock hovers unchanged and integrates cleanly in ProxyServer', function () {
        $varHover = ['kind' => 'markdown', 'value' => "```php\n<?php\n\$box: Box<int>\n```"];
        expect(HoverEnricher::enrich($varHover, '', 'src/App.tphp'))->toBe($varHover);

        $plainText = ['kind' => 'plaintext', 'value' => 'int'];
        expect(HoverEnricher::enrich($plainText, '', 'src/App.tphp'))->toBe($plainText);

        $projectDir = hoverTestCreateDir('tphp-hover-proxy-proj');
        $shadowDir = hoverTestCreateDir('tphp-hover-proxy-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $boxFile = $projectDir . '/src/Box.tphp';
            $boxSrc = "<?php\n\nnamespace Demo;\n\n/** Box docblock. */\nclass Box<T> {}\n";
            file_put_contents($boxFile, $boxSrc);

            $workspace = new ShadowWorkspace($projectDir, $shadowDir);
            /** @var list<array<string, mixed>> $clientInbox */
            $clientInbox = [];

            $proxy = new ProxyServer(
                sendToClient: static function (array $msg) use (&$clientInbox): void {
                    $clientInbox[] = $msg;
                },
                sendToUpstream: static function (array $msg): void {
                },
                workspace: $workspace,
            );

            $boxUri = UriMapper::pathToUri($boxFile);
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
                'params' => ['textDocument' => ['uri' => $boxUri, 'languageId' => 'tphp', 'version' => 1, 'text' => $boxSrc]],
            ]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 99,
                'method' => 'textDocument/hover',
                'params' => [
                    'textDocument' => ['uri' => $boxUri],
                    'position' => ['line' => 5, 'character' => 7],
                ],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 99,
                'result' => [
                    'contents' => [
                        'kind' => 'markdown',
                        'value' => "```php\n<?php\nnamespace Demo;\nclass Box\n```",
                    ],
                ],
            ]);

            $hoverRes = end($clientInbox);
            expect($hoverRes['id'])->toBe(99)
                ->and($hoverRes['result']['contents']['value'])->toContain('class Box<T>')
                ->and($hoverRes['result']['contents']['value'])->toContain('Box docblock.')
            ;
        } finally {
            hoverTestRemoveDir($projectDir);
            hoverTestRemoveDir($shadowDir);
        }
    });

    test('deduplicates upstream docblock descriptions above the code fence and resolves {@inheritDoc} via trait PHPDoc @implements', function () {
        $fnSource = <<<'TPHP'
<?php

/**
 * This function print a statement
 */
function hello()
{
    echo 'hello world';
}
TPHP;

        $helloHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "This function print a statement\n\n```php\n<?php\nfunction hello();\n```",
        ], $fnSource, 'index.tphp');

        expect(substr_count($helloHover['value'], 'This function print a statement'))->toBe(1)
            ->and($helloHover['value'])->toContain("```php\n<?php\nfunction hello();\n```")
        ;

        $tmpDir = hoverTestCreateDir('tphp-hover-inheritdoc');

        try {
            mkdir($tmpDir . '/vendor/composer', 0777, true);
            mkdir($tmpDir . '/vendor/noctud/collection/src', 0777, true);

            file_put_contents($tmpDir . '/vendor/composer/installed.json', (string) json_encode([
                'packages' => [
                    [
                        'name' => 'noctud/collection',
                        'install-path' => '../noctud/collection',
                        'autoload' => [
                            'psr-4' => ['Noctud\\Collection\\' => 'src/'],
                        ],
                    ],
                ],
            ]));

            file_put_contents($tmpDir . '/vendor/noctud/collection/src/MutableCollection.php', <<<'PHP'
<?php

namespace Noctud\Collection;

/**
 * @template E
 */
interface MutableCollection
{
    /**
     * Adds an element to this collection.
     *
     * @param E $element The element to add
     * @return static The collection itself for chaining
     */
    public function add(mixed $element): static;
}
PHP);

            file_put_contents($tmpDir . '/vendor/noctud/collection/src/MutableCollectionLogic.php', <<<'PHP'
<?php

namespace Noctud\Collection;

/**
 * @template E
 * @mixin MutableCollection<E>
 * @implements MutableCollection<E>
 */
trait MutableCollectionLogic
{
    /**
     * {@inheritDoc}
     * @param E $element
     */
    public function add(mixed $element): static
    {
        return $this;
    }
}
PHP);

            $upstreamAddHover = [
                'kind' => 'markdown',
                'value' => "{@inheritDoc}\n\n**\$element** `int`\nThe element to add\n\n**return** `MutableList<int>`\nThe collection itself for chaining\n\n```php\n<?php\nnamespace Noctud\\Collection;\ntrait MutableCollectionLogic {\n    public function add(mixed \$element): static;\n}\n```",
            ];

            $enriched = HoverEnricher::enrich($upstreamAddHover, '', $tmpDir . '/index.tphp', $tmpDir);

            expect($enriched['value'])->not()->toContain('{@inheritDoc}')
                ->and($enriched['value'])->toContain('trait MutableCollectionLogic<E> {')
                ->and($enriched['value'])->toContain('public function add(E $element): static;')
                ->and($enriched['value'])->toContain('Adds an element to this collection.')
                ->and($enriched['value'])->toContain('**$element** `int`')
                ->and($enriched['value'])->toContain('**return** `MutableList<int>`')
                ->and(substr_count($enriched['value'], 'The element to add'))->toBe(1)
                ->and(substr_count($enriched['value'], 'The collection itself for chaining'))->toBe(1)
            ;
        } finally {
            hoverTestRemoveDir($tmpDir);
        }
    });

    test('displays @param and @return descriptions when upstream hover only shows template/param/return type headers without prose', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T>
{
    /**
     * @param T $item This is a description
     * @return T The stored item
     */
    public function add(T $item): T
    {
        return $item;
    }
}
TPHP;

        $upstreamHover = [
            'kind' => 'markdown',
            'value' => "**template** `T`\n\n**\$item** `T`\n\n**return** `T`\n\n```php\n<?php\nclass Box {\n    public function add(mixed \$item): mixed;\n}\n```",
        ];

        $enriched = HoverEnricher::enrich($upstreamHover, $tphp, 'src/Box.tphp');

        expect($enriched['value'])->toContain('class Box<T> {')
            ->and($enriched['value'])->toContain('public function add(T $item): T;')
            ->and($enriched['value'])->toContain('- `$item` — This is a description')
            ->and($enriched['value'])->toContain('**Returns:** The stored item')
            ->and($enriched['value'])->toContain('**template** `T`')
            ->and($enriched['value'])->toContain('**$item** `T`')
        ;
    });

    test('drops stale cached @param and @return descriptions when deleted or replaced in live source', function () {
        $deletedDocSource = <<<'TPHP'
<?php

class Box<T>
{
    public function add(T $item): void {}
}
TPHP;

        $staleUpstream = [
            'kind' => 'markdown',
            'value' => "**template** `T`\n\n**\$item** `T`\n  This is a description\n\n**return** `void`\n  Old return desc\n\n```php\n<?php\nclass Box {\n    public function add(mixed \$item): void;\n}\n```",
        ];

        $deletedResult = HoverEnricher::enrich($staleUpstream, $deletedDocSource, 'src/Box.tphp');

        expect($deletedResult['value'])->not()->toContain('This is a description')
            ->and($deletedResult['value'])->not()->toContain('Old return desc')
            ->and($deletedResult['value'])->toContain('**template** `T`')
            ->and($deletedResult['value'])->toContain('**$item** `T`')
        ;

        $updatedDocSource = <<<'TPHP'
<?php

class Box<T>
{
    /**
     * @param T $item New description
     */
    public function add(T $item): void {}
}
TPHP;

        $updatedResult = HoverEnricher::enrich($staleUpstream, $updatedDocSource, 'src/Box.tphp');

        expect($updatedResult['value'])->not()->toContain('This is a description')
            ->and($updatedResult['value'])->not()->toContain('Old return desc')
            ->and($updatedResult['value'])->toContain('- `$item` — New description')
            ->and(substr_count($updatedResult['value'], 'New description'))->toBe(1)
        ;
    });
});
