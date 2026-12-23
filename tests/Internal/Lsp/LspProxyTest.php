<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\ComposerProjectIndex;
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

            $wslProject = '/home/dev/project';
            $wslTphpPath = $wslProject . '/src/Box.tphp';
            $wslMapper = new UriMapper($wslProject, $shadowDir, 'file://wsl.localhost/Ubuntu');
            $wslUri = 'file://wsl.localhost/Ubuntu' . $wslTphpPath;
            $wslShadow = $wslMapper->toShadowUri($wslUri);

            expect(UriMapper::uriToPath($wslUri))->toBe($wslTphpPath)
                ->and($wslShadow)->toBe(UriMapper::pathToUri($shadowDir . '/src/Box.php'))
                ->and($wslMapper->toRealUri(UriMapper::pathToUri($shadowDir . '/src/Animal.php')))
                ->toBe('file://wsl.localhost/Ubuntu' . $wslProject . '/src/Animal.php')
            ;

            if (\DIRECTORY_SEPARATOR !== '\\') {
                $liveWslMapper = new UriMapper($tmpDir, $shadowDir, 'file://wsl.localhost/Ubuntu');
                $liveWslUri = 'file://wsl.localhost/Ubuntu' . $tphpFile;
                $liveWslShadow = $liveWslMapper->toShadowUri($liveWslUri);

                expect(UriMapper::uriToPath($liveWslUri))->toBe($tphpFile)
                    ->and($liveWslShadow)->toBe(UriMapper::pathToUri($shadowDir . '/src/Box.php'))
                    ->and($liveWslMapper->toRealUri($liveWslShadow))->toBe($liveWslUri)
                ;
            }
        } finally {
            lspTestRemoveDir($tmpDir);
            lspTestRemoveDir($shadowDir);
        }
    });

    test('CompletionEnricher virtually closes unclosed generics and detects type positions', function () {
        $src1 = "<?php\n\n\$b = new Box<Do\n";
        $prep1 = CompletionEnricher::prepareForCompletion($src1, 2, 15);
        expect($prep1['source'])->toBe("<?php\n\n\$b = new Box<Do>\n")
            ->and($prep1['insertedLength'])->toBe(1)
            ->and($prep1['inTypePosition'])->toBeTrue()
        ;

        $src2 = "<?php\n\n\$b = new Box<();\n";
        $prep2 = CompletionEnricher::prepareForCompletion($src2, 2, 13);
        expect($prep2['source'])->toBe("<?php\n\n\$b = new Box<mixed>();\n")
            ->and($prep2['insertedLength'])->toBe(6)
            ->and($prep2['inTypePosition'])->toBeTrue()
        ;

        $src3 = "<?php\n\n\$b = new Box<Do>();\n";
        $prep3 = CompletionEnricher::prepareForCompletion($src3, 2, 15);
        expect($prep3['source'])->toBe($src3)
            ->and($prep3['insertedLength'])->toBe(0)
            ->and($prep3['inTypePosition'])->toBeTrue()
        ;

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
            [
                'range' => [
                    'start' => ['line' => $genReturnLine, 'character' => 13],
                    'end' => ['line' => $genReturnLine, 'character' => 14],
                ],
                'severity' => 1,
                'code' => 'syntax_error',
                'message' => 'Expected `;`',
            ],
            [
                'range' => [
                    'start' => ['line' => $genReturnLine, 'character' => 11],
                    'end' => ['line' => $genReturnLine, 'character' => 13],
                ],
                'severity' => 1,
                'code' => 'argument_type_mismatch',
                'message' => 'Expected Dog, got mixed',
            ],
            [
                'range' => [
                    'start' => ['line' => 0, 'character' => 0],
                    'end' => ['line' => 0, 'character' => 5],
                ],
                'severity' => 2,
                'code' => 'unused_import',
                'message' => 'Unused import',
            ],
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
            [
                'range' => ['start' => ['line' => $genEchoLine, 'character' => 9], 'end' => ['line' => $genEchoLine, 'character' => 17]],
                'severity' => 1,
                'code' => 'unknown_variable',
                'message' => 'Undefined variable $missing',
            ],
            [
                'range' => ['start' => ['line' => 4, 'character' => 0], 'end' => ['line' => 4, 'character' => 12]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class unsigned-int not found',
            ],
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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });

    test('CompletionEnricher detects parameter, union, intersection, shape, multi-line generic, and statement-start type alias contexts without value-expression false positives', function () {
        $paramSrc = "<?php\nclass Svc { public function build(UserI";
        $prepParam = CompletionEnricher::prepareForCompletion($paramSrc, 1, 39);
        expect($prepParam['inTypePosition'])->toBeTrue();

        $secondParamSrc = "<?php\nfunction run(int \$a, UserI";
        $prepSecond = CompletionEnricher::prepareForCompletion($secondParamSrc, 1, 26);
        expect($prepSecond['inTypePosition'])->toBeTrue();

        $defaultExprSrc = "<?php\nfunction run(int \$a = UserI";
        $prepDefault = CompletionEnricher::prepareForCompletion($defaultExprSrc, 1, 26);
        expect($prepDefault['inTypePosition'])->toBeFalse();

        $unionRet = "<?php\nfunction run(): int|UserI";
        expect(CompletionEnricher::prepareForCompletion($unionRet, 1, 25)['inTypePosition'])->toBeTrue();

        $intersectProp = "<?php\nclass C { public Countable&UserI";
        expect(CompletionEnricher::prepareForCompletion($intersectProp, 1, 32)['inTypePosition'])->toBeTrue();

        $shapeSrc = "<?php\nclass C { public array{id: UserI";
        expect(CompletionEnricher::prepareForCompletion($shapeSrc, 1, 32)['inTypePosition'])->toBeTrue();

        $bitwiseSrc = "<?php\nfunction run(): void { \$m = FLAG_A | FLAG_B";
        expect(CompletionEnricher::prepareForCompletion($bitwiseSrc, 1, 44)['inTypePosition'])->toBeFalse();

        $multiLineGeneric = "<?php\n\$b = new Box<\n    UserI\n";
        $prepMulti = CompletionEnricher::prepareForCompletion($multiLineGeneric, 2, 9);
        expect($prepMulti['inTypePosition'])->toBeTrue()
            ->and($prepMulti['insertedLength'])->toBe(1)
            ->and($prepMulti['source'])->toBe("<?php\n\$b = new Box<\n    UserI>\n")
        ;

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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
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
        $fooParamAlias['character'] += 7;

        $fooOutOfScope = $findPos('SecretAlias $outOfScope');
        $fooMissing = $findPos('MissingClass $missing');
        $newAlias = $findPos('new StringOrInt()');
        $newAlias['character'] += 4;

        $bodyAlias = $findPos('@param LocalRow $row');
        $bodyAlias['character'] += 7;

        $upstream = [
            [
                'range' => ['start' => $fooParamAlias, 'end' => ['line' => $fooParamAlias['line'], 'character' => $fooParamAlias['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\StringOrInt not found',
            ],
            [
                'range' => ['start' => $fooOutOfScope, 'end' => ['line' => $fooOutOfScope['line'], 'character' => $fooOutOfScope['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\SecretAlias not found',
            ],
            [
                'range' => ['start' => $fooMissing, 'end' => ['line' => $fooMissing['line'], 'character' => $fooMissing['character'] + 12]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\MissingClass not found',
            ],
            [
                'range' => ['start' => $newAlias, 'end' => ['line' => $newAlias['line'], 'character' => $newAlias['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\StringOrInt not found',
            ],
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

        $inHook = "<?php\nclass Box { public int \$x { get {\n    ty";
        expect(CompletionEnricher::contextualKeywordCompletions($inHook, \strlen($inHook), 'ty'))->toBe([]);

        $inExpr = "<?php\nfunction f(): void { \$x = ty";
        expect(CompletionEnricher::contextualKeywordCompletions($inExpr, \strlen($inExpr), 'ty'))->toBe([]);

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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });

    test('ProxyServer disables inlayHint requests and swallows workspace/inlayHint/refresh locally by default', function () {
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
        );

        $proxy->handleClientMessage([
            'jsonrpc' => '2.0',
            'id' => 60,
            'method' => 'textDocument/inlayHint',
            'params' => [
                'textDocument' => ['uri' => 'file:///tmp/Index.tphp'],
                'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 5, 'character' => 0]],
            ],
        ]);

        expect($upstreamInbox)->toBe([])
            ->and($clientInbox)->toHaveCount(1)
            ->and($clientInbox[0])->toBe(['jsonrpc' => '2.0', 'id' => 60, 'result' => []])
        ;

        $clientInbox = [];
        $proxy->handleUpstreamMessage([
            'jsonrpc' => '2.0',
            'id' => 900,
            'method' => 'workspace/inlayHint/refresh',
            'params' => null,
        ]);

        expect($clientInbox)->toBe([])
            ->and($upstreamInbox)->toHaveCount(1)
            ->and($upstreamInbox[0])->toBe(['jsonrpc' => '2.0', 'id' => 900, 'result' => null])
        ;
    });

    test('ProxyServer rewrites composer/vendor/php watched files to shadow URIs and polls out-of-band composer install/update changes', function () {
        $projectDir = lspTestCreateDir('tphp-composer-watch-proj');
        $shadowDir = lspTestCreateDir('tphp-composer-watch-shadow');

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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });

    test('CompletionEnricher and ProxyServer strip auto-inserted $param placeholders from method, function, and constructor completion snippets', function () {
        expect(CompletionEnricher::stripCallableSnippetArgs('add(${1:\$element})$0'))->toBe('add($0)')
            ->and(CompletionEnricher::stripCallableSnippetArgs('map(${1:\$fn}, ${2:\$items})$0'))->toBe('map($0)')
            ->and(CompletionEnricher::stripCallableSnippetArgs('Box(${1:\$item})'))->toBe('Box($0)')
            ->and(CompletionEnricher::stripCallableSnippetArgs('Box(${1:\$item})$0', stripParens: true))->toBe('Box')
            ->and(CompletionEnricher::stripCallableSnippetArgs('Box($0)', stripParens: true))->toBe('Box')
            ->and(CompletionEnricher::stripCallableSnippetArgs('Box()', stripParens: true))->toBe('Box')
            ->and(CompletionEnricher::stripCallableSnippetArgs('get()$0'))->toBe('get()$0')
            ->and(CompletionEnricher::stripCallableSnippetArgs('trim(...)'))->toBe('trim(...)')
            ->and(CompletionEnricher::stripCallableSnippetArgs("foreach (\${1:\$xs} as \${2:\$x}) {\n\t\$0\n}"))->toBe("foreach (\${1:\$xs} as \${2:\$x}) {\n\t\$0\n}")
        ;

        /** @var list<array<string, mixed>> $clientInbox */
        $clientInbox = [];
        $proxy = new ProxyServer(
            sendToClient: static function (array $msg) use (&$clientInbox): void {
                $clientInbox[] = $msg;
            },
            sendToUpstream: static function (array $msg): void {
            },
        );

        $proxy->handleClientMessage([
            'jsonrpc' => '2.0',
            'id' => 77,
            'method' => 'textDocument/completion',
            'params' => [
                'textDocument' => ['uri' => 'file:///tmp/Index.tphp'],
                'position' => ['line' => 0, 'character' => 0],
            ],
        ]);

        $proxy->handleUpstreamMessage([
            'jsonrpc' => '2.0',
            'id' => 77,
            'result' => [
                'isIncomplete' => false,
                'items' => [
                    [
                        'label' => 'add',
                        'kind' => 2,
                        'insertTextFormat' => 2,
                        'insertText' => 'add(${1:\$element})$0',
                    ],
                    [
                        'label' => 'Box',
                        'kind' => 7,
                        'insertTextFormat' => 2,
                        'textEdit' => [
                            'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 3]],
                            'newText' => 'Box(${1:\$item})$0',
                        ],
                    ],
                    [
                        'label' => 'get',
                        'kind' => 2,
                        'insertTextFormat' => 2,
                        'insertText' => 'get()$0',
                    ],
                ],
            ],
        ]);

        $res = end($clientInbox);
        expect($res['result']['items'][0]['insertText'])->toBe('add($0)')
            ->and($res['result']['items'][1]['textEdit']['newText'])->toBe('Box')
            ->and($res['result']['items'][1]['insertTextFormat'])->toBe(1)
            ->and($res['result']['items'][2]['insertText'])->toBe('get()$0')
        ;
    });

    test('ProxyServer rewrites editor.action.showReferences CodeLens arguments back to .tphp URIs/positions and drops empty lenses', function () {
        $projectDir = lspTestCreateDir('tphp-codelens-proj');
        $shadowDir = lspTestCreateDir('tphp-codelens-shadow');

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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });

    test('ProxyServer inserts blank lines around auto-imported use statements after <?php and namespace without spacing existing use groups', function () {
        $projectDir = lspTestCreateDir('tphp-autoimport-proj');
        $shadowDir = lspTestCreateDir('tphp-autoimport-shadow');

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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });

    test('CompletionEnricher resolves import type from vendor installed.json, suggests aliases before from is typed, and auto-imports aliases at usage sites', function () {
        $projectDir = lspTestCreateDir('tphp-import-gaps-proj');
        $shadowDir = lspTestCreateDir('tphp-import-gaps-shadow');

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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });

    test('CompletionEnricher suggests auto-capturable outer variables inside multi-line fn () { ... } closures without leaking into long function closures', function () {
        $src = <<<'TPHP'
<?php

$name = 'John Doe';
$age = 20;

$func = fn () {
    echo $n
};
TPHP;

        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($src, 6, 11);
        $items = CompletionEnricher::shortClosureOuterVariableCompletions($src, $cursorOffset, 6, 11);

        expect($items)->toHaveCount(1)
            ->and($items[0]['label'])->toBe('$name')
            ->and($items[0]['kind'])->toBe(6)
            ->and($items[0]['textEdit'])->toBe([
                'range' => [
                    'start' => ['line' => 6, 'character' => 9],
                    'end' => ['line' => 6, 'character' => 11],
                ],
                'newText' => '$name',
            ])
        ;

        $dollarOnly = str_replace('echo $n', 'echo $', $src);
        $allItems = CompletionEnricher::shortClosureOuterVariableCompletions(
            $dollarOnly,
            CompletionEnricher::utf16PositionToByteOffset($dollarOnly, 6, 10),
            6,
            10,
        );
        expect(array_column($allItems, 'label'))->toBe(['$name', '$age']);

        $nestedLong = "<?php\n\$name = 'Ada';\n\$f = fn () {\n    \$g = function () {\n        echo \$n\n    };\n};\n";
        expect(CompletionEnricher::shortClosureOuterVariableCompletions(
            $nestedLong,
            CompletionEnricher::utf16PositionToByteOffset($nestedLong, 4, 15),
            4,
            15,
        ))->toBe([]);

        $nestedShort = "<?php\nfunction outer(string \$prefix): Closure {\n    return fn (string \$mid) {\n        \$local = '!';\n        return fn () {\n            echo \$\n        };\n    };\n}\n";
        $nestedItems = CompletionEnricher::shortClosureOuterVariableCompletions(
            $nestedShort,
            CompletionEnricher::utf16PositionToByteOffset($nestedShort, 5, 18),
            5,
            18,
        );
        expect(array_column($nestedItems, 'label'))->toBe(['$prefix', '$mid', '$local']);
    });

    test('UriMapper and ShadowWorkspace never overwrite real .tphp files on Windows drive-case mismatches or out-of-root opens', function () {
        $winMapper = new UriMapper('C:/PHP/test-project', 'C:/Users/dev/AppData/Local/Temp/tphp-lsp-win');
        $lowerUri = 'file:///c%3A/PHP/test-project/src/Collection/GenericCollection.tphp';
        $lowerPath = (string) UriMapper::uriToPath($lowerUri);

        expect($winMapper->toShadowPath($lowerPath))
            ->toBe('C:/Users/dev/AppData/Local/Temp/tphp-lsp-win/src/Collection/GenericCollection.php')
            ->and($winMapper->toShadowPath('c:/php/test-project/src/Box.tphp'))
            ->toBe('C:/Users/dev/AppData/Local/Temp/tphp-lsp-win/src/Box.php')
            ->and($winMapper->toShadowPath('D:/outside/Standalone.tphp'))
            ->toStartWith('C:/Users/dev/AppData/Local/Temp/tphp-lsp-win/_external/')
            ->and($winMapper->toShadowPath('D:/outside/Standalone.tphp'))
            ->toEndWith('.php')
        ;

        $projectDir = lspTestCreateDir('tphp-save-proj');
        $outsideDir = lspTestCreateDir('tphp-save-outside');
        $shadowDir = lspTestCreateDir('tphp-save-shadow');

        try {
            $outsideTphp = $outsideDir . '/Outside.tphp';
            $originalSource = "<?php\n\nclass Outside<T> {}\n";
            file_put_contents($outsideTphp, $originalSource);

            $workspace = new ShadowWorkspace($projectDir, $shadowDir);
            $writtenShadow = $workspace->writeShadowFile($outsideTphp, "<?php\n/** @template T */\nclass Outside {}\n");

            expect($writtenShadow)->toStartWith($shadowDir . '/_external/')
                ->and($writtenShadow)->toEndWith('.php')
                ->and((string) file_get_contents($outsideTphp))->toBe($originalSource)
            ;
        } finally {
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
            lspTestRemoveDir($outsideDir);
        }
    });

    test('UriMapper strips Windows verbatim extended-length prefixes (//?/, /?/, ///?/, and encoded backslashes) when mapping shadow URIs back to real project files', function () {
        $winProject = 'C:/wamp64/laravel/Generics';
        $winShadow = 'C:/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca';
        $mapper = new UriMapper($winProject, $winShadow);
        $expectedRealUri = 'file:///C:/wamp64/laravel/Generics/routes/web.php';

        $verbatimUris = [
            'file:///?/C:/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca/routes/web.php',
            'file:////?/C:/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca/routes/web.php',
            'file://///?/C:/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca/routes/web.php',
            'file:////?/c%3A/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca/routes/web.php',
            'file://%5C%5C%3F%5CC%3A%5CUsers%5CACER%5CAppData%5CLocal%5CTemp%5Ctphp-lsp-763b2b97b2ca%5Croutes%5Cweb.php',
        ];

        foreach ($verbatimUris as $shadowUri) {
            expect($mapper->toRealUri($shadowUri))->toBe($expectedRealUri, "Failed for URI: {$shadowUri}");
        }

        $spacedMapper = new UriMapper('C:/My App', 'C:/Users/My User/AppData/Local/Temp/tphp-lsp-1234567890ab');
        expect($spacedMapper->toRealUri('file:////?/c%3A/Users/My%20User/AppData/Local/Temp/tphp-lsp-1234567890ab/routes/web.php'))
            ->toBe('file:///C:/My%20App/routes/web.php')
        ;
    });

    test('ShadowWorkspace canonicalizes sys_get_temp_dir() and ProxyServer remaps verbatim shadow URIs on references and CodeLens', function () {
        $projectDir = lspTestCreateDir('tphp-verbatim-proj');
        $shadowDir = lspTestCreateDir('tphp-verbatim-shadow');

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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });

    test('CompletionEnricher and ProxyServer reject generic enum headers cleanly without suggesting variance keywords or leaking templates', function () {
        $enumVariance = "<?php\nenum Status<co";
        $enumVarianceLabels = array_column(
            CompletionEnricher::contextualKeywordCompletions($enumVariance, \strlen($enumVariance), 'co'),
            'label',
        );
        expect($enumVarianceLabels)->not()->toContain('covariant')
            ->and($enumVarianceLabels)->not()->toContain('contravariant')
        ;

        $enumBound = "<?php\nenum Status<T o";
        $enumBoundLabels = array_column(
            CompletionEnricher::contextualKeywordCompletions($enumBound, \strlen($enumBound), 'o'),
            'label',
        );
        expect($enumBoundLabels)->not()->toContain('of');

        $enumMethodBound = "<?php\nenum Status {\n    public function map<T o";
        $enumMethodBoundLabels = array_column(
            CompletionEnricher::contextualKeywordCompletions($enumMethodBound, \strlen($enumMethodBound), 'o'),
            'label',
        );
        expect($enumMethodBoundLabels)->toContain('of');

        $badEnumBody = "<?php\nenum Bad<T>: string\n{\n    type Code = non-empty-string;\n    public function get(): \n}\n";
        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($badEnumBody, 4, 27);
        $localLabels = array_column(CompletionEnricher::localTypeSymbolCompletions($badEnumBody, $cursorOffset), 'label');
        expect($localLabels)->toContain('Code')
            ->and($localLabels)->not()->toContain('T')
        ;

        $projectDir = lspTestCreateDir('tphp-enum-lsp-proj');
        $shadowDir = lspTestCreateDir('tphp-enum-lsp-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $file = $projectDir . '/src/Status.tphp';
            $src = "<?php\n\nenum Status<T>: string\n{\n    case Active = 'active';\n}\n";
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

            $openDiag = end($clientInbox);
            expect($openDiag['method'])->toBe('textDocument/publishDiagnostics')
                ->and($openDiag['params']['uri'])->toBe($uri)
                ->and($openDiag['params']['diagnostics'])->toHaveCount(1)
                ->and($openDiag['params']['diagnostics'][0]['severity'])->toBe(1)
                ->and($openDiag['params']['diagnostics'][0]['source'])->toBe('tphp')
                ->and($openDiag['params']['diagnostics'][0]['code'])->toBe('tphp_syntax_error')
                ->and($openDiag['params']['diagnostics'][0]['range']['start']['line'])->toBe(2)
                ->and($openDiag['params']['diagnostics'][0]['message'])->toContain('Enums cannot declare generic type parameters')
            ;
        } finally {
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });

    test('ProxyServer supports prepareRename and safe WorkspaceEdit remapping across .tphp, fn () captures, callables, and .php files', function () {
        $projectDir = lspTestCreateDir('tphp-rename-proj');
        $shadowDir = lspTestCreateDir('tphp-rename-shadow');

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
            lspTestRemoveDir($shadowDir);
            lspTestRemoveDir($projectDir);
        }
    });
});
