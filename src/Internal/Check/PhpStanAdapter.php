<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

use TypePHP\Lang\Internal\Util\PathUtil;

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

    public function requiresConfig(): bool
    {
        return false;
    }

    public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $configFile = self::resolveActiveConfigFile($root, $extraArgs);
        if ($configFile === null) {
            return [];
        }

        $files = [$configFile];

        $content = @file_get_contents($configFile);
        if (\is_string($content) && $content !== '') {
            $containerXmlPath = self::extractNeonSymfonyContainerXmlPath($content);
            if ($containerXmlPath !== null) {
                $norm = str_replace('\\', '/', $containerXmlPath);
                if (stripos($norm, '%currentWorkingDirectory%/') === 0) {
                    $resolved = $root . '/' . substr($norm, 26);
                } elseif (str_contains($norm, '%')) {
                    $resolved = null;
                } elseif (PathUtil::isAbsolute($norm)) {
                    $resolved = $norm;
                } else {
                    $configDir = rtrim(str_replace('\\', '/', \dirname($configFile)), '/');
                    $resolved = $configDir . '/' . ltrim($norm, '/');
                }

                if ($resolved !== null && is_file($resolved)) {
                    $real = realpath($resolved);
                    $normResolved = rtrim(str_replace('\\', '/', $real !== false ? $real : $resolved), '/');
                    $normConfig = rtrim(str_replace('\\', '/', $configFile), '/');
                    if ($normResolved !== $normConfig) {
                        $files[] = $normResolved;
                    }
                }
            }
        }

        return $files;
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

        $tmpDir = self::extractNeonTmpDir($content);
        if ($tmpDir === null || $tmpDir === '') {
            return [];
        }

        $norm = str_replace('\\', '/', $tmpDir);
        if (stripos($norm, '%currentWorkingDirectory%/') === 0) {
            $norm = $root . '/' . substr($norm, 26);
        } elseif (str_contains($norm, '%')) {
            return [];
        } elseif (! PathUtil::isAbsolute($norm)) {
            $configDir = rtrim(str_replace('\\', '/', \dirname($configFile)), '/');
            $norm = $configDir . '/' . ltrim($norm, '/');
        }

        return [$norm];
    }

    public function isCacheableInvocation(array $extraArgs): bool
    {
        foreach ($extraArgs as $arg) {
            $lower = strtolower(trim($arg));
            if (
                $lower === '--generate-baseline'
                || str_starts_with($lower, '--generate-baseline=')
                || $lower === '-b'
                || str_starts_with($lower, '-b=')
                || $lower === '--clear-result-cache'
                || $lower === '--no-cache'
                || $lower === '--debug'
                || $lower === '-vv'
                || $lower === '-vvv'
                || $lower === '--pro'
            ) {
                return false;
            }
        }

        return true;
    }

    public function hasConfig(string $projectRoot, array $extraArgs = []): bool
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');

        if (self::hasExplicitConfigurationFlag($extraArgs)) {
            return true;
        }

        return is_file($root . '/phpstan.neon')
            || is_file($root . '/phpstan.neon.dist')
            || is_file($root . '/phpstan.dist.neon');
    }

    public function missingConfigHint(string $suggestedPath): string
    {
        return "No phpstan configuration found and no paths were given.\n"
            . "Create a 'phpstan.neon' (e.g. level: max, paths: [{$suggestedPath}]) or run:\n"
            . "  tphp check {$suggestedPath} -- --level=max";
    }

    /**
     * @param list<string> $extraArgs
     */
    private static function hasExplicitConfigurationFlag(array $extraArgs): bool
    {
        $count = \count($extraArgs);

        for ($i = 0; $i < $count; $i++) {
            $arg = $extraArgs[$i];
            if ($arg === '--configuration' || str_starts_with($arg, '--configuration=')) {
                return true;
            }

            if ($arg === '-c' || str_starts_with($arg, '-c=')) {
                $val = $arg === '-c' ? ($extraArgs[$i + 1] ?? '') : substr($arg, 3);
                $lower = strtolower(trim($val));
                if (! str_ends_with($lower, '.xml') && ! str_ends_with($lower, '.xml.dist')) {
                    return true;
                }
            }
        }

        return false;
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

    public function prepareConfigContent(string $relativePath, string $content): string
    {
        $lower = strtolower($relativePath);
        if (! str_ends_with($lower, '.neon') && ! str_ends_with($lower, '.neon.dist')) {
            return $content;
        }

        return self::rewriteNeonTphpPaths($content);
    }

    /**
     * Rewrites `.tphp` suffixes to `.php` inside NEON `path`, `paths`, `excludePaths`
     * (`analyse` / `analyseAndScan`), `scanFiles`, and `bootstrapFiles` entries while
     * leaving comments, `message:` patterns, and unrelated keys untouched.
     */
    private static function rewriteNeonTphpPaths(string $content): string
    {
        if (stripos($content, '.tphp') === false) {
            return $content;
        }

        $nl = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $lines = explode("\n", str_replace("\r\n", "\n", $content));

        $listSectionIndent = null;
        $inExcludePaths = false;
        $excludePathsIndent = null;

        foreach ($lines as $idx => $line) {
            $trimmedLeft = ltrim($line, " \t");
            if ($trimmedLeft === '' || str_starts_with($trimmedLeft, '#')) {
                continue;
            }

            $indent = self::indentWidth($line);

            if ($excludePathsIndent !== null && $indent <= $excludePathsIndent) {
                $inExcludePaths = false;
                $excludePathsIndent = null;
            }

            if ($listSectionIndent !== null && $indent <= $listSectionIndent) {
                $listSectionIndent = null;
            }

            $colonPos = strpos($trimmedLeft, ':');
            if ($colonPos !== false && ! str_starts_with($trimmedLeft, '-') && ! self::isQuotedPrefix($trimmedLeft, $colonPos)) {
                $rawKey = rtrim(substr($trimmedLeft, 0, $colonPos), " \t");
                $lowerKey = strtolower($rawKey);
                $afterColon = substr($trimmedLeft, $colonPos + 1);
                $leadingAfterColon = substr($afterColon, 0, \strlen($afterColon) - \strlen(ltrim($afterColon, " \t")));
                $valuePart = substr($afterColon, \strlen($leadingAfterColon));

                if ($lowerKey === 'path') {
                    $prefix = substr($line, 0, \strlen($line) - \strlen($trimmedLeft))
                        . substr($trimmedLeft, 0, $colonPos + 1)
                        . $leadingAfterColon;
                    $lines[$idx] = $prefix . self::rewriteScalarTphpSuffix($valuePart);

                    continue;
                }

                $isExcludeSubKey = $inExcludePaths && ($lowerKey === 'analyse' || $lowerKey === 'analyseandscan');
                $isPathListKey = $lowerKey === 'paths'
                    || $lowerKey === 'excludepaths'
                    || $lowerKey === 'scanfiles'
                    || $lowerKey === 'bootstrapfiles'
                    || $isExcludeSubKey;

                if ($isPathListKey) {
                    if ($lowerKey === 'excludepaths') {
                        $inExcludePaths = true;
                        $excludePathsIndent = $indent;
                    }

                    $commentStart = self::findUnquotedCommentStart($valuePart);
                    $withoutComment = $commentStart !== null ? substr($valuePart, 0, $commentStart) : $valuePart;
                    $trimmedVal = trim($withoutComment, " \t");

                    if ($trimmedVal === '') {
                        $listSectionIndent = $indent;
                    } elseif (str_starts_with($trimmedVal, '[') && str_contains($trimmedVal, ']')) {
                        $prefix = substr($line, 0, \strlen($line) - \strlen($trimmedLeft))
                            . substr($trimmedLeft, 0, $colonPos + 1)
                            . $leadingAfterColon;
                        $lines[$idx] = $prefix . self::rewriteInlineListTphpSuffixes($valuePart);
                    }

                    continue;
                }

                continue;
            }

            if ($listSectionIndent !== null && str_starts_with($trimmedLeft, '-')) {
                $afterDash = substr($trimmedLeft, 1);
                $leadingAfterDash = substr($afterDash, 0, \strlen($afterDash) - \strlen(ltrim($afterDash, " \t")));
                $valuePart = substr($afterDash, \strlen($leadingAfterDash));

                if ($valuePart !== '' && $leadingAfterDash !== '') {
                    $prefix = substr($line, 0, \strlen($line) - \strlen($trimmedLeft))
                        . '-'
                        . $leadingAfterDash;
                    $lines[$idx] = $prefix . self::rewriteScalarTphpSuffix($valuePart);
                }
            }
        }

        return implode($nl, $lines);
    }

    private static function rewriteScalarTphpSuffix(string $valuePart): string
    {
        if ($valuePart === '') {
            return $valuePart;
        }

        $first = $valuePart[0];
        if ($first === '\'' || $first === '"') {
            $closeQuote = self::findClosingQuote($valuePart, 0, $first);
            if ($closeQuote === null) {
                return $valuePart;
            }
            $inner = substr($valuePart, 1, $closeQuote - 1);
            if (! str_ends_with(strtolower($inner), '.tphp')) {
                return $valuePart;
            }

            return $first . substr($inner, 0, -5) . '.php' . substr($valuePart, $closeQuote);
        }

        $commentStart = self::findUnquotedCommentStart($valuePart);
        $rawVal = $commentStart !== null ? substr($valuePart, 0, $commentStart) : $valuePart;
        $tail = $commentStart !== null ? substr($valuePart, $commentStart) : '';

        $trimmedRight = rtrim($rawVal, " \t");
        $trailingWs = substr($rawVal, \strlen($trimmedRight));

        if (! str_ends_with(strtolower($trimmedRight), '.tphp')) {
            return $valuePart;
        }

        return substr($trimmedRight, 0, -5) . '.php' . $trailingWs . $tail;
    }

    private static function rewriteInlineListTphpSuffixes(string $valuePart): string
    {
        $openPos = strpos($valuePart, '[');
        if ($openPos === false) {
            return $valuePart;
        }

        $closePos = self::findMatchingBracket($valuePart, $openPos);
        if ($closePos === null) {
            return $valuePart;
        }

        $inner = substr($valuePart, $openPos + 1, $closePos - $openPos - 1);
        $items = self::splitTopLevelCommas($inner);
        $rewritten = [];

        foreach ($items as $item) {
            $leadLen = \strlen($item) - \strlen(ltrim($item, " \t"));
            $lead = substr($item, 0, $leadLen);
            $rest = substr($item, $leadLen);
            $rewritten[] = $lead . self::rewriteScalarTphpSuffix($rest);
        }

        return substr($valuePart, 0, $openPos + 1)
            . implode(',', $rewritten)
            . substr($valuePart, $closePos);
    }

    private static function indentWidth(string $line): int
    {
        $len = \strlen($line);
        $width = 0;

        for ($i = 0; $i < $len; $i++) {
            if ($line[$i] === ' ') {
                $width += 1;
            } elseif ($line[$i] === "\t") {
                $width += 4;
            } else {
                break;
            }
        }

        return $width;
    }

    private static function isQuotedPrefix(string $text, int $beforePos): bool
    {
        $first = $text[0] ?? '';

        return $beforePos > 0 && ($first === '\'' || $first === '"');
    }

    private static function findClosingQuote(string $text, int $openIdx, string $quote): ?int
    {
        $len = \strlen($text);

        for ($i = $openIdx + 1; $i < $len; $i++) {
            $ch = $text[$i];
            if ($quote === '"' && $ch === '\\' && $i + 1 < $len) {
                $i++;

                continue;
            }
            if ($quote === '\'' && $ch === '\'' && $i + 1 < $len && $text[$i + 1] === '\'') {
                $i++;

                continue;
            }
            if ($ch === $quote) {
                return $i;
            }
        }

        return null;
    }

    private static function findUnquotedCommentStart(string $text): ?int
    {
        $len = \strlen($text);
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inQuote !== null) {
                if ($inQuote === '"' && $ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($inQuote === '\'' && $ch === '\'' && $i + 1 < $len && $text[$i + 1] === '\'') {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }

            if ($ch === '#' && ($i === 0 || $text[$i - 1] === ' ' || $text[$i - 1] === "\t")) {
                return $i;
            }
        }

        return null;
    }

    private static function findMatchingBracket(string $text, int $openIdx): ?int
    {
        $len = \strlen($text);
        $depth = 0;
        $inQuote = null;

        for ($i = $openIdx; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inQuote !== null) {
                if ($inQuote === '"' && $ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($inQuote === '\'' && $ch === '\'' && $i + 1 < $len && $text[$i + 1] === '\'') {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === '[') {
                $depth++;
            } elseif ($ch === ']') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevelCommas(string $inner): array
    {
        $len = \strlen($inner);
        /** @var list<string> $parts */
        $parts = [];
        $start = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $inner[$i];
            if ($inQuote !== null) {
                if ($inQuote === '"' && $ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($inQuote === '\'' && $ch === '\'' && $i + 1 < $len && $inner[$i + 1] === '\'') {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === ',') {
                $parts[] = substr($inner, $start, $i - $start);
                $start = $i + 1;
            }
        }

        $parts[] = substr($inner, $start);

        return $parts;
    }

    /**
     * @param list<string> $extraArgs
     *
     * @return list<string>
     */
    public function configuredPaths(string $projectRoot, array $extraArgs = []): array
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $configFile = self::resolveActiveConfigFile($root, $extraArgs);
        if ($configFile === null) {
            return [];
        }

        /** @var array<string, true> $visited */
        $visited = [];

        return self::extractNeonConfiguredPaths($configFile, $root, $visited, 0);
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

            if (str_starts_with($arg, '--configuration=')) {
                $candidate = trim(substr($arg, 16));
            } elseif (str_starts_with($arg, '-c=')) {
                $candidate = trim(substr($arg, 3));
            } elseif (($arg === '--configuration' || $arg === '-c') && isset($extraArgs[$i + 1])) {
                $candidate = trim($extraArgs[$i + 1]);
                $i++;
            }

            if ($candidate !== null && $candidate !== '') {
                $norm = str_replace('\\', '/', $candidate);
                $full = PathUtil::isAbsolute($norm) ? $norm : ($root . '/' . ltrim($norm, '/'));

                return is_file($full) ? $full : null;
            }
        }

        foreach (['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'] as $name) {
            $candidate = $root . '/' . $name;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $visited
     *
     * @return list<string>
     */
    private static function extractNeonConfiguredPaths(
        string $configFile,
        string $projectRoot,
        array &$visited,
        int $depth,
    ): array {
        if ($depth > 5) {
            return [];
        }

        $real = realpath($configFile);
        $normFile = rtrim(str_replace('\\', '/', $real !== false ? $real : $configFile), '/');
        if (isset($visited[$normFile])) {
            return [];
        }
        $visited[$normFile] = true;

        $content = @file_get_contents($normFile);
        if (! \is_string($content) || $content === '') {
            return [];
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $content));
        $configDir = \dirname($normFile);

        /** @var list<string> $includes */
        $includes = [];
        /** @var list<string> $localPaths */
        $localPaths = [];
        $overridePaths = false;

        $section = null;
        $sectionIndent = 0;
        $inIncludesList = false;
        $includesListIndent = 0;
        $inPathsList = false;
        $pathsListIndent = 0;

        foreach ($lines as $line) {
            $trimmedLeft = ltrim($line, " \t");
            if ($trimmedLeft === '' || str_starts_with($trimmedLeft, '#')) {
                continue;
            }

            $indent = self::indentWidth($line);

            if ($inIncludesList && $indent <= $includesListIndent) {
                $inIncludesList = false;
            }
            if ($inPathsList && $indent <= $pathsListIndent) {
                $inPathsList = false;
            }
            if ($section !== null && $indent <= $sectionIndent) {
                $section = null;
            }

            $colonPos = strpos($trimmedLeft, ':');
            if ($colonPos !== false && ! str_starts_with($trimmedLeft, '-') && ! self::isQuotedPrefix($trimmedLeft, $colonPos)) {
                $rawKey = rtrim(substr($trimmedLeft, 0, $colonPos), " \t");
                $lowerKey = strtolower($rawKey);
                $afterColon = substr($trimmedLeft, $colonPos + 1);
                $commentStart = self::findUnquotedCommentStart($afterColon);
                $valRaw = trim($commentStart !== null ? substr($afterColon, 0, $commentStart) : $afterColon, " \t");

                if ($indent === 0) {
                    if ($lowerKey === 'includes' || $lowerKey === 'includes!') {
                        if ($valRaw === '') {
                            $inIncludesList = true;
                            $includesListIndent = 0;
                        } elseif (str_starts_with($valRaw, '[') && str_contains($valRaw, ']')) {
                            foreach (self::extractInlineListScalars($valRaw) as $inc) {
                                $includes[] = $inc;
                            }
                        }
                    } elseif ($lowerKey === 'parameters' || $lowerKey === 'parameters!') {
                        $section = 'parameters';
                        $sectionIndent = 0;
                    }

                    continue;
                }

                if ($section === 'parameters' && ($lowerKey === 'paths' || $lowerKey === 'paths!')) {
                    if ($lowerKey === 'paths!') {
                        $overridePaths = true;
                        $localPaths = [];
                    }

                    if ($valRaw === '') {
                        $inPathsList = true;
                        $pathsListIndent = $indent;
                    } elseif (str_starts_with($valRaw, '[') && str_contains($valRaw, ']')) {
                        foreach (self::extractInlineListScalars($valRaw) as $p) {
                            $localPaths[] = $p;
                        }
                    }
                }

                continue;
            }

            if (str_starts_with($trimmedLeft, '-')) {
                $afterDash = substr($trimmedLeft, 1);
                $leading = substr($afterDash, 0, \strlen($afterDash) - \strlen(ltrim($afterDash, " \t")));
                if ($leading === '') {
                    continue;
                }
                $scalar = self::unquoteNeonScalar(substr($afterDash, \strlen($leading)));
                if ($scalar === '') {
                    continue;
                }

                if ($inIncludesList) {
                    $includes[] = $scalar;
                } elseif ($inPathsList) {
                    $localPaths[] = $scalar;
                }
            }
        }

        /** @var list<string> $merged */
        $merged = [];
        if (! $overridePaths) {
            foreach ($includes as $inc) {
                $normInc = str_replace('\\', '/', $inc);
                if (str_starts_with(strtolower($normInc), 'vendor/') || str_contains(strtolower($normInc), '/vendor/')) {
                    continue;
                }
                $incFull = PathUtil::isAbsolute($normInc) ? $normInc : ($configDir . '/' . ltrim($normInc, '/'));
                if (! is_file($incFull)) {
                    continue;
                }

                foreach (self::extractNeonConfiguredPaths($incFull, $projectRoot, $visited, $depth + 1) as $p) {
                    if (! \in_array($p, $merged, true)) {
                        $merged[] = $p;
                    }
                }
            }
        }

        foreach ($localPaths as $p) {
            $normP = str_replace('\\', '/', $p);
            if (! \in_array($normP, $merged, true)) {
                $merged[] = $normP;
            }
        }

        return $merged;
    }

    private static function extractNeonTmpDir(string $content): ?string
    {
        if (stripos($content, 'tmpdir') === false) {
            return null;
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $content));
        $inParameters = false;
        $sectionIndent = 0;

        foreach ($lines as $line) {
            $trimmedLeft = ltrim($line, " \t");
            if ($trimmedLeft === '' || str_starts_with($trimmedLeft, '#')) {
                continue;
            }

            $indent = self::indentWidth($line);
            if ($inParameters && $indent <= $sectionIndent) {
                $inParameters = false;
            }

            $colonPos = strpos($trimmedLeft, ':');
            if ($colonPos === false || str_starts_with($trimmedLeft, '-') || self::isQuotedPrefix($trimmedLeft, $colonPos)) {
                continue;
            }

            $lowerKey = strtolower(rtrim(substr($trimmedLeft, 0, $colonPos), " \t"));
            if ($indent === 0) {
                if ($lowerKey === 'parameters' || $lowerKey === 'parameters!') {
                    $inParameters = true;
                    $sectionIndent = 0;
                }

                continue;
            }

            if ($inParameters && $lowerKey === 'tmpdir') {
                $scalar = self::unquoteNeonScalar(substr($trimmedLeft, $colonPos + 1));

                return $scalar !== '' ? $scalar : null;
            }
        }

        return null;
    }

    private static function extractNeonSymfonyContainerXmlPath(string $content): ?string
    {
        if (stripos($content, 'containerxmlpath') === false) {
            return null;
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $content));
        $inParameters = false;
        $parametersIndent = 0;
        $inSymfony = false;
        $symfonyIndent = 0;

        foreach ($lines as $line) {
            $trimmedLeft = ltrim($line, " \t");
            if ($trimmedLeft === '' || str_starts_with($trimmedLeft, '#')) {
                continue;
            }

            $indent = self::indentWidth($line);
            if ($inSymfony && $indent <= $symfonyIndent) {
                $inSymfony = false;
            }
            if ($inParameters && $indent <= $parametersIndent) {
                $inParameters = false;
                $inSymfony = false;
            }

            $colonPos = strpos($trimmedLeft, ':');
            if ($colonPos === false || str_starts_with($trimmedLeft, '-') || self::isQuotedPrefix($trimmedLeft, $colonPos)) {
                continue;
            }

            $lowerKey = strtolower(rtrim(substr($trimmedLeft, 0, $colonPos), " \t"));
            if ($indent === 0) {
                if ($lowerKey === 'parameters' || $lowerKey === 'parameters!') {
                    $inParameters = true;
                    $parametersIndent = 0;
                }

                continue;
            }

            if ($inParameters && ! $inSymfony && ($lowerKey === 'symfony' || $lowerKey === 'symfony!')) {
                $inSymfony = true;
                $symfonyIndent = $indent;

                continue;
            }

            if ($inSymfony && $lowerKey === 'containerxmlpath') {
                $scalar = self::unquoteNeonScalar(substr($trimmedLeft, $colonPos + 1));

                return $scalar !== '' ? $scalar : null;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function extractInlineListScalars(string $value): array
    {
        $openPos = strpos($value, '[');
        if ($openPos === false) {
            return [];
        }
        $closePos = self::findMatchingBracket($value, $openPos);
        if ($closePos === null) {
            return [];
        }

        $inner = substr($value, $openPos + 1, $closePos - $openPos - 1);
        /** @var list<string> $items */
        $items = [];

        foreach (self::splitTopLevelCommas($inner) as $rawItem) {
            $scalar = self::unquoteNeonScalar($rawItem);
            if ($scalar !== '') {
                $items[] = $scalar;
            }
        }

        return $items;
    }

    private static function unquoteNeonScalar(string $raw): string
    {
        $commentStart = self::findUnquotedCommentStart($raw);
        $cleaned = trim($commentStart !== null ? substr($raw, 0, $commentStart) : $raw, " \t");
        if ($cleaned === '') {
            return '';
        }

        $first = $cleaned[0];
        if ($first === '\'' || $first === '"') {
            $close = self::findClosingQuote($cleaned, 0, $first);
            if ($close === \strlen($cleaned) - 1) {
                $inner = substr($cleaned, 1, -1);

                return $first === '\''
                    ? str_replace("''", "'", $inner)
                    : str_replace(['\\"', '\\\\'], ['"', '\\'], $inner);
            }
        }

        return $cleaned;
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
