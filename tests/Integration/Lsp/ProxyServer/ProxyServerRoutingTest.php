<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\JsonRpcTransport;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('ProxyServer: Routing, Lifecycle & Watched Files', function () {
    test('ProxyServer routes initialize, didOpen, completion inside unclosed <, definition, and filtered diagnostics end-to-end', function () {
        $projectDir = TempWorkspace::create('tphp-proxy-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-proxy-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            $runnerFile = $projectDir . '/src/Runner.tphp';
            $dogFile = $projectDir . '/src/Dog.php';

            $tphpSource = "<?php\n\nclass Runner\n{\n    public function run(): void\n    {\n        \$b = new Box<Do\n    }\n}\n";
            file_put_contents($runnerFile, $tphpSource);
            file_put_contents($dogFile, "<?php\nclass Dog {}\n");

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

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($projectDir)],
            ]);

            expect($upstreamInbox[0]['params']['rootUri'])->toBe(UriMapper::pathToUri($shadowDir));

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => [
                    'capabilities' => [
                        'completionProvider' => ['triggerCharacters' => ['>']],
                        'documentFormattingProvider' => true,
                        'codeActionProvider' => true,
                        'renameProvider' => true,
                        'semanticTokensProvider' => ['full' => true],
                        'inlayHintProvider' => true,
                    ],
                ],
            ]);

            $initCaps = $clientInbox[0]['result']['capabilities'];
            expect($initCaps['completionProvider']['triggerCharacters'])->toContain('<')
                ->and($initCaps['documentFormattingProvider'])->toBeTrue()
                ->and($initCaps['documentRangeFormattingProvider'])->toBeTrue()
                ->and($initCaps['codeActionProvider'])->toBeFalse()
                ->and($initCaps['renameProvider'])->toBeTrue()
                ->and(\array_key_exists('semanticTokensProvider', $initCaps))->toBeFalse()
                ->and(\array_key_exists('inlayHintProvider', $initCaps))->toBeFalse()
            ;

            $runnerUri = UriMapper::pathToUri($runnerFile);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => [
                        'uri' => $runnerUri,
                        'languageId' => 'tphp',
                        'version' => 1,
                        'text' => $tphpSource,
                    ],
                ],
            ]);

            $didOpenDiag = end($clientInbox);
            expect($didOpenDiag['method'])->toBe('textDocument/publishDiagnostics')
                ->and($didOpenDiag['params']['uri'])->toBe($runnerUri)
                ->and($didOpenDiag['params']['diagnostics'])->toHaveCount(1)
                ->and($didOpenDiag['params']['diagnostics'][0]['source'])->toBe('tphp')
            ;

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri],
                    'position' => ['line' => 6, 'character' => 23],
                ],
            ]);

            expect($upstreamInbox)->toHaveCount(2)
                ->and($upstreamInbox[0]['method'])->toBe('textDocument/didChange')
                ->and($upstreamInbox[0]['params']['contentChanges'][0]['text'])->toContain('function __tphp_type_probe(Do $__tphp): void {}')
                ->and($upstreamInbox[1]['method'])->toBe('textDocument/completion')
            ;

            $compPos = $upstreamInbox[1]['params']['position'];
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 2,
                'result' => [
                    [
                        'label' => 'Dog',
                        'kind' => 7,
                        'textEdit' => [
                            'range' => [
                                'start' => ['line' => $compPos['line'], 'character' => $compPos['character'] - 2],
                                'end' => ['line' => $compPos['line'], 'character' => $compPos['character']],
                            ],
                            'newText' => 'Dog',
                        ],
                    ],
                ],
            ]);

            expect($upstreamInbox)->toHaveCount(3)
                ->and($upstreamInbox[2]['method'])->toBe('textDocument/didChange')
            ;

            $compResponse = end($clientInbox);
            expect($compResponse['id'])->toBe(2)
                ->and($compResponse['result'][0]['label'])->toBe('Dog')
                ->and($compResponse['result'][0]['textEdit']['range'])->toBe([
                    'start' => ['line' => 6, 'character' => 21],
                    'end' => ['line' => 6, 'character' => 23],
                ])
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer returns exit code 0 only after shutdown and 1 when exiting without shutdown', function () {
        $proxy = new ProxyServer(
            sendToClient: static function (array $msg): void {
            },
            sendToUpstream: static function (array $msg): void {
            },
        );

        expect($proxy->exitCode())->toBe(1);

        $proxy->handleClientMessage(['jsonrpc' => '2.0', 'method' => 'exit', 'params' => null]);
        expect($proxy->shouldExit())->toBeTrue()
            ->and($proxy->exitCode())->toBe(1)
        ;

        $cleanProxy = new ProxyServer(
            sendToClient: static function (array $msg): void {
            },
            sendToUpstream: static function (array $msg): void {
            },
        );
        $cleanProxy->handleClientMessage(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'shutdown', 'params' => null]);
        $cleanProxy->handleClientMessage(['jsonrpc' => '2.0', 'method' => 'exit', 'params' => null]);

        expect($cleanProxy->shouldExit())->toBeTrue()
            ->and($cleanProxy->exitCode())->toBe(0)
        ;

        if (\DIRECTORY_SEPARATOR !== '\\') {
            $autoload = (string) realpath(__DIR__ . '/../../../../vendor/autoload.php');
            $runnerCode = 'require ' . var_export($autoload, true) . '; exit(\\TypePHP\\Lang\\Internal\\Lsp\\ProxyServer::runStdio([\\PHP_BINARY, "-r", "stream_get_contents(STDIN);"]));';

            $runCase = static function (array $messages) use ($runnerCode): int {
                $proc = proc_open([\PHP_BINARY, '-r', $runnerCode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                expect($proc)->not()->toBeFalse();
                if (! \is_resource($proc)) {
                    return -1;
                }
                foreach ($messages as $m) {
                    fwrite($pipes[0], JsonRpcTransport::encode($m));
                }
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);

                return proc_close($proc);
            };

            expect($runCase([
                ['jsonrpc' => '2.0', 'method' => 'exit', 'params' => null],
            ]))->toBe(1)
                ->and($runCase([
                    ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'shutdown', 'params' => null],
                    ['jsonrpc' => '2.0', 'method' => 'exit', 'params' => null],
                ]))->toBe(0)
            ;
        }
    });

    test('ProxyServer rewrites URIs and UTF-16 ranges on default passthrough requests and watched files', function () {
        $projectDir = TempWorkspace::create('tphp-passthrough-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-passthrough-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            $runnerFile = $projectDir . '/src/Runner.tphp';
            $boxFile = $projectDir . '/src/Box.tphp';

            $runnerSource = "<?php\n\nclass Runner\n{\n    public function map<T>((T) => T \$fn): T\n    {\n        \$x = 1;\n\n        return \$x;\n    }\n}\n";
            $boxSource = "<?php\n\nclass Box<T, U>\n{\n    public T \$val;\n}\n";
            file_put_contents($runnerFile, $runnerSource);
            file_put_contents($boxFile, $boxSource);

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

            $runnerUri = UriMapper::pathToUri($runnerFile);
            $shadowRunnerUri = UriMapper::pathToUri($shadowDir . '/src/Runner.php');
            $boxUri = UriMapper::pathToUri($boxFile);
            $shadowBoxUri = UriMapper::pathToUri($shadowDir . '/src/Box.php');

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
                        'uri' => $runnerUri,
                        'languageId' => 'tphp',
                        'version' => 1,
                        'text' => $runnerSource,
                    ],
                ],
            ]);

            $transpiledLines = explode("\n", (string) file_get_contents($shadowDir . '/src/Runner.php'));
            $genReturnLine = (int) array_search('        return $x;', $transpiledLines, true);
            expect($genReturnLine)->toBeGreaterThan(8);

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 10,
                'method' => 'textDocument/documentHighlight',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri],
                    'position' => ['line' => 8, 'character' => 15],
                ],
            ]);

            expect($upstreamInbox[0]['params']['textDocument']['uri'])->toBe($shadowRunnerUri)
                ->and($upstreamInbox[0]['params']['position'])->toBe(['line' => $genReturnLine, 'character' => 15])
            ;

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 10,
                'result' => [
                    [
                        'range' => [
                            'start' => ['line' => $genReturnLine, 'character' => 15],
                            'end' => ['line' => $genReturnLine, 'character' => 17],
                        ],
                        'kind' => 2,
                    ],
                ],
            ]);

            $hlRes = end($clientInbox);
            expect($hlRes['result'][0]['range'])->toBe([
                'start' => ['line' => 8, 'character' => 15],
                'end' => ['line' => 8, 'character' => 17],
            ]);

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 11,
                'method' => 'callHierarchy/incomingCalls',
                'params' => [
                    'item' => [
                        'name' => 'map',
                        'kind' => 6,
                        'uri' => $runnerUri,
                        'range' => [
                            'start' => ['line' => 8, 'character' => 8],
                            'end' => ['line' => 8, 'character' => 18],
                        ],
                        'selectionRange' => [
                            'start' => ['line' => 8, 'character' => 8],
                            'end' => ['line' => 8, 'character' => 18],
                        ],
                    ],
                ],
            ]);

            expect($upstreamInbox[0]['params']['item']['uri'])->toBe($shadowRunnerUri)
                ->and($upstreamInbox[0]['params']['item']['range'])->toBe([
                    'start' => ['line' => $genReturnLine, 'character' => 8],
                    'end' => ['line' => $genReturnLine, 'character' => 18],
                ])
            ;

            $boxLines = explode("\n", (string) file_get_contents($shadowDir . '/src/Box.php'));
            $genBoxLine = (int) array_search('class Box', $boxLines, true);
            expect($genBoxLine)->toBeGreaterThan(2);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 11,
                'result' => [
                    [
                        'from' => [
                            'name' => 'Box',
                            'kind' => 5,
                            'uri' => $shadowBoxUri,
                            'range' => [
                                'start' => ['line' => $genBoxLine, 'character' => 6],
                                'end' => ['line' => $genBoxLine, 'character' => 9],
                            ],
                            'selectionRange' => [
                                'start' => ['line' => $genBoxLine, 'character' => 6],
                                'end' => ['line' => $genBoxLine, 'character' => 9],
                            ],
                        ],
                        'fromRanges' => [
                            [
                                'start' => ['line' => $genBoxLine, 'character' => 6],
                                'end' => ['line' => $genBoxLine, 'character' => 9],
                            ],
                        ],
                    ],
                ],
            ]);

            $callRes = end($clientInbox);
            expect($callRes['result'][0]['from']['uri'])->toBe($boxUri)
                ->and($callRes['result'][0]['from']['range'])->toBe([
                    'start' => ['line' => 2, 'character' => 6],
                    'end' => ['line' => 2, 'character' => 9],
                ])
                ->and($callRes['result'][0]['fromRanges'][0])->toBe([
                    'start' => ['line' => 2, 'character' => 6],
                    'end' => ['line' => 2, 'character' => 9],
                ])
            ;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 12,
                'method' => 'textDocument/foldingRange',
                'params' => ['textDocument' => ['uri' => $runnerUri]],
            ]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 12,
                'result' => [
                    ['startLine' => $genReturnLine - 2, 'endLine' => $genReturnLine + 1],
                ],
            ]);

            $foldRes = end($clientInbox);
            expect($foldRes['result'][0])->toBe(['startLine' => 6, 'endLine' => 9]);

            $newTphp = $projectDir . '/src/Added.tphp';
            $newTphpUri = UriMapper::pathToUri($newTphp);
            $shadowAddedUri = UriMapper::pathToUri($shadowDir . '/src/Added.php');
            file_put_contents($newTphp, "<?php\n\nclass Added<T> {}\n");

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'workspace/didChangeWatchedFiles',
                'params' => [
                    'changes' => [
                        ['uri' => $newTphpUri, 'type' => 1],
                    ],
                ],
            ]);

            expect($upstreamInbox[0]['params']['changes'][0]['uri'])->toBe($shadowAddedUri)
                ->and(is_file($shadowDir . '/src/Added.php'))->toBeTrue()
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer rewrites composer/vendor/php watched files to shadow URIs and polls out-of-band composer install/update changes', function () {
        $projectDir = TempWorkspace::create('tphp-composer-watch-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-composer-watch-shadow')->root;

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/composer.json', (string) json_encode(['require' => []]));

            $workspace = new ShadowWorkspace($projectDir, $shadowDir);
            /** @var list<array<string, mixed>> $upstreamInbox */
            $upstreamInbox = [];

            $proxy = new ProxyServer(
                sendToClient: static function (array $msg): void {
                },
                sendToUpstream: static function (array $msg) use (&$upstreamInbox): void {
                    $upstreamInbox[] = $msg;
                },
                workspace: $workspace,
            );

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($projectDir)],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);

            $newPhp = $projectDir . '/src/Plain.php';
            file_put_contents($newPhp, "<?php\nclass Plain {}\n");

            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'workspace/didChangeWatchedFiles',
                'params' => [
                    'changes' => [
                        ['uri' => UriMapper::pathToUri($newPhp), 'type' => 1],
                        ['uri' => UriMapper::pathToUri($projectDir . '/composer.json'), 'type' => 2],
                    ],
                ],
            ]);

            expect($upstreamInbox[0]['params']['changes'][0]['uri'])->toBe(UriMapper::pathToUri($shadowDir . '/src/Plain.php'))
                ->and($upstreamInbox[0]['params']['changes'][1]['uri'])->toBe(UriMapper::pathToUri($shadowDir . '/composer.json'))
                ->and(is_file($shadowDir . '/src/Plain.php'))->toBeTrue()
            ;

            mkdir($projectDir . '/vendor/composer', 0777, true);
            file_put_contents($projectDir . '/composer.lock', '{"packages":[]}');
            file_put_contents($projectDir . '/vendor/composer/installed.json', '{"packages":[]}');
            file_put_contents($projectDir . '/vendor/composer/autoload_psr4.php', "<?php\nreturn [];\n");

            $upstreamInbox = [];
            $proxy->pollWorkspaceChanges(force: true);

            expect($upstreamInbox)->toHaveCount(1)
                ->and($upstreamInbox[0]['method'])->toBe('workspace/didChangeWatchedFiles')
                ->and(is_dir($shadowDir . '/vendor'))->toBeTrue()
                ->and(is_file($shadowDir . '/composer.lock'))->toBeTrue()
            ;

            $notifiedUris = array_column($upstreamInbox[0]['params']['changes'], 'uri');
            expect($notifiedUris)->toContain(UriMapper::pathToUri($shadowDir . '/composer.lock'))
                ->and($notifiedUris)->toContain(UriMapper::pathToUri($shadowDir . '/vendor/composer/installed.json'))
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ShadowWorkspace canonicalizes sys_get_temp_dir() and ProxyServer remaps verbatim shadow URIs on references and CodeLens', function () {
        $projectDir = TempWorkspace::create('tphp-verbatim-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-verbatim-shadow')->root;

        try {
            $defaultWorkspace = new ShadowWorkspace($projectDir);
            $realTmp = realpath(sys_get_temp_dir());
            $expectedTmp = UriMapper::normalizePath($realTmp !== false ? $realTmp : sys_get_temp_dir());
            expect($defaultWorkspace->uriMapper()->shadowRoot())->toStartWith($expectedTmp . '/tphp-lsp-');

            mkdir($projectDir . '/routes', 0777, true);
            mkdir($projectDir . '/app/Http/Controllers', 0777, true);

            $webFile = $projectDir . '/routes/web.php';
            $ctrlFile = $projectDir . '/app/Http/Controllers/HomeController.tphp';
            $ctrlSrc = "<?php\n\nnamespace App\\Http\\Controllers;\n\nclass HomeController\n{\n    public function users(): void {}\n}\n";

            file_put_contents($webFile, "<?php\n\nuse App\\Http\\Controllers\\HomeController;\n\nRoute::get('/users', [HomeController::class, 'users']);\n");
            file_put_contents($ctrlFile, $ctrlSrc);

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

            $realWebUri = UriMapper::pathToUri($webFile);
            $realCtrlUri = UriMapper::pathToUri($ctrlFile);
            $shadowWebPath = $shadowDir . '/routes/web.php';
            $upstreamWebUri = \DIRECTORY_SEPARATOR === '\\'
                ? ('file:////?/' . ltrim($shadowWebPath, '/'))
                : UriMapper::pathToUri($shadowWebPath);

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
                    'textDocument' => ['uri' => $realCtrlUri, 'languageId' => 'tphp', 'version' => 1, 'text' => $ctrlSrc],
                ],
            ]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 101,
                'method' => 'textDocument/references',
                'params' => [
                    'textDocument' => ['uri' => $realCtrlUri],
                    'position' => ['line' => 6, 'character' => 20],
                    'context' => ['includeDeclaration' => false],
                ],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 101,
                'result' => [
                    [
                        'uri' => $upstreamWebUri,
                        'range' => [
                            'start' => ['line' => 4, 'character' => 22],
                            'end' => ['line' => 4, 'character' => 36],
                        ],
                    ],
                ],
            ]);

            $refsRes = end($clientInbox);
            expect($refsRes['id'])->toBe(101)
                ->and($refsRes['result'][0]['uri'])->toBe($realWebUri)
            ;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 102,
                'method' => 'textDocument/codeLens',
                'params' => ['textDocument' => ['uri' => $realCtrlUri]],
            ]);

            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 102,
                'result' => [
                    [
                        'range' => ['start' => ['line' => 6, 'character' => 4], 'end' => ['line' => 6, 'character' => 27]],
                        'command' => [
                            'title' => '1 reference',
                            'command' => 'editor.action.showReferences',
                            'arguments' => [
                                UriMapper::pathToUri($shadowDir . '/app/Http/Controllers/HomeController.php'),
                                ['line' => 6, 'character' => 20],
                                [
                                    [
                                        'uri' => $upstreamWebUri,
                                        'range' => ['start' => ['line' => 4, 'character' => 22], 'end' => ['line' => 4, 'character' => 36]],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

            $lensRes = end($clientInbox);
            expect($lensRes['id'])->toBe(102)
                ->and($lensRes['result'][0]['command']['arguments'][0])->toBe($realCtrlUri)
                ->and($lensRes['result'][0]['command']['arguments'][2][0]['uri'])->toBe($realWebUri)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
