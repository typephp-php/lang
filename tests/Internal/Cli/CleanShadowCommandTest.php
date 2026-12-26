<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Cli\CleanCommand;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

function cleanShadowCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('Shadow Workspace Versioning & `tphp clean --shadow`', function () {
    test('tphp clean --shadow removes current project shadow workspaces safely without touching symlinked vendor files or other projects', function () {
        $projectA = cleanShadowCreateDir('tphp-clean-proj-a');
        $projectB = cleanShadowCreateDir('tphp-clean-proj-b');

        $lspShadowA = ShadowWorkspace::defaultShadowRoot($projectA, 'tphp-lsp-');
        $checkShadowA = ShadowWorkspace::defaultShadowRoot($projectA, 'tphp-check-');
        $lspShadowB = ShadowWorkspace::defaultShadowRoot($projectB, 'tphp-lsp-');

        $out1 = fopen('php://memory', 'r+');
        $out2 = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        $helpOut = fopen('php://memory', 'r+');
        /** @var resource $out1 */
        /** @var resource $out2 */
        /** @var resource $err */
        /** @var resource $helpOut */

        try {
            mkdir($projectA . '/src', 0777, true);
            mkdir($projectA . '/vendor/acme', 0777, true);
            $vendorMarker = $projectA . '/vendor/acme/keep.php';
            file_put_contents($vendorMarker, "<?php\n// keep\n");
            file_put_contents($projectA . '/src/Box.tphp', "<?php\n\nclass Box<T> {}\n");

            mkdir($projectB . '/src', 0777, true);
            file_put_contents($projectB . '/src/Other.tphp', "<?php\n\nclass Other {}\n");

            (new ShadowWorkspace($projectA, $lspShadowA))->syncAll();
            (new ShadowWorkspace($projectB, $lspShadowB))->syncAll();

            $fakeAdapter = new class () implements AnalyzerAdapter {
                public function name(): string
                {
                    return 'fake';
                }

                public function installHint(): string
                {
                    return 'install fake';
                }

                public function hasConfig(string $projectRoot, array $extraArgs = []): bool
                {
                    return true;
                }

                public function missingConfigHint(string $suggestedPath): string
                {
                    return '';
                }

                public function detectBinary(string $projectRoot): ?string
                {
                    return \PHP_BINARY;
                }

                public function configuredPaths(string $projectRoot, array $extraArgs = []): array
                {
                    return ['src'];
                }

                public function prepareConfigContent(string $relativePath, string $content): string
                {
                    return $content;
                }

                public function requiresConfig(): bool
                {
                    return false;
                }

                public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function preservedShadowDirs(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function isCacheableInvocation(array $extraArgs): bool
                {
                    return true;
                }

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    return [$binary, '-r', 'echo "[]";'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    return ['ok' => true, 'diagnostics' => [], 'error' => null];
                }
            };

            (new ShadowChecker([$fakeAdapter]))->check($projectA, 'fake', ['src']);

            expect(is_dir($lspShadowA))->toBeTrue()
                ->and(is_dir($checkShadowA))->toBeTrue()
                ->and(is_dir($lspShadowB))->toBeTrue()
                ->and(trim((string) file_get_contents($lspShadowA . '/' . ShadowWorkspace::VERSION_FILENAME)))->toBe(Transpiler::CACHE_VERSION)
                ->and(trim((string) file_get_contents($checkShadowA . '/' . ShadowWorkspace::VERSION_FILENAME)))->toBe(Transpiler::CACHE_VERSION)
            ;

            $cmd = new CleanCommand($projectA);
            expect($cmd->execute(['clean', '--shadow'], $out1, $err))->toBe(0)
                ->and(is_dir($lspShadowA))->toBeFalse()
                ->and(is_dir($checkShadowA))->toBeFalse()
                ->and(is_dir($lspShadowB))->toBeTrue()
                ->and(is_file($vendorMarker))->toBeTrue()
            ;

            rewind($out1);
            $plainOut1 = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($out1)) ?? '';
            expect($plainOut1)->toContain('Removed 2 shadow workspace directories');

            expect($cmd->execute(['clean', '--shadow'], $out2, $err))->toBe(0);
            rewind($out2);
            expect((string) stream_get_contents($out2))->toContain('No shadow workspace directories found.');

            expect($cmd->execute(['clean', '--all'], $out2, $err))->toBe(1)
                ->and($cmd->execute(['clean', '--shadow', '--out=dist'], $out2, $err))->toBe(1)
                ->and($cmd->execute(['clean', '--shadow', '--side-by-side'], $out2, $err))->toBe(1)
                ->and($cmd->execute(['clean', '--unknown'], $out2, $err))->toBe(1)
            ;

            $outAll = fopen('php://memory', 'r+');
            /** @var resource $outAll */
            expect($cmd->execute(['clean', '--shadow', '--all'], $outAll, $err))->toBe(0)
                ->and(is_dir($lspShadowB))->toBeFalse()
            ;
            fclose($outAll);

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('--shadow');
        } finally {
            fclose($out1);
            fclose($out2);
            fclose($err);
            fclose($helpOut);
            ShadowWorkspace::deleteDirectorySafe($lspShadowA);
            ShadowWorkspace::deleteDirectorySafe($checkShadowA);
            ShadowWorkspace::deleteDirectorySafe($lspShadowB);
            ShadowWorkspace::deleteDirectorySafe($projectA);
            ShadowWorkspace::deleteDirectorySafe($projectB);
        }
    });

    test('ShadowWorkspace and ShadowChecker auto-invalidate stale shadow files when .tphp-version mismatches CACHE_VERSION', function () {
        $projectDir = cleanShadowCreateDir('tphp-shadow-ver-proj');
        $lspShadow = cleanShadowCreateDir('tphp-shadow-ver-lsp');
        $checkShadow = cleanShadowCreateDir('tphp-shadow-ver-check');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $boxTphp = $projectDir . '/src/Box.tphp';
            file_put_contents($boxTphp, "<?php\n\nclass Box<T> {}\n");

            $workspace = new ShadowWorkspace($projectDir, $lspShadow);
            $workspace->syncAll();

            $lspBoxPhp = $lspShadow . '/src/Box.php';
            $lspVerFile = $lspShadow . '/' . ShadowWorkspace::VERSION_FILENAME;
            file_put_contents($lspBoxPhp, "<?php\n// stale v0\n");
            touch($lspBoxPhp, time() + 120);
            file_put_contents($lspVerFile, '0');

            $workspace->syncAll();
            expect((string) file_get_contents($lspBoxPhp))->toContain('@template T')
                ->and(trim((string) file_get_contents($lspVerFile)))->toBe(Transpiler::CACHE_VERSION)
            ;

            $fakeAdapter = new class () implements AnalyzerAdapter {
                public function name(): string
                {
                    return 'fake';
                }

                public function installHint(): string
                {
                    return 'install fake';
                }

                public function hasConfig(string $projectRoot, array $extraArgs = []): bool
                {
                    return true;
                }

                public function missingConfigHint(string $suggestedPath): string
                {
                    return '';
                }

                public function detectBinary(string $projectRoot): ?string
                {
                    return \PHP_BINARY;
                }

                public function configuredPaths(string $projectRoot, array $extraArgs = []): array
                {
                    return ['src'];
                }

                public function prepareConfigContent(string $relativePath, string $content): string
                {
                    return $content;
                }

                public function requiresConfig(): bool
                {
                    return false;
                }

                public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function preservedShadowDirs(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function isCacheableInvocation(array $extraArgs): bool
                {
                    return true;
                }

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    return [$binary, '-r', 'echo "[]";'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    return ['ok' => true, 'diagnostics' => [], 'error' => null];
                }
            };

            mkdir($projectDir . '/other', 0777, true);
            $otherTphp = $projectDir . '/other/Item.tphp';
            file_put_contents($otherTphp, "<?php\n\nclass Item<U> {}\n");

            $checker = new ShadowChecker([$fakeAdapter]);
            $checker->check($projectDir, 'fake', ['src'], [], $checkShadow);

            $checkOtherPhp = $checkShadow . '/other/Item.php';
            $checkVerFile = $checkShadow . '/' . ShadowWorkspace::VERSION_FILENAME;
            file_put_contents($checkOtherPhp, "<?php\n// stale check v0\n");
            touch($checkOtherPhp, time() + 120);
            file_put_contents($checkVerFile, '0');

            $checker->check($projectDir, 'fake', ['src'], [], $checkShadow);
            expect((string) file_get_contents($checkOtherPhp))->toContain('@template U')
                ->and(trim((string) file_get_contents($checkVerFile)))->toBe(Transpiler::CACHE_VERSION)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($lspShadow);
            ShadowWorkspace::deleteDirectorySafe($checkShadow);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
