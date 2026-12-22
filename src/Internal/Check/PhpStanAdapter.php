<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

/**
 * PHPStan adapter (`--error-format=json --no-progress`) for `ShadowChecker`.
 *
 * @phpstan-import-type CheckDiagnostic from AnalyzerAdapter
 *
 * @internal
 */
final class PhpStanAdapter implements AnalyzerAdapter
{
    public function name(): string
    {
        return 'phpstan';
    }

    public function installHint(): string
    {
        return 'composer require --dev phpstan/phpstan';
    }

    public function hasConfig(string $projectRoot): bool
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');

        return is_file($root . '/phpstan.neon')
            || is_file($root . '/phpstan.neon.dist')
            || is_file($root . '/phpstan.dist.neon');
    }

    public function detectBinary(string $projectRoot): ?string
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');

        $localCandidates = [
            $root . '/vendor/phpstan/phpstan/phpstan',
            $root . '/vendor/phpstan/phpstan/phpstan.phar',
            $root . '/vendor/bin/phpstan',
        ];

        foreach ($localCandidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        $pathEnv = getenv('PATH');
        if (\is_string($pathEnv) && $pathEnv !== '') {
            foreach (explode(\PATH_SEPARATOR, $pathEnv) as $dir) {
                $norm = rtrim(str_replace('\\', '/', trim($dir)), '/');
                if ($norm === '') {
                    continue;
                }
                foreach (['phpstan.phar', 'phpstan'] as $name) {
                    $candidate = $norm . '/' . $name;
                    if (is_file($candidate)) {
                        return $candidate;
                    }
                }
            }
        }

        return null;
    }

    public function buildCommand(string $binary, array $paths, array $extraArgs): array
    {
        $command = [
            \PHP_BINARY,
            $binary,
            'analyse',
            '--error-format=json',
            '--no-progress',
        ];

        foreach ($extraArgs as $arg) {
            $command[] = $arg;
        }

        foreach ($paths as $path) {
            $command[] = $path;
        }

        return $command;
    }

    public function parseOutput(string $stdout, string $stderr, int $exitCode): array
    {
        $decoded = self::decodeJsonPayload($stdout);
        if ($decoded === null) {
            if ($exitCode === 0 && trim($stdout) === '') {
                return ['ok' => true, 'diagnostics' => [], 'error' => null];
            }

            $detail = trim($stderr !== '' ? $stderr : $stdout);

            return [
                'ok' => false,
                'diagnostics' => [],
                'error' => $detail !== ''
                    ? $detail
                    : "PHPStan exited with code {$exitCode} and produced no JSON output.",
            ];
        }

        /** @var list<CheckDiagnostic> $diagnostics */
        $diagnostics = [];

        $files = $decoded['files'] ?? null;
        if (\is_array($files)) {
            foreach ($files as $filePath => $fileData) {
                if (! \is_string($filePath) || ! \is_array($fileData)) {
                    continue;
                }
                $messages = $fileData['messages'] ?? null;
                if (! \is_array($messages)) {
                    continue;
                }

                foreach ($messages as $msg) {
                    if (! \is_array($msg)) {
                        continue;
                    }
                    $text = \is_string($msg['message'] ?? null) ? $msg['message'] : '';
                    if ($text === '') {
                        continue;
                    }

                    $rawLine = $msg['line'] ?? null;
                    $line = \is_int($rawLine) && $rawLine > 0 ? $rawLine : 1;
                    $identifier = \is_string($msg['identifier'] ?? null) && $msg['identifier'] !== ''
                        ? $msg['identifier']
                        : 'phpstan';

                    $diagnostics[] = [
                        'file' => $filePath,
                        'line' => $line,
                        'column' => 0,
                        'severity' => 'error',
                        'code' => $identifier,
                        'source' => 'phpstan',
                        'message' => $text,
                    ];
                }
            }
        }

        $globalErrors = $decoded['errors'] ?? null;
        if (\is_array($globalErrors)) {
            foreach ($globalErrors as $err) {
                if (! \is_string($err) || trim($err) === '') {
                    continue;
                }
                $diagnostics[] = [
                    'file' => '',
                    'line' => 0,
                    'column' => 0,
                    'severity' => 'error',
                    'code' => 'phpstan_error',
                    'source' => 'phpstan',
                    'message' => trim($err),
                ];
            }
        }

        return [
            'ok' => true,
            'diagnostics' => $diagnostics,
            'error' => null,
        ];
    }

    /**
     * @return array<mixed, mixed>|null
     */
    private static function decodeJsonPayload(string $stdout): ?array
    {
        $trimmed = trim($stdout);
        if ($trimmed === '') {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (\is_array($decoded) && (isset($decoded['totals']) || isset($decoded['files']) || isset($decoded['errors']))) {
            return $decoded;
        }

        $bracePos = strpos($trimmed, '{');
        if ($bracePos !== false && $bracePos > 0) {
            $sliced = json_decode(substr($trimmed, $bracePos), true);
            if (\is_array($sliced) && (isset($sliced['totals']) || isset($sliced['files']) || isset($sliced['errors']))) {
                return $sliced;
            }
        }

        return null;
    }
}
