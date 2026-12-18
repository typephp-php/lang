<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Internal\Lsp\JsonRpcTransport;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Lang;

function lspTestCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function lspTestRemoveDir(string $dir): void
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

describe('LSP Proxy Foundation (Transport, UriMapper, CompletionEnricher, DiagnosticFilter, ProxyServer)', function () {
    test('JsonRpcTransport decodes chunked and coalesced Content-Length frames', function () {
        $msg1 = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []];
        $msg2 = ['jsonrpc' => '2.0', 'method' => 'initialized', 'params' => []];
        $wire = JsonRpcTransport::encode($msg1) . JsonRpcTransport::encode($msg2);

        $transport = new JsonRpcTransport();
        $transport->feed(substr($wire, 0, 12));
        expect($transport->popMessage())->toBeNull();

        $transport->feed(substr($wire, 12));
        expect($transport->popMessage())->toBe($msg1)
            ->and($transport->popMessage())->toBe($msg2)
            ->and($transport->popMessage())->toBeNull()
        ;
    });

    test('UriMapper converts paths and shadow/real URIs bidirectionally', function () {
        $tmpDir = lspTestCreateDir('tphp-urimap');
        $shadowDir = lspTestCreateDir('tphp-urimap-shadow');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $tphpFile = $tmpDir . '/src/Box.tphp';
            $phpFile = $tmpDir . '/src/Animal.php';
            file_put_contents($tphpFile, "<?php\nclass Box<T> {}\n");
            file_put_contents($phpFile, "<?php\nclass Animal {}\n");

            $mapper = new UriMapper($tmpDir, $shadowDir);

            $tphpUri = UriMapper::pathToUri($tphpFile);
            $shadowTphpUri = $mapper->toShadowUri($tphpUri);
            $phpUri = UriMapper::pathToUri($phpFile);
            $shadowPhpUri = $mapper->toShadowUri($phpUri);

            expect($shadowTphpUri)->toBe(UriMapper::pathToUri($shadowDir . '/src/Box.php'))
                ->and($mapper->toRealUri($shadowTphpUri))->toBe($tphpUri)
                ->and($shadowPhpUri)->toBe(UriMapper::pathToUri($shadowDir . '/src/Animal.php'))
                ->and($mapper->toRealUri($shadowPhpUri))->toBe($phpUri)
            ;

            $wslMapper = new UriMapper($tmpDir, $shadowDir, 'file://wsl.localhost/Ubuntu');
            $wslUri = 'file://wsl.localhost/Ubuntu' . $tphpFile;
            $wslShadow = $wslMapper->toShadowUri($wslUri);

            expect(UriMapper::uriToPath($wslUri))->toBe($tphpFile)
                ->and($wslShadow)->toBe(UriMapper::pathToUri($shadowDir . '/src/Box.php'))
                ->and($wslMapper->toRealUri($wslShadow))->toBe($wslUri)
            ;
        } finally {
            lspTestRemoveDir($tmpDir);
            lspTestRemoveDir($shadowDir);
        }
    });

    test('CompletionEnricher virtually closes unclosed generics and detects type positions', function () {
        // 1. Mid-typing `new Box<Do|` -> closes to `new Box<Do>`
        $src1 = "<?php\n\n\$b = new Box<Do\n";
        $prep1 = CompletionEnricher::prepareForCompletion($src1, 2, 15);
        expect($prep1['source'])->toBe("<?php\n\n\$b = new Box<Do>\n")
            ->and($prep1['insertedLength'])->toBe(1)
            ->and($prep1['inTypePosition'])->toBeTrue()
        ;

        // 2. Empty generic slot `new Box<|()` -> inserts `mixed>` so TypeParser doesn't reject `<>`
        $src2 = "<?php\n\n\$b = new Box<();\n";
        $prep2 = CompletionEnricher::prepareForCompletion($src2, 2, 13);
        expect($prep2['source'])->toBe("<?php\n\n\$b = new Box<mixed>();\n")
            ->and($prep2['insertedLength'])->toBe(6)
            ->and($prep2['inTypePosition'])->toBeTrue()
        ;

        // 3. Already closed `new Box<Do|>()` -> no virtual insertion needed
        $src3 = "<?php\n\n\$b = new Box<Do>();\n";
        $prep3 = CompletionEnricher::prepareForCompletion($src3, 2, 15);
        expect($prep3['source'])->toBe($src3)
            ->and($prep3['insertedLength'])->toBe(0)
            ->and($prep3['inTypePosition'])->toBeTrue()
        ;

        // 4. Built-in type keyword filtering
        $posItems = CompletionEnricher::builtinTypeCompletionItems('pos');
        $labels = array_column($posItems, 'label');
        expect($labels)->toContain('positive-int')
            ->and($labels)->toContain('positive-float')
            ->and($labels)->not()->toContain('class-string')
        ;
    });

    test('DiagnosticFilter keeps tphp structural errors and PHP syntax errors while dropping upstream type-inference diagnostics', function () {
        $tphp = "<?php\n\nfunction demo(positive-int \$x): int\n{\n    return \$x\n}\n";
        $res = Lang::transpileWithMap($tphp, 'src/Demo.tphp', tolerant: true, lspMode: true);

        $genReturnLine = (int) array_search('    return $x', explode("\n", $res->code), true);

        $upstream = [
            // Pure PHP syntax error (MUST pass through and map back to line 4 in .tphp)
            [
                'range' => [
                    'start' => ['line' => $genReturnLine, 'character' => 13],
                    'end' => ['line' => $genReturnLine, 'character' => 14],
                ],
                'severity' => 1,
                'code' => 'syntax_error',
                'message' => 'Expected `;`',
            ],
            // Upstream type-inference warning/error (MUST be dropped to avoid false positives!)
            [
                'range' => [
                    'start' => ['line' => $genReturnLine, 'character' => 11],
                    'end' => ['line' => $genReturnLine, 'character' => 13],
                ],
                'severity' => 1,
                'code' => 'argument_type_mismatch',
                'message' => 'Expected Dog, got mixed',
            ],
            // Upstream unused import warning (MUST be dropped)
            [
                'range' => [
                    'start' => ['line' => 0, 'character' => 0],
                    'end' => ['line' => 0, 'character' => 5],
                ],
                'severity' => 2,
                'code' => 'unused_import',
                'message' => 'Unused import',
            ],
            // Upstream undefined variable warning (MUST pass through as yellow severity 2)
            [
                'range' => [
                    'start' => ['line' => $genReturnLine, 'character' => 11],
                    'end' => ['line' => $genReturnLine, 'character' => 16],
                ],
                'severity' => 2,
                'code' => 'undefined_variable',
                'message' => 'Undefined variable $missingVar',
            ],
        ];

        $merged = DiagnosticFilter::merge($res->diagnostics, $tphp, $res->sourceMap, $upstream);

        expect($merged)->toHaveCount(2)
            ->and($merged[0]['source'])->toBe('tphp-php-syntax')
            ->and($merged[0]['message'])->toBe('Expected `;`')
            ->and($merged[0]['range']['start']['line'])->toBe(4)
            ->and($merged[1]['severity'])->toBe(2)
            ->and($merged[1]['source'])->toBe('tphp-php')
            ->and($merged[1]['code'])->toBe('undefined_variable')
        ;
    });

    test('DiagnosticFilter surfaces argument_count_mismatch & unknown_named_argument as red errors, undefined symbols as yellow warnings, and suppresses TypePHP keywords & type mismatches', function () {
        $tphp = "<?php\n\nnamespace App;\n\nfunction run(unsigned-int \$n): void\n{\n    new Box<int>();\n    echo \$missing;\n}\n";
        $res = Lang::transpileWithMap($tphp, 'src/Arity.tphp', tolerant: true, lspMode: true);

        $genNewLine = (int) array_search('    /** @var Box<int> */ new Box();', explode("\n", $res->code), true);
        $genEchoLine = (int) array_search('    echo $missing;', explode("\n", $res->code), true);

        $upstream = [
            // Red structural errors (MUST pass through as severity 1)
            [
                'range' => ['start' => ['line' => $genNewLine, 'character' => 32], 'end' => ['line' => $genNewLine, 'character' => 34]],
                'severity' => 1,
                'code' => 'argument_count_mismatch',
                'message' => 'Expected 1 argument, got 0',
            ],
            [
                'range' => ['start' => ['line' => $genNewLine, 'character' => 32], 'end' => ['line' => $genNewLine, 'character' => 34]],
                'severity' => 1,
                'code' => 'unknown_named_argument',
                'message' => 'Unknown named parameter $wrong',
            ],
            // Yellow undefined symbol warning (MUST pass through as severity 2)
            [
                'range' => ['start' => ['line' => $genEchoLine, 'character' => 9], 'end' => ['line' => $genEchoLine, 'character' => 17]],
                'severity' => 1,
                'code' => 'unknown_variable',
                'message' => 'Undefined variable $missing',
            ],
            // TypePHP-only refinement keyword false positive (MUST be dropped)
            [
                'range' => ['start' => ['line' => 4, 'character' => 0], 'end' => ['line' => 4, 'character' => 12]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class unsigned-int not found',
            ],
            // Static type-mismatch & unused property noise (MUST be dropped)
            [
                'range' => ['start' => ['line' => $genEchoLine, 'character' => 9], 'end' => ['line' => $genEchoLine, 'character' => 17]],
                'severity' => 1,
                'code' => 'argument_type_mismatch',
                'message' => 'Expected int, got mixed',
            ],
            [
                'range' => ['start' => ['line' => 4, 'character' => 0], 'end' => ['line' => 4, 'character' => 5]],
                'severity' => 4,
                'code' => 'unused_property',
                'message' => 'Property is written but never read',
            ],
        ];

        $merged = DiagnosticFilter::merge($res->diagnostics, $tphp, $res->sourceMap, $upstream);

        expect($merged)->toHaveCount(3)
            ->and($merged[0]['code'])->toBe('argument_count_mismatch')
            ->and($merged[0]['severity'])->toBe(1)
            ->and($merged[0]['range']['start']['line'])->toBe(6)
            ->and($merged[1]['code'])->toBe('unknown_named_argument')
            ->and($merged[1]['severity'])->toBe(1)
            ->and($merged[2]['code'])->toBe('unknown_variable')
            ->and($merged[2]['severity'])->toBe(2)
            ->and($merged[2]['range']['start']['line'])->toBe(7)
        ;
    });

    test('ProxyServer routes initialize, didOpen, completion inside unclosed <, definition, and filtered diagnostics end-to-end', function () {
        $projectDir = lspTestCreateDir('tphp-proxy-proj');
        $shadowDir = lspTestCreateDir('tphp-proxy-shadow');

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

            // 1. Initialize rewrites rootUri to shadow workspace and filters capabilities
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
                    ],
                ],
            ]);

            $initCaps = $clientInbox[0]['result']['capabilities'];
            expect($initCaps['completionProvider']['triggerCharacters'])->toContain('<')
                ->and($initCaps['documentFormattingProvider'])->toBeTrue()
                ->and($initCaps['documentRangeFormattingProvider'])->toBeTrue()
                ->and($initCaps['codeActionProvider'])->toBeFalse()
                ->and($initCaps['renameProvider'])->toBeFalse()
            ;

            // 2. didOpen transpiles `.tphp` -> shadow `.php` and publishes `.tphp` structural error for unclosed `<`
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

            // 3. Completion at `new Box<Do|` sends FIFO virtual didChange -> completion -> restore didChange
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

            // Simulate upstream returning `Dog` completion item; proxy merges `.tphp` keywords & remaps textEdit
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
            lspTestRemoveDir($projectDir);
            lspTestRemoveDir($shadowDir);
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
            $autoload = (string) realpath(__DIR__ . '/../../../vendor/autoload.php');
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
        $projectDir = lspTestCreateDir('tphp-passthrough-proj');
        $shadowDir = lspTestCreateDir('tphp-passthrough-shadow');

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
            expect($genReturnLine)->toBeGreaterThan(8); // expanded docblock shifted lines down

            // 1. textDocument/documentHighlight rewrites URI + position outgoing, and range incoming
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

            // 2. textDocument/inlayHint maps range outgoing and remaps position + cross-file location.uri incoming
            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 11,
                'method' => 'textDocument/inlayHint',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri],
                    'range' => [
                        'start' => ['line' => 8, 'character' => 8],
                        'end' => ['line' => 8, 'character' => 18],
                    ],
                ],
            ]);

            expect($upstreamInbox[0]['params']['textDocument']['uri'])->toBe($shadowRunnerUri)
                ->and($upstreamInbox[0]['params']['range'])->toBe([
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
                        'position' => ['line' => $genReturnLine, 'character' => 17],
                        'label' => [
                            [
                                'value' => 'Box',
                                'location' => [
                                    'uri' => $shadowBoxUri,
                                    'range' => [
                                        'start' => ['line' => $genBoxLine, 'character' => 6],
                                        'end' => ['line' => $genBoxLine, 'character' => 9],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

            $hintRes = end($clientInbox);
            expect($hintRes['result'][0]['position'])->toBe(['line' => 8, 'character' => 17])
                ->and($hintRes['result'][0]['label'][0]['location']['uri'])->toBe($boxUri)
                ->and($hintRes['result'][0]['label'][0]['location']['range'])->toBe([
                    'start' => ['line' => 2, 'character' => 6],
                    'end' => ['line' => 2, 'character' => 9],
                ])
            ;

            // 3. textDocument/foldingRange remaps startLine/endLine back to .tphp lines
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

            // 4. workspace/didChangeWatchedFiles syncs new disk .tphp files and rewrites change URI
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
            lspTestRemoveDir($projectDir);
            lspTestRemoveDir($shadowDir);
        }
    });

    test('ProxyServer surfaces non-generic type-argument warnings immediately across open unsaved editor buffers', function () {
        $projectDir = lspTestCreateDir('tphp-arity-proxy-proj');
        $shadowDir = lspTestCreateDir('tphp-arity-proxy-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $userFile = $projectDir . '/src/User.tphp';
            $runnerFile = $projectDir . '/src/Runner.tphp';

            $userGeneric = "<?php\n\nnamespace Demo;\n\nclass User<T> {}\n";
            $runnerCode = "<?php\n\nnamespace Demo;\n\nfunction boot(): void\n{\n    \$u = new User<int>();\n}\n";

            file_put_contents($userFile, $userGeneric);
            file_put_contents($runnerFile, $runnerCode);
            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['Demo\\' => 'src/']],
            ]));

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

            $userUri = UriMapper::pathToUri($userFile);
            $runnerUri = UriMapper::pathToUri($runnerFile);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($projectDir)],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);

            // 1. Open both files while User<T> IS generic -> 0 warnings
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => ['textDocument' => ['uri' => $userUri, 'languageId' => 'tphp', 'version' => 1, 'text' => $userGeneric]],
            ]);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => ['textDocument' => ['uri' => $runnerUri, 'languageId' => 'tphp', 'version' => 1, 'text' => $runnerCode]],
            ]);

            $initialDiag = end($clientInbox);
            expect($initialDiag['params']['diagnostics'])->toBe([]);

            // 2. Remove <T> from User.tphp in memory (unsaved) and re-check Runner.tphp -> immediate yellow warning
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $userUri, 'version' => 2],
                    'contentChanges' => [['text' => "<?php\n\nnamespace Demo;\n\nclass User {}\n"]],
                ],
            ]);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri, 'version' => 2],
                    'contentChanges' => [['text' => $runnerCode]],
                ],
            ]);

            $warnDiag = end($clientInbox);
            expect($warnDiag['params']['uri'])->toBe($runnerUri)
                ->and($warnDiag['params']['diagnostics'])->toHaveCount(1)
                ->and($warnDiag['params']['diagnostics'][0]['severity'])->toBe(2)
                ->and($warnDiag['params']['diagnostics'][0]['code'])->toBe('non_generic_type_arguments')
                ->and($warnDiag['params']['diagnostics'][0]['range']['start']['line'])->toBe(6)
            ;
        } finally {
            lspTestRemoveDir($projectDir);
            lspTestRemoveDir($shadowDir);
        }
    });

    test('CompletionEnricher detects parameter, union, intersection, shape, multi-line generic, and statement-start type alias contexts without value-expression false positives', function () {
        // 1. Function/method/closure parameter positions
        $paramSrc = "<?php\nclass Svc { public function build(UserI";
        $prepParam = CompletionEnricher::prepareForCompletion($paramSrc, 1, 39);
        expect($prepParam['inTypePosition'])->toBeTrue();

        $secondParamSrc = "<?php\nfunction run(int \$a, UserI";
        $prepSecond = CompletionEnricher::prepareForCompletion($secondParamSrc, 1, 26);
        expect($prepSecond['inTypePosition'])->toBeTrue();

        // Default value expression after `=` must NOT be treated as a parameter type
        $defaultExprSrc = "<?php\nfunction run(int \$a = UserI";
        $prepDefault = CompletionEnricher::prepareForCompletion($defaultExprSrc, 1, 26);
        expect($prepDefault['inTypePosition'])->toBeFalse();

        // 2. Return/property unions, intersections, and array shapes
        $unionRet = "<?php\nfunction run(): int|UserI";
        expect(CompletionEnricher::prepareForCompletion($unionRet, 1, 25)['inTypePosition'])->toBeTrue();

        $intersectProp = "<?php\nclass C { public Countable&UserI";
        expect(CompletionEnricher::prepareForCompletion($intersectProp, 1, 32)['inTypePosition'])->toBeTrue();

        $shapeSrc = "<?php\nclass C { public array{id: UserI";
        expect(CompletionEnricher::prepareForCompletion($shapeSrc, 1, 32)['inTypePosition'])->toBeTrue();

        // Bitwise OR inside value expression must NOT be treated as a type position
        $bitwiseSrc = "<?php\nfunction run(): void { \$m = FLAG_A | FLAG_B";
        expect(CompletionEnricher::prepareForCompletion($bitwiseSrc, 1, 44)['inTypePosition'])->toBeFalse();

        // 3. Multi-line unclosed generic `<`
        $multiLineGeneric = "<?php\n\$b = new Box<\n    UserI\n";
        $prepMulti = CompletionEnricher::prepareForCompletion($multiLineGeneric, 2, 9);
        expect($prepMulti['inTypePosition'])->toBeTrue()
            ->and($prepMulti['insertedLength'])->toBe(1)
            ->and($prepMulti['source'])->toBe("<?php\n\$b = new Box<\n    UserI>\n")
        ;

        // 4. Statement start inside function allows local typed-local alias completion without triggering type probe
        $stmtSrc = "<?php\nfunction run(): void {\n    UserI";
        $prepStmt = CompletionEnricher::prepareForCompletion($stmtSrc, 2, 9);
        expect($prepStmt['inTypePosition'])->toBeFalse()
            ->and($prepStmt['includeLocalSymbols'])->toBeTrue()
        ;
    });

    test('CompletionEnricher scopes templates and type aliases strictly while resolving forward-declared class aliases', function () {
        $src = <<<'TPHP'
<?php

class ClosedFirst<TClosed>
{
    type SecretId = positive-int;
}

function closedHelper<TFunc>(): void {}

class OrderService<TState>
{
    type OrderId = positive-int;
    import type RemoteRow from VendorRepo;

    public function pay<R>(
        
    ): void {
        type LocalRow = array{ok: bool};
    }

    type ForwardId = positive-int;
}
TPHP;

        // Cursor inside OrderService::pay( | ) (line 15, col 8)
        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($src, 15, 8);
        $items = CompletionEnricher::localTypeSymbolCompletions($src, $cursorOffset);
        $labels = array_column($items, 'label');

        expect($labels)->toContain('TState')
            ->and($labels)->toContain('R')
            ->and($labels)->toContain('OrderId')
            ->and($labels)->toContain('RemoteRow')
            ->and($labels)->toContain('ForwardId')
            ->and($labels)->not()->toContain('TClosed')
            ->and($labels)->not()->toContain('SecretId')
            ->and($labels)->not()->toContain('TFunc')
        ;
    });

    test('ProxyServer completes scoped type aliases in parameter lists, unions, shapes, typed locals, and cross-file import type statements', function () {
        $projectDir = lspTestCreateDir('tphp-alias-comp-proj');
        $shadowDir = lspTestCreateDir('tphp-alias-comp-shadow');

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

            // 1. Cross-file `import type { UserId, User| } from UserTypes;` (line 6, col 31)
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

            // Resolved directly without sending a type probe to upstream
            expect($upstreamInbox)->toBe([]);
            $importComp = end($clientInbox);
            $importLabels = array_column($importComp['result'], 'label');
            expect($importLabels)->toContain('UserRow')
                ->and($importLabels)->not()->toContain('UserId') // already imported in `{ UserId, ... }`
            ;

            // 2. Parameter position `public function build(UserI|` (line 9, col 31)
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
            expect($upstreamInbox)->toHaveCount(2); // didChange probe + completion
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 21, 'result' => []]);
            $paramLabels = array_column(end($clientInbox)['result'], 'label');
            expect($paramLabels)->toContain('UserId')
                ->and($paramLabels)->not()->toContain('User')
            ;

            // 3. Array shape position `array{id: Serv|` (line 10, col 40)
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

            // 4. Union return position `: int|UserI|` (line 11, col 38)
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

            // 5. Statement-start typed local `Serv|` inside method body (line 14, col 12) — NO type probe!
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
            lspTestRemoveDir($projectDir);
            lspTestRemoveDir($shadowDir);
        }
    });

    test('CompletionEnricher suggests file-scoped top-level and forward-declared file aliases across functions and classes without leaking across namespaces', function () {
        $src = <<<'TPHP'
<?php

namespace Alpha {
    type AlphaId = positive-int;
}

namespace Beta {
    import type RemoteId from UserTypes;
    type BetaId = positive-int;

    function run(
        
    ): void {}

    type ForwardBeta = non-empty-string;
}
TPHP;

        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($src, 11, 8);
        $items = CompletionEnricher::localTypeSymbolCompletions($src, $cursorOffset);
        $labels = array_column($items, 'label');

        expect($labels)->toContain('RemoteId')
            ->and($labels)->toContain('BetaId')
            ->and($labels)->toContain('ForwardBeta')
            ->and($labels)->not()->toContain('AlphaId')
        ;
    });

    test('DiagnosticFilter suppresses upstream unknown_class false positives for in-scope type aliases while keeping out-of-scope, missing, and new-instantiated warnings', function () {
        $tphp = <<<'TPHP'
<?php

namespace App;

interface ClosedTypes
{
    type SecretAlias = int;
}

type StringOrInt = int|string;

function foo(StringOrInt $bar, SecretAlias $outOfScope, MissingClass $missing): void
{
    new StringOrInt();
}

function withBodyAlias(LocalRow $row): LocalRow
{
    type LocalRow = array{id: positive-int};

    return $row;
}
TPHP;

        $res = Lang::transpileWithMap($tphp, 'src/AliasDiag.tphp', tolerant: true, lspMode: true);
        $genLines = explode("\n", $res->code);

        $findPos = static function (string $needle) use ($genLines): array {
            foreach ($genLines as $lineIdx => $text) {
                $col = strpos($text, $needle);
                if ($col !== false) {
                    return ['line' => $lineIdx, 'character' => $col];
                }
            }

            throw new RuntimeException("Missing needle: {$needle}");
        };

        $fooParamAlias = $findPos('@param StringOrInt $bar');
        $fooParamAlias['character'] += 7; // `StringOrInt`

        $fooOutOfScope = $findPos('SecretAlias $outOfScope');
        $fooMissing = $findPos('MissingClass $missing');
        $newAlias = $findPos('new StringOrInt()');
        $newAlias['character'] += 4; // `StringOrInt`

        $bodyAlias = $findPos('@param LocalRow $row');
        $bodyAlias['character'] += 7; // `LocalRow`

        $upstream = [
            // 1. In-scope file alias on standalone function (MUST be suppressed, including namespace-qualified message)
            [
                'range' => ['start' => $fooParamAlias, 'end' => ['line' => $fooParamAlias['line'], 'character' => $fooParamAlias['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\StringOrInt not found',
            ],
            // 2. Out-of-scope alias from ClosedTypes without import type (MUST remain)
            [
                'range' => ['start' => $fooOutOfScope, 'end' => ['line' => $fooOutOfScope['line'], 'character' => $fooOutOfScope['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\SecretAlias not found',
            ],
            // 3. Truly missing class (MUST remain)
            [
                'range' => ['start' => $fooMissing, 'end' => ['line' => $fooMissing['line'], 'character' => $fooMissing['character'] + 12]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\MissingClass not found',
            ],
            // 4. Misusing alias with `new StringOrInt()` (MUST remain)
            [
                'range' => ['start' => $newAlias, 'end' => ['line' => $newAlias['line'], 'character' => $newAlias['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\StringOrInt not found',
            ],
            // 5. Function-body `type LocalRow` used in function signature (MUST be suppressed)
            [
                'range' => ['start' => $bodyAlias, 'end' => ['line' => $bodyAlias['line'], 'character' => $bodyAlias['character'] + 8]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class LocalRow not found',
            ],
        ];

        $merged = DiagnosticFilter::merge($res->diagnostics, $tphp, $res->sourceMap, $upstream);

        expect($merged)->toHaveCount(3)
            ->and($merged[0]['message'])->toContain('SecretAlias')
            ->and($merged[1]['message'])->toContain('MissingClass')
            ->and($merged[2]['message'])->toContain('StringOrInt')
            ->and($merged[2]['range']['start']['line'])->toBe(13)
        ;
    });

    test('CompletionEnricher suggests contextual .tphp keywords (type, import type, from, as, covariant, contravariant, of, mutates) only in valid positions', function () {
        // 1. Statement start in file, class, and function suggests `type` and `import type`
        $fileStart = "<?php\n\nty";
        $fileItems = CompletionEnricher::contextualKeywordCompletions($fileStart, \strlen($fileStart), 'ty');
        expect(array_column($fileItems, 'label'))->toContain('type');

        $classStart = "<?php\nclass Box {\n    imp";
        $classItems = CompletionEnricher::contextualKeywordCompletions($classStart, \strlen($classStart), 'imp');
        expect(array_column($classItems, 'label'))->toContain('import type');

        $afterImport = "<?php\nclass Box {\n    import t";
        $afterImportItems = CompletionEnricher::contextualKeywordCompletions($afterImport, \strlen($afterImport), 't');
        expect(array_column($afterImportItems, 'label'))->toContain('type');

        $importFrom = "<?php\nclass Box {\n    import type UserId f";
        $importFromItems = CompletionEnricher::contextualKeywordCompletions($importFrom, \strlen($importFrom), 'f');
        expect(array_column($importFromItems, 'label'))->toContain('from');

        $importAs = "<?php\nclass Box {\n    import type { UserId a";
        $importAsItems = CompletionEnricher::contextualKeywordCompletions($importAs, \strlen($importAs), 'a');
        expect(array_column($importAsItems, 'label'))->toContain('as');

        // Forbidden inside property hooks and value expressions
        $inHook = "<?php\nclass Box { public int \$x { get {\n    ty";
        expect(CompletionEnricher::contextualKeywordCompletions($inHook, \strlen($inHook), 'ty'))->toBe([]);

        $inExpr = "<?php\nfunction f(): void { \$x = ty";
        expect(CompletionEnricher::contextualKeywordCompletions($inExpr, \strlen($inExpr), 'ty'))->toBe([]);

        // 2. Class template header suggests `covariant`, `contravariant`, and `of`; function template suggests `of` only
        $classTplStart = "<?php\nclass Box<co";
        $classTplLabels = array_column(CompletionEnricher::contextualKeywordCompletions($classTplStart, \strlen($classTplStart), 'co'), 'label');
        expect($classTplLabels)->toContain('covariant')
            ->and($classTplLabels)->toContain('contravariant')
        ;

        $fnTplStart = "<?php\nfunction foo<co";
        $fnTplLabels = array_column(CompletionEnricher::contextualKeywordCompletions($fnTplStart, \strlen($fnTplStart), 'co'), 'label');
        expect($fnTplLabels)->not()->toContain('covariant')
            ->and($fnTplLabels)->not()->toContain('contravariant')
        ;

        $fnTplBound = "<?php\nfunction foo<T o";
        expect(array_column(CompletionEnricher::contextualKeywordCompletions($fnTplBound, \strlen($fnTplBound), 'o'), 'label'))
            ->toContain('of')
        ;

        // 3. `mutates` after non-static method signature only (not static method or standalone function)
        $methodMut = "<?php\nclass S { public function logout() mut";
        expect(array_column(CompletionEnricher::contextualKeywordCompletions($methodMut, \strlen($methodMut), 'mut'), 'label'))
            ->toContain('mutates')
        ;

        $staticMut = "<?php\nclass S { public static function boot() mut";
        expect(CompletionEnricher::contextualKeywordCompletions($staticMut, \strlen($staticMut), 'mut'))->toBe([]);

        $fnMut = "<?php\nfunction standalone() mut";
        expect(CompletionEnricher::contextualKeywordCompletions($fnMut, \strlen($fnMut), 'mut'))->toBe([]);
    });

    test('ProxyServer publishes unused_template_parameter warnings and merges contextual .tphp keywords on completion', function () {
        $projectDir = lspTestCreateDir('tphp-kw-unused-proj');
        $shadowDir = lspTestCreateDir('tphp-kw-unused-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $file = $projectDir . '/src/Demo.tphp';
            $src = "<?php\n\nclass Demo\n{\n    ty\n    public function foo<T>(\$bar): void {}\n}\n";
            file_put_contents($file, $src);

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

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $src],
                ],
            ]);

            $openDiag = end($clientInbox);
            $codes = array_column($openDiag['params']['diagnostics'], 'code');
            expect($codes)->toContain('unused_template_parameter');

            // Completion at `    ty|` inside class Demo (line 4, char 6) merges `type` without a type probe
            $upstreamInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 30,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'position' => ['line' => 4, 'character' => 6],
                ],
            ]);
            expect($upstreamInbox)->toHaveCount(1)
                ->and($upstreamInbox[0]['method'])->toBe('textDocument/completion')
            ;
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 30, 'result' => []]);
            $labels = array_column(end($clientInbox)['result'], 'label');
            expect($labels)->toContain('type');
        } finally {
            lspTestRemoveDir($projectDir);
            lspTestRemoveDir($shadowDir);
        }
    });

    test('ProxyServer handles textDocument/formatting and textDocument/rangeFormatting locally without forwarding to upstream', function () {
        $projectDir = lspTestCreateDir('tphp-fmt-proj');
        $shadowDir = lspTestCreateDir('tphp-fmt-shadow');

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
            lspTestRemoveDir($projectDir);
            lspTestRemoveDir($shadowDir);
        }
    });

    test('ProxyServer prevents inlayHint and codeLens flicker during type probes, transient errors, and ContentModified cancellations while allowing real updates', function () {
        $projectDir = lspTestCreateDir('tphp-flicker-proj');
        $shadowDir = lspTestCreateDir('tphp-flicker-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $file = $projectDir . '/src/Index.tphp';
            $validSrc = "<?php\n\nfunction foo<T>(list<T> \$bar): void {}\n\nfoo<int>([1, 2]);\n";
            file_put_contents($file, $validSrc);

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

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $validSrc],
                ],
            ]);

            $shadowLines = explode("\n", (string) file_get_contents($shadowDir . '/src/Index.php'));
            $genCallLine = (int) array_search('foo([1, 2]);', $shadowLines, true);
            if ($genCallLine === 0) {
                foreach ($shadowLines as $idx => $lineText) {
                    if (str_contains($lineText, 'foo([1, 2]);')) {
                        $genCallLine = $idx;

                        break;
                    }
                }
            }

            // 1. Seed valid inlayHint & codeLens caches
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 50,
                'method' => 'textDocument/inlayHint',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 5, 'character' => 0]],
                ],
            ]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 50,
                'result' => [
                    [
                        'position' => ['line' => $genCallLine, 'character' => 4],
                        'label' => 'bar:',
                    ],
                ],
            ]);
            expect(end($clientInbox)['result'][0]['label'])->toBe('bar:');

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 51,
                'method' => 'textDocument/codeLens',
                'params' => ['textDocument' => ['uri' => $uri]],
            ]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 51,
                'result' => [
                    [
                        'range' => ['start' => ['line' => $genCallLine - 2, 'character' => 0], 'end' => ['line' => $genCallLine - 2, 'character' => 10]],
                        'command' => ['title' => '1 reference', 'command' => ''],
                    ],
                ],
            ]);
            expect(end($clientInbox)['result'][0]['command']['title'])->toBe('1 reference');

            // 2. Trigger a type-position completion probe (simulating typing inside `foo<int>`)
            $probeSrc = "<?php\n\nfunction foo<T>(list<T> \$bar): void {}\n\nfoo<i\n";
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'version' => 2],
                    'contentChanges' => [['text' => $probeSrc]],
                ],
            ]);

            $upstreamInbox = [];
            $clientInbox = [];
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 52,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'position' => ['line' => 4, 'character' => 5],
                ],
            ]);

            // While probe is active: workspace/inlayHint/refresh & codeLens/refresh are swallowed locally
            $upstreamInbox = [];
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 900, 'method' => 'workspace/inlayHint/refresh', 'params' => null]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 901, 'method' => 'workspace/codeLens/refresh', 'params' => null]);
            expect($clientInbox)->toBe([])
                ->and($upstreamInbox)->toHaveCount(2)
                ->and($upstreamInbox[0])->toBe(['jsonrpc' => '2.0', 'id' => 900, 'result' => null])
                ->and($upstreamInbox[1])->toBe(['jsonrpc' => '2.0', 'id' => 901, 'result' => null])
            ;

            // While probe is active (and TranspileError active): inlayHint & codeLens serve cached results immediately
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 53,
                'method' => 'textDocument/inlayHint',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 5, 'character' => 0]],
                ],
            ]);
            expect(end($clientInbox)['id'])->toBe(53)
                ->and(end($clientInbox)['result'][0]['label'])->toBe('bar:')
            ;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 54,
                'method' => 'textDocument/codeLens',
                'params' => ['textDocument' => ['uri' => $uri]],
            ]);
            expect(end($clientInbox)['id'])->toBe(54)
                ->and(end($clientInbox)['result'][0]['command']['title'])->toBe('1 reference')
            ;

            // Finish probe -> immediate post-restore refresh is also suppressed once
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 52, 'result' => []]);
            $clientInbox = [];
            $upstreamInbox = [];
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 902, 'method' => 'workspace/inlayHint/refresh', 'params' => null]);
            expect($clientInbox)->toBe([])
                ->and($upstreamInbox[0])->toBe(['jsonrpc' => '2.0', 'id' => 902, 'result' => null])
            ;

            // Subsequent unrelated refresh DOES pass through to client
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 903, 'method' => 'workspace/inlayHint/refresh', 'params' => null]);
            expect($clientInbox)->toHaveCount(1)
                ->and($clientInbox[0]['method'])->toBe('workspace/inlayHint/refresh')
            ;

            // 3. Valid buffer, upstream returns ContentModified (-32801) -> cached hints preserved
            $removedCallSrc = "<?php\n\nfunction foo<T>(list<T> \$bar): void {}\n";
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'version' => 3],
                    'contentChanges' => [['text' => $removedCallSrc]],
                ],
            ]);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 55,
                'method' => 'textDocument/inlayHint',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 5, 'character' => 0]],
                ],
            ]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 55,
                'error' => ['code' => -32801, 'message' => 'Content modified'],
            ]);
            expect(end($clientInbox)['id'])->toBe(55)
                ->and(end($clientInbox)['result'][0]['label'])->toBe('bar:')
            ;

            // 4. Valid buffer with 0 errors and genuine empty result [] -> clears stale hints
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 56,
                'method' => 'textDocument/inlayHint',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 5, 'character' => 0]],
                ],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 56, 'result' => []]);
            expect(end($clientInbox)['id'])->toBe(56)
                ->and(end($clientInbox)['result'])->toBe([])
            ;
        } finally {
            lspTestRemoveDir($projectDir);
            lspTestRemoveDir($shadowDir);
        }
    });
});
