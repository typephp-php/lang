<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;
use TypePHP\TypePHP;

describe('ShadowChecker: Remap Overrides', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('1. ShadowChecker::remapDiagnostics() preserves $symbolMap overrides so line numbers stay exact when parent .tphp is not autoloaded', function () {
        $projectDir = TempWorkspace::create('tphp-bug1-proj')->root;
        $shadowDir = TempWorkspace::create('tphp-bug1-shadow')->root;
        $ns = 'Bug1Remap_' . bin2hex(random_bytes(3));

        try {
            mkdir($projectDir . '/src', 0777, true);

            file_put_contents($projectDir . '/src/Base.tphp', <<<TPHP
<?php

namespace {$ns};

class Base<T>
{
    public function handle(T \$item): int
    {
        return 0;
    }
}
TPHP);

            $childFile = $projectDir . '/src/Child.tphp';
            $childSource = <<<TPHP
<?php

namespace {$ns};

class Child extends Base<string>
{
    public function handle(string \$item): int
    {
        return 'bad';
    }
}
TPHP;
            file_put_contents($childFile, $childSource);

            $shadowChild = $shadowDir . '/src/Child.php';

            $lineReaderAdapter = new class ($shadowChild) implements AnalyzerAdapter {
                public function __construct(private readonly string $shadowChild)
                {
                }

                public function name(): string
                {
                    return 'linereader';
                }

                public function installHint(): string
                {
                    return '';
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
                    return [$binary, '-r', 'echo "ok";'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    $lines = explode("\n", (string) file_get_contents($this->shadowChild));
                    $genLine = (int) array_search("        return 'bad';", $lines, true) + 1;

                    return [
                        'ok' => true,
                        'diagnostics' => [[
                            'file' => $this->shadowChild,
                            'line' => $genLine,
                            'column' => 0,
                            'severity' => 'error',
                            'code' => 'return.type',
                            'source' => 'linereader',
                            'message' => 'Should return int but returns string.',
                        ]],
                        'error' => null,
                    ];
                }
            };

            $checker = new ShadowChecker([$lineReaderAdapter]);
            $res = $checker->check($projectDir, 'linereader', ['src'], [], $shadowDir);

            expect($res['ok'])->toBeTrue()
                ->and((string) file_get_contents($shadowChild))->toContain('@param string $item')
                ->and($res['diagnostics'])->toHaveCount(1)
                ->and($res['diagnostics'][0]['file'])->toBe('src/Child.tphp')
                ->and($res['diagnostics'][0]['line'])->toBe(9)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
