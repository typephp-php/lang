<?php

declare(strict_types=1);

namespace TypePHP\Lang\Tests\Support;

use TypePHP\Lang\Internal\Check\AnalyzerAdapter;

/**
 * Configurable `AnalyzerAdapter` test double for `ShadowChecker` and `tphp build --check` tests.
 *
 * @phpstan-import-type CheckDiagnostic from AnalyzerAdapter
 */
final class FakeAnalyzerAdapter implements AnalyzerAdapter
{
    /**
     * @var list<CheckDiagnostic>
     */
    public array $diagnostics;

    /**
     * @var list<string>
     */
    public array $configuredTargets;

    /**
     * @var list<string>
     */
    public array $lastPaths = [];

    /**
     * @var list<string>
     */
    public array $lastExtraArgs = [];

    /**
     * @param list<CheckDiagnostic> $diagnostics
     * @param list<string> $configuredTargets
     */
    public function __construct(
        public readonly string $adapterName = 'fake',
        public bool $ok = true,
        array $diagnostics = [],
        public ?string $error = null,
        public bool $configRequired = false,
        public bool $configPresent = true,
        public ?string $binaryPath = \PHP_BINARY,
        array $configuredTargets = ['src'],
        public bool $cacheable = false,
    ) {
        $this->diagnostics = $diagnostics;
        $this->configuredTargets = $configuredTargets;
    }

    public function name(): string
    {
        return $this->adapterName;
    }

    public function installHint(): string
    {
        return "install {$this->adapterName}";
    }

    public function requiresConfig(): bool
    {
        return $this->configRequired;
    }

    public function hasConfig(string $projectRoot, array $extraArgs = []): bool
    {
        return $this->configPresent;
    }

    public function missingConfigHint(string $suggestedPath): string
    {
        return "missing config for {$suggestedPath}";
    }

    public function detectBinary(string $projectRoot): ?string
    {
        return $this->binaryPath;
    }

    public function buildCommand(string $binary, array $paths, array $extraArgs): array
    {
        $this->lastPaths = $paths;
        $this->lastExtraArgs = $extraArgs;

        return [\PHP_BINARY, '-r', 'exit(0);'];
    }

    public function parseOutput(string $stdout, string $stderr, int $exitCode): array
    {
        return [
            'ok' => $this->ok,
            'diagnostics' => $this->diagnostics,
            'error' => $this->error,
        ];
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
        return $this->configuredTargets;
    }

    public function preservedShadowDirs(string $projectRoot, array $extraArgs = []): array
    {
        return [];
    }

    public function isCacheableInvocation(array $extraArgs): bool
    {
        return $this->cacheable;
    }
}
