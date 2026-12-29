<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('ProxyServer: Diagnostics, Hints, Snippets & Enum Headers', function () {
    test('ProxyServer surfaces non-generic type-argument warnings immediately across open unsaved editor buffers', function () {
        $projectDir = TempWorkspace::create('tphp-arity-proxy-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-arity-proxy-shadow')->root;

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
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer publishes unused_template_parameter warnings and merges contextual .tphp keywords on completion', function () {
        $projectDir = TempWorkspace::create('tphp-kw-unused-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-kw-unused-shadow')->root;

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
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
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

        $projectDir = TempWorkspace::create('tphp-enum-lsp-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-enum-lsp-shadow')->root;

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
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
