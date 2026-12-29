<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\BackendLocator;
use TypePHP\Lang\Internal\Lsp\JsonRpcTransport;
use TypePHP\Lang\Internal\Lsp\UriMapper;

/**
 * @param resource $stdout
 * @param callable(array<string, mixed>): bool $predicate
 *
 * @return array<string, mixed>|null
 */
function lspIntegrationReadUntil($stdout, JsonRpcTransport $transport, callable $predicate, float $timeoutSec = 8.0): ?array
{
    $deadline = microtime(true) + $timeoutSec;

    while (microtime(true) < $deadline) {
        while (($msg = $transport->popMessage()) !== null) {
            if ($predicate($msg)) {
                return $msg;
            }
        }

        $read = [$stdout];
        $write = null;
        $except = null;
        $remainingUsec = max(10_000, (int) (($deadline - microtime(true)) * 1_000_000));
        $changed = @stream_select($read, $write, $except, 0, min(200_000, $remainingUsec));
        if ($changed === false) {
            break;
        }
        if ($changed === 0) {
            continue;
        }

        $chunk = @fread($stdout, 65536);
        if (\is_string($chunk) && $chunk !== '') {
            $transport->feed($chunk);
        } elseif (feof($stdout)) {
            break;
        }
    }

    while (($msg = $transport->popMessage()) !== null) {
        if ($predicate($msg)) {
            return $msg;
        }
    }

    return null;
}

describe('Live PHPantom LSP Integration (tphp lsp)', function () {
    test('provides real generic member completion, go-to-definition, and syntax-only diagnostics via phpantom_lsp', function () {
        $backend = BackendLocator::resolve();
        if ($backend === null) {
            $this->markTestSkipped('phpantom_lsp binary not installed');
        }

        $projectRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../..'));
        $binTphp = $projectRoot . '/bin/tphp';
        $shadowDir = sys_get_temp_dir() . '/tphp-live-lsp-' . bin2hex(random_bytes(4));

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open([\PHP_BINARY, $binTphp, 'lsp', '--shadow-dir=' . $shadowDir], $descriptors, $pipes, $projectRoot);
        expect($proc)->not()->toBeFalse();

        if (! \is_resource($proc)) {
            return;
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $transport = new JsonRpcTransport();

        try {
            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'processId' => getmypid(),
                    'rootUri' => UriMapper::pathToUri($projectRoot),
                    'capabilities' => new stdClass(),
                ],
            ]);

            $initRes = lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 1);
            expect($initRes)->not()->toBeNull()
                ->and($initRes['result']['capabilities']['completionProvider']['triggerCharacters'] ?? [])->toContain('<')
            ;

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'method' => 'initialized',
                'params' => new stdClass(),
            ]);

            $runnerPath = $projectRoot . '/tests/Fixtures/Generics/Runner.tphp';
            $runnerUri = UriMapper::pathToUri($runnerPath);
            $runnerSource = <<<'TPHP'
<?php

namespace TypePHP\Lang\Tests\Fixtures\Generics;

