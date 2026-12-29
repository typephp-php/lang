<?php

declare(strict_types=1);

namespace TypePHP\Lang\Tests\Support;

use TypePHP\Lang\Internal\Lsp\JsonRpcTransport;

/**
 * Shared JSON-RPC stream helper for `ProxyServer` and live LSP integration tests.
 */
final class LspTestClient
{
    /**
     * Reads JSON-RPC frames from `$stdout` until `$predicate` returns `true` or `$timeoutSec` elapses.
     *
     * @param resource $stdout
     * @param callable(array<string, mixed>): bool $predicate
     *
     * @return array<string, mixed>|null
     */
    public static function readUntil(
        $stdout,
        JsonRpcTransport $transport,
        callable $predicate,
        float $timeoutSec = 8.0,
    ): ?array {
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
            $remaining = max(0.0, $deadline - microtime(true));
            $sec = (int) floor($remaining);
            $usec = (int) (($remaining - $sec) * 1_000_000);
            $changed = @stream_select($read, $write, $except, $sec, $usec);

            if ($changed === false || $changed === 0) {
                continue;
            }

            $chunk = @fread($stdout, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $transport->feed($chunk);
        }

        while (($msg = $transport->popMessage()) !== null) {
            if ($predicate($msg)) {
                return $msg;
            }
        }

        return null;
    }

    /**
     * @param resource $stdin
     * @param array<string, mixed> $message
     */
    public static function send($stdin, array $message): void
    {
        JsonRpcTransport::write($stdin, $message);
    }
}
