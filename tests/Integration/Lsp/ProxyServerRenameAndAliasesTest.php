<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\ComposerProjectIndex;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('ProxyServer: Scoped Aliases, Vendor Imports & Rename', function () {
    test('ProxyServer completes scoped type aliases in parameter lists, unions, shapes, typed locals, and cross-file import type statements', function () {
        $projectDir = TempWorkspace::create('tphp-alias-comp-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-alias-comp-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            $typesFile = $projectDir . '/src/UserTypes.tphp';
            $serviceFile = $projectDir . '/src/UserService.tphp';

            file_put_contents($typesFile, <<<'TPHP'
<?php

namespace Demo;

class UserTypes
{
    type UserId = positive-int;
    type UserRow = array{id: UserId, name: non-empty-string};
}

function buildMeta(): void
{
    type MetaId = non-empty-string;
}
TPHP);
            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['Demo\\' => 'src/']],
            ]));

            $serviceSource = <<<'TPHP'
<?php

namespace Demo;

class UserService
{
    import type { UserId, User } from UserTypes;
    type ServiceCode = non-empty-string;

    public function build(UserI
    public function shape(array{id: Serv
    public function union(): int|UserI
    public function local(): void
    {
        Serv
    }

    type ForwardCode = positive-int;
}
TPHP;
            file_put_contents($serviceFile, $serviceSource);

            $workspace = new ShadowWorkspace($projectDir, $shadowDir);
            /** @var list<array<string, mixed>> $clientInbox */
            $clientInbox = [];
            /** @var list<array<string, mixed>> $upstreamInbox */
            $upstreamInbox = [];

            $proxy = new ProxyServer(
                sendToClient: static function (array $msg) use (&$clientInbox): void {
                    $clientInbox[] = $msg;
                },
                sendToUpstream: static function (array $msg) use (&$upstreamInbox): void {
                    $upstreamInbox[] = $msg;
                },
                workspace: $workspace,
            );

            $serviceUri = UriMapper::pathToUri($serviceFile);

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
                    'textDocument' => [
                        'uri' => $serviceUri,
                        'languageId' => 'tphp',
                        'version' => 1,
                        'text' => $serviceSource,
                    ],
                ],
            ]);

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 20,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $serviceUri],
                    'position' => ['line' => 6, 'character' => 31],
                ],
            ]);

            expect($upstreamInbox)->toBe([]);
            $importComp = end($clientInbox);
            $importLabels = array_column($importComp['result'], 'label');
            expect($importLabels)->toContain('UserRow')
                ->and($importLabels)->not()->toContain('UserId')
            ;

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 21,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $serviceUri],
                    'position' => ['line' => 9, 'character' => 31],
                ],
            ]);
            expect($upstreamInbox)->toHaveCount(2);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 21, 'result' => []]);
            $paramLabels = array_column(end($clientInbox)['result'], 'label');
            expect($paramLabels)->toContain('UserId')
                ->and($paramLabels)->not()->toContain('User')
            ;

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 22,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $serviceUri],
                    'position' => ['line' => 10, 'character' => 40],
                ],
            ]);
            expect($upstreamInbox)->toHaveCount(2);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 22, 'result' => []]);
            $shapeLabels = array_column(end($clientInbox)['result'], 'label');
            expect($shapeLabels)->toContain('ServiceCode');

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 23,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $serviceUri],
                    'position' => ['line' => 11, 'character' => 38],
                ],
            ]);
            expect($upstreamInbox)->toHaveCount(2);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 23, 'result' => []]);
            $unionLabels = array_column(end($clientInbox)['result'], 'label');
            expect($unionLabels)->toContain('UserId');

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 24,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $serviceUri],
                    'position' => ['line' => 14, 'character' => 12],
                ],
            ]);
            expect($upstreamInbox)->toHaveCount(1)
                ->and($upstreamInbox[0]['method'])->toBe('textDocument/completion')
            ;
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 24, 'result' => []]);
            $localLabels = array_column(end($clientInbox)['result'], 'label');
            expect($localLabels)->toContain('ServiceCode');
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('CompletionEnricher resolves import type from vendor installed.json, suggests aliases before from is typed, and auto-imports aliases at usage sites', function () {
        $projectDir = TempWorkspace::create('tphp-import-gaps-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-import-gaps-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            mkdir($projectDir . '/vendor/composer', 0777, true);
            mkdir($projectDir . '/vendor/acme/types/src', 0777, true);

            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['Demo\\' => 'src/']],
            ]));

            file_put_contents($projectDir . '/vendor/composer/installed.json', (string) json_encode([
                'packages' => [
                    [
                        'name' => 'acme/types',
                        'install-path' => '../acme/types',
                        'autoload' => ['psr-4' => ['Acme\\Types\\' => 'src/']],
                    ],
                ],
            ]));

            file_put_contents($projectDir . '/vendor/acme/types/src/MoneyTypes.php', <<<'PHP'
<?php

namespace Acme\Types;

/**
 * @phpstan-type Cents positive-int
 * @phpstan-type CurrencyCode non-empty-string
 */
class MoneyTypes {}
PHP);

            file_put_contents($projectDir . '/src/OrderTypes.tphp', <<<'TPHP'
<?php

namespace Demo;

class OrderTypes
{
    type OrderId = positive-int;
    type OrderRow = array{id: OrderId};
}
TPHP);

            $vendorImportSrc = <<<'TPHP'