class Runner
{
    public static function probe(): string
    {
        $box = new Box<Dog>(new Dog('Rex'));

        return $box->get()->name;
    }
}
TPHP;

            JsonRpcTransport::write($pipes[0], [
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

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri],
                    'position' => ['line' => 10, 'character' => 28],
                ],
            ]);

            $compRes = lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 2);
            expect($compRes)->not()->toBeNull();

            $rawItems = $compRes['result']['items'] ?? $compRes['result'] ?? [];
            $labels = \is_array($rawItems) ? array_column($rawItems, 'label') : [];
            expect($labels)->toContain('name');

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'textDocument/definition',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri],
                    'position' => ['line' => 8, 'character' => 20],
                ],
            ]);

            $defRes = lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 3);
            expect($defRes)->not()->toBeNull();

            $defResult = $defRes['result'] ?? null;
            $firstLoc = \is_array($defResult) ? (isset($defResult['uri']) ? $defResult : ($defResult[0] ?? null)) : null;
            $defUri = \is_array($firstLoc) ? ($firstLoc['uri'] ?? $firstLoc['targetUri'] ?? '') : '';

            expect($defUri)->toBe(UriMapper::pathToUri($projectRoot . '/tests/Fixtures/Generics/Box.tphp'));

            $boxProbeSource = str_replace("\$box = new Box<Dog>(new Dog('Rex'));", '$box = new Box<D', $runnerSource);

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri, 'version' => 2],
                    'contentChanges' => [['text' => $boxProbeSource]],
                ],
            ]);

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'id' => 5,
                'method' => 'textDocument/completion',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri],
                    'position' => ['line' => 8, 'character' => 24],
                ],
            ]);

            $boxCompRes = lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 5);
            expect($boxCompRes)->not()->toBeNull();

            $boxRawItems = $boxCompRes['result']['items'] ?? $boxCompRes['result'] ?? [];
            $boxLabels = \is_array($boxRawItems) ? array_column($boxRawItems, 'label') : [];
            expect($boxLabels)->toContain('Dog');

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri, 'version' => 3],
                    'contentChanges' => [['text' => $runnerSource]],
                ],
            ]);

            $undefSource = str_replace('return $box->get()->name;', "\$missingVar;\n        return \$box->get()->name;", $runnerSource);

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri, 'version' => 4],
                    'contentChanges' => [['text' => $undefSource]],
                ],
            ]);

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'id' => 6,
                'method' => 'textDocument/diagnostic',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri],
                ],
            ]);

            $diagRes = lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 6);
            expect($diagRes)->not()->toBeNull();

            $diagItems = $diagRes['result']['items'] ?? [];
            $diagCodes = \is_array($diagItems) ? array_column($diagItems, 'code') : [];
            $diagSeverities = \is_array($diagItems) ? array_column($diagItems, 'severity') : [];
            expect($diagCodes)->toContain('unknown_variable')
                ->and($diagSeverities)->toContain(2)
            ;

            if (! empty($initRes['result']['capabilities']['renameProvider'])) {
                JsonRpcTransport::write($pipes[0], [
                    'jsonrpc' => '2.0',
                    'id' => 7,
                    'method' => 'textDocument/rename',
                    'params' => [
                        'textDocument' => ['uri' => $runnerUri],
                        'position' => ['line' => 8, 'character' => 20],
                        'newName' => 'Crate',
                    ],
                ]);

                $renameRes = lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 7);
                expect($renameRes)->not()->toBeNull();

                $changes = $renameRes['result']['changes'] ?? [];
                $docChanges = $renameRes['result']['documentChanges'] ?? [];
                $allUris = array_keys(\is_array($changes) ? $changes : []);
                if (\is_array($docChanges)) {
                    foreach ($docChanges as $dc) {
                        if (\is_array($dc) && isset($dc['textDocument']['uri']) && \is_string($dc['textDocument']['uri'])) {
                            $allUris[] = $dc['textDocument']['uri'];
                        }
                    }
                }
                expect($allUris)->toContain($runnerUri);
            }

            JsonRpcTransport::write($pipes[0], ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'shutdown', 'params' => null]);
            lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 4, 2.0);
            JsonRpcTransport::write($pipes[0], ['jsonrpc' => '2.0', 'method' => 'exit', 'params' => null]);
        } finally {
            @fclose($pipes[0]);
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            $status = proc_get_status($proc);
            if ($status['running']) {
                @proc_terminate($proc);
            }
            @proc_close($proc);
        }
    });

    test('flags missing arguments and unknown named arguments as red errors, undefined symbols as yellow warnings, and suppresses magic __get/__call and namespaced arrow callables', function () {
        $backend = BackendLocator::resolve();
        if ($backend === null) {
            $this->markTestSkipped('phpantom_lsp binary not installed');
        }

        $projectRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../..'));
        $binTphp = $projectRoot . '/bin/tphp';
        $shadowDir = sys_get_temp_dir() . '/tphp-live-diag-' . bin2hex(random_bytes(4));

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open([\PHP_BINARY, $binTphp, 'lsp', '--shadow-dir=' . $shadowDir], $descriptors, $pipes, $projectRoot);
        expect($proc)->not()->toBeFalse();

        if (! \is_resource($proc)) {
            return;
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $transport = new JsonRpcTransport();

        try {
            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'processId' => getmypid(),
                    'rootUri' => UriMapper::pathToUri($projectRoot),
                    'capabilities' => new stdClass(),
                ],
            ]);
            expect(lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 1))->not()->toBeNull();
            JsonRpcTransport::write($pipes[0], ['jsonrpc' => '2.0', 'method' => 'initialized', 'params' => new stdClass()]);

            $probePath = $projectRoot . '/tests/Fixtures/Generics/ArityAndMagicProbe.tphp';
            $probeUri = UriMapper::pathToUri($probePath);
            $probeSource = <<<'TPHP'
