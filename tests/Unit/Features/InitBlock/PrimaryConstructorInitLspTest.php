<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Lsp\HoverEnricher;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\TphpStructureChecker;
use TypePHP\Lang\Internal\Lsp\UnusedTemplateChecker;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('LSP Parity for Primary Constructor init {} Blocks', function () {
    afterEach(function () {
        Lang::reset();
        GenericArityChecker::reset();
        HoverEnricher::reset();
    });

    test('1. UnusedTemplateChecker recognizes template usages inside init {} (typed locals, expressions, aliases) and flags unused templates', function () {
        $tphp = <<<'TPHP'
<?php

class UsedInLocal<T>(mixed $raw)
{
    public mixed $val;

    init {
        T $checked = $raw;
        $this->val = $checked;
    }
}

class UsedInNew<T>()
{
    public object $box;

    init {
        $this->box = new Box<T>();
    }
}

class UsedInAlias<T>(mixed $raw)
{
    public array $items;

    init {
        type Items = list<T>;
        Items $list = [$raw];
        $this->items = $list;
    }
}

class UnusedWithInit<T>()
{
    public int $n;

    init {
        $this->n = 1;
    }
}

class PartialUnusedWithInit<T, U>(public T $first)
{
    init {
        $x = $this->first;
    }
}
TPHP;

        $warnings = UnusedTemplateChecker::check($tphp);

        expect($warnings)->toHaveCount(2)
            ->and($warnings[0]['code'])->toBe('unused_template_parameter')
            ->and($warnings[0]['message'])->toContain("'T'")
            ->and($warnings[0]['range']['start']['line'])->toBe(32)
            ->and($warnings[1]['code'])->toBe('unused_template_parameter')
            ->and($warnings[1]['message'])->toContain("'U'")
            ->and($warnings[1]['range']['start']['line'])->toBe(41)
        ;
    });

    test('2. GenericArityChecker validates typed locals, expressions, unpromoted/promoted primary params, and aliases inside init {}', function () {
        $tphp = <<<'TPHP'
<?php

class PlainUser
{
    public function ping(): void {}
}

class Box<T>(public T $item)
{
    public function insert(T $val): void {}
}

class Service(
    Box<int> $box,
    public PlainUser $owner,
) {
    public object $cached;

    init {
        PlainUser<int> $badLocal = $this->owner;
        Pair<int, string, bool> $badAlias = [1, 'a'];
        $this->cached = new PlainUser<string>();
        $box->insert<int>(1);
        $this->owner->ping<int>();
    }

    type Pair<A, B = A> = array{0: A, 1: B};
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/InitArity.tphp');

        $lines = explode("\n", $tphp);
        $lineOf = static function (string $needle) use ($lines): int {
            foreach ($lines as $idx => $text) {
                if (str_contains($text, $needle)) {
                    return $idx;
                }
            }

            throw new RuntimeException("Needle not found: {$needle}");
        };

        expect($warnings)->toHaveCount(5)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['range']['start']['line'])->toBe($lineOf('PlainUser<int> $badLocal'))
            ->and($warnings[1]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[1]['range']['start']['line'])->toBe($lineOf('Pair<int, string, bool>'))
            ->and($warnings[2]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[2]['range']['start']['line'])->toBe($lineOf('new PlainUser<string>()'))
            ->and($warnings[3]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[3]['message'])->toContain('Box::insert()')
            ->and($warnings[3]['range']['start']['line'])->toBe($lineOf('$box->insert<int>(1)'))
            ->and($warnings[4]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[4]['message'])->toContain('PlainUser::ping()')
            ->and($warnings[4]['range']['start']['line'])->toBe($lineOf('$this->owner->ping<int>()'))
        ;
    });

    test('3. TphpStructureChecker detects shadowed templates and unknown imported aliases inside init {}', function () {
        $tmpDir = TempWorkspace::create('tphp-init-struct')->root;

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['InitStruct\\' => 'src/']],
            ]));
            file_put_contents($tmpDir . '/src/UserTypes.tphp', "<?php\n\nnamespace InitStruct;\n\nclass UserTypes\n{\n    type UserId = positive-int;\n}\n");

            $src = <<<'TPHP'
<?php

namespace InitStruct;

class Service<T>(public T $item)
{
    public \Closure $fn;

