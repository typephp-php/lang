<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Util\PathUtil;
use TypePHP\Lang\Internal\Util\Utf16;

/**
 * Resolves non-PHP Go to Definition targets in `.tphp` files (100% regex-free):
 * - Twig template string literals (`'blog/show.html.twig'`, `'@Admin/index.html.twig'`)
 *   using Symfony `config/packages/twig.{yaml,yml,php}`, `config/bundles.php`, and standard template dirs.
 * - Laravel Blade view string literals (`view('blog.show')`, `View::make(...)`, `Route::view(...)`,
 *   `new Content(view: ...)`, `->markdown(...)`, `#[Layout(...)]`, explicit `.blade.php`) using `config/view.php` & `resources/views/`.
 * - Relative/project file paths in PHPDoc `@see` and `{@see ...}` tags (with optional `:line` / `#Lline`).
 *
 * @phpstan-type DefinitionMatch array{
 *     targetPath: string,
 *     targetLine: int,
 *     originStartOffset: int,
 *     originEndOffset: int
 * }
 * @phpstan-type TwigConfig array{
 *     mtimeKey: string,
 *     defaultPaths: list<string>,
 *     namespaces: array<string, list<string>>,
 *     bundles: array<string, string>
 * }
 * @phpstan-type BladeConfig array{
 *     mtimeKey: string,
 *     paths: list<string>
 * }
 *
 * @internal
 */
final class DefinitionEnricher
{
    private const array DEFAULT_TEMPLATE_DIRS = [
        'templates',
        'resources/views',
        'views',
        'app/Resources/views',
    ];

    private const array BLADE_EXTENSIONS = [
        '.blade.php',
        '.php',
        '.html',
    ];

    /**
     * @var array<string, TwigConfig>
     */
    private static array $twigConfigCache = [];

    /**
     * @var array<string, BladeConfig>
     */
    private static array $bladeConfigCache = [];

    public static function reset(): void
    {
        self::$twigConfigCache = [];
        self::$bladeConfigCache = [];
    }

