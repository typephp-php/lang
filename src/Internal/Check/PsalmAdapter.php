<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * Psalm adapter (`--output-format=json --no-progress`) for `ShadowChecker`.
 *
 * 100% regex-free XML config/baseline parser and `.tphp -> .php` path rewriter.
 *
 * @phpstan-import-type CheckDiagnostic from AnalyzerAdapter
 *
 * @internal
 */
final class PsalmAdapter implements AnalyzerAdapter
{
    private const array DEFAULT_CONFIG_FILES = [
        'psalm.xml',
        'psalm.xml.dist',
        'psalm.dist.xml',
    ];

    public function name(): string
    {
        return 'psalm';
    }

    public function installHint(): string
    {
        return 'composer require --dev vimeo/psalm';
    }

    public function requiresConfig(): bool
    {
        return true;
    }

    public function hasConfig(string $projectRoot, array $extraArgs = []): bool
    {
        if (self::hasExplicitConfigFlag($extraArgs)) {
            return true;
        }

        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        foreach (self::DEFAULT_CONFIG_FILES as $filename) {
            if (is_file($root . '/' . $filename)) {
                return true;
            }
        }

        return false;
    }

    public function missingConfigHint(string $suggestedPath): string
    {
        return "No psalm configuration found.\n"
            . "Create a 'psalm.xml' (e.g. run `vendor/bin/psalm --init {$suggestedPath}`) or pass an explicit config:\n"
            . '  tphp check --tool=psalm -- --config=psalm.xml';
    }

    public function detectBinary(string $projectRoot): ?string
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');

        $localCandidates = [
            $root . '/vendor/vimeo/psalm/psalm',
            $root . '/vendor/psalm/phar/psalm.phar',
            $root . '/vendor/bin/psalm.phar',
            $root . '/vendor/bin/psalm',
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
                foreach (['psalm.phar', 'psalm'] as $name) {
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
            '--output-format=json',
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
                    : "Psalm exited with code {$exitCode} and produced no JSON output.",
            ];
        }

        if ($exitCode === 124) {
            $detail = trim($stderr);

            return [
                'ok' => false,
                'diagnostics' => [],
                'error' => $detail !== '' ? $detail : 'Psalm timed out before completing analysis (exit code 124).',
            ];
        }

        /** @var list<CheckDiagnostic> $diagnostics */
        $diagnostics = [];

        foreach ($decoded as $issue) {
            if (! \is_array($issue)) {
                continue;
            }

            $message = \is_string($issue['message'] ?? null) ? trim($issue['message']) : '';
            if ($message === '') {
                continue;
            }

            $filePath = \is_string($issue['file_path'] ?? null) && $issue['file_path'] !== ''
                ? $issue['file_path']
                : (\is_string($issue['file_name'] ?? null) ? $issue['file_name'] : '');

            $rawLine = $issue['line_from'] ?? null;
            $line = \is_int($rawLine) && $rawLine > 0 ? $rawLine : 1;

            $rawColumn = $issue['column_from'] ?? null;
            $column = \is_int($rawColumn) && $rawColumn > 0 ? $rawColumn : 0;

            $rawSeverity = \is_string($issue['severity'] ?? null) ? strtolower($issue['severity']) : 'error';
            $severity = $rawSeverity === 'info' ? 'warning' : 'error';

            $code = \is_string($issue['type'] ?? null) && $issue['type'] !== ''
                ? $issue['type']
                : 'psalm';

            $diagnostics[] = [
                'file' => $filePath,
                'line' => $line,
                'column' => $column,
                'severity' => $severity,
                'code' => $code,
                'source' => 'psalm',
                'message' => $message,
            ];
        }

        if ($diagnostics === [] && $exitCode !== 0) {
            $detail = trim($stderr);

            return [
                'ok' => false,
                'diagnostics' => [],
                'error' => $detail !== '' ? $detail : "Psalm exited with code {$exitCode}.",
            ];
        }

