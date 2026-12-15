<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\BackendLocator;
use TypePHP\Lang\Internal\Lsp\JsonRpcTransport;
use TypePHP\Lang\Internal\Lsp\UriMapper;

/**
 * Reads JSON-RPC messages from a running `tphp lsp` stdout pipe until `$predicate` matches or timeout expires.
 *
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

        $projectRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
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
            // 1. Initialize against the real typephp-lang workspace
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

            // 2. Open `tests/Fixtures/Generics/Runner.tphp` with an added `$box->get()->` completion probe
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

            // 3. Request member completion on `$box->get()->|` (line 10, right after `->`, before `name`)
            //    `Box<Dog>::get(): T` must substitute `T = Dog` (which inherits `public string $name` from `Animal.php`!)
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

            // 4. Go-to-definition on `Box` in `new Box<Dog>` must map back to `tests/Fixtures/Generics/Box.tphp`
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

            // 4b. Typing `$box = new Box<D|` completes `Dog` via the type probe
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

            // Restore the original Runner buffer
            JsonRpcTransport::write($pipes[0], [
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $runnerUri, 'version' => 3],
                    'contentChanges' => [['text' => $runnerSource]],
                ],
            ]);

            // 4c. Undefined variable surfaces as a yellow warning (severity 2) via pull diagnostics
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

            // 5. Clean shutdown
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
});