    /**
     * Resolves a Twig template or `@see` file path at the given 0-based LSP `(line, utf16Column)`
     * position, or returns `null` if the cursor does not point at a resolvable file target.
     *
     * @return DefinitionMatch|null
     */
    public static function resolve(
        string $source,
        int $line,
        int $utf16Column,
        string $filePath = '',
        ?string $projectRoot = null,
    ): ?array {
        if ($source === '') {
            return null;
        }

        $cursorOffset = Utf16::positionToOffset($source, $line, $utf16Column);

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        $found = self::findTokenAtOffset($tokens, $cursorOffset);
        if ($found === null) {
            return null;
        }

        $targetToken = $found['token'];
        $targetIndex = $found['index'];

        $normProjectRoot = ($projectRoot !== null && trim($projectRoot) !== '')
            ? PathUtil::canonicalize($projectRoot)
            : null;

        if ($targetToken->id === \T_CONSTANT_ENCAPSED_STRING) {
            return self::resolveFromStringToken($tokens, $targetIndex, $filePath, $normProjectRoot);
        }

        if ($targetToken->id === \T_DOC_COMMENT) {
            return self::resolveFromDocComment($source, $targetToken, $cursorOffset, $filePath, $normProjectRoot);
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return array{token: PhpToken, index: int}|null
     */
    private static function findTokenAtOffset(array $tokens, int $offset): ?array
    {
        $low = 0;
        $high = \count($tokens) - 1;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $tok = $tokens[$mid];
            $start = $tok->pos;
            $end = $start + \strlen($tok->text);

            if ($offset < $start) {
                $high = $mid - 1;
            } elseif ($offset > $end) {
                $low = $mid + 1;
            } else {
                if ($offset === $end && $mid + 1 < \count($tokens)) {
                    $next = $tokens[$mid + 1];
                    if ($next->id === \T_CONSTANT_ENCAPSED_STRING || $next->id === \T_DOC_COMMENT) {
                        return ['token' => $next, 'index' => $mid + 1];
                    }
                }

                return ['token' => $tok, 'index' => $mid];
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return DefinitionMatch|null
     */
    private static function resolveFromStringToken(
        array $tokens,
        int $tokenIndex,
        string $filePath,
        ?string $projectRoot,
    ): ?array {
        $tok = $tokens[$tokenIndex];
        $decoded = self::decodeConstantString($tok->text);
        if ($decoded === null || $decoded === '' || str_contains($decoded, "\n") || str_contains($decoded, "\r")) {
            return null;
        }

        $lower = strtolower($decoded);
        $resolvedPath = null;

        if (str_ends_with($lower, '.twig')) {
            $resolvedPath = self::resolveTwigTemplatePath($decoded, $filePath, $projectRoot);
        } elseif (str_ends_with($lower, '.blade.php')) {
            $resolvedPath = self::resolveExplicitBladePath($decoded, $filePath, $projectRoot);
        } elseif ($projectRoot !== null && self::isBladeViewArgumentContext($tokens, $tokenIndex)) {
            $resolvedPath = self::resolveBladeViewName($decoded, $projectRoot);
        }

        if ($resolvedPath === null) {
            return null;
        }

        return [
            'targetPath' => $resolvedPath,
            'targetLine' => 0,
            'originStartOffset' => $tok->pos + 1,
            'originEndOffset' => $tok->pos + \strlen($tok->text) - 1,
        ];
    }

    /**
     * @return DefinitionMatch|null
     */
    private static function resolveFromDocComment(
        string $source,
        PhpToken $docToken,
        int $cursorOffset,
        string $filePath,
        ?string $projectRoot,
    ): ?array {
        if (stripos($docToken->text, '@see') === false) {
            return null;
        }

        $docStart = $docToken->pos;
        $docEnd = $docStart + \strlen($docToken->text);

        $lineStart = $cursorOffset;
        while ($lineStart > $docStart && $source[$lineStart - 1] !== "\n") {
            $lineStart--;
        }

        $lineEnd = $cursorOffset;
        while ($lineEnd < $docEnd && $source[$lineEnd] !== "\n" && $source[$lineEnd] !== "\r") {
            $lineEnd++;
        }

        $lineText = substr($source, $lineStart, $lineEnd - $lineStart);
        $relCursor = $cursorOffset - $lineStart;

        $candidate = self::extractInlineSeeAtCursor($lineText, $relCursor)
            ?? self::extractBlockSeeAtCursor($lineText, $relCursor);

        if ($candidate === null) {
            return null;
        }

        $resolved = self::resolveSeeFileTarget($candidate['raw'], $filePath, $projectRoot);
        if ($resolved === null) {
            return null;
        }

        return [
            'targetPath' => $resolved['path'],
            'targetLine' => $resolved['line'],
            'originStartOffset' => $lineStart + $candidate['relStart'],
            'originEndOffset' => $lineStart + $candidate['relEnd'],
        ];
    }

    /**
     * Extracts the target token from an inline `{@see path [desc]}` tag containing `$relCursor`.
     *
     * @return array{raw: string, relStart: int, relEnd: int}|null
     */
    private static function extractInlineSeeAtCursor(string $lineText, int $relCursor): ?array
    {
        $len = \strlen($lineText);
        $searchFrom = 0;

        while (($openPos = stripos($lineText, '{@see', $searchFrom)) !== false) {
            $afterTag = $openPos + 5;
            $searchFrom = $afterTag;

            if ($afterTag >= $len || ($lineText[$afterTag] !== ' ' && $lineText[$afterTag] !== "\t")) {
                continue;
            }

            $closePos = strpos($lineText, '}', $afterTag);
            if ($closePos === false) {
                continue;
            }

            $pStart = $afterTag;
            while ($pStart < $closePos && ($lineText[$pStart] === ' ' || $lineText[$pStart] === "\t")) {
                $pStart++;
            }

            $pEnd = $pStart;
            while ($pEnd < $closePos && $lineText[$pEnd] !== ' ' && $lineText[$pEnd] !== "\t") {
                $pEnd++;
            }

            if ($pEnd > $pStart && $relCursor >= $pStart && $relCursor <= $pEnd) {
                return [
                    'raw' => substr($lineText, $pStart, $pEnd - $pStart),
                    'relStart' => $pStart,
                    'relEnd' => $pEnd,
                ];
            }
        }

        return null;
    }

    /**
     * Extracts the target token from a block `* @see path [desc]` or single-line `/** @see path *\/` tag.
     *
     * @return array{raw: string, relStart: int, relEnd: int}|null
     */
    private static function extractBlockSeeAtCursor(string $lineText, int $relCursor): ?array
    {
        $len = \strlen($lineText);
        $i = 0;

        while ($i < $len && ($lineText[$i] === ' ' || $lineText[$i] === "\t")) {
            $i++;
        }

        if ($i + 2 < $len && substr($lineText, $i, 3) === '/**') {
            $i += 3;
        } elseif ($i < $len && $lineText[$i] === '*') {
            $i++;
        }

        while ($i < $len && ($lineText[$i] === ' ' || $lineText[$i] === "\t")) {
            $i++;
        }

        if ($i + 4 >= $len || strtolower(substr($lineText, $i, 4)) !== '@see') {
            return null;
        }

        $afterTag = $i + 4;
        if ($lineText[$afterTag] !== ' ' && $lineText[$afterTag] !== "\t") {
            return null;
        }

        $limit = $len;
        $closeDoc = strpos($lineText, '*/', $afterTag);
        if ($closeDoc !== false) {
            $limit = $closeDoc;
        }

        $pStart = $afterTag;
        while ($pStart < $limit && ($lineText[$pStart] === ' ' || $lineText[$pStart] === "\t")) {
            $pStart++;
        }

        $pEnd = $pStart;
        while ($pEnd < $limit && $lineText[$pEnd] !== ' ' && $lineText[$pEnd] !== "\t") {
            $pEnd++;
        }

        if ($pEnd <= $pStart || $relCursor < $pStart || $relCursor > $pEnd) {
            return null;
        }

        return [
            'raw' => substr($lineText, $pStart, $pEnd - $pStart),
            'relStart' => $pStart,
            'relEnd' => $pEnd,
        ];
    }

    /**
     * Resolves a `@see` target token (optionally with `:line` or `#Lline`) relative to the
     * current `.tphp` file’s directory first, then `$projectRoot`, then Twig template roots.
     *
     * @return array{path: string, line: int}|null
     */
    private static function resolveSeeFileTarget(
        string $rawTarget,
        string $filePath,
        ?string $projectRoot,
    ): ?array {
        $trimmed = trim($rawTarget);
        if (
            $trimmed === ''
            || str_contains($trimmed, '://')
            || str_starts_with(strtolower($trimmed), 'mailto:')
            || str_starts_with($trimmed, '$')
        ) {
            return null;
        }

        $direct = self::resolveLocalOrProjectFile($trimmed, $filePath, $projectRoot);
        if ($direct !== null) {
            return ['path' => $direct, 'line' => 0];
        }

        $stripped = self::splitTrailingLineAnchor($trimmed);
        if ($stripped !== null) {
            $anchored = self::resolveLocalOrProjectFile($stripped['path'], $filePath, $projectRoot);
            if ($anchored !== null) {
                return ['path' => $anchored, 'line' => $stripped['line']];
            }

            if (str_ends_with(strtolower($stripped['path']), '.twig')) {
                $twig = self::resolveTwigTemplatePath($stripped['path'], $filePath, $projectRoot);
                if ($twig !== null) {
                    return ['path' => $twig, 'line' => $stripped['line']];
                }
            }
        }

        if (str_ends_with(strtolower($trimmed), '.twig')) {
            $twig = self::resolveTwigTemplatePath($trimmed, $filePath, $projectRoot);
            if ($twig !== null) {
                return ['path' => $twig, 'line' => 0];
            }
        }

        return null;
    }

    private static function resolveLocalOrProjectFile(
        string $rawPath,
        string $filePath,
        ?string $projectRoot,
    ): ?string {
        $norm = str_replace('\\', '/', $rawPath);
        if ($norm === '') {
            return null;
        }

        if (str_starts_with($norm, '/') && $projectRoot !== null) {
            $projCandidate = $projectRoot . '/' . ltrim($norm, '/');
            if (is_file($projCandidate)) {
                return PathUtil::canonicalize($projCandidate);
            }
        }

        if (PathUtil::isAbsolute($norm)) {
            return is_file($norm) ? PathUtil::canonicalize($norm) : null;
        }

        if ($filePath !== '') {
            $fileDir = \dirname(PathUtil::canonicalize($filePath));
            $relCandidate = $fileDir . '/' . $norm;
            if (is_file($relCandidate)) {
                return PathUtil::canonicalize($relCandidate);
            }
        }

        if ($projectRoot !== null) {
            $rootCandidate = $projectRoot . '/' . ltrim($norm, '/');
            if (is_file($rootCandidate)) {
                return PathUtil::canonicalize($rootCandidate);
            }
        }

        return null;
    }

    /**
     * Splits trailing `:line` or `#Lline` (1-based) into `['path' => ..., 'line' => 0-based]`.
     *
     * @return array{path: string, line: int}|null
     */
    private static function splitTrailingLineAnchor(string $raw): ?array
    {
        $hashPos = strrpos($raw, '#');
        if ($hashPos !== false && $hashPos > 0) {
            $frag = substr($raw, $hashPos + 1);
            if (\strlen($frag) >= 2 && ($frag[0] === 'L' || $frag[0] === 'l')) {
                $digits = substr($frag, 1);
                if (ctype_digit($digits) && (int) $digits > 0) {
                    return [
                        'path' => substr($raw, 0, $hashPos),
                        'line' => (int) $digits - 1,
                    ];
                }
            }
        }

        $colonPos = strrpos($raw, ':');
        if ($colonPos !== false && $colonPos > 1) {
            $digits = substr($raw, $colonPos + 1);
            if ($digits !== '' && ctype_digit($digits) && (int) $digits > 0) {
                return [
                    'path' => substr($raw, 0, $colonPos),
                    'line' => (int) $digits - 1,
                ];
            }
        }

        return null;
    }

    private static function resolveTwigTemplatePath(
        string $templateName,
        string $filePath,
        ?string $projectRoot,
    ): ?string {
        $normName = str_replace('\\', '/', trim($templateName));
        if ($normName === '') {
            return null;
        }

        $config = $projectRoot !== null ? self::loadTwigConfig($projectRoot) : null;

        if (str_starts_with($normName, '@')) {
            $rest = substr($normName, 1);
            if (str_starts_with($rest, '!')) {
                $rest = substr($rest, 1);
            }

            $slashPos = strpos($rest, '/');
            if ($slashPos === false || $slashPos === 0) {
                return null;
            }

            $namespace = substr($rest, 0, $slashPos);
            $lowerNs = strtolower($namespace);
            $relTemplate = ltrim(substr($rest, $slashPos + 1), '/');
            if ($relTemplate === '' || $config === null) {
                return null;
            }

            foreach ($config['namespaces'][$lowerNs] ?? [] as $dir) {
                $candidate = $dir . '/' . $relTemplate;
                if (is_file($candidate)) {
                    return PathUtil::canonicalize($candidate);
                }
            }

            if ($lowerNs === '__main__' || $lowerNs === 'app') {
                foreach ($config['defaultPaths'] as $dir) {
                    $candidate = $dir . '/' . $relTemplate;
                    if (is_file($candidate)) {
                        return PathUtil::canonicalize($candidate);
                    }
                }
            }

            foreach ($config['defaultPaths'] as $dir) {
                foreach ([$namespace . 'Bundle', $namespace] as $bundleDirName) {
                    $overrideCandidate = $dir . '/bundles/' . $bundleDirName . '/' . $relTemplate;
                    if (is_file($overrideCandidate)) {
                        return PathUtil::canonicalize($overrideCandidate);
                    }
                }
            }

            if ($projectRoot !== null && isset($config['bundles'][$lowerNs])) {
                $bundleFile = ComposerProjectIndex::locateClassFile($config['bundles'][$lowerNs], $projectRoot);
                if ($bundleFile !== null) {
                    $bundleDir = \dirname(PathUtil::canonicalize($bundleFile));
                    $parentDir = \dirname($bundleDir);
                    foreach (
                        [
                            $bundleDir . '/Resources/views/' . $relTemplate,
                            $bundleDir . '/templates/' . $relTemplate,
                            $parentDir . '/templates/' . $relTemplate,
                            $parentDir . '/Resources/views/' . $relTemplate,
                        ] as $bundleCandidate
                    ) {
                        if (is_file($bundleCandidate)) {
                            return PathUtil::canonicalize($bundleCandidate);
                        }
                    }
                }
            }

            return null;
        }

        $rel = ltrim($normName, '/');
        if ($rel === '') {
            return null;
        }

        if ($config !== null) {
            foreach ($config['defaultPaths'] as $dir) {
                $candidate = $dir . '/' . $rel;
                if (is_file($candidate)) {
                    return PathUtil::canonicalize($candidate);
                }
            }
        }

        if ($projectRoot !== null) {
            $directProject = $projectRoot . '/' . $rel;
            if (is_file($directProject)) {
                return PathUtil::canonicalize($directProject);
            }
        }

        if ($filePath !== '') {
            $localDir = \dirname(PathUtil::canonicalize($filePath));
            $adjacent = $localDir . '/' . $rel;
            if (is_file($adjacent)) {
                return PathUtil::canonicalize($adjacent);
            }
        }

        return null;
    }

    /**
     * Checks whether the string literal at `$tokenIndex` occupies a known Laravel Blade view
     * argument slot (preventing false positives on `route()`, `config()`, `__()`, etc.).
     *
     * @param list<PhpToken> $tokens
     */
    private static function isBladeViewArgumentContext(array $tokens, int $tokenIndex): bool
    {
        $call = self::findEnclosingCallArg($tokens, $tokenIndex);
        if ($call === null) {
            return false;
        }

        $openParenIdx = $call['openParenIdx'];
        $argIndex = $call['argIndex'];
        $namedArg = $call['namedArg'];
        $insideArray = $call['insideArray'];

        $calleeIdx = self::prevSignificantTokenIndex($tokens, $openParenIdx - 1);
        if ($calleeIdx === null) {
            return false;
        }

        $calleeTok = $tokens[$calleeIdx];
        if (! TokenStream::isNameToken($calleeTok) && ! TokenStream::isIdentifierLike($calleeTok)) {
            return false;
        }

        $calleeShortLower = strtolower(TphpSyntax::shortName($calleeTok->text));
        $beforeIdx = self::prevSignificantTokenIndex($tokens, $calleeIdx - 1);
        $beforeTok = $beforeIdx !== null ? $tokens[$beforeIdx] : null;

        if ($beforeTok !== null && $beforeTok->id === \T_DOUBLE_COLON) {
            $classIdx = self::prevSignificantTokenIndex($tokens, $beforeIdx - 1);
            if ($classIdx === null || ! TokenStream::isNameToken($tokens[$classIdx])) {
                return false;
            }
            $classShortLower = strtolower(TphpSyntax::shortName($tokens[$classIdx]->text));

            if ($classShortLower === 'view') {
                if ($calleeShortLower === 'make' || $calleeShortLower === 'exists') {
                    return ! $insideArray && ($namedArg === 'view' || ($namedArg === null && $argIndex === 0));
                }
                if ($calleeShortLower === 'first') {
                    return $insideArray && ($namedArg === 'views' || ($namedArg === null && $argIndex === 0));
                }

                return false;
            }

            if ($classShortLower === 'route' && $calleeShortLower === 'view') {
                return ! $insideArray && ($namedArg === 'view' || ($namedArg === null && $argIndex === 1));
            }

            if ($classShortLower === 'response' && $calleeShortLower === 'view') {
                return ! $insideArray && ($namedArg === 'view' || ($namedArg === null && $argIndex === 0));
            }

            return false;
        }

        if ($beforeTok !== null && ($beforeTok->id === \T_OBJECT_OPERATOR || $beforeTok->id === \T_NULLSAFE_OBJECT_OPERATOR)) {
            if ($insideArray) {
                return false;
            }

            return match ($calleeShortLower) {
                'view' => $namedArg === 'view' || ($namedArg === null && $argIndex === 0),
                'markdown' => $namedArg === 'view' || $namedArg === 'markdown' || ($namedArg === null && $argIndex === 0),
                'text' => $namedArg === 'text' || $namedArg === 'view' || ($namedArg === null && $argIndex === 0),
                'layout' => $namedArg === 'view' || $namedArg === 'layout' || ($namedArg === null && $argIndex === 0),
                'extends' => $namedArg === 'view' || $namedArg === 'extends' || ($namedArg === null && $argIndex === 0),
                default => false,
            };
        }

        if ($beforeTok !== null && $beforeTok->id === \T_NEW) {
            if ($insideArray || $calleeShortLower !== 'content') {
                return false;
            }

            if ($namedArg !== null) {
                return \in_array($namedArg, ['view', 'html', 'text', 'markdown'], true);
            }

            return $argIndex >= 0 && $argIndex <= 3;
        }

        if ($calleeShortLower === 'layout' && ! $insideArray && self::isInsideAttributeGroup($tokens, $calleeIdx)) {
            return $namedArg === 'name' || $namedArg === 'view' || ($namedArg === null && $argIndex === 0);
        }

        if ($calleeShortLower === 'view' && ! $insideArray) {
            return $namedArg === 'view' || ($namedArg === null && $argIndex === 0);
        }

        return false;
    }

    /**
     * Finds the enclosing `(` call argument position and optional named argument label for `$tokenIndex`,
     * allowing one surrounding array literal (`[...]`) for `View::first(['a', 'b'])`.
     *
     * @param list<PhpToken> $tokens
     *
     * @return array{openParenIdx: int, argIndex: int, namedArg: ?string, insideArray: bool}|null
     */
    private static function findEnclosingCallArg(array $tokens, int $tokenIndex): ?array
    {
        $scanFrom = $tokenIndex - 1;
        $namedArg = null;

        $prevIdx = self::prevSignificantTokenIndex($tokens, $scanFrom);
        if ($prevIdx !== null && $tokens[$prevIdx]->text === ':') {
            $labelIdx = self::prevSignificantTokenIndex($tokens, $prevIdx - 1);
            if ($labelIdx !== null && TokenStream::isIdentifierLike($tokens[$labelIdx])) {
                $namedArg = strtolower($tokens[$labelIdx]->text);
                $scanFrom = $labelIdx - 1;
            }
        }

        $first = self::scanBackwardToUnmatchedOpener($tokens, $scanFrom);
        if ($first === null) {
            return null;
        }

        if ($first['openerText'] === '(') {
            return [
                'openParenIdx' => $first['openerIdx'],
                'argIndex' => $first['commaCount'],
                'namedArg' => $namedArg,
                'insideArray' => false,
            ];
        }

        if ($first['openerText'] !== '[' || $namedArg !== null) {
            return null;
        }

        $arrayScanFrom = $first['openerIdx'] - 1;
        $arrayNamedArg = null;
        $beforeBracketIdx = self::prevSignificantTokenIndex($tokens, $arrayScanFrom);
        if ($beforeBracketIdx !== null && $tokens[$beforeBracketIdx]->text === ':') {
            $labelIdx = self::prevSignificantTokenIndex($tokens, $beforeBracketIdx - 1);
            if ($labelIdx !== null && TokenStream::isIdentifierLike($tokens[$labelIdx])) {
                $arrayNamedArg = strtolower($tokens[$labelIdx]->text);
                $arrayScanFrom = $labelIdx - 1;
            }
        }

        $outer = self::scanBackwardToUnmatchedOpener($tokens, $arrayScanFrom);
        if ($outer === null || $outer['openerText'] !== '(') {
            return null;
        }

        return [
            'openParenIdx' => $outer['openerIdx'],
            'argIndex' => $outer['commaCount'],
            'namedArg' => $arrayNamedArg,
            'insideArray' => true,
        ];
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return array{openerIdx: int, openerText: '('|'[', commaCount: int}|null
     */
    private static function scanBackwardToUnmatchedOpener(array $tokens, int $fromIndex): ?array
    {
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $commaCount = 0;

        for ($i = $fromIndex; $i >= 0; $i--) {
            $tok = $tokens[$i];
            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            if ($tok->text === ')') {
                $paren++;
            } elseif ($tok->text === '(') {
                if ($paren === 0 && $bracket === 0 && $brace === 0) {
                    return ['openerIdx' => $i, 'openerText' => '(', 'commaCount' => $commaCount];
                }
                if ($paren > 0) {
                    $paren--;
                }
            } elseif ($tok->text === ']') {
                $bracket++;
            } elseif ($tok->text === '[' || $tok->id === \T_ATTRIBUTE) {
                if ($paren === 0 && $bracket === 0 && $brace === 0) {
                    return $tok->text === '['
                        ? ['openerIdx' => $i, 'openerText' => '[', 'commaCount' => $commaCount]
                        : null;
                }
                if ($bracket > 0) {
                    $bracket--;
                }
            } elseif (TokenStream::isCloseBrace($tok)) {
                $brace++;
            } elseif (TokenStream::isOpenBrace($tok)) {
                if ($brace === 0) {
                    return null;
                }
                $brace--;
            } elseif ($tok->text === ';' || $tok->id === \T_OPEN_TAG) {
                if ($paren === 0 && $bracket === 0 && $brace === 0) {
                    return null;
                }
            } elseif ($tok->text === ',' && $paren === 0 && $bracket === 0 && $brace === 0) {
                $commaCount++;
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function isInsideAttributeGroup(array $tokens, int $index): bool
    {
        $bracketDepth = 0;

        for ($i = $index - 1; $i >= 0; $i--) {
            $tok = $tokens[$i];
            if ($tok->text === ';') {
                return false;
            }
            if ($tok->text === ']') {
                $bracketDepth++;
            } elseif ($tok->id === \T_ATTRIBUTE) {
                if ($bracketDepth === 0) {
                    return true;
                }
                $bracketDepth--;
            } elseif ($tok->text === '[' && $bracketDepth > 0) {
                $bracketDepth--;
            }
        }

        return false;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function prevSignificantTokenIndex(array $tokens, int $fromIndex): ?int
    {
        for ($i = $fromIndex; $i >= 0; $i--) {
            if (! TokenStream::isTrivia($tokens[$i])) {
                return $i;
            }
        }

        return null;
    }

    private static function resolveExplicitBladePath(
        string $rawPath,
        string $filePath,
        ?string $projectRoot,
    ): ?string {
        $norm = str_replace('\\', '/', trim($rawPath));
        if ($norm === '') {
            return null;
        }

        if ($projectRoot !== null) {
            $rel = ltrim($norm, '/');
            foreach (self::loadBladeConfig($projectRoot)['paths'] as $dir) {
                $candidate = $dir . '/' . $rel;
                if (is_file($candidate)) {
                    return PathUtil::canonicalize($candidate);
                }
            }
        }

        return self::resolveLocalOrProjectFile($norm, $filePath, $projectRoot);
    }

    private static function resolveBladeViewName(string $viewName, string $projectRoot): ?string
    {
        $trimmed = trim($viewName);
        if ($trimmed === '' || str_contains($trimmed, ' ') || str_contains($trimmed, '://') || str_contains($trimmed, '..')) {
            return null;
        }

        $paths = self::loadBladeConfig($projectRoot)['paths'];
        $sepPos = strpos($trimmed, '::');

        if ($sepPos !== false) {
            $namespace = trim(substr($trimmed, 0, $sepPos));
            $subView = trim(substr($trimmed, $sepPos + 2));
            if ($namespace === '' || $subView === '') {
                return null;
            }

            $rel = ltrim(str_replace(['\\', '.'], '/', $subView), '/');
            if ($rel === '') {
                return null;
            }

            $nsCandidates = [$namespace];
            $lowerNs = strtolower($namespace);
            if ($lowerNs !== $namespace) {
                $nsCandidates[] = $lowerNs;
            }

            foreach ($paths as $dir) {
                foreach ($nsCandidates as $nsDir) {
                    foreach (self::BLADE_EXTENSIONS as $ext) {
                        $candidate = $dir . '/vendor/' . $nsDir . '/' . $rel . $ext;
                        if (is_file($candidate)) {
                            return PathUtil::canonicalize($candidate);
                        }
                    }
                }
            }

            return null;
        }

        $rel = ltrim(str_replace(['\\', '.'], '/', $trimmed), '/');
        if ($rel === '') {
            return null;
        }

        foreach ($paths as $dir) {
            foreach (self::BLADE_EXTENSIONS as $ext) {
                $candidate = $dir . '/' . $rel . $ext;
                if (is_file($candidate)) {
                    return PathUtil::canonicalize($candidate);
                }
            }
        }

        return null;
    }

    /**
     * @return BladeConfig
     */
    private static function loadBladeConfig(string $projectRoot): array
    {
        $viewConfigFile = $projectRoot . '/config/view.php';
        clearstatcache(true, $viewConfigFile);
        $mtimeKey = is_file($viewConfigFile) ? (string) (@filemtime($viewConfigFile) ?: 0) : '-1';

        if (isset(self::$bladeConfigCache[$projectRoot]) && self::$bladeConfigCache[$projectRoot]['mtimeKey'] === $mtimeKey) {
            return self::$bladeConfigCache[$projectRoot];
        }

        /** @var list<string> $paths */
        $paths = [];

        if (is_file($viewConfigFile)) {
            $raw = @file_get_contents($viewConfigFile);
            if (\is_string($raw) && $raw !== '') {
                self::parseLaravelViewConfigPhp($raw, \dirname($viewConfigFile), $projectRoot, $paths);
            }
        }

        $defaultViews = $projectRoot . '/resources/views';
        if (! \in_array($defaultViews, $paths, true)) {
            $paths[] = $defaultViews;
        }

        return self::$bladeConfigCache[$projectRoot] = [
            'mtimeKey' => $mtimeKey,
            'paths' => $paths,
        ];
    }

    /**
     * Statically extracts `'paths' => [...]` entries from Laravel `config/view.php` without executing PHP.
     *
     * @param list<string> $paths
     */
    private static function parseLaravelViewConfigPhp(
        string $source,
        string $configDir,
        string $projectRoot,
        array &$paths,
    ): void {
        $stream = TokenStream::fromSource($source);

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_CONSTANT_ENCAPSED_STRING && self::decodeConstantString($tok->text) === 'paths') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentId() !== \T_DOUBLE_ARROW) {
                    continue;
                }
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() !== '[') {
                    continue;
                }
                $stream->advance();

                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    if ($stream->currentText() === ']') {
                        $stream->advance();

                        break;
                    }

                    $resolved = self::parseLaravelPathExpr($stream, $configDir, $projectRoot);
                    if ($resolved !== null && ! \in_array($resolved, $paths, true)) {
                        $paths[] = $resolved;
                    }

                    $stream->skipTrivia();
                    if ($stream->currentText() === ',') {
                        $stream->advance();

                        continue;
                    }
                    if ($stream->currentText() !== ']') {
                        $stream->advance();
                    }
                }

                return;
            }

            $stream->advance();
        }
    }

    /**
     * Parses Laravel helper calls (`resource_path(...)`, `base_path(...)`, `app_path(...)`)
     * or static `__DIR__` / string path expressions inside `config/view.php`.
     */
    private static function parseLaravelPathExpr(TokenStream $stream, string $configDir, string $projectRoot): ?string
    {
        $tok = $stream->current();
        if ($tok === null) {
            return null;
        }

        if ($tok->id === \T_STRING || $tok->id === \T_NAME_FULLY_QUALIFIED) {
            $helperBase = match (strtolower(ltrim($tok->text, '\\'))) {
                'resource_path' => $projectRoot . '/resources',
                'base_path' => $projectRoot,
                'app_path' => $projectRoot . '/app',
                default => null,
            };

            if ($helperBase !== null) {
                $cp = $stream->checkpoint();
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '(') {
                    $stream->advance();
                    $stream->skipTrivia();
                    $sub = '';
                    if ($stream->currentText() !== ')') {
                        $argTok = $stream->current();
                        if ($argTok === null || $argTok->id !== \T_CONSTANT_ENCAPSED_STRING) {
                            $stream->rollback($cp);

                            return null;
                        }
                        $decoded = self::decodeConstantString($argTok->text);
                        if ($decoded === null) {
                            $stream->rollback($cp);

                            return null;
                        }
                        $sub = ltrim(str_replace('\\', '/', $decoded), '/');
                        $stream->advance();
                        $stream->skipTrivia();
                    }
                    if ($stream->currentText() === ')') {
                        $stream->advance();

                        return PathUtil::canonicalize($sub !== '' ? ($helperBase . '/' . $sub) : $helperBase);
                    }
                }
                $stream->rollback($cp);
            }
        }

        $raw = self::parsePhpPathExpr($stream, $configDir, $projectRoot);

        return $raw !== null ? PathUtil::canonicalize(PathUtil::resolveProjectPath($raw, $projectRoot)) : null;
    }

    /**
     * @return TwigConfig
     */
    private static function loadTwigConfig(string $projectRoot): array
    {
        $yamlFile = $projectRoot . '/config/packages/twig.yaml';
        $ymlFile = $projectRoot . '/config/packages/twig.yml';
        $phpFile = $projectRoot . '/config/packages/twig.php';
        $bundlesFile = $projectRoot . '/config/bundles.php';

        $mtimeParts = [];
        foreach ([$yamlFile, $ymlFile, $phpFile, $bundlesFile] as $f) {
            clearstatcache(true, $f);
            $mtimeParts[] = is_file($f) ? (string) (@filemtime($f) ?: 0) : '-1';
        }
        $mtimeKey = implode(':', $mtimeParts);

        if (isset(self::$twigConfigCache[$projectRoot]) && self::$twigConfigCache[$projectRoot]['mtimeKey'] === $mtimeKey) {
            return self::$twigConfigCache[$projectRoot];
        }

        /** @var list<string> $defaultPaths */
        $defaultPaths = [];
        /** @var array<string, list<string>> $namespaces */
        $namespaces = [];

        if (is_file($yamlFile)) {
            $raw = @file_get_contents($yamlFile);
            if (\is_string($raw) && $raw !== '') {
                self::parseTwigYaml($raw, $projectRoot, $defaultPaths, $namespaces);
            }
        } elseif (is_file($ymlFile)) {
            $raw = @file_get_contents($ymlFile);
            if (\is_string($raw) && $raw !== '') {
                self::parseTwigYaml($raw, $projectRoot, $defaultPaths, $namespaces);
            }
        }

        if (is_file($phpFile)) {
            $raw = @file_get_contents($phpFile);
            if (\is_string($raw) && $raw !== '') {
                self::parseTwigPhp($raw, \dirname($phpFile), $projectRoot, $defaultPaths, $namespaces);
            }
        }

        foreach (self::DEFAULT_TEMPLATE_DIRS as $relDir) {
            $absDir = $projectRoot . '/' . $relDir;
            if (! \in_array($absDir, $defaultPaths, true)) {
                $defaultPaths[] = $absDir;
            }
        }

        $bundles = [];
        if (is_file($bundlesFile)) {
            $raw = @file_get_contents($bundlesFile);
            if (\is_string($raw) && $raw !== '') {
                $bundles = self::parseSymfonyBundlesPhp($raw);
            }
        }

        return self::$twigConfigCache[$projectRoot] = [
            'mtimeKey' => $mtimeKey,
            'defaultPaths' => $defaultPaths,
            'namespaces' => $namespaces,
            'bundles' => $bundles,
        ];
    }

    /**
     * Parses `twig.default_path` and `twig.paths` from Symfony YAML without regex or `ext-yaml`.
     *
     * @param list<string> $defaultPaths
     * @param array<string, list<string>> $namespaces
     */
    private static function parseTwigYaml(
        string $content,
        string $projectRoot,
        array &$defaultPaths,
        array &$namespaces,
    ): void {
        $lines = explode("\n", str_replace("\r\n", "\n", $content));
        $inTwig = false;
        $twigIndent = 0;
        $inPaths = false;
        $pathsIndent = 0;

        foreach ($lines as $line) {
            $stripped = self::stripYamlComment($line);
            $trimmedLeft = ltrim($stripped, " \t");
            $trimmed = rtrim($trimmedLeft, " \t");
            if ($trimmed === '') {
                continue;
            }

            $indent = self::indentWidth($line);

            if ($inPaths && $indent <= $pathsIndent) {
                $inPaths = false;
            }
            if ($inTwig && $indent <= $twigIndent) {
                $inTwig = false;
                $inPaths = false;
            }

            if (! $inTwig) {
                if ($indent === 0) {
                    $colonPos = self::findUnquotedColon($trimmed);
                    if ($colonPos !== null && strtolower(trim(substr($trimmed, 0, $colonPos))) === 'twig') {
                        $inTwig = true;
                        $twigIndent = 0;
                    }
                }

                continue;
            }

            if ($inPaths) {
                if (str_starts_with($trimmed, '-')) {
                    $afterDash = ltrim(substr($trimmed, 1), " \t");
                    $resolved = self::resolveSymfonyPathScalar(self::unquoteYamlScalar($afterDash), $projectRoot);
                    if ($resolved !== null && ! \in_array($resolved, $defaultPaths, true)) {
                        $defaultPaths[] = $resolved;
                    }

                    continue;
                }

                $colonPos = self::findUnquotedColon($trimmed);
                if ($colonPos !== null) {
                    $rawPath = self::unquoteYamlScalar(trim(substr($trimmed, 0, $colonPos)));
                    $rawNs = trim(substr($trimmed, $colonPos + 1));
                    $resolved = self::resolveSymfonyPathScalar($rawPath, $projectRoot);
                    if ($resolved === null) {
                        continue;
                    }

                    $lowerNsVal = strtolower($rawNs);
                    if ($rawNs === '' || $rawNs === '~' || $lowerNsVal === 'null') {
                        if (! \in_array($resolved, $defaultPaths, true)) {
                            $defaultPaths[] = $resolved;
                        }
                    } else {
                        $nsName = strtolower(ltrim(self::unquoteYamlScalar($rawNs), '@'));
                        if ($nsName === '') {
                            if (! \in_array($resolved, $defaultPaths, true)) {
                                $defaultPaths[] = $resolved;
                            }
                        } else {
                            $existing = $namespaces[$nsName] ?? [];
                            if (! \in_array($resolved, $existing, true)) {
                                $existing[] = $resolved;
                                $namespaces[$nsName] = $existing;
                            }
                        }
                    }
                }

                continue;
            }

            $colonPos = self::findUnquotedColon($trimmed);
            if ($colonPos === null) {
                continue;
            }

            $key = strtolower(trim(substr($trimmed, 0, $colonPos)));
            $val = trim(substr($trimmed, $colonPos + 1));

            if ($key === 'default_path' && $val !== '' && $val !== '~' && strtolower($val) !== 'null') {
                $resolved = self::resolveSymfonyPathScalar(self::unquoteYamlScalar($val), $projectRoot);
                if ($resolved !== null && ! \in_array($resolved, $defaultPaths, true)) {
                    array_unshift($defaultPaths, $resolved);
                }

                continue;
            }

            if ($key === 'paths') {
                if ($val === '') {
                    $inPaths = true;
                    $pathsIndent = $indent;
                } elseif (str_starts_with($val, '[') && str_ends_with($val, ']')) {
                    foreach (self::splitTopLevelCommas(substr($val, 1, -1)) as $item) {
                        $resolved = self::resolveSymfonyPathScalar(self::unquoteYamlScalar(trim($item)), $projectRoot);
                        if ($resolved !== null && ! \in_array($resolved, $defaultPaths, true)) {
                            $defaultPaths[] = $resolved;
                        }
                    }
                }
            }
        }
    }

    /**
     * Statically parses `config/packages/twig.php` via `\PhpToken` without executing user code.
     *
     * @param list<string> $defaultPaths
     * @param array<string, list<string>> $namespaces
     */
    private static function parseTwigPhp(
        string $source,
        string $configDir,
        string $projectRoot,
        array &$defaultPaths,
        array &$namespaces,
    ): void {
        $stream = TokenStream::fromSource($source);

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_OBJECT_OPERATOR) {
                $stream->advance();
                $stream->skipTrivia();
                $methodTok = $stream->current();
                if ($methodTok === null || ! TokenStream::isIdentifierLike($methodTok)) {
                    continue;
                }
                $mLower = strtolower($methodTok->text);
                if ($mLower === 'defaultpath' || $mLower === 'path') {
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(') {
                        $stream->advance();
                        $stream->skipTrivia();
                        $rawPath = self::parsePhpPathExpr($stream, $configDir, $projectRoot);
                        $resolved = $rawPath !== null ? self::resolveSymfonyPathScalar($rawPath, $projectRoot) : null;

                        if ($mLower === 'defaultpath') {
                            if ($resolved !== null && ! \in_array($resolved, $defaultPaths, true)) {
                                array_unshift($defaultPaths, $resolved);
                            }
                        } elseif ($resolved !== null) {
                            $stream->skipTrivia();
                            $ns = null;
                            if ($stream->currentText() === ',') {
                                $stream->advance();
                                $stream->skipTrivia();
                                $nsTok = $stream->current();
                                if ($nsTok !== null && $nsTok->id === \T_CONSTANT_ENCAPSED_STRING) {
                                    $ns = self::decodeConstantString($nsTok->text);
                                    $stream->advance();
                                }
                            }

                            self::registerTwigPath($resolved, $ns, $defaultPaths, $namespaces);
                        }
                    }

                    continue;
                }

                continue;
            }

            if ($tok->id === \T_CONSTANT_ENCAPSED_STRING) {
                $key = self::decodeConstantString($tok->text);
                if ($key === 'default_path' || $key === 'paths') {
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentId() !== \T_DOUBLE_ARROW) {
                        continue;
                    }
                    $stream->advance();
                    $stream->skipTrivia();

                    if ($key === 'default_path') {
                        $rawPath = self::parsePhpPathExpr($stream, $configDir, $projectRoot);
                        $resolved = $rawPath !== null ? self::resolveSymfonyPathScalar($rawPath, $projectRoot) : null;
                        if ($resolved !== null && ! \in_array($resolved, $defaultPaths, true)) {
                            array_unshift($defaultPaths, $resolved);
                        }

                        continue;
                    }

                    if ($stream->currentText() === '[') {
                        $stream->advance();
                        while (! $stream->eof()) {
                            $stream->skipTrivia();
                            if ($stream->currentText() === ']') {
                                $stream->advance();

                                break;
                            }
                            $entryPath = self::parsePhpPathExpr($stream, $configDir, $projectRoot);
                            $stream->skipTrivia();
                            $ns = null;
                            if ($stream->currentId() === \T_DOUBLE_ARROW) {
                                $stream->advance();
                                $stream->skipTrivia();
                                $nsTok = $stream->current();
                                if ($nsTok !== null && $nsTok->id === \T_CONSTANT_ENCAPSED_STRING) {
                                    $ns = self::decodeConstantString($nsTok->text);
                                    $stream->advance();
                                } elseif ($nsTok !== null) {
                                    $stream->advance();
                                }
                                $stream->skipTrivia();
                            }

                            if ($entryPath !== null) {
                                $resolved = self::resolveSymfonyPathScalar($entryPath, $projectRoot);
                                if ($resolved !== null) {
                                    self::registerTwigPath($resolved, $ns, $defaultPaths, $namespaces);
                                }
                            }

                            if ($stream->currentText() === ',') {
                                $stream->advance();

                                continue;
                            }

                            if ($stream->currentText() !== ']') {
                                $stream->advance();
                            }
                        }

                        continue;
                    }
                }
            }

            $stream->advance();
        }
    }

    /**
     * Parses a static PHP string or `__DIR__ . '/...'` / `dirname(__DIR__, N) . '/...'` expression.
     */
    private static function parsePhpPathExpr(TokenStream $stream, string $configDir, string $projectRoot): ?string
    {
        $tok = $stream->current();
        if ($tok === null) {
            return null;
        }

        $buf = '';
        $matched = false;

        if ($tok->id === \T_DIR) {
            $buf = $configDir;
            $matched = true;
            $stream->advance();
        } elseif ($tok->id === \T_CONSTANT_ENCAPSED_STRING) {
            $decoded = self::decodeConstantString($tok->text);
            if ($decoded === null) {
                return null;
            }
            $buf = $decoded;
            $matched = true;
            $stream->advance();
        } elseif (
            ($tok->id === \T_STRING && strtolower($tok->text) === 'dirname')
            || ($tok->id === \T_NAME_FULLY_QUALIFIED && strtolower($tok->text) === '\dirname')
        ) {
            $cp = $stream->checkpoint();
            $stream->advance();
            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_DIR) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $levels = 1;
                    if ($stream->currentText() === ',') {
                        $stream->advance();
                        $stream->skipTrivia();
                        $numTok = $stream->current();
                        if ($numTok !== null && $numTok->id === \T_LNUMBER && ctype_digit($numTok->text)) {
                            $levels = max(1, (int) $numTok->text);
                            $stream->advance();
                            $stream->skipTrivia();
                        }
                    }
                    if ($stream->currentText() === ')') {
                        $stream->advance();
                        $buf = \dirname($configDir, $levels);
                        $matched = true;
                    }
                }
            }
            if (! $matched) {
                $stream->rollback($cp);

                return null;
            }
        } else {
            return null;
        }

        while (true) {
            $cp = $stream->checkpoint();
            $stream->skipTrivia();
            if ($stream->currentText() !== '.') {
                $stream->rollback($cp);

                break;
            }
            $stream->advance();
            $stream->skipTrivia();
            $seg = $stream->current();
            if ($seg === null || $seg->id !== \T_CONSTANT_ENCAPSED_STRING) {
                return null;
            }
            $decoded = self::decodeConstantString($seg->text);
            if ($decoded === null) {
                return null;
            }
            $buf .= $decoded;
            $stream->advance();
        }

        return str_replace('%kernel.project_dir%', $projectRoot, $buf);
    }

    /**
     * Statically extracts `bundleNamespaceLower => FQCN` from Symfony `config/bundles.php`.
     *
     * @return array<string, string>
     */
    private static function parseSymfonyBundlesPhp(string $source): array
    {
        $stream = TokenStream::fromSource($source);
        /** @var array<string, string> $classImports */
        $classImports = [];
        /** @var array<string, string> $bundles */
        $bundles = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_USE) {
                TphpSyntax::consumeFileUseImports($stream, $classImports);

                continue;
            }

            if (
                TokenStream::isNameToken($tok)
                && $stream->peekSignificant(1)?->id === \T_DOUBLE_COLON
                && $stream->peekSignificant(2)?->id === \T_CLASS
            ) {
                $fqcn = HierarchySymbolScanner::resolveName($tok->text, '', $classImports);
                $short = TphpSyntax::shortName($fqcn);
                if ($short !== '') {
                    $lowerShort = strtolower($short);
                    $bundles[$lowerShort] = $fqcn;
                    if (str_ends_with($lowerShort, 'bundle') && \strlen($short) > 6) {
                        $bundles[substr($lowerShort, 0, -6)] = $fqcn;
                    }
                }
                $stream->advance();
                $stream->skipTrivia();
                $stream->advance();
                $stream->skipTrivia();
                $stream->advance();

                continue;
            }

            $stream->advance();
        }

        return $bundles;
    }

    /**
     * @param list<string> $defaultPaths
     * @param array<string, list<string>> $namespaces
     */
    private static function registerTwigPath(
        string $resolved,
        ?string $namespace,
        array &$defaultPaths,
        array &$namespaces,
    ): void {
        $cleanNs = $namespace !== null ? strtolower(ltrim(trim($namespace), '@')) : '';
        if ($cleanNs === '') {
            if (! \in_array($resolved, $defaultPaths, true)) {
                $defaultPaths[] = $resolved;
            }

            return;
        }

        $existing = $namespaces[$cleanNs] ?? [];
        if (! \in_array($resolved, $existing, true)) {
            $existing[] = $resolved;
            $namespaces[$cleanNs] = $existing;
        }
    }

    private static function resolveSymfonyPathScalar(string $raw, string $projectRoot): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $expanded = str_replace('%kernel.project_dir%', $projectRoot, $trimmed);
        if (str_contains($expanded, '%')) {
            return null;
        }

        return PathUtil::canonicalize(PathUtil::resolveProjectPath($expanded, $projectRoot));
    }

    private static function decodeConstantString(string $raw): ?string
    {
        $len = \strlen($raw);
        if ($len < 2) {
            return null;
        }

        $quote = $raw[0];
        if (($quote !== '\'' && $quote !== '"') || $raw[$len - 1] !== $quote) {
            return null;
        }

        $inner = substr($raw, 1, -1);
        $innerLen = \strlen($inner);
        $out = '';

        for ($i = 0; $i < $innerLen; $i++) {
            $ch = $inner[$i];
            if ($ch === '\\' && $i + 1 < $innerLen) {
                $next = $inner[$i + 1];
                if ($quote === '\'' && ($next === '\\' || $next === '\'')) {
                    $out .= $next;
                    $i++;

                    continue;
                }
                if ($quote === '"' && ($next === '\\' || $next === '"' || $next === '$')) {
                    $out .= $next;
                    $i++;

                    continue;
                }
            }
            $out .= $ch;
        }

        return $out;
    }

    private static function stripYamlComment(string $line): string
    {
        $len = \strlen($line);
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $line[$i];
            if ($inQuote !== null) {
                if ($inQuote === '"' && $ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($inQuote === '\'' && $ch === '\'' && $i + 1 < $len && $line[$i + 1] === '\'') {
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

            if ($ch === '#' && ($i === 0 || $line[$i - 1] === ' ' || $line[$i - 1] === "\t")) {
                return substr($line, 0, $i);
            }
        }

        return $line;
    }

    private static function findUnquotedColon(string $text): ?int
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

            if ($ch === ':' && ($i + 1 === $len || $text[$i + 1] === ' ' || $text[$i + 1] === "\t")) {
                return $i;
            }
        }

        return null;
    }

    private static function unquoteYamlScalar(string $raw): string
    {
        $trimmed = trim($raw);
        $len = \strlen($trimmed);
        if ($len < 2) {
            return $trimmed;
        }

        $first = $trimmed[0];
        if ($first === '\'' && $trimmed[$len - 1] === '\'') {
            return str_replace("''", "'", substr($trimmed, 1, -1));
        }

        if ($first === '"' && $trimmed[$len - 1] === '"') {
            return str_replace(['\\"', '\\\\'], ['"', '\\'], substr($trimmed, 1, -1));
        }

        return $trimmed;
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
}
