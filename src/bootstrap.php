<?php

declare(strict_types=1);

namespace TypePHP\Lang;

if (! \defined('TYPEPHP_LANG_BOOTED')) {
    \define('TYPEPHP_LANG_BOOTED', true);

    $isTooling = false;
    $binary = '';
    $argv = $_SERVER['argv'] ?? null;
    if (\is_array($argv) && \count($argv) > 0) {
        $candidate = $argv[0] ?? null;
        if (\is_string($candidate)) {
            $baseArg0 = strtolower(basename(str_replace('\\', '/', $candidate)));
            if (\in_array($baseArg0, ['php', 'php.exe', 'php-cgi', 'php-fpm'], true) && isset($argv[1]) && \is_string($argv[1])) {
                $candidate = $argv[1];
            }
            $rawBinary = strtolower(basename(str_replace('\\', '/', $candidate)));
            $binary = preg_replace('/\.(phar|bat|exe|cmd)$/i', '', $rawBinary) ?? $rawBinary;

            $toolingBinaries = [
                'phpstan' => true,
                'psalm' => true,
                'php-cs-fixer' => true,
                'phpcs' => true,
                'phpcbf' => true,
                'pint' => true,
                'rector' => true,
                'mago' => true,
                'composer' => true,
                'deptrac' => true,
                'phan' => true,
                'paratest' => true,
            ];
            $isTooling = isset($toolingBinaries[$binary]);
        }
    }

    if ($binary === 'composer') {
        Internal\Cli\ShimInstaller::ensureInstalled();
    }

    if (! $isTooling) {
        if ($binary !== 'pest' && $binary !== 'phpunit') {
            Internal\Cli\ShimInstaller::ensureInstalled();
        }
        Lang::boot();
    }
}
