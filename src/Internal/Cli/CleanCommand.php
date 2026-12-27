<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use Throwable;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;

/**
 * `tphp clean [--out=dir|--side-by-side|--shadow [--all]]`
 *
 * @internal
 */
final class CleanCommand
{
    public function __construct(
        private readonly ?string $projectRoot = null,
        private readonly ?string $tempDir = null,
    ) {
    }

    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public function execute(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $c = [CliFormatter::class, 'color'];
        $outDir = null;
        $sideBySide = false;
        $cleanShadow = false;
        $cleanAllShadows = false;
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'clean' && $i === 0) {
                continue;
            }
            if ($arg === '--side-by-side') {
                $sideBySide = true;

                continue;
            }
            if ($arg === '--shadow') {
                $cleanShadow = true;

                continue;
            }
            if ($arg === '--all') {
                $cleanAllShadows = true;

                continue;
            }
            if (str_starts_with($arg, '--out=')) {
                $val = trim(substr($arg, 6));
                if ($val === '') {
                    $this->writeCliError($errorStream, 'Option --out requires a non-empty directory path.');

                    return 1;
                }
                $outDir = $val;

                continue;
            }
            if ($arg === '-o') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || trim($next) === '' || str_starts_with($next, '-')) {
                    $this->writeCliError($errorStream, 'Option -o requires a directory path.');

                    return 1;
                }
                $outDir = trim($next);
                $i++;

                continue;
            }
            if (str_starts_with($arg, '-')) {
                $this->writeCliError($errorStream, 'Unknown option "' . $arg . '" for `tphp clean`.');

                return 1;
            }
        }

        if ($cleanAllShadows && ! $cleanShadow) {
            $this->writeCliError($errorStream, 'Option --all can only be combined with --shadow.');

            return 1;
        }

        if ($cleanShadow && ($sideBySide || $outDir !== null)) {
            $this->writeCliError($errorStream, 'Cannot combine --shadow with --side-by-side or --out/-o.');

            return 1;
        }

        if ($sideBySide && $outDir !== null) {
            $this->writeCliError($errorStream, 'Cannot combine --side-by-side with --out/-o.');

            return 1;
        }

        if ($cleanShadow) {
            $root = $this->projectRoot !== null && $this->projectRoot !== ''
                ? $this->projectRoot
                : Config::getProjectRoot();

            $removedDirs = ShadowWorkspace::cleanShadowWorkspaces($root, $cleanAllShadows, $this->tempDir);

            fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Clean Shadow', 'bold') . "\n\n");
            if ($removedDirs === []) {
                fwrite($outputStream, '  ' . $c('•', 'cyan') . " No shadow workspace directories found.\n\n");

                return 0;
            }

            $label = \count($removedDirs) === 1 ? 'directory' : 'directories';
            fwrite(
                $outputStream,
                '  ' . $c('✓', 'green') . ' Removed ' . $c((string) \count($removedDirs), 'bold') . " shadow workspace {$label}:\n",
            );
            foreach ($removedDirs as $dir) {
                fwrite($outputStream, '    ' . $c('•', 'cyan') . ' ' . $dir . "\n");
            }
            fwrite($outputStream, "\n");

            return 0;
        }

        try {
            $removed = Builder::clean($outDir, $sideBySide);
        } catch (Throwable $e) {
            $this->writeCliError($errorStream, $e->getMessage());

            return 1;
        }

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Clean', 'bold') . "\n\n");
        fwrite(
            $outputStream,
            '  ' . $c('✓', 'green') . ' Removed ' . $c((string) $removed, 'bold') . " generated .php file(s).\n\n",
        );

        return 0;
    }

    /**
     * @param resource $errorStream
     */
    private function writeCliError($errorStream, string $message): void
    {
        $c = [CliFormatter::class, 'color'];
        fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Clean Error', 'bold') . "\n\n");
        fwrite($errorStream, '  ' . $c('✗', 'red') . ' ' . $message . "\n\n");
    }
}