<?php

namespace Demo;

use Acme\Types\MoneyTypes;

class Checkout
{
    import type { Ce } from MoneyTypes;
}
TPHP;

            $gap1 = CompletionEnricher::importTypeCompletions(
                $vendorImportSrc,
                CompletionEnricher::utf16PositionToByteOffset($vendorImportSrc, 8, 20),
                $projectDir . '/src/Checkout.tphp',
                $projectDir,
            );
            expect($gap1['matched'])->toBeTrue()
                ->and(array_column($gap1['items'], 'label'))->toBe(['Cents'])
            ;

            $noFromSrc = "<?php\n\nnamespace Demo;\n\nclass Cart\n{\n    import type { Ord\n}\n";
            $gap2 = CompletionEnricher::importTypeCompletions(
                $noFromSrc,
                CompletionEnricher::utf16PositionToByteOffset($noFromSrc, 6, 21),
                $projectDir . '/src/Cart.tphp',
                $projectDir,
            );
            expect($gap2['matched'])->toBeTrue()
                ->and(array_column($gap2['items'], 'label'))->toContain('OrderId')
                ->and($gap2['items'][0]['insertText'])->toBe('OrderId } from OrderTypes;')
            ;

            $usageSrc = "<?php\n\nnamespace Demo;\n\nclass Service\n{\n    public function show(OrderR\n}\n";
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

            $svcFile = $projectDir . '/src/Service.tphp';
            file_put_contents($svcFile, $usageSrc);
            $svcUri = UriMapper::pathToUri($svcFile);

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
                'params' => ['textDocument' => ['uri' => $svcUri, 'languageId' => 'tphp', 'version' => 1, 'text' => $usageSrc]],
            ]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 95,
                'method' => 'textDocument/completion',
                'params' => ['textDocument' => ['uri' => $svcUri], 'position' => ['line' => 6, 'character' => 31]],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 95, 'result' => []]);

            $items = end($clientInbox)['result'];
            $orderRowItems = array_values(array_filter($items, static fn (array $i): bool => ($i['label'] ?? null) === 'OrderRow'));

            expect($orderRowItems)->toHaveCount(1)
                ->and($orderRowItems[0]['additionalTextEdits'][0]['range']['start']['line'])->toBe(6)
                ->and($orderRowItems[0]['additionalTextEdits'][0]['newText'])->toBe("    import type OrderRow from OrderTypes;\n\n")
            ;
        } finally {
            ComposerProjectIndex::reset();
            CompletionEnricher::reset();
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer supports prepareRename and safe WorkspaceEdit remapping across .tphp, fn () captures, callables, and .php files', function () {
        $projectDir = TempWorkspace::create('tphp-rename-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-rename-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            $boxFile = $projectDir . '/src/Box.tphp';
            $plainFile = $projectDir . '/src/Plain.php';

            $boxSrc = <<<'TPHP'
<?php

class Dog {}

function feed(Dog $d, (Dog) => list<Dog> $fn): void
{
    $count = 1;
    $cb = fn () {
        return $count + 1;
    };
    $b = new Dog();
}
TPHP;
            file_put_contents($boxFile, $boxSrc);
            file_put_contents($plainFile, "<?php\n\$x = new Dog();\n");

            $workspace = new ShadowWorkspace($projectDir, $shadowDir);
            /** @var list<array<string, mixed>> $clientInbox */
            $clientInbox = [];
            /** @var list<array<string, mixed>> $upstreamInbox */
            $upstreamInbox = [];

            $proxy = new ProxyServer(
                sendToClient: static function (array $msg) use (&$clientInbox): void {
                    $clientInbox[] = $msg;
                },
                sendToUpstream: static function (array $msg) use (&$upstreamInbox): void {
                    $upstreamInbox[] = $msg;
                },
                workspace: $workspace,
            );

            $boxUri = UriMapper::pathToUri($boxFile);
            $shadowBoxUri = UriMapper::pathToUri($shadowDir . '/src/Box.php');
            $plainUri = UriMapper::pathToUri($plainFile);
            $shadowPlainUri = UriMapper::pathToUri($shadowDir . '/src/Plain.php');

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($projectDir)],
            ]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => ['capabilities' => ['renameProvider' => ['prepareProvider' => true]]],
            ]);
            expect(end($clientInbox)['result']['capabilities']['renameProvider'])
                ->toBe(['prepareProvider' => true])
            ;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => ['uri' => $boxUri, 'languageId' => 'tphp', 'version' => 7, 'text' => $boxSrc],
                ],
            ]);

            $shadowPhp = (string) file_get_contents($shadowDir . '/src/Box.php');
            $shadowLines = explode("\n", $shadowPhp);
            $findGenRange = static function (string $needle, string $word) use ($shadowLines): array {
                foreach ($shadowLines as $lineIdx => $text) {
                    $anchor = strpos($text, $needle);
                    if ($anchor !== false) {
                        $col = strpos($text, $word, $anchor);
                        if ($col !== false) {
                            return [
                                'start' => ['line' => $lineIdx, 'character' => $col],
                                'end' => ['line' => $lineIdx, 'character' => $col + \strlen($word)],
                            ];
                        }
                    }
                }

                throw new RuntimeException("Missing {$needle} / {$word}");
            };

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 200,
                'method' => 'textDocument/prepareRename',
                'params' => [
                    'textDocument' => ['uri' => $boxUri],
                    'position' => ['line' => 2, 'character' => 7],
                ],
            ]);
            expect($upstreamInbox[0]['params']['textDocument']['uri'])->toBe($shadowBoxUri)
                ->and($upstreamInbox[0]['params']['position'])->toBe(['line' => 2, 'character' => 7])
            ;

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 200,
                'result' => [
                    'range' => ['start' => ['line' => 2, 'character' => 6], 'end' => ['line' => 2, 'character' => 9]],
                    'placeholder' => 'Dog',
                ],
            ]);
            expect(end($clientInbox)['result'])->toBe([
                'range' => ['start' => ['line' => 2, 'character' => 6], 'end' => ['line' => 2, 'character' => 9]],
                'placeholder' => 'Dog',
            ]);

            $dogParamRange = $findGenRange('function feed(', 'Dog');
            $dogArrowFirst = $findGenRange('@param \Closure(', 'Dog');
            $dogArrowCol2 = strpos($shadowLines[$dogArrowFirst['start']['line']], 'Dog', $dogArrowFirst['end']['character']);
            expect($dogArrowCol2)->not()->toBeFalse();
            $dogArrowSecond = [
                'start' => ['line' => $dogArrowFirst['start']['line'], 'character' => (int) $dogArrowCol2],
                'end' => ['line' => $dogArrowFirst['start']['line'], 'character' => (int) $dogArrowCol2 + 3],
            ];
            $dogNewRange = $findGenRange('new Dog()', 'Dog');

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 201,
                'method' => 'textDocument/rename',
                'params' => [
                    'textDocument' => ['uri' => $boxUri],
                    'position' => ['line' => 2, 'character' => 7],
                    'newName' => 'Hound',
                ],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 201,
                'result' => [
                    'documentChanges' => [
                        [
                            'textDocument' => ['uri' => $shadowBoxUri, 'version' => 99],
                            'edits' => [
                                ['range' => ['start' => ['line' => 2, 'character' => 6], 'end' => ['line' => 2, 'character' => 9]], 'newText' => 'Hound'],
                                ['range' => $dogParamRange, 'newText' => 'Hound'],
                                ['range' => $dogArrowFirst, 'newText' => 'Hound'],
                                ['range' => $dogArrowSecond, 'newText' => 'Hound'],
                                ['range' => $dogNewRange, 'newText' => 'Hound'],
                            ],
                        ],
                        [
                            'textDocument' => ['uri' => $shadowPlainUri, 'version' => null],
                            'edits' => [
                                ['range' => ['start' => ['line' => 1, 'character' => 9], 'end' => ['line' => 1, 'character' => 12]], 'newText' => 'Hound'],
                            ],
                        ],
                        [
                            'kind' => 'rename',
                            'oldUri' => $shadowBoxUri,
                            'newUri' => UriMapper::pathToUri($shadowDir . '/src/Hound.php'),
                        ],
                    ],
                ],
            ]);

            $renameRes = end($clientInbox)['result'];
            $boxDocChange = $renameRes['documentChanges'][0];
            expect($boxDocChange['textDocument']['uri'])->toBe($boxUri)
                ->and($boxDocChange['textDocument']['version'])->toBe(7)
                ->and($boxDocChange['edits'])->toBe([
                    ['range' => ['start' => ['line' => 2, 'character' => 6], 'end' => ['line' => 2, 'character' => 9]], 'newText' => 'Hound'],
                    ['range' => ['start' => ['line' => 4, 'character' => 14], 'end' => ['line' => 4, 'character' => 17]], 'newText' => 'Hound'],
                    ['range' => ['start' => ['line' => 4, 'character' => 23], 'end' => ['line' => 4, 'character' => 26]], 'newText' => 'Hound'],
                    ['range' => ['start' => ['line' => 4, 'character' => 36], 'end' => ['line' => 4, 'character' => 39]], 'newText' => 'Hound'],
                    ['range' => ['start' => ['line' => 10, 'character' => 13], 'end' => ['line' => 10, 'character' => 16]], 'newText' => 'Hound'],
                ])
                ->and($renameRes['documentChanges'][1]['textDocument']['uri'])->toBe($plainUri)
                ->and($renameRes['documentChanges'][2])->toBe([
                    'kind' => 'rename',
                    'oldUri' => $boxUri,
                    'newUri' => UriMapper::pathToUri($projectDir . '/src/Hound.tphp'),
                ])
            ;

            $countDeclRange = $findGenRange('$count = 1;', '$count');
            $countUseRange = $findGenRange('use ($count)', '$count');
            $countBodyRange = $findGenRange('return $count + 1;', '$count');

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 202,
                'method' => 'textDocument/rename',
                'params' => [
                    'textDocument' => ['uri' => $boxUri],
                    'position' => ['line' => 6, 'character' => 5],
                    'newName' => '$total',
                ],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 202,
                'result' => [
                    'changes' => [
                        $shadowBoxUri => [
                            ['range' => $countDeclRange, 'newText' => '$total'],
                            ['range' => $countUseRange, 'newText' => '$total'],
                            ['range' => $countBodyRange, 'newText' => '$total'],
                        ],
                    ],
                ],
            ]);

            $varRenameEdits = end($clientInbox)['result']['changes'][$boxUri];
            expect($varRenameEdits)->toBe([
                ['range' => ['start' => ['line' => 6, 'character' => 4], 'end' => ['line' => 6, 'character' => 10]], 'newText' => '$total'],
                ['range' => ['start' => ['line' => 8, 'character' => 15], 'end' => ['line' => 8, 'character' => 21]], 'newText' => '$total'],
            ]);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
