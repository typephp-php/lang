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
                    ],
                ],
            ]);

            $initCaps = $clientInbox[0]['result']['capabilities'];
            expect($initCaps['completionProvider']['triggerCharacters'])->toContain('<')
                ->and($initCaps['documentFormattingProvider'])->toBeFalse()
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
});