        if ($exitCode !== 0 && $exitCode !== 2) {
            $detail = trim($stderr);

            return [
                'ok' => false,
                'diagnostics' => [],
                'error' => $detail !== '' ? $detail : "Psalm exited with code {$exitCode}.",
            ];
        }

        return [
            'ok' => true,
            'diagnostics' => $diagnostics,
            'error' => null,
        ];
    }

    public function prepareConfigContent(string $relativePath, string $content): string
    {
        $lower = strtolower(str_replace('\\', '/', $relativePath));
        if (str_starts_with($lower, 'var/cache/')) {
            return $content;
        }
        if (! str_ends_with($lower, '.xml') && ! str_ends_with($lower, '.xml.dist')) {
            return $content;
        }

        return self::rewriteXmlTphpPaths($content);
    }

    public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        /** @var list<string> $files */
        $files = [];
        /** @var array<string, true> $seen */
        $seen = [];

        $addPath = static function (string $path) use (&$files, &$seen): void {
            if (! is_file($path) && ! is_dir($path)) {
                return;
            }
            $real = realpath($path);
            $norm = rtrim(str_replace('\\', '/', $real !== false ? $real : $path), '/');
            if (! isset($seen[$norm])) {
                $seen[$norm] = true;
                $files[] = $norm;
            }
        };

        $configFile = self::resolveActiveConfigFile($root, $extraArgs);
        if ($configFile !== null) {
            $addPath($configFile);

            $content = @file_get_contents($configFile);
            if (\is_string($content) && $content !== '') {
                $configDir = rtrim(str_replace('\\', '/', \dirname($configFile)), '/');
                $meta = self::parseConfigXmlMetadata($content);
                $baseDir = $meta['resolveFromConfigFile'] ? $configDir : $root;

                foreach ($meta['referencedFiles'] as $refPath) {
                    $resolved = self::resolveRelativeOrRootPath($refPath, $baseDir, $root, expectDir: false);
                    if ($resolved !== null) {
                        $addPath($resolved);
                    }
                }

                foreach ($meta['referencedDirs'] as $refDir) {
                    $resolved = self::resolveRelativeOrRootPath($refDir, $baseDir, $root, expectDir: true);
                    if ($resolved !== null) {
                        $addPath($resolved);
                    }
                }

                if ($meta['hasSymfonyPlugin'] && ! $meta['hasExplicitContainerXml']) {
                    foreach ([
                        'var/cache/dev/App_KernelDevDebugContainer.xml',
                        'var/cache/test/App_KernelTestDebugContainer.xml',
                    ] as $defaultContainerXml) {
                        $resolved = self::resolveRelativeOrRootPath($defaultContainerXml, $root, $root, expectDir: false);
                        if ($resolved !== null) {
                            $addPath($resolved);

                            break;
                        }
                    }
                }
            }
        }

        foreach (self::extractBaselineFlagPaths($extraArgs) as $baselineArg) {
            $resolved = self::resolveRelativeOrRootPath($baselineArg, $root, $root, expectDir: false);
            if ($resolved !== null) {
                $addPath($resolved);
            }
        }

        return $files;
    }

    public function configuredPaths(string $projectRoot, array $extraArgs = []): array
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $configFile = self::resolveActiveConfigFile($root, $extraArgs);
        if ($configFile === null) {
            return [];
        }

        $content = @file_get_contents($configFile);
        if (! \is_string($content) || $content === '') {
            return [];
        }

        return self::parseConfigXmlMetadata($content)['projectPaths'];
    }

    public function preservedShadowDirs(string $projectRoot, array $extraArgs = []): array
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $configFile = self::resolveActiveConfigFile($root, $extraArgs);
        if ($configFile === null) {
            return [];
        }

        $content = @file_get_contents($configFile);
        if (! \is_string($content) || $content === '') {
            return [];
        }

        $meta = self::parseConfigXmlMetadata($content);
        $rawCacheDir = $meta['cacheDirectory'];
        if ($rawCacheDir === null || trim($rawCacheDir) === '') {
            return [];
        }

        $norm = str_replace('\\', '/', trim($rawCacheDir));
        if (PathUtil::isAbsolute($norm)) {
            return [$norm];
        }

        $configDir = rtrim(str_replace('\\', '/', \dirname($configFile)), '/');
        $baseDir = $meta['resolveFromConfigFile'] ? $configDir : $root;

        return [$baseDir . '/' . ltrim($norm, '/')];
    }

    public function isCacheableInvocation(array $extraArgs): bool
    {
        foreach ($extraArgs as $arg) {
            $lower = strtolower(trim($arg));
            if (
                $lower === '--set-baseline'
                || str_starts_with($lower, '--set-baseline=')
                || $lower === '--update-baseline'
                || str_starts_with($lower, '--update-baseline=')
                || $lower === '--remove-unused-baseline'
                || $lower === '--alter'
                || str_starts_with($lower, '--alter=')
                || $lower === '--init'
                || $lower === '--clear-cache'
                || $lower === '--clear-global-cache'
                || $lower === '--consolidate-cache'
                || $lower === '--no-cache'
                || $lower === '--debug'
                || $lower === '--debug-by-line'
                || $lower === '--debug-emitted-issues'
                || $lower === '--debug-performance'
                || $lower === '--profile'
                || $lower === '--report'
                || str_starts_with($lower, '--report=')
                || $lower === '--record-references'
                || $lower === '--overlay'
                || str_starts_with($lower, '--overlay=')
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rewrites `.tphp` suffixes to `.php` inside XML `<file name="...">`, `<file src="...">`,
     * and `<psalm autoloader="...">` attributes while leaving comments, `<![CDATA[...]]>`,
     * quotes, whitespace, and line endings untouched.
     */
    private static function rewriteXmlTphpPaths(string $content): string
    {
        if (stripos($content, '.tphp') === false) {
            return $content;
        }

        $len = \strlen($content);
        $out = '';
        $pos = 0;

        while ($pos < $len) {
            $lt = strpos($content, '<', $pos);
            if ($lt === false) {
                $out .= substr($content, $pos);

                break;
            }

            if ($lt > $pos) {
                $out .= substr($content, $pos, $lt - $pos);
                $pos = $lt;
            }

            if (substr($content, $pos, 4) === '<!--') {
                $end = strpos($content, '-->', $pos + 4);
                $nextPos = $end !== false ? ($end + 3) : $len;
                $out .= substr($content, $pos, $nextPos - $pos);
                $pos = $nextPos;

                continue;
            }

            if (substr($content, $pos, 9) === '<![CDATA[') {
                $end = strpos($content, ']]>', $pos + 9);
                $nextPos = $end !== false ? ($end + 3) : $len;
                $out .= substr($content, $pos, $nextPos - $pos);
                $pos = $nextPos;

                continue;
            }

            if (substr($content, $pos, 2) === '<?') {
                $end = strpos($content, '?>', $pos + 2);
                $nextPos = $end !== false ? ($end + 2) : $len;
                $out .= substr($content, $pos, $nextPos - $pos);
                $pos = $nextPos;

                continue;
            }

            if (substr($content, $pos, 2) === '<!' || substr($content, $pos, 2) === '</') {
                $end = strpos($content, '>', $pos + 2);
                $nextPos = $end !== false ? ($end + 1) : $len;
                $out .= substr($content, $pos, $nextPos - $pos);
                $pos = $nextPos;

                continue;
            }

            $tagInfo = self::scanOpenTag($content, $pos, $len);
            if ($tagInfo === null) {
                $out .= '<';
                $pos++;

                continue;
            }

            $lowerTag = strtolower($tagInfo['name']);
            $targetAttrs = match ($lowerTag) {
                'file' => ['name' => true, 'src' => true],
                'psalm' => ['autoloader' => true],
                default => [],
            };

            if ($targetAttrs === [] || $tagInfo['attrs'] === []) {
                $out .= substr($content, $pos, $tagInfo['end'] - $pos);
                $pos = $tagInfo['end'];

                continue;
            }

            $cursor = $pos;
            foreach ($tagInfo['attrs'] as $attr) {
                if (! isset($targetAttrs[strtolower($attr['name'])])) {
                    continue;
                }

                $val = substr($content, $attr['valStart'], $attr['valEnd'] - $attr['valStart']);
                if (! str_ends_with(strtolower($val), '.tphp')) {
                    continue;
                }

                $out .= substr($content, $cursor, $attr['valStart'] - $cursor);
                $out .= substr($val, 0, -5) . '.php';
                $cursor = $attr['valEnd'];
            }

            if ($cursor < $tagInfo['end']) {
                $out .= substr($content, $cursor, $tagInfo['end'] - $cursor);
            }
            $pos = $tagInfo['end'];
        }

        return $out;
    }

    /**
     * Parses direct `<projectFiles>` target paths and referenced files (`errorBaseline`,
     * `autoloader`, `<stubs><file>`) from a Psalm config XML string without regexes.
     *
     * @return array{
     *     resolveFromConfigFile: bool,
     *     cacheDirectory: ?string,
     *     projectPaths: list<string>,
     *     referencedFiles: list<string>,
     *     referencedDirs: list<string>,
     *     hasSymfonyPlugin: bool,
     *     hasExplicitContainerXml: bool
     * }
     */
    private static function parseConfigXmlMetadata(string $content): array
    {
        $len = \strlen($content);
        $pos = 0;
        $resolveFromConfigFile = true;
        $cacheDirectory = null;
        $hasSymfonyPlugin = false;
        $hasExplicitContainerXml = false;
        /** @var list<string> $projectPaths */
        $projectPaths = [];
        /** @var list<string> $referencedFiles */
        $referencedFiles = [];
        /** @var list<string> $referencedDirs */
        $referencedDirs = [];
        /** @var list<string> $stack */
        $stack = [];

        while ($pos < $len) {
            $lt = strpos($content, '<', $pos);
            if ($lt === false) {
                break;
            }
            $pos = $lt;

            if (substr($content, $pos, 4) === '<!--') {
                $end = strpos($content, '-->', $pos + 4);
                $pos = $end !== false ? ($end + 3) : $len;

                continue;
            }

            if (substr($content, $pos, 9) === '<![CDATA[') {
                $end = strpos($content, ']]>', $pos + 9);
                $pos = $end !== false ? ($end + 3) : $len;

                continue;
            }

            if (substr($content, $pos, 2) === '<?') {
                $end = strpos($content, '?>', $pos + 2);
                $pos = $end !== false ? ($end + 2) : $len;

                continue;
            }

            if (substr($content, $pos, 2) === '<!') {
                $end = strpos($content, '>', $pos + 2);
                $pos = $end !== false ? ($end + 1) : $len;

                continue;
            }

            if (substr($content, $pos, 2) === '</') {
                $end = strpos($content, '>', $pos + 2);
                $closeName = $end !== false ? strtolower(trim(substr($content, $pos + 2, $end - $pos - 2))) : '';
                if ($closeName !== '') {
                    $colonPos = strrpos($closeName, ':');
                    if ($colonPos !== false) {
                        $closeName = substr($closeName, $colonPos + 1);
                    }
                    for ($s = \count($stack) - 1; $s >= 0; $s--) {
                        if ($stack[$s] === $closeName) {
                            $stack = \array_slice($stack, 0, $s);

                            break;
                        }
                    }
                }
                $pos = $end !== false ? ($end + 1) : $len;

                continue;
            }

            $tagInfo = self::scanOpenTag($content, $pos, $len);
            if ($tagInfo === null) {
                $pos++;

                continue;
            }

            $lowerTag = strtolower($tagInfo['name']);
            $parentTag = $stack !== [] ? $stack[\count($stack) - 1] : null;

            /** @var array<string, string> $attrMap */
            $attrMap = [];
            foreach ($tagInfo['attrs'] as $attr) {
                $attrMap[strtolower($attr['name'])] = trim(substr($content, $attr['valStart'], $attr['valEnd'] - $attr['valStart']));
            }

            if ($lowerTag === 'pluginclass') {
                $cls = ltrim($attrMap['class'] ?? '', '\\');
                if (strcasecmp($cls, 'Psalm\\SymfonyPsalmPlugin\\Plugin') === 0) {
                    $hasSymfonyPlugin = true;
                }
            } elseif ($lowerTag === 'containerxml' && ! $tagInfo['selfClosing']) {
                $closePos = stripos($content, '</containerXml>', $tagInfo['end']);
                if ($closePos !== false) {
                    $innerPath = trim(substr($content, $tagInfo['end'], $closePos - $tagInfo['end']));
                    if ($innerPath !== '') {
                        $referencedFiles[] = $innerPath;
                        $hasExplicitContainerXml = true;
                    }
                    $pos = $closePos + 15;

                    continue;
                }
            }

            if ($lowerTag === 'psalm') {
                if (isset($attrMap['resolvefromconfigfile'])) {
                    $val = strtolower($attrMap['resolvefromconfigfile']);
                    $resolveFromConfigFile = $val !== 'false' && $val !== '0';
                }
                if (isset($attrMap['errorbaseline']) && $attrMap['errorbaseline'] !== '') {
                    $referencedFiles[] = $attrMap['errorbaseline'];
                }
                if (isset($attrMap['autoloader']) && $attrMap['autoloader'] !== '') {
                    $referencedFiles[] = $attrMap['autoloader'];
                }
                if (isset($attrMap['cachedirectory']) && $attrMap['cachedirectory'] !== '') {
                    $cacheDirectory = $attrMap['cachedirectory'];
                }
            } elseif ($lowerTag === 'directory') {
                $rawName = $attrMap['name'] ?? '';
                if ($rawName !== '') {
                    $norm = str_replace('\\', '/', $rawName);
                    if (str_starts_with($norm, './') && \strlen($norm) > 2) {
                        $norm = substr($norm, 2);
                    }
                    if ($parentTag === 'projectfiles' && ! \in_array($norm, $projectPaths, true)) {
                        $projectPaths[] = $norm;
                    }
                    $lowerNorm = strtolower(trim($norm, '/'));
                    if (
                        $lowerNorm !== ''
                        && $lowerNorm !== 'vendor'
                        && ! str_starts_with($lowerNorm, 'vendor/')
                        && ! str_contains($norm, '*')
                        && ! \in_array($norm, $referencedDirs, true)
                    ) {
                        $referencedDirs[] = $norm;
                    }
                }
            } elseif ($parentTag === 'projectfiles' && $lowerTag === 'file') {
                $rawName = $attrMap['name'] ?? '';
                if ($rawName !== '') {
                    $norm = str_replace('\\', '/', $rawName);
                    if (str_starts_with($norm, './') && \strlen($norm) > 2) {
                        $norm = substr($norm, 2);
                    }
                    if (! \in_array($norm, $projectPaths, true)) {
                        $projectPaths[] = $norm;
                    }
                }
            } elseif ($parentTag === 'stubs' && $lowerTag === 'file') {
                $stubName = $attrMap['name'] ?? '';
                if ($stubName !== '') {
                    $referencedFiles[] = $stubName;
                }
            }

            if (! $tagInfo['selfClosing']) {
                $stack[] = $lowerTag;
            }

            $pos = $tagInfo['end'];
        }

        return [
            'resolveFromConfigFile' => $resolveFromConfigFile,
            'cacheDirectory' => $cacheDirectory,
            'projectPaths' => $projectPaths,
            'referencedFiles' => $referencedFiles,
            'referencedDirs' => $referencedDirs,
            'hasSymfonyPlugin' => $hasSymfonyPlugin,
            'hasExplicitContainerXml' => $hasExplicitContainerXml,
        ];
    }

    /**
     * Scans a single XML start or self-closing tag starting at `<` (`$start`), respecting quoted
     * attribute values (including `>` inside quotes).
     *
     * @return array{
     *     name: string,
     *     attrs: list<array{name: string, valStart: int, valEnd: int}>,
     *     selfClosing: bool,
     *     end: int
     * }|null
     */
    private static function scanOpenTag(string $content, int $start, int $len): ?array
    {
        $i = $start + 1;
        $nameStart = $i;

        while ($i < $len && self::isXmlNameChar($content[$i])) {
            $i++;
        }

        if ($i === $nameStart) {
            return null;
        }

        $rawName = substr($content, $nameStart, $i - $nameStart);
        $colonPos = strrpos($rawName, ':');
        $localName = $colonPos !== false ? substr($rawName, $colonPos + 1) : $rawName;

        /** @var list<array{name: string, valStart: int, valEnd: int}> $attrs */
        $attrs = [];
        $selfClosing = false;

        while ($i < $len) {
            while ($i < $len && self::isXmlWhitespace($content[$i])) {
                $i++;
            }

            if ($i >= $len) {
                return null;
            }

            if ($content[$i] === '>') {
                return [
                    'name' => $localName,
                    'attrs' => $attrs,
                    'selfClosing' => $selfClosing,
                    'end' => $i + 1,
                ];
            }

            if ($content[$i] === '/' && $i + 1 < $len && $content[$i + 1] === '>') {
                return [
                    'name' => $localName,
                    'attrs' => $attrs,
                    'selfClosing' => true,
                    'end' => $i + 2,
                ];
            }

            $attrStart = $i;
            while ($i < $len && self::isXmlNameChar($content[$i])) {
                $i++;
            }

            if ($i === $attrStart) {
                $i++;

                continue;
            }

            $attrName = substr($content, $attrStart, $i - $attrStart);

            while ($i < $len && self::isXmlWhitespace($content[$i])) {
                $i++;
            }

            if ($i >= $len || $content[$i] !== '=') {
                continue;
            }
            $i++;

            while ($i < $len && self::isXmlWhitespace($content[$i])) {
                $i++;
            }

            if ($i >= $len) {
                return null;
            }

            $quote = $content[$i];
            if ($quote !== '"' && $quote !== '\'') {
                while ($i < $len && ! self::isXmlWhitespace($content[$i]) && $content[$i] !== '>' && $content[$i] !== '/') {
                    $i++;
                }

                continue;
            }

            $valStart = $i + 1;
            $closeQuote = strpos($content, $quote, $valStart);
            if ($closeQuote === false) {
                return null;
            }

            $attrs[] = [
                'name' => $attrName,
                'valStart' => $valStart,
                'valEnd' => $closeQuote,
            ];
            $i = $closeQuote + 1;
        }

        return null;
    }

    private static function isXmlNameChar(string $ch): bool
    {
        return ctype_alnum($ch) || $ch === '_' || $ch === '-' || $ch === '.' || $ch === ':';
    }

    private static function isXmlWhitespace(string $ch): bool
    {
        return $ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r";
    }

    /**
     * @param list<string> $extraArgs
     */
    private static function hasExplicitConfigFlag(array $extraArgs): bool
    {
        $count = \count($extraArgs);

        for ($i = 0; $i < $count; $i++) {
            $arg = $extraArgs[$i];
            if ($arg === '--config' || str_starts_with($arg, '--config=')) {
                return true;
            }

            if ($arg === '-c' || str_starts_with($arg, '-c=')) {
                $val = $arg === '-c' ? ($extraArgs[$i + 1] ?? '') : substr($arg, 3);
                $lower = strtolower(trim($val));
                if (! str_ends_with($lower, '.neon') && ! str_ends_with($lower, '.neon.dist')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $extraArgs
     */
    private static function resolveActiveConfigFile(string $root, array $extraArgs): ?string
    {
        $count = \count($extraArgs);

        for ($i = 0; $i < $count; $i++) {
            $arg = $extraArgs[$i];
            $candidate = null;

            if (str_starts_with($arg, '--config=')) {
                $candidate = trim(substr($arg, 9));
            } elseif (str_starts_with($arg, '-c=')) {
                $candidate = trim(substr($arg, 3));
            } elseif (($arg === '--config' || $arg === '-c') && isset($extraArgs[$i + 1])) {
                $candidate = trim($extraArgs[$i + 1]);
                $i++;
            }

            if ($candidate !== null && $candidate !== '') {
                $norm = str_replace('\\', '/', $candidate);
                $full = PathUtil::isAbsolute($norm) ? $norm : ($root . '/' . ltrim($norm, '/'));

                return is_file($full) ? $full : null;
            }
        }

        foreach (self::DEFAULT_CONFIG_FILES as $filename) {
            $candidate = $root . '/' . $filename;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param list<string> $extraArgs
     *
     * @return list<string>
     */
    private static function extractBaselineFlagPaths(array $extraArgs): array
    {
        /** @var list<string> $paths */
        $paths = [];
        $count = \count($extraArgs);

        for ($i = 0; $i < $count; $i++) {
            $arg = $extraArgs[$i];
            if (str_starts_with($arg, '--use-baseline=')) {
                $val = trim(substr($arg, 15));
                if ($val !== '') {
                    $paths[] = $val;
                }
            } elseif (str_starts_with($arg, '--set-baseline=')) {
                $val = trim(substr($arg, 15));
                if ($val !== '') {
                    $paths[] = $val;
                }
            } elseif (($arg === '--use-baseline' || $arg === '--set-baseline') && isset($extraArgs[$i + 1])) {
                $val = trim($extraArgs[$i + 1]);
                if ($val !== '' && ! str_starts_with($val, '-')) {
                    $paths[] = $val;
                    $i++;
                }
            }
        }

        return $paths;
    }

    private static function resolveRelativeOrRootPath(
        string $entry,
        string $primaryDir,
        string $projectRoot,
        bool $expectDir = false,
    ): ?string {
        $norm = str_replace('\\', '/', trim($entry));
        if ($norm === '' || str_contains($norm, '*')) {
            return null;
        }

        $exists = static fn (string $p): bool => $expectDir ? is_dir($p) : is_file($p);

        if (PathUtil::isAbsolute($norm) && $exists($norm)) {
            return $norm;
        }

        $rel = ltrim($norm, '/');
        if ($rel === '') {
            return null;
        }

        $primary = $primaryDir . '/' . $rel;
        if ($exists($primary)) {
            return $primary;
        }

        $fallback = $projectRoot . '/' . $rel;

        return $exists($fallback) ? $fallback : null;
    }

    /**
     * @return list<mixed>|null
     */
    private static function decodeJsonPayload(string $stdout): ?array
    {
        $trimmed = trim($stdout);
        if ($trimmed === '') {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (self::isPsalmJsonList($decoded)) {
            /** @var list<mixed> $decoded */
            return $decoded;
        }

        $offset = 0;
        while (($bracketPos = strpos($trimmed, '[', $offset)) !== false) {
            if ($bracketPos > 0) {
                $sliced = json_decode(substr($trimmed, $bracketPos), true);
                if (self::isPsalmJsonList($sliced)) {
                    /** @var list<mixed> $sliced */
                    return $sliced;
                }
            }
            $offset = $bracketPos + 1;
        }

        return null;
    }

    private static function isPsalmJsonList(mixed $decoded): bool
    {
        if (! \is_array($decoded) || ! array_is_list($decoded)) {
            return false;
        }

        if ($decoded === []) {
            return true;
        }

        $first = $decoded[0];
        if (! \is_array($first)) {
            return false;
        }

        return isset($first['message'])
            || isset($first['type'])
            || isset($first['file_name'])
            || isset($first['file_path']);
    }
}