    init {
        import type { UserId, MissingAlias } from UserTypes;
        $this->fn = fn<T>(T $x): T => $x;
    }
}
TPHP;

            $diags = TphpStructureChecker::check($src, $tmpDir . '/src/Service.tphp', $tmpDir);

            expect($diags)->toHaveCount(2)
                ->and($diags[0]['code'])->toBe('unknown_imported_type_alias')
                ->and($diags[0]['message'])->toContain("'MissingAlias'")
                ->and($diags[0]['range']['start']['line'])->toBe(9)
                ->and($diags[1]['code'])->toBe('shadowed_template_parameter')
                ->and($diags[1]['message'])->toContain("'T'")
                ->and($diags[1]['range']['start']['line'])->toBe(10)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('4. CompletionEnricher suggests contextual init keyword only where valid, local templates/aliases inside init {}, and primary ctor params inside fn () {} in init {}', function () {
        $eligible = "<?php\n\nfinal readonly class User(public positive-int \$id)\n{\n    public string \$slug;\n\n    in";
        expect(array_column(CompletionEnricher::contextualKeywordCompletions($eligible, \strlen($eligible), 'in'), 'label'))
            ->toContain('init')
        ;

        $immediate = "<?php\n\nfinal readonly class User(public positive-int \$id)\n{\n    in";
        expect(array_column(CompletionEnricher::contextualKeywordCompletions($immediate, \strlen($immediate), 'in'), 'label'))
            ->toContain('init')
        ;

        $ineligibleCases = [
            "<?php\n\nclass Plain\n{\n    in",
            "<?php\n\ninterface Contract\n{\n    in",
            "<?php\n\ntrait Helper\n{\n    in",
            "<?php\n\nenum Status: string\n{\n    in",
            "<?php\n\n\$o = new class(1) {\n    in",
            "<?php\n\nclass AlreadyHasInit(public int \$id)\n{\n    init {}\n\n    in",
            "<?php\n\nclass InsideInit(public int \$id)\n{\n    init {\n        in",
            "<?php\n\nfunction standalone(): void\n{\n    in",
        ];

        foreach ($ineligibleCases as $src) {
            expect(array_column(CompletionEnricher::contextualKeywordCompletions($src, \strlen($src), 'in'), 'label'))
                ->not()->toContain('init')
            ;
        }

        // Local templates & forward class aliases inside init {}
        $aliasSrc = <<<'TPHP'
<?php

class Account<TState>(non-empty-string $raw)
{
    public Email $email;

    init {
        
    }

    type Email = non-empty-string;
}
TPHP;

        $aliasLabels = array_column(
            CompletionEnricher::localTypeSymbolCompletions(
                $aliasSrc,
                CompletionEnricher::utf16PositionToByteOffset($aliasSrc, 7, 8),
            ),
            'label',
        );
        expect($aliasLabels)->toContain('TState')
            ->and($aliasLabels)->toContain('Email')
        ;

        // Multi-line fn () {} inside init {} suggests primary ctor params + init locals, NOT sibling class properties
        $captureSrc = <<<'TPHP'
<?php

class Worker(
    non-empty-string $prefix,
    public positive-int $seed,
) {
    public string $unrelatedProp = 'no';
    public \Closure $cb;

    init {
        $localSuffix = '!';
        $this->cb = fn (string $arg) {
            echo $
        };
    }
}
TPHP;

        $captureLabels = array_column(
            CompletionEnricher::shortClosureOuterVariableCompletions(
                $captureSrc,
                CompletionEnricher::utf16PositionToByteOffset($captureSrc, 12, 18),
                12,
                18,
            ),
            'label',
        );

        expect($captureLabels)->toContain('$prefix')
            ->and($captureLabels)->toContain('$seed')
            ->and($captureLabels)->toContain('$localSuffix')
            ->and($captureLabels)->not()->toContain('$unrelatedProp')
            ->and($captureLabels)->not()->toContain('$arg')
        ;
    });

    test('5. HoverEnricher merges init {} docblocks onto primary constructor hovers without leaking onto following methods', function () {
        $tphp = <<<'TPHP'
<?php

namespace Demo;

/**
 * Validated email value object.
 */
final readonly class Email(
    non-empty-string $raw,
) {
    public non-empty-string $value;

    /**
     * Normalizes whitespace and validates the @ separator.
     *
     * @param non-empty-string $raw Unnormalized email input
     * @throws \InvalidArgumentException When the address is malformed
     */
    init {
        $this->value = strtolower(trim($raw));
    }

    public function domain(): string
    {
        return explode('@', $this->value)[1];
    }
}
TPHP;

        $ctorHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nfinal readonly class Email {\n    public function __construct(string \$raw);\n}\n```",
        ], $tphp, 'src/Email.tphp');

        expect($ctorHover['value'])->toContain('public function __construct(non-empty-string $raw);')
            ->and($ctorHover['value'])->toContain('Validated email value object.')
            ->and($ctorHover['value'])->toContain('Normalizes whitespace and validates the @ separator.')
            ->and($ctorHover['value'])->toContain('- `$raw` — Unnormalized email input')
            ->and($ctorHover['value'])->toContain('**Throws:** `\InvalidArgumentException` — When the address is malformed')
        ;

        $domainHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nfinal readonly class Email {\n    public function domain(): string;\n}\n```",
        ], $tphp, 'src/Email.tphp');

        expect($domainHover['value'])->toContain('public function domain(): string;')
            ->and($domainHover['value'])->not()->toContain('Normalizes whitespace')
            ->and($domainHover['value'])->not()->toContain('Unnormalized email input')
        ;
    });

    test('6. ProxyServer maps documentSymbol selectionRange inside fullRange for primary constructor init {} and relocated extends classes', function () {
        $projectDir = TempWorkspace::create('tphp-doc-sym-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-doc-sym-shadow')->root;

        try {
            $file = $projectDir . '/index.tphp';
            $src = <<<'TPHP'
<?php

final readonly class DateRange(
    public DateTimeImmutable $start,
    public DateTimeImmutable $end,
) {
    init {
        if ($this->start > $this->end) {
            throw new InvalidArgumentException('Start date must be before or equal to end date.');
        }
    }
}
TPHP;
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
                'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $src]],
            ]);

            $genLines = explode("\n", (string) file_get_contents($shadowDir . '/index.php'));
            $ctorLine = 0;
            $ctorEndLine = 0;
            foreach ($genLines as $idx => $lineText) {
                if (str_contains($lineText, 'public function __construct(')) {
                    $ctorLine = $idx;

                    break;
                }
            }
            $ctorNameStart = (int) strpos($genLines[$ctorLine], '__construct');
            $ctorEndLine = \count($genLines) - 2;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 10,
                'method' => 'textDocument/documentSymbol',
                'params' => ['textDocument' => ['uri' => $uri]],
            ]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 10,
                'result' => [
                    [
                        'name' => 'DateRange',
                        'kind' => 5,
                        'range' => ['start' => ['line' => 2, 'character' => 0], 'end' => ['line' => \count($genLines) - 1, 'character' => 1]],
                        'selectionRange' => ['start' => ['line' => 2, 'character' => 21], 'end' => ['line' => 2, 'character' => 30]],
                        'children' => [
                            [
                                'name' => '__construct',
                                'kind' => 9,
                                'range' => ['start' => ['line' => $ctorLine, 'character' => 4], 'end' => ['line' => $ctorEndLine, 'character' => 5]],
                                'selectionRange' => [
                                    'start' => ['line' => $ctorLine, 'character' => $ctorNameStart],
                                    'end' => ['line' => $ctorLine, 'character' => $ctorNameStart + \strlen('__construct')],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

            $ctorSym = end($clientInbox)['result'][0]['children'][0];
            expect($ctorSym['range'])->toBe([
                'start' => ['line' => 6, 'character' => 4],
                'end' => ['line' => 10, 'character' => 5],
            ])->and($ctorSym['selectionRange'])->toBe([
                'start' => ['line' => 6, 'character' => 4],
                'end' => ['line' => 6, 'character' => 8],
            ]);

            // Also verify Case B (extends Base(...) without init {}) stays contained
            $caseB = "<?php\n\nclass Admin(int \$id) extends Base(\$id) {}\n";
            $resB = Lang::transpileWithMap($caseB, 'src/Admin.tphp', tolerant: true, lspMode: true);
            $genB = explode("\n", $resB->code);
            $genBCtorLine = 0;
            foreach ($genB as $idx => $lineText) {
                if (str_contains($lineText, 'public function __construct(')) {
                    $genBCtorLine = $idx;

                    break;
                }
            }
            $bStartCol = (int) strpos($genB[$genBCtorLine], '__construct');
            $bMappedStart = $resB->sourceMap->toSourcePosition($genBCtorLine, $bStartCol, utf16: true);
            $bMappedEnd = $resB->sourceMap->toSourcePosition($genBCtorLine, $bStartCol + \strlen('__construct'), utf16: true, isRangeEnd: true);

            expect($bMappedEnd['line'])->toBe($bMappedStart['line'])
                ->and($bMappedEnd['column'])->toBeGreaterThanOrEqual($bMappedStart['column'])
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
