<?php

declare(strict_types=1);

namespace TypePHP\Lang\Tests\Support;

use RuntimeException;
use TypePHP\Lang\Internal\Cli\CommandRunner;

/**
 * Invokes `CommandRunner::run()` in-process with captured memory streams and ANSI stripping.
 */
final class CliHarness
{
    /**
     * @param list<string> $args
     *
     * @return array{
     *     exitCode: int,
     *     stdout: string,
     *     stderr: string,
     *     plainStdout: string,
     *     plainStderr: string
     * }
     */
    public static function run(array $args, ?string $cwd = null): array
    {
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        if ($out === false || $err === false) {
            throw new RuntimeException('Failed to open php://memory streams for CliHarness.');
        }

        $prevCwd = getcwd();
        if ($cwd !== null) {
            chdir($cwd);
        }

        try {
            $exitCode = CommandRunner::run($args, $out, $err);
        } finally {
            if ($cwd !== null && $prevCwd !== false) {
                chdir($prevCwd);
            }
        }

        rewind($out);
        rewind($err);
        $stdout = (string) stream_get_contents($out);
        $stderr = (string) stream_get_contents($err);
        fclose($out);
        fclose($err);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'plainStdout' => self::stripAnsi($stdout),
            'plainStderr' => self::stripAnsi($stderr),
        ];
    }

    /**
     * @param list<string> $args
     *
     * @return array<mixed>
     */
    public static function runJson(array $args, ?string $cwd = null): array
    {
        $result = self::run($args, $cwd);
        $decoded = json_decode($result['stdout'], true);
        if (! \is_array($decoded)) {
            throw new RuntimeException("Expected JSON stdout from CLI, got:\n{$result['plainStdout']}\nSTDERR:\n{$result['plainStderr']}");
        }

        return $decoded;
    }

    public static function stripAnsi(string $text): string
    {
        return preg_replace('/\x1b\[[0-9;]*m/', '', $text) ?? $text;
    }
}