<?php

namespace TypePHP\Lang\Tests\Fixtures\Generics\ArityProbe;

type StringOrInt = int|string;

function acceptAlias(StringOrInt $bar): void {}

function unusedGeneric<T>($bar): void {}

class Box<covariant T>
{
    public function __construct(
        private T $item,
    ) {}

    public function get(): T
    {
        return $this->item;
    }

    public function map<R>((T) => R $fn): R
    {
        return $fn($this->item);
    }
}

class MagicBox
{
    public function __get(string $name): mixed
    {
        return null;
    }

    public function __call(string $name, array $args): mixed
    {
        return null;
    }
}

function demo(): void
{
    new Box<int>();
    new Box<int>(wrong: 1);
    echo $missingVar;
    missingFn();

    $m = new MagicBox();
    $m->dynamicCall();
    $val = $m->dynamicProp;
    echo $val;
}
TPHP;

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => [
                        'uri' => $probeUri,
                        'languageId' => 'tphp',
                        'version' => 1,
                        'text' => $probeSource,
                    ],
                ],
            ]);

            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'textDocument/diagnostic',
                'params' => [
                    'textDocument' => ['uri' => $probeUri],
                ],
            ]);

            $diagRes = lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 2);
            expect($diagRes)->not()->toBeNull();

            /** @var list<array<string, mixed>> $items */
            $items = \is_array($diagRes['result']['items'] ?? null) ? $diagRes['result']['items'] : [];

            $byCode = [];
            foreach ($items as $item) {
                $code = \is_string($item['code'] ?? null) ? $item['code'] : '';
                $byCode[$code][] = $item;
            }

            expect(isset($byCode['argument_count_mismatch']))->toBeTrue()
                ->and($byCode['argument_count_mismatch'][0]['severity'])->toBe(1)
                ->and(isset($byCode['unknown_named_argument']))->toBeTrue()
                ->and($byCode['unknown_named_argument'][0]['severity'])->toBe(1)
                ->and(isset($byCode['unknown_variable']))->toBeTrue()
                ->and($byCode['unknown_variable'][0]['severity'])->toBe(2)
                ->and(isset($byCode['unknown_function']))->toBeTrue()
                ->and($byCode['unknown_function'][0]['severity'])->toBe(2)
                ->and(isset($byCode['unknown_class']))->toBeFalse()
                ->and(isset($byCode['unknown_member']))->toBeFalse()
                ->and(isset($byCode['unused_template_parameter']))->toBeTrue()
                ->and($byCode['unused_template_parameter'][0]['severity'])->toBe(2)
            ;

            JsonRpcTransport::write($pipes[0], ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'shutdown', 'params' => null]);
            lspIntegrationReadUntil($pipes[1], $transport, static fn (array $m): bool => ($m['id'] ?? null) === 3, 2.0);
            JsonRpcTransport::write($pipes[0], ['jsonrpc' => '2.0', 'method' => 'exit', 'params' => null]);
        } finally {
            @fclose($pipes[0]);
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            $status = proc_get_status($proc);
            if ($status['running']) {
                @proc_terminate($proc);
            }
            @proc_close($proc);
        }
    });
});
