<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Check\ShadowManifest;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

function shadowManifestTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function makeFakeCheckAdapter(): AnalyzerAdapter
{
    return new class () implements AnalyzerAdapter {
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
}

describe('TDD: Manifest-Backed Incremental ShadowChecker (`tphp check`)', function () {
    test('1. writes .tphp-check-manifest.json and skips recompiling unchanged files (including checked targets) with zero shadow writes', function () {
        $projectDir = shadowManifestTempDir('tphp-chk-man-proj');
        $shadowDir = shadowManifestTempDir('tphp-chk-man-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $boxFile = $projectDir . '/src/Box.tphp';
            $otherFile = $projectDir . '/src/Other.tphp';
            file_put_contents($boxFile, "<?php\n\nnamespace ChkMan;\n\nclass Box<T> { public function get(T \$v): T { return \$v; } }\n");
            file_put_contents($otherFile, "<?php\n\nnamespace ChkMan;\n\nfunction answer(): positive-int { return 42; }\n");

            $past = time() - 120;
            touch($boxFile, $past);
            touch($otherFile, $past);

            $checker = new ShadowChecker([makeFakeCheckAdapter()]);

            $first = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            $manifestPath = $shadowDir . '/' . ShadowManifest::FILENAME;
            $shadowBox = $shadowDir . '/src/Box.php';

            expect($first['ok'])->toBeTrue()
                ->and($first['recompiledFiles'])->toBe(2)
                ->and($first['skippedFiles'])->toBe(0)
                ->and(is_file($manifestPath))->toBeTrue()
            ;

            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            expect($decoded)->toBeArray()
                ->and($decoded['schema_version'] ?? null)->toBe(ShadowManifest::SCHEMA_VERSION)
                ->and($decoded['transpiler_version'] ?? null)->toBe(Transpiler::CACHE_VERSION)
                ->and(isset($decoded['files'][$boxFile]))->toBeTrue()
            ;

            clearstatcache(true, $shadowBox);
            $boxMtimeBefore = filemtime($shadowBox);
            touch($manifestPath, $past);
            clearstatcache(true, $manifestPath);
            $manifestMtimeBefore = filemtime($manifestPath);

            $second = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);

            clearstatcache(true, $shadowBox);
            clearstatcache(true, $manifestPath);
            expect($second['ok'])->toBeTrue()
                ->and($second['recompiledFiles'])->toBe(0)
                ->and($second['skippedFiles'])->toBe(2)
                ->and(filemtime($shadowBox))->toBe($boxMtimeBefore)
                ->and(filemtime($manifestPath))->toBe($manifestMtimeBefore)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('2. detects older-mtime git checkouts, same-second edits, and tampered shadow outputs while avoiding spurious recompiles on touch', function () {
        $projectDir = shadowManifestTempDir('tphp-chk-hash-proj');
        $shadowDir = shadowManifestTempDir('tphp-chk-hash-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $file = $projectDir . '/src/Calc.tphp';
            $shadowFile = $shadowDir . '/src/Calc.php';

            file_put_contents($file, "<?php\n\nfunction val(): positive-int { return 111; }\n");
            touch($file, time() - 120);

            $checker = new ShadowChecker([makeFakeCheckAdapter()]);
            expect($checker->check($projectDir, 'fake', ['src'], [], $shadowDir)['recompiledFiles'])->toBe(1);

            file_put_contents($file, "<?php\n\nfunction val(): positive-int { return 222; }\n");
            touch($file, time() - 3600);

            $afterCheckout = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            expect($afterCheckout['recompiledFiles'])->toBe(1)
                ->and((string) file_get_contents($shadowFile))->toContain('return 222;')
            ;

            $now = time();
            file_put_contents($file, "<?php\n\nfunction val(): positive-int { return 333; }\n");
            touch($file, $now);
            expect($checker->check($projectDir, 'fake', ['src'], [], $shadowDir)['recompiledFiles'])->toBe(1);

            file_put_contents($file, "<?php\n\nfunction val(): positive-int { return 444; }\n");
            touch($file, $now);
            $afterSameSecond = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            expect($afterSameSecond['recompiledFiles'])->toBe(1)
                ->and((string) file_get_contents($shadowFile))->toContain('return 444;')
            ;

            touch($file, time() + 60);
            $afterTouch = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            expect($afterTouch['recompiledFiles'])->toBe(0)
                ->and($afterTouch['skippedFiles'])->toBe(1)
            ;

            file_put_contents($shadowFile, "<?php\n// tampered\n");
            touch($shadowFile, time() + 120);
            $afterTamper = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            expect($afterTamper['recompiledFiles'])->toBe(1)
                ->and((string) file_get_contents($shadowFile))->toContain('return 444;')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('3. invalidates subclasses on transitive .tphp and external .php ancestor changes (including older mtimes) while skipping unrelated files', function () {
        $projectDir = shadowManifestTempDir('tphp-chk-anc-proj');
        $shadowDir = shadowManifestTempDir('tphp-chk-anc-shadow');
        $ns = 'ChkAnc_' . bin2hex(random_bytes(3));

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => [$ns . '\\' => 'src/']],
            ]));

            $phpParent = $projectDir . '/src/LegacyBase.php';
            $midTphp = $projectDir . '/src/Mid.tphp';
            $leafTphp = $projectDir . '/src/Leaf.tphp';
            $unrelatedTphp = $projectDir . '/src/Unrelated.tphp';

            file_put_contents($phpParent, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$ns};\n\nclass LegacyBase { public int \$val = 0; }\n");
            file_put_contents($midTphp, "<?php\n\nnamespace {$ns};\n\nclass Mid extends LegacyBase {}\n");
            file_put_contents($leafTphp, "<?php\n\nnamespace {$ns};\n\nclass Leaf extends Mid { public positive-int \$val = 1; }\n");
            file_put_contents($unrelatedTphp, "<?php\n\nnamespace {$ns};\n\nclass Unrelated { public positive-int \$id = 1; }\n");

            $past = time() - 120;
            foreach ([$phpParent, $midTphp, $leafTphp, $unrelatedTphp] as $f) {
                touch($f, $past);
            }

            $checker = new ShadowChecker([makeFakeCheckAdapter()]);
            $first = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            $shadowLeaf = $shadowDir . '/src/Leaf.php';

            expect($first['recompiledFiles'])->toBe(3)
                ->and((string) file_get_contents($shadowLeaf))->toContain('public int $val = 1;')
            ;

            file_put_contents($phpParent, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$ns};\n\nclass LegacyBase { public \$val = 0; }\n");
            touch($phpParent, time() - 3600);

            $second = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            expect($second['recompiledFiles'])->toBe(2)
                ->and($second['skippedFiles'])->toBe(1)
                ->and((string) file_get_contents($shadowLeaf))->toContain('public $val = 1;')
                ->and((string) file_get_contents($shadowLeaf))->not()->toContain('public int $val = 1;')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('4. caches and replays TranspileError diagnostics on unchanged broken targets, clears when fixed, and recovers from corrupt or outdated manifests', function () {
        $projectDir = shadowManifestTempDir('tphp-chk-err-proj');
        $shadowDir = shadowManifestTempDir('tphp-chk-err-shadow');

        try {
            mkdir($projectDir . '/src', 0777, true);
            $goodFile = $projectDir . '/src/Good.tphp';
            $brokenFile = $projectDir . '/src/Broken.tphp';
            $manifestPath = $shadowDir . '/' . ShadowManifest::FILENAME;

            file_put_contents($goodFile, "<?php\n\nfunction good(): positive-int { return 1; }\n");
            file_put_contents($brokenFile, "<?php\n\nclass Box<T, T> {}\n");
            $past = time() - 120;
            touch($goodFile, $past);
            touch($brokenFile, $past);

            $checker = new ShadowChecker([makeFakeCheckAdapter()]);

            $first = $checker->check($projectDir, 'fake', ['src/Broken.tphp'], [], $shadowDir);
            expect($first['exitCode'])->toBe(1)
                ->and($first['diagnostics'])->toHaveCount(1)
                ->and($first['diagnostics'][0]['code'])->toBe('duplicate_template_parameter')
                ->and($first['recompiledFiles'])->toBe(2)
            ;

            $second = $checker->check($projectDir, 'fake', ['src/Broken.tphp'], [], $shadowDir);
            expect($second['exitCode'])->toBe(1)
                ->and($second['diagnostics'])->toHaveCount(1)
                ->and($second['diagnostics'][0]['code'])->toBe('duplicate_template_parameter')
                ->and($second['recompiledFiles'])->toBe(0)
                ->and($second['skippedFiles'])->toBe(2)
            ;

            $goodOnly = $checker->check($projectDir, 'fake', ['src/Good.tphp'], [], $shadowDir);
            expect($goodOnly['exitCode'])->toBe(0)
                ->and($goodOnly['diagnostics'])->toBe([])
                ->and($goodOnly['recompiledFiles'])->toBe(0)
            ;

            file_put_contents($brokenFile, "<?php\n\nclass Box<T> {}\n");
            $afterFix = $checker->check($projectDir, 'fake', ['src/Broken.tphp'], [], $shadowDir);
            expect($afterFix['exitCode'])->toBe(0)
                ->and($afterFix['diagnostics'])->toBe([])
                ->and($afterFix['recompiledFiles'])->toBe(1)
                ->and($afterFix['skippedFiles'])->toBe(1)
            ;

            file_put_contents($manifestPath, '{corrupt');
            $afterCorrupt = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            expect($afterCorrupt['recompiledFiles'])->toBe(2);

            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            expect($decoded)->toBeArray();
            $decoded['transpiler_version'] = '0';
            file_put_contents($manifestPath, (string) json_encode($decoded));

            $afterBump = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir);
            expect($afterBump['recompiledFiles'])->toBe(2);

            $afterFresh = $checker->check($projectDir, 'fake', ['src'], [], $shadowDir, fresh: true);
            expect($afterFresh['recompiledFiles'])->toBe(2);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
