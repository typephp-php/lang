<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\PhpStanAdapter;
use TypePHP\Lang\Internal\Check\PsalmAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Cli\CheckCommand;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;

function psalmTestCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('First-Class Psalm Static Analysis (`tphp check --tool=psalm`)', function () {
    test('1. PsalmAdapter parses JSON issues, info warnings, noisy prefixes, coverage errors, timeouts, and crashes', function () {
        $adapter = new PsalmAdapter();

        expect($adapter->name())->toBe('psalm')
            ->and($adapter->installHint())->toBe('composer require --dev vimeo/psalm')
            ->and($adapter->requiresConfig())->toBeTrue()
            ->and($adapter->parseOutput('[]', '', 0))->toBe([
                'ok' => true,
                'diagnostics' => [],
                'error' => null,
            ])
            ->and($adapter->parseOutput('', '', 0))->toBe([
                'ok' => true,
                'diagnostics' => [],
                'error' => null,
            ])
        ;

        $json = (string) json_encode([
            [
                'severity' => 'error',
                'line_from' => 14,
                'line_to' => 14,
                'type' => 'InvalidArgument',
                'message' => 'Argument 1 of takeStringBox expects Box<string>, but Box<int> provided',
                'file_name' => 'src/Box.php',
                'file_path' => '/tmp/shadow/src/Box.php',
                'column_from' => 19,
                'column_to' => 26,
            ],
            [
                'severity' => 'info',
                'line_from' => 22,
                'line_to' => 22,
                'type' => 'UnusedVariable',
                'message' => '$tmp is never referenced',
                'file_name' => 'src/Box.php',
                'file_path' => '',
                'column_from' => 5,
                'column_to' => 9,
            ],
        ]);

        $parsed = $adapter->parseOutput("PHP Deprecated: [notice] noisy prefix\n" . $json, '', 2);
        expect($parsed['ok'])->toBeTrue()
            ->and($parsed['diagnostics'])->toBe([
                [
                    'file' => '/tmp/shadow/src/Box.php',
                    'line' => 14,
                    'column' => 19,
                    'severity' => 'error',
                    'code' => 'InvalidArgument',
                    'source' => 'psalm',
                    'message' => 'Argument 1 of takeStringBox expects Box<string>, but Box<int> provided',
                ],
                [
                    'file' => 'src/Box.php',
                    'line' => 22,
                    'column' => 5,
                    'severity' => 'warning',
                    'code' => 'UnusedVariable',
                    'source' => 'psalm',
                    'message' => '$tmp is never referenced',
                ],
            ])
        ;

        $coverageFail = $adapter->parseOutput('[]', 'Type coverage 82.00% is below the minimum of 95.00%.', 2);
        expect($coverageFail['ok'])->toBeFalse()
            ->and($coverageFail['error'])->toBe('Type coverage 82.00% is below the minimum of 95.00%.')
        ;

        $timeout = $adapter->parseOutput($json, 'Timed out', 124);
        expect($timeout['ok'])->toBeFalse()
            ->and($timeout['error'])->toBe('Timed out')
        ;

        $crash = $adapter->parseOutput('not json', 'Fatal config crash', 1);
        expect($crash['ok'])->toBeFalse()
            ->and($crash['error'])->toBe('Fatal config crash')
        ;
    });

    test('2. PsalmAdapter rewrites .tphp suffixes in psalm.xml and baselines without corrupting comments, CDATA, or CRLF', function () {
        $adapter = new PsalmAdapter();

        $psalmXml = "<?xml version=\"1.0\"?>\r\n"
            . "<psalm errorLevel=\"1\" autoloader=\"src/boot.tphp\" errorBaseline=\"psalm-baseline.xml\" xmlns=\"https://getpsalm.org/schema/config\">\r\n"
            . "    <!-- <file name=\"src/Commented.tphp\"/> -->\r\n"
            . "    <projectFiles>\r\n"
            . "        <directory name=\"src\"/>\r\n"
            . "        <file name='src/Entry.TPHP'/>\r\n"
            . "        <file name=\"src/keep.tphp.bak\"/>\r\n"
            . "        <ignoreFiles>\r\n"
            . "            <file name=\"src/Legacy/*.tphp\"/>\r\n"
            . "        </ignoreFiles>\r\n"
            . "    </projectFiles>\r\n"
            . "    <issueHandlers>\r\n"
            . "        <MixedAssignment>\r\n"
            . "            <errorLevel type=\"suppress\">\r\n"
            . "                <file name=\"src/Dynamic.tphp\"/>\r\n"
            . "            </errorLevel>\r\n"
            . "        </MixedAssignment>\r\n"
            . "    </issueHandlers>\r\n"
            . "</psalm>\r\n";

        $rewrittenConfig = $adapter->prepareConfigContent('psalm.xml.dist', $psalmXml);

        expect($rewrittenConfig)->toContain("\r\n")
            ->and($rewrittenConfig)->toContain('autoloader="src/boot.php"')
            ->and($rewrittenConfig)->toContain('<!-- <file name="src/Commented.tphp"/> -->')
            ->and($rewrittenConfig)->toContain("<file name='src/Entry.php'/>")
            ->and($rewrittenConfig)->toContain('<file name="src/keep.tphp.bak"/>')
            ->and($rewrittenConfig)->toContain('<file name="src/Legacy/*.php"/>')
            ->and($rewrittenConfig)->toContain('<file name="src/Dynamic.php"/>')
        ;

        $baselineXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<files psalm-version="6.0.0">
  <file src="src/Ignored.tphp">
    <InvalidReturnStatement>
      <code><![CDATA[return 'src/Ignored.tphp';]]></code>
    </InvalidReturnStatement>
  </file>
</files>
XML;

        $rewrittenBaseline = $adapter->prepareConfigContent('psalm-baseline.xml', $baselineXml);
        expect($rewrittenBaseline)->toContain('<file src="src/Ignored.php">')
            ->and($rewrittenBaseline)->toContain("<![CDATA[return 'src/Ignored.tphp';]]>")
        ;

        $neon = "parameters:\n    path: src/Box.tphp\n";
        expect($adapter->prepareConfigContent('phpstan.neon', $neon))->toBe($neon);
    });

    test('3. PsalmAdapter resolves psalm.xml/psalm.xml.dist/psalm.dist.xml, configuredPaths, extraShadowFiles, and binaries', function () {
        $tmpDir = psalmTestCreateDir('tphp-psalm-meta');

        try {
            mkdir($tmpDir . '/ci', 0777, true);
            mkdir($tmpDir . '/stubs', 0777, true);
            mkdir($tmpDir . '/vendor/vimeo/psalm', 0777, true);

            file_put_contents($tmpDir . '/vendor/vimeo/psalm/psalm', "#!/usr/bin/env php\n");
            file_put_contents($tmpDir . '/ci/custom-baseline.xml', "<files/>\n");
            file_put_contents($tmpDir . '/stubs/custom.phpstub', "<?php\n");
            file_put_contents($tmpDir . '/ci/psalm-ci.xml', <<<'XML'
<?xml version="1.0"?>
<psalm errorLevel="2" resolveFromConfigFile="false" errorBaseline="ci/custom-baseline.xml">
    <projectFiles>
        <directory name="./app"/>
        <file name="src/Kernel.tphp"/>
        <ignoreFiles>
            <directory name="app/Generated"/>
        </ignoreFiles>
    </projectFiles>
    <stubs>
        <file name="stubs/custom.phpstub"/>
    </stubs>
</psalm>
XML);

            $adapter = new PsalmAdapter();

            expect($adapter->detectBinary($tmpDir))->toBe($tmpDir . '/vendor/vimeo/psalm/psalm')
                ->and($adapter->hasConfig($tmpDir))->toBeFalse()
                ->and($adapter->hasConfig($tmpDir, ['--config=ci/psalm-ci.xml']))->toBeTrue()
                ->and($adapter->configuredPaths($tmpDir, ['--config=ci/psalm-ci.xml']))->toBe(['app', 'src/Kernel.tphp'])
                ->and($adapter->extraShadowFiles($tmpDir, ['-c', 'ci/psalm-ci.xml']))->toBe([
                    $tmpDir . '/ci/psalm-ci.xml',
                    $tmpDir . '/ci/custom-baseline.xml',
                    $tmpDir . '/stubs/custom.phpstub',
                ])
            ;

            file_put_contents($tmpDir . '/psalm.dist.xml', <<<'XML'
<?xml version="1.0"?>
<psalm errorLevel="1">
    <projectFiles>
        <directory name="src"/>
    </projectFiles>
</psalm>
XML);

            expect($adapter->hasConfig($tmpDir))->toBeTrue()
                ->and($adapter->configuredPaths($tmpDir))->toBe(['src'])
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('4. ShadowChecker auto-detects Psalm, mirrors custom baselines & .phpstub files, remaps exact .tphp line+column, and exits 0 on info-only runs', function () {
        $projectDir = psalmTestCreateDir('tphp-psalm-shadow-proj');
        $shadowDir = psalmTestCreateDir('tphp-psalm-shadow-out');

        try {
            mkdir($projectDir . '/src', 0777, true);
            mkdir($projectDir . '/ci', 0777, true);
            mkdir($projectDir . '/stubs', 0777, true);

            $tphpSrc = <<<'TPHP'
<?php

namespace PsalmDemo;

class Box<T>
{
    public function __construct(public T $item) {}
}

function demo(Box<int> $box): string
{
    return $box->item;
}
TPHP;

            file_put_contents($projectDir . '/src/Box.tphp', $tphpSrc);
            file_put_contents($projectDir . '/stubs/extra.phpstub', "<?php\n");
            file_put_contents($projectDir . '/ci/psalm-baseline.xml', "<files><file src=\"src/Box.tphp\"/></files>\n");
            file_put_contents($projectDir . '/psalm.xml', <<<'XML'
<?xml version="1.0"?>
<psalm errorLevel="1" errorBaseline="ci/psalm-baseline.xml">
    <projectFiles>
        <directory name="src"/>
    </projectFiles>
</psalm>
XML);

            $shadowBoxPhp = $shadowDir . '/src/Box.php';
            $shadowBoxExport = var_export($shadowBoxPhp, true);
            $fakePsalmBin = $projectDir . '/fake-psalm.php';

            $fakeScript = <<<PHP
<?php
\$shadowBox = {$shadowBoxExport};
\$lines = explode("\n", (string) file_get_contents(\$shadowBox));
\$retLine = 1;
\$retCol = 1;
foreach (\$lines as \$idx => \$line) {
    \$pos = strpos(\$line, '\$box->item');
    if (\$pos !== false) {
        \$retLine = \$idx + 1;
        \$retCol = \$pos + 1;
        break;
    }
}
\$severity = in_array('--info-only', \$argv, true) ? 'info' : 'error';
echo json_encode([[
    'severity' => \$severity,
    'line_from' => \$retLine,
    'column_from' => \$retCol,
    'type' => \$severity === 'info' ? 'UnusedParam' : 'InvalidReturnStatement',
    'message' => 'Mismatch',
    'file_name' => 'src/Box.php',
    'file_path' => \$shadowBox,
]]);
exit(\$severity === 'info' ? 0 : 2);
PHP;
            file_put_contents($fakePsalmBin, $fakeScript);

            $testPsalmAdapter = new class ($fakePsalmBin) implements AnalyzerAdapter {
                private readonly PsalmAdapter $inner;

                public function __construct(private readonly string $fakeBin)
                {
                    $this->inner = new PsalmAdapter();
                }

                public function name(): string
                {
                    return $this->inner->name();
                }

                public function installHint(): string
                {
                    return $this->inner->installHint();
                }

                public function requiresConfig(): bool
                {
                    return $this->inner->requiresConfig();
                }

                public function hasConfig(string $projectRoot, array $extraArgs = []): bool
                {
                    return $this->inner->hasConfig($projectRoot, $extraArgs);
                }

                public function missingConfigHint(string $suggestedPath): string
                {
                    return $this->inner->missingConfigHint($suggestedPath);
                }

                public function detectBinary(string $projectRoot): ?string
                {
                    return $this->fakeBin;
                }

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    return $this->inner->buildCommand($binary, $paths, $extraArgs);
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    return $this->inner->parseOutput($stdout, $stderr, $exitCode);
                }

                public function prepareConfigContent(string $relativePath, string $content): string
                {
                    return $this->inner->prepareConfigContent($relativePath, $content);
                }

                public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
                {
                    return $this->inner->extraShadowFiles($projectRoot, $extraArgs);
                }

                public function configuredPaths(string $projectRoot, array $extraArgs = []): array
                {
                    return $this->inner->configuredPaths($projectRoot, $extraArgs);
                }
            };

            $checker = new ShadowChecker([new PhpStanAdapter(), $testPsalmAdapter]);

            // Auto-selects Psalm because psalm.xml exists and phpstan.neon does not
            $errRes = $checker->check($projectDir, 'auto', [], [], $shadowDir);

            expect($errRes['ok'])->toBeTrue()
                ->and($errRes['tool'])->toBe('psalm')
                ->and($errRes['exitCode'])->toBe(1)
                ->and($errRes['targets'])->toBe(['src'])
                ->and($errRes['diagnostics'])->toBe([[
                    'file' => 'src/Box.tphp',
                    'line' => 12,
                    'column' => 12,
                    'severity' => 'error',
                    'code' => 'InvalidReturnStatement',
                    'source' => 'psalm',
                    'message' => 'Mismatch',
                ]])
                ->and(is_file($shadowDir . '/stubs/extra.phpstub'))->toBeTrue()
                ->and((string) file_get_contents($shadowDir . '/ci/psalm-baseline.xml'))->toContain('src="src/Box.php"')
                ->and((string) file_get_contents($projectDir . '/ci/psalm-baseline.xml'))->toContain('src="src/Box.tphp"')
            ;

            // Info-only run returns warning severity and exit code 0
            $infoRes = $checker->check($projectDir, 'psalm', [], ['--info-only'], $shadowDir);
            expect($infoRes['ok'])->toBeTrue()
                ->and($infoRes['exitCode'])->toBe(0)
                ->and($infoRes['diagnostics'][0]['severity'])->toBe('warning')
            ;

            // Removing psalm.xml fails fast even when explicit paths are provided
            unlink($projectDir . '/psalm.xml');
            $noCfgRes = $checker->check($projectDir, 'psalm', ['src'], [], $shadowDir);
            expect($noCfgRes['ok'])->toBeFalse()
                ->and($noCfgRes['exitCode'])->toBe(1)
                ->and($noCfgRes['error'])->toContain('No psalm configuration found.')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('5. runs live Psalm via `tphp check --tool=psalm` when Psalm is installed locally or on PATH', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
        $psalmAdapter = new PsalmAdapter();
        $psalmBin = $psalmAdapter->detectBinary($repoRoot);
        if ($psalmBin === null) {
            $this->markTestSkipped('Psalm binary not installed in vendor/ or PATH');
        }

        $tmpDir = psalmTestCreateDir('tphp-psalm-live');
        $shadowDir = psalmTestCreateDir('tphp-psalm-live-shadow');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            if (is_dir($repoRoot . '/vendor')) {
                @symlink($repoRoot . '/vendor', $tmpDir . '/vendor');
            }

            file_put_contents($tmpDir . '/psalm.xml', <<<'XML'
<?xml version="1.0"?>
<psalm errorLevel="2" findUnusedCode="false" errorBaseline="psalm-baseline.xml" xmlns="https://getpsalm.org/schema/config">
    <projectFiles>
        <directory name="src"/>
    </projectFiles>
</psalm>
XML);

            file_put_contents($tmpDir . '/psalm-baseline.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<files>
  <file src="src/Baselined.tphp">
    <InvalidReturnStatement>
      <code><![CDATA['ignored']]></code>
    </InvalidReturnStatement>
    <InvalidReturnType>
      <code><![CDATA[int]]></code>
    </InvalidReturnType>
  </file>
</files>
XML);

            file_put_contents($tmpDir . '/src/Baselined.tphp', <<<'TPHP'
<?php

namespace LivePsalm;

function baselinedMismatch(): int
{
    return 'ignored';
}
TPHP);

            file_put_contents($tmpDir . '/src/Box.tphp', <<<'TPHP'
<?php

namespace LivePsalm;

class Box<T>
{
    public function __construct(public T $item) {}
}

function takeStringBox(Box<string> $box): string
{
    return $box->item;
}

function takePositive(positive-int $n): int
{
    return $n;
}

function runChecks(): void
{
    $intBox = new Box<int>(1);
    takeStringBox($intBox);
    takePositive(-5);
}
TPHP);

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            $exitCode = (new CheckCommand($tmpDir))->execute([
                'check',
                '--tool=psalm',
                '--format=json',
                '--shadow-dir=' . $shadowDir,
                '--fresh',
            ], $out, $err);

            rewind($out);
            $payload = json_decode((string) stream_get_contents($out), true);
            fclose($out);
            fclose($err);

            expect($exitCode)->toBe(1)
                ->and($payload)->toBeArray()
                ->and($payload['tool'])->toBe('psalm')
                ->and($payload['ok'])->toBeFalse()
            ;

            /** @var list<array{file: string, line: int, column: int, severity: string, code: string, source: string, message: string}> $diags */
            $diags = $payload['diagnostics'];
            $files = array_column($diags, 'file');
            $lines = array_column($diags, 'line');

            expect($files)->toContain('src/Box.tphp')
                ->and($files)->not()->toContain('src/Baselined.tphp')
                ->and($lines)->toContain(23)
                ->and($lines)->toContain(24)
            ;

            foreach ($diags as $diag) {
                expect($diag['source'])->toBe('psalm')
                    ->and($diag['column'])->toBeGreaterThan(0)
                ;
            }
        } finally {
            $vendorLink = $tmpDir . '/vendor';
            if (is_link($vendorLink)) {
                @unlink($vendorLink);
            } elseif (\DIRECTORY_SEPARATOR === '\\' && is_dir($vendorLink)) {
                @rmdir($vendorLink);
            }
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('6. defaults to phpstan when both are installed, falls back to psalm when only psalm is installed, and honors lang.check.tool with CLI override', function () {
        $tmpDir = psalmTestCreateDir('tphp-check-tool-cfg');
        $shadowDir = psalmTestCreateDir('tphp-check-tool-cfg-shadow');

        $makeStub = static function (string $name, bool $installed, bool $hasCfg): AnalyzerAdapter {
            return new class ($name, $installed, $hasCfg) implements AnalyzerAdapter {
                public function __construct(
                    private readonly string $toolName,
                    private readonly bool $installed,
                    private readonly bool $hasCfg,
                ) {
                }

                public function name(): string
                {
                    return $this->toolName;
                }

                public function installHint(): string
                {
                    return 'install ' . $this->toolName;
                }

                public function requiresConfig(): bool
                {
                    return false;
                }

                public function hasConfig(string $projectRoot, array $extraArgs = []): bool
                {
                    return $this->hasCfg;
                }

                public function missingConfigHint(string $suggestedPath): string
                {
                    return '';
                }

                public function detectBinary(string $projectRoot): ?string
                {
                    return $this->installed ? \PHP_BINARY : null;
                }

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    return [$binary, '-r', 'echo "[]";'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    return ['ok' => true, 'diagnostics' => [], 'error' => null];
                }

                public function prepareConfigContent(string $relativePath, string $content): string
                {
                    return $content;
                }

                public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function configuredPaths(string $projectRoot, array $extraArgs = []): array
                {
                    return ['src'];
                }
            };
        };

        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Ok.tphp', "<?php\n\nfunction ok(): int { return 1; }\n");

            // 1) Only Psalm installed -> defaults to psalm
            $onlyPsalm = new ShadowChecker([
                $makeStub('phpstan', installed: false, hasCfg: false),
                $makeStub('psalm', installed: true, hasCfg: true),
            ]);
            expect($onlyPsalm->check($tmpDir, 'auto', ['src'], [], $shadowDir)['tool'])->toBe('psalm');

            // 2) Both installed & both configured -> defaults to phpstan
            $bothInstalled = new ShadowChecker([
                $makeStub('phpstan', installed: true, hasCfg: true),
                $makeStub('psalm', installed: true, hasCfg: true),
            ]);
            expect($bothInstalled->check($tmpDir, 'auto', ['src'], [], $shadowDir)['tool'])->toBe('phpstan');

            // 3) Both installed, neither configured -> defaults to phpstan
            $bothNoCfg = new ShadowChecker([
                $makeStub('phpstan', installed: true, hasCfg: false),
                $makeStub('psalm', installed: true, hasCfg: false),
            ]);
            expect($bothNoCfg->check($tmpDir, 'auto', ['src'], [], $shadowDir)['tool'])->toBe('phpstan');

            // 4) typephp.php lang.check.tool = 'psalm' overrides auto -> selects psalm
            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php

return [
    'lang' => [
        'check' => [
            'tool' => 'psalm',
        ],
    ],
];
PHP);

            $cmd = new CheckCommand($tmpDir, $bothInstalled);
            expect($cmd->execute(['check', '--format=json', '--no-progress', '--shadow-dir=' . $shadowDir, 'src'], $out, $err))->toBe(0);
            rewind($out);
            $jsonFromCfg = json_decode((string) stream_get_contents($out), true);
            expect($jsonFromCfg['tool'])->toBe('psalm');

            // 5) CLI --tool=phpstan overrides typephp.php lang.check.tool
            $out2 = fopen('php://memory', 'r+');
            /** @var resource $out2 */
            expect($cmd->execute(['check', '--tool=phpstan', '--format=json', '--no-progress', '--shadow-dir=' . $shadowDir, 'src'], $out2, $err))->toBe(0);
            rewind($out2);
            $jsonFromCli = json_decode((string) stream_get_contents($out2), true);
            expect($jsonFromCli['tool'])->toBe('phpstan');
            fclose($out2);

            // 6) Config::getCheckTool() & Lang::setConfig() integration
            TypePHP\Lang\Internal\Build\Config::setProjectRoot($tmpDir);
            expect(TypePHP\Lang\Internal\Build\Config::getCheckTool())->toBe('psalm');

            TypePHP\Lang\Lang::setConfig(['check' => ['tool' => 'PHPStan']]);
            expect(TypePHP\Lang\Internal\Build\Config::getCheckTool())->toBe('phpstan');

            // 7) Shared -c flag disambiguates .xml vs .neon
            expect((new PhpStanAdapter())->hasConfig($tmpDir, ['-c', 'psalm.xml']))->toBeFalse()
                ->and((new PsalmAdapter())->hasConfig($tmpDir, ['-c', 'psalm.xml']))->toBeTrue()
                ->and((new PhpStanAdapter())->hasConfig($tmpDir, ['-c', 'phpstan.neon']))->toBeTrue()
                ->and((new PsalmAdapter())->hasConfig($tmpDir, ['-c', 'phpstan.neon']))->toBeFalse()
            ;
        } finally {
            TypePHP\Lang\Lang::reset();
            fclose($out);
            fclose($err);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });
});
