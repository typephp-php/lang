<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('ProxyServer: Formatting, CodeLens & Auto-Import Spacing', function () {
    test('ProxyServer handles textDocument/formatting and textDocument/rangeFormatting locally without forwarding to upstream', function () {
        $projectDir = TempWorkspace::create('tphp-fmt-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-fmt-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            $file = $projectDir . '/src/Box.tphp';
            $dirty = "<?php\nclass Box<T>{\npublic function get():T{return \$this->v;}\n}\n";
            file_put_contents($file, $dirty);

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

            $uri = UriMapper::pathToUri($file);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($projectDir)],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);

            $initCaps = $clientInbox[0]['result']['capabilities'];
            expect($initCaps['documentFormattingProvider'])->toBeTrue()
                ->and($initCaps['documentRangeFormattingProvider'])->toBeTrue()
            ;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $dirty],
                ],
            ]);

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 40,
                'method' => 'textDocument/formatting',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'options' => ['tabSize' => 4, 'insertSpaces' => true],
                ],
            ]);

            expect($upstreamInbox)->toBe([]);
            $fmtRes = end($clientInbox);
            expect($fmtRes['id'])->toBe(40)
                ->and($fmtRes['result'])->not()->toBeEmpty()
                ->and($fmtRes['result'][0]['newText'])->toContain('class Box<T>')
            ;

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 41,
                'method' => 'textDocument/rangeFormatting',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => [
                        'start' => ['line' => 1, 'character' => 0],
                        'end' => ['line' => 1, 'character' => 13],
                    ],
                    'options' => ['tabSize' => 4, 'insertSpaces' => true],
                ],
            ]);

            expect($upstreamInbox)->toBe([]);
            $rangeRes = end($clientInbox);
            expect($rangeRes['id'])->toBe(41)
                ->and($rangeRes['result'])->not()->toBeEmpty()
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer rewrites editor.action.showReferences CodeLens arguments back to .tphp URIs/positions and drops empty lenses', function () {
        $projectDir = TempWorkspace::create('tphp-codelens-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-codelens-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            $file = $projectDir . '/src/Box.tphp';
            $src = "<?php\n\nclass Box<T>\n{\n    public function add(T \$item): void {}\n}\n\n\$b = new Box<int>();\n\$b->add(1);\n";
            file_put_contents($file, $src);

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

            $realUri = UriMapper::pathToUri($file);
            $shadowUri = UriMapper::pathToUri($shadowDir . '/src/Box.php');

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
                    'textDocument' => ['uri' => $realUri, 'languageId' => 'tphp', 'version' => 1, 'text' => $src],
                ],
            ]);

            $genLines = explode("\n", (string) file_get_contents($shadowDir . '/src/Box.php'));
            $genAddLine = 0;
            $genCallLine = 0;
            foreach ($genLines as $idx => $lineText) {
                if (str_contains($lineText, 'public function add(')) {
                    $genAddLine = $idx;
                }
                if (str_contains($lineText, '$b->add(1);')) {
                    $genCallLine = $idx;
                }
            }

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 88,
                'method' => 'textDocument/codeLens',
                'params' => ['textDocument' => ['uri' => $realUri]],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 88,
                'result' => [
                    [
                        'range' => ['start' => ['line' => $genAddLine, 'character' => 4], 'end' => ['line' => $genAddLine, 'character' => 23]],
                        'command' => [
                            'title' => '1 reference',
                            'command' => 'editor.action.showReferences',
                            'arguments' => [
                                $shadowUri,
                                ['line' => $genAddLine, 'character' => 20],
                                [
                                    [
                                        'uri' => $shadowUri,
                                        'range' => ['start' => ['line' => $genCallLine, 'character' => 4], 'end' => ['line' => $genCallLine, 'character' => 7]],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 5]],
                    ],
                ],
            ]);

            $res = end($clientInbox);
            expect($res['id'])->toBe(88)
                ->and($res['result'])->toHaveCount(1)
                ->and($res['result'][0]['range']['start']['line'])->toBe(4)
                ->and($res['result'][0]['command']['arguments'][0])->toBe($realUri)
                ->and($res['result'][0]['command']['arguments'][1]['line'])->toBe(4)
                ->and($res['result'][0]['command']['arguments'][2][0]['uri'])->toBe($realUri)
                ->and($res['result'][0]['command']['arguments'][2][0]['range']['start']['line'])->toBe(8)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer inserts blank lines around auto-imported use statements after <?php and namespace without spacing existing use groups', function () {
        $projectDir = TempWorkspace::create('tphp-autoimport-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-autoimport-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            $file = $projectDir . '/src/Index.tphp';
            $src = "<?php\n\nclass Box<T> {}\n\n\$x = TypePHP::getGenericType(\$b);\n";
            file_put_contents($file, $src);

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
                'id' => 91,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'position' => ['line' => 4, 'character' => 12],
                ],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 91,
                'result' => [
                    [
                        'label' => 'TypePHP',
                        'kind' => 7,
                        'additionalTextEdits' => [
                            [
                                'range' => [
                                    'start' => ['line' => 1, 'character' => 0],
                                    'end' => ['line' => 1, 'character' => 0],
                                ],
                                'newText' => "use TypePHP\\TypePHP;\n",
                            ],
                        ],
                    ],
                ],
            ]);

            $edit = end($clientInbox)['result'][0]['additionalTextEdits'][0];
            expect($edit['newText'])->toBe("\nuse TypePHP\\TypePHP;\n");

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 92,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'position' => ['line' => 4, 'character' => 12],
                ],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 92,
                'result' => [
                    [
                        'label' => 'TypePHP',
                        'kind' => 7,
                        'additionalTextEdits' => [
                            [
                                'range' => [
                                    'start' => ['line' => 0, 'character' => 30],
                                    'end' => ['line' => 0, 'character' => 30],
                                ],
                                'newText' => "\nuse TypePHP\\TypePHP;\n",
                            ],
                        ],
                    ],
                ],
            ]);

            $editAfterOpen = end($clientInbox)['result'][0]['additionalTextEdits'][0];
            expect($editAfterOpen['newText'])->toBe("\n\nuse TypePHP\\TypePHP;");

            $groupedSrc = "<?php\n\nuse Foo\\Bar;\n\nclass Box<T> {}\n";
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'version' => 2],
                    'contentChanges' => [['text' => $groupedSrc]],
                ],
            ]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 93,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'position' => ['line' => 4, 'character' => 10],
                ],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 93,
                'result' => [
                    [
                        'label' => 'TypePHP',
                        'kind' => 7,
                        'additionalTextEdits' => [
                            [
                                'range' => [
                                    'start' => ['line' => 2, 'character' => 0],
                                    'end' => ['line' => 2, 'character' => 0],
                                ],
                                'newText' => "use TypePHP\\TypePHP;\n",
                            ],
                        ],
                    ],
                ],
            ]);

            $groupedEdit = end($clientInbox)['result'][0]['additionalTextEdits'][0];
            expect($groupedEdit['newText'])->toBe("use TypePHP\\TypePHP;\n");
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer keeps cached CodeLenses steady across mid-typing empty/partial responses and refreshes once diagnostics confirm a clean deletion', function () {
        $projectDir = TempWorkspace::create('tphp-codelens-stable-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-codelens-stable-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            $file = $projectDir . '/src/DateRange.tphp';
            $validSrc = "<?php\n\nfinal readonly class DateRange(\n    public DateTimeImmutable \$start,\n    public DateTimeImmutable \$end,\n) {}\n";
            file_put_contents($file, $validSrc);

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
                workspace: new ShadowWorkspace($projectDir, $shadowDir),
            );

            $uri = UriMapper::pathToUri($file);
            $shadowUri = UriMapper::pathToUri($shadowDir . '/src/DateRange.php');

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'rootUri' => UriMapper::pathToUri($projectDir),
                    'capabilities' => ['workspace' => ['codeLens' => ['refreshSupport' => true]]],
                ],
            ]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => ['capabilities' => ['diagnosticProvider' => ['interFileDependencies' => false]]],
            ]);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $validSrc]],
            ]);

            $lens = static fn (int $line, string $title): array => [
                'range' => ['start' => ['line' => $line, 'character' => 0], 'end' => ['line' => $line, 'character' => 5]],
                'command' => ['title' => $title, 'command' => 'editor.action.showReferences', 'arguments' => [$shadowUri, ['line' => $line, 'character' => 0], []]],
            ];

            $proxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'textDocument/codeLens', 'params' => ['textDocument' => ['uri' => $uri]]]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 2, 'result' => [$lens(2, '0 references'), $lens(3, '1 reference'), $lens(4, '1 reference')]]);
            expect(end($clientInbox)['result'])->toHaveCount(3);

            $brokenSrc = str_replace(') {}', ") {\n    init {\n        \$this->\n    }\n}", $validSrc);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => ['textDocument' => ['uri' => $uri, 'version' => 2], 'contentChanges' => [['text' => $brokenSrc]]],
            ]);

            $proxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'textDocument/codeLens', 'params' => ['textDocument' => ['uri' => $uri]]]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 3, 'result' => []]);
            expect(end($clientInbox)['result'])->toHaveCount(3);

            $proxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'textDocument/codeLens', 'params' => ['textDocument' => ['uri' => $uri]]]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 4, 'result' => [$lens(2, '0 references')]]);
            expect(end($clientInbox)['result'])->toHaveCount(3);

            $clientInbox = [];
            $proxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'textDocument/diagnostic', 'params' => ['textDocument' => ['uri' => $uri]]]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 5,
                'result' => ['kind' => 'full', 'items' => [['range' => ['start' => ['line' => 6, 'character' => 8], 'end' => ['line' => 6, 'character' => 15]], 'severity' => 1, 'code' => 'syntax_error', 'message' => 'Unexpected `}`']]],
            ]);
            expect(array_column($clientInbox, 'method'))->not()->toContain('workspace/codeLens/refresh');

            $reducedSrc = str_replace("    public DateTimeImmutable \$end,\n", '', $validSrc);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => ['textDocument' => ['uri' => $uri, 'version' => 3], 'contentChanges' => [['text' => $reducedSrc]]],
            ]);
            $proxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'textDocument/codeLens', 'params' => ['textDocument' => ['uri' => $uri]]]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 6, 'result' => [$lens(2, '0 references'), $lens(3, '1 reference')]]);
            expect(end($clientInbox)['result'])->toHaveCount(3);

            $clientInbox = [];
            $proxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'textDocument/diagnostic', 'params' => ['textDocument' => ['uri' => $uri]]]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 7, 'result' => ['kind' => 'full', 'items' => []]]);
            $refreshMsg = array_values(array_filter($clientInbox, static fn (array $m): bool => ($m['method'] ?? null) === 'workspace/codeLens/refresh'));
            expect($refreshMsg)->toHaveCount(1);

            $upstreamInbox = [];
            $proxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => $refreshMsg[0]['id'], 'result' => null]);
            expect($upstreamInbox)->toBe([]);

            $proxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'textDocument/codeLens', 'params' => ['textDocument' => ['uri' => $uri]]]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 8, 'result' => [$lens(2, '0 references'), $lens(3, '1 reference')]]);
            expect(end($clientInbox)['result'])->toHaveCount(2);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
