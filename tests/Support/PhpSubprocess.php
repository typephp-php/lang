<?php

declare(strict_types=1);

namespace TypePHP\Lang\Tests\Support;

use RuntimeException;

/**
 * Executes isolated PHP code in a child process using `PHP_BINARY` with optional environment overrides.
 */
final class PhpSubprocess
{
    /**
     * @param array<string, string> $extraEnv
     *
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public static function run(string $code, array $extraEnv = [], ?string $cwd = null): array
    {
        $env = null;
        if ($extraEnv !== []) {
            $current = getenv();
            $env = \is_array($current) ? $current : [];
            foreach ($extraEnv as $key => $value) {
                $env[$key] = $value;
            }
        }

        $proc = @proc_open(
            [\PHP_BINARY, '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env,
        );

        if (! \is_resource($proc)) {
            throw new RuntimeException('Failed to spawn PHP subprocess.');
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }
}
