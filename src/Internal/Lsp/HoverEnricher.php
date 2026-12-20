<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use Composer\Autoload\ClassLoader;
use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use TypePHP\Lang\Internal\Autoload\ClassMapScanner;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

/**
 * Enriches upstream `phpantom_lsp` hover popups with `.tphp`-style generic signatures
 * (`class Box<T>`, `function map<R>(...)`, rich `@param`/`@return`/`@var` types) and
 * cleanly formatted docblocks (including `{@inheritDoc}` resolution across traits/interfaces)
 * for classes, methods, constructors, functions, properties, and constants (100% regex-free).
 *
 * @phpstan-type ParsedDocblock array{
 *     prose: string,
 *     hasInheritDoc: bool,
 *     docParents: list<string>,
 *     templates: list<string>,
 *     extends: array<string, string>,
 *     implements: array<string, string>,
 *     params: array<string, array{type: string, description: string}>,
 *     paramOuts: array<string, array{type: string, description: string}>,
 *     return: array{type: string, description: string}|null,
 *     var: array{type: string, description: string}|null,
 *     selfOut: ?string,
 *     throws: list<string>,
 *     deprecated: list<string>,
 *     see: list<string>,
 *     properties: array<string, array{type: string, description: string}>
 * }
 * @phpstan-type ParamDecl array{
 *     modifiers: string,
 *     isOut: bool,
 *     type: string,
 *     byRef: bool,
 *     variadic: bool,
 *     name: string,
 *     default: ?string
 * }
 * @phpstan-type MethodDecl array{
 *     docText: ?string,
 *     modifiers: string,
 *     byRef: bool,
 *     name: string,
 *     tphpTemplates: ?string,
 *     params: list<ParamDecl>,
 *     returnType: ?string,
 *     mutates: ?string
 * }
 * @phpstan-type PropertyDecl array{
 *     docText: ?string,
 *     modifiers: string,
 *     type: string,
 *     name: string,
 *     default: ?string
 * }
 * @phpstan-type ConstDecl array{
 *     docText: ?string,
 *     modifiers: string,
 *     type: string,
 *     name: string,
 *     value: ?string
 * }
 * @phpstan-type ClassDecl array{
 *     docText: ?string,
 *     namespace: string,
 *     modifiers: string,
 *     kind: 'class'|'interface'|'trait'|'enum',
 *     name: string,
 *     tphpTemplates: ?string,
 *     backedType: ?string,
 *     extends: list<array{raw: string, fqcn: string, generic: ?string}>,
 *     implements: list<array{raw: string, fqcn: string, generic: ?string}>,
 *     traits: list<string>,
 *     docParents: list<string>,
 *     methods: array<string, MethodDecl>,
 *     properties: array<string, PropertyDecl>,
 *     constants: array<string, ConstDecl>
 * }
 * @phpstan-type FunctionDecl array{
 *     docText: ?string,
 *     namespace: string,
 *     byRef: bool,
 *     name: string,
 *     tphpTemplates: ?string,
 *     params: list<ParamDecl>,
 *     returnType: ?string
 * }
 * @phpstan-type ComposerIndex array{
 *     mtimeKey: string,
 *     psr4: array<string, list<string>>,
 *     fallback: list<string>,
 *     classmap: list<string>,
 *     files: list<string>
 * }
 *
 * @internal
 */
final class HoverEnricher
{
    private const CLASSLIKE_KIND_MAP = [
        \T_CLASS => 'class',
        \T_INTERFACE => 'interface',
        \T_TRAIT => 'trait',
        \T_ENUM => 'enum',
    ];

    /**
     * @var array<string, ComposerIndex>
     */
    private static array $composerIndexCache = [];

    public static function reset(): void
    {
        self::$composerIndexCache = [];
    }

    /**
     * Enriches an LSP `Hover.contents` payload when it represents a resolvable userland/vendor
     * class, constructor, method, function, property, or constant. Returns `$contents` unchanged
     * for local variables, internal PHP symbols, or unrecognized formats.
     *
     * @param array<string, string> $openBuffers Normalized path => unsaved source text
     */
    public static function enrich(
        mixed $contents,
        string $currentSource = '',
        string $currentFilePath = '',
        ?string $projectRoot = null,
        array $openBuffers = [],
    ): mixed {
        $isMarkupArray = \is_array($contents)
            && ($contents['kind'] ?? null) === 'markdown'
            && \is_string($contents['value'] ?? null);

        if ($isMarkupArray) {
            /** @var string $markdown */
            $markdown = $contents['value'];
            $enriched = self::enrichMarkdown($markdown, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($enriched === null) {
                return $contents;
            }
            $contents['value'] = $enriched;

            return $contents;
        }

        if (\is_string($contents)) {
            return self::enrichMarkdown($contents, $currentSource, $currentFilePath, $projectRoot, $openBuffers) ?? $contents;
        }

        return $contents;
    }

    /**
     * @param array<string, string> $openBuffers
     */
    private static function enrichMarkdown(
        string $markdown,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?string {
        $parts = self::splitFirstPhpFence($markdown);
        if ($parts === null) {
            return null;
        }

        $target = self::parseUpstreamHoverCode($parts['code']);
        if ($target === null) {
            return null;
        }

        $normProjectRoot = ($projectRoot !== null && $projectRoot !== '')
            ? UriMapper::normalizePath($projectRoot)
            : null;

        /** @var array<string, string> $normBuffers */
        $normBuffers = [];
        foreach ($openBuffers as $path => $buf) {
            $normBuffers[UriMapper::normalizePath($path)] = $buf;
        }

        $rawBefore = self::stripInheritDoc($parts['before']);

        if ($target['kind'] === 'function') {
            $rendered = self::renderFunctionHover(
                $target['fqcn'],
                $currentSource,
                $currentFilePath,
                $normProjectRoot,
                $normBuffers,
                $rawBefore,
            );
        } else {
            $rendered = self::renderClassOrMemberHover(
                $target['kind'],
                $target['fqcn'],
                $target['member'],
                $currentSource,
                $currentFilePath,
                $normProjectRoot,
                $normBuffers,
                $rawBefore,
            );
        }

        if ($rendered === null) {
            return null;
        }

        return self::assembleHoverMarkdown(
            $rendered['signature'],
            $rendered['docs'],
            $rendered['filteredBefore'],
            $parts['after'],
        );
    }

    /**
     * @param array<string, string> $openBuffers
     *
     * @return array{signature: string, docs: string, filteredBefore: string}|null
     */
    private static function renderClassOrMemberHover(
        string $kind,
        string $fqcn,
        ?string $member,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
        string $rawBefore,
    ): ?array {
        $classDecl = self::resolveClassDecl($fqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
        if ($classDecl === null) {
            return null;
        }

        $classDoc = $classDecl['docText'] !== null ? self::parseDocblock($classDecl['docText']) : self::emptyDocblock();
        $classHeader = self::formatClassHeader($classDecl, $classDoc);
        $nsLine = $classDecl['namespace'] !== '' ? ("namespace {$classDecl['namespace']};\n") : '';

        if ($kind === 'classlike') {
            $sig = "<?php\n{$nsLine}{$classHeader}";
            $docs = self::formatDocblockMarkdown($classDoc, includeParamDescs: false, includeReturnDesc: false);

            return ['signature' => $sig, 'docs' => $docs, 'filteredBefore' => $rawBefore];
        }

        if ($kind === 'constructor') {
            $ctor = self::findMethodInHierarchy($classDecl, '__construct', $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            $ctorDoc = ($ctor !== null && $ctor['docText'] !== null) ? self::parseDocblock($ctor['docText']) : self::emptyDocblock();
            if ($ctor !== null && $ctorDoc['hasInheritDoc']) {
                $ctorDoc = self::mergeInheritedMethodDoc($classDecl, '__construct', $ctorDoc, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            }

            $memberLine = $ctor !== null
                ? ('    ' . self::formatMethodSignature($ctor, $ctorDoc, isConstructor: true) . ';')
                : '    public function __construct();';

            $sig = "<?php\n{$nsLine}{$classHeader} {\n{$memberLine}\n}";

            $filteredBefore = self::filterStaleUpstreamBefore($rawBefore, $ctorDoc);
            $upstreamDescText = self::extractUpstreamDescriptionLines($filteredBefore);

            $docParts = [];
            $classMarkdown = self::formatDocblockMarkdown($classDoc, includeParamDescs: false, includeReturnDesc: false);
            if ($classMarkdown !== '') {
                $docParts[] = $classMarkdown;
            }
            $ctorMarkdown = self::formatDocblockMarkdown($ctorDoc, includeParamDescs: true, includeReturnDesc: false, upstreamDescText: $upstreamDescText);
            if ($ctorMarkdown !== '' && $ctorMarkdown !== $classMarkdown) {
                $docParts[] = $ctorMarkdown;
            }

            return ['signature' => $sig, 'docs' => implode("\n\n", $docParts), 'filteredBefore' => $filteredBefore];
        }

        if ($kind === 'method' && $member !== null) {
            $method = self::findMethodInHierarchy($classDecl, $member, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($method === null) {
                return null;
            }

            $methodDoc = $method['docText'] !== null ? self::parseDocblock($method['docText']) : self::emptyDocblock();
            if ($methodDoc['hasInheritDoc'] || $methodDoc['prose'] === '') {
                $methodDoc = self::mergeInheritedMethodDoc($classDecl, $member, $methodDoc, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            }

            $filteredBefore = self::filterStaleUpstreamBefore($rawBefore, $methodDoc);
            $upstreamDescText = self::extractUpstreamDescriptionLines($filteredBefore);

            $memberLine = '    ' . self::formatMethodSignature($method, $methodDoc, isConstructor: false) . ';';
            $shortClassHeader = self::formatClassShortHeader($classDecl, $classDoc);
            $sig = "<?php\n{$nsLine}{$shortClassHeader} {\n{$memberLine}\n}";
            $docs = self::formatDocblockMarkdown($methodDoc, includeParamDescs: true, includeReturnDesc: true, upstreamDescText: $upstreamDescText);

            return ['signature' => $sig, 'docs' => $docs, 'filteredBefore' => $filteredBefore];
        }

        if ($kind === 'property' && $member !== null) {
            $prop = self::findPropertyInHierarchy($classDecl, $member, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($prop === null) {
                if (isset($classDoc['properties'][$member])) {
                    $docProp = $classDoc['properties'][$member];
                    $shortClassHeader = self::formatClassShortHeader($classDecl, $classDoc);
                    $typePrefix = $docProp['type'] !== '' ? ($docProp['type'] . ' ') : '';
                    $sig = "<?php\n{$nsLine}{$shortClassHeader} {\n    public {$typePrefix}\${$member};\n}";

                    return ['signature' => $sig, 'docs' => $docProp['description'], 'filteredBefore' => $rawBefore];
                }

                return null;
            }

            $propDoc = $prop['docText'] !== null ? self::parseDocblock($prop['docText']) : self::emptyDocblock();
            $memberLine = '    ' . self::formatPropertySignature($prop, $propDoc) . ';';
            $shortClassHeader = self::formatClassShortHeader($classDecl, $classDoc);
            $sig = "<?php\n{$nsLine}{$shortClassHeader} {\n{$memberLine}\n}";
            $docs = self::formatDocblockMarkdown($propDoc, includeParamDescs: false, includeReturnDesc: false);

            return ['signature' => $sig, 'docs' => $docs, 'filteredBefore' => $rawBefore];
        }

        if ($kind === 'constant' && $member !== null) {
            $const = self::findConstInHierarchy($classDecl, $member, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($const === null) {
                return null;
            }

            $constDoc = $const['docText'] !== null ? self::parseDocblock($const['docText']) : self::emptyDocblock();
            $memberLine = '    ' . self::formatConstSignature($const, $constDoc) . ';';
            $shortClassHeader = self::formatClassShortHeader($classDecl, $classDoc);
            $sig = "<?php\n{$nsLine}{$shortClassHeader} {\n{$memberLine}\n}";
            $docs = self::formatDocblockMarkdown($constDoc, includeParamDescs: false, includeReturnDesc: false);

            return ['signature' => $sig, 'docs' => $docs, 'filteredBefore' => $rawBefore];
        }

        return null;
    }

    /**
     * @param array<string, string> $openBuffers
     *
     * @return array{signature: string, docs: string, filteredBefore: string}|null
     */
    private static function renderFunctionHover(
        string $fqcn,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
        string $rawBefore,
    ): ?array {
        $fnDecl = self::resolveFunctionDecl($fqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
        if ($fnDecl === null) {
            return null;
        }

        $fnDoc = $fnDecl['docText'] !== null ? self::parseDocblock($fnDecl['docText']) : self::emptyDocblock();
        $filteredBefore = self::filterStaleUpstreamBefore($rawBefore, $fnDoc);
        $upstreamDescText = self::extractUpstreamDescriptionLines($filteredBefore);

        $nsLine = $fnDecl['namespace'] !== '' ? ("namespace {$fnDecl['namespace']};\n") : '';
        $fnLine = self::formatFunctionSignature($fnDecl, $fnDoc) . ';';
        $sig = "<?php\n{$nsLine}{$fnLine}";
        $docs = self::formatDocblockMarkdown($fnDoc, includeParamDescs: true, includeReturnDesc: true, upstreamDescText: $upstreamDescText);

        return ['signature' => $sig, 'docs' => $docs, 'filteredBefore' => $filteredBefore];
    }

    /**
     * Walks ancestor classes, interfaces, traits, and PHPDoc `@implements`/`@extends`/`@mixin`
     * targets to resolve `{@inheritDoc}` prose and missing parameter/return descriptions.
     *
     * @param ClassDecl $classDecl
     * @param ParsedDocblock $baseDoc
     * @param array<string, string> $openBuffers
     *
     * @return ParsedDocblock
     */
    private static function mergeInheritedMethodDoc(
        array $classDecl,
        string $methodName,
        array $baseDoc,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): array {
        $lower = strtolower($methodName);
        $queue = self::collectParentFqcns($classDecl);
        /** @var array<string, true> $visited */
        $visited = [strtolower(($classDecl['namespace'] !== '' ? ($classDecl['namespace'] . '\\') : '') . $classDecl['name']) => true];
        $idx = 0;

        while (isset($queue[$idx])) {
            $parentFqcn = $queue[$idx++];
            $parentLower = strtolower($parentFqcn);
            if ($parentFqcn === '' || isset($visited[$parentLower])) {
                continue;
            }
            $visited[$parentLower] = true;

            $parentDecl = self::resolveClassDecl($parentFqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($parentDecl === null) {
                continue;
            }

            if (isset($parentDecl['methods'][$lower]) && $parentDecl['methods'][$lower]['docText'] !== null) {
                $parentDoc = self::parseDocblock($parentDecl['methods'][$lower]['docText']);
                if ($baseDoc['prose'] === '' && $parentDoc['prose'] !== '') {
                    $baseDoc['prose'] = $parentDoc['prose'];
                }
                foreach ($parentDoc['params'] as $var => $info) {
                    if (! isset($baseDoc['params'][$var])) {
                        $baseDoc['params'][$var] = $info;
                    } elseif ($baseDoc['params'][$var]['description'] === '' && $info['description'] !== '') {
                        $baseDoc['params'][$var]['description'] = $info['description'];
                    }
                }
                if ($parentDoc['return'] !== null) {
                    if ($baseDoc['return'] === null) {
                        $baseDoc['return'] = $parentDoc['return'];
                    } elseif ($baseDoc['return']['description'] === '' && $parentDoc['return']['description'] !== '') {
                        $baseDoc['return']['description'] = $parentDoc['return']['description'];
                    }
                }
                if ($baseDoc['throws'] === [] && $parentDoc['throws'] !== []) {
                    $baseDoc['throws'] = $parentDoc['throws'];
                }
                if ($baseDoc['prose'] !== '' && ! $parentDoc['hasInheritDoc']) {
                    return $baseDoc;
                }
            }

            foreach (self::collectParentFqcns($parentDecl) as $nextParent) {
                $queue[] = $nextParent;
            }
        }

        return $baseDoc;
    }

    private static function assembleHoverMarkdown(
        string $signature,
        string $docs,
        string $beforeFence,
        string $afterFence,
    ): string {
        $sections = [];
        $sections[] = "```php\n" . $signature . "\n```";

        $trimmedDocs = trim($docs);
        $cleanedBefore = self::cleanUpstreamBefore($beforeFence, $trimmedDocs);
        $cleanedAfter = self::cleanUpstreamAfter($afterFence, $trimmedDocs);

        if ($trimmedDocs !== '') {
            $sections[] = $trimmedDocs;
        }

        if ($cleanedBefore !== '') {
            $sections[] = $cleanedBefore;
        }

        if ($cleanedAfter !== '') {
            if (($trimmedDocs !== '' || $cleanedBefore !== '') && ! str_starts_with($cleanedAfter, '---')) {
                $sections[] = "---\n" . $cleanedAfter;
            } else {
                $sections[] = $cleanedAfter;
            }
        }

        return implode("\n\n", $sections);
    }

    private static function cleanUpstreamBefore(string $beforeFence, string $docs): string
    {
        $stripped = self::stripInheritDoc($beforeFence);
        if ($stripped === '') {
            return '';
        }

        if (self::isBareParamHeader($stripped)) {
            return '';
        }

        $normDocs = $docs !== '' ? self::collapseWhitespace($docs) : '';
        $paragraphs = explode("\n\n", str_replace("\r\n", "\n", $stripped));
        /** @var list<string> $kept */
        $kept = [];

        foreach ($paragraphs as $para) {
            $cleanPara = trim(self::stripInheritDoc($para));
            if ($cleanPara === '') {
                continue;
            }

            if ($normDocs !== '') {
                $normPara = self::collapseWhitespace($cleanPara);
                if ($normPara !== '' && str_contains($normDocs, $normPara)) {
                    continue;
                }
            }

            $kept[] = $cleanPara;
        }

        return implode("\n\n", $kept);
    }

    private static function cleanUpstreamAfter(string $afterFence, string $docs): string
    {
        $stripped = self::stripInheritDoc($afterFence);
        if ($stripped === '') {
            return '';
        }

        if ($docs !== '') {
            $normDocs = self::collapseWhitespace($docs);
            $normAfter = self::collapseWhitespace($stripped);
            if ($normAfter !== '' && str_contains($normDocs, $normAfter)) {
                return '';
            }
        }

        return $stripped;
    }

    /**
     * Strips `**template** \`...\``, `**$var** \`...\``, and `**return** \`...\`` header lines
     * from upstream hover Markdown so per-tag deduplication only checks actual prose descriptions.
     */
    private static function extractUpstreamDescriptionLines(string $beforeFence): string
    {
        if ($beforeFence === '') {
            return '';
        }

        /** @var list<string> $lines */
        $lines = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $beforeFence)) as $line) {
            $t = trim($line);
            if ($t === '') {
                continue;
            }
            if (
                str_starts_with($t, '**$')
                || str_starts_with($t, '**template**')
                || str_starts_with($t, '**return**')
                || str_starts_with($t, '`$')
            ) {
                continue;
            }
            $lines[] = $t;
        }

        return self::collapseWhitespace(implode(' ', $lines));
    }

    /**
     * Removes stale parameter/return description lines cached by `phpantom_lsp` when the
     * live source docblock no longer contains them (while preserving live type headers and
     * matching inherited descriptions).
     *
     * @param ParsedDocblock $liveDoc
     */
    private static function filterStaleUpstreamBefore(string $beforeFence, array $liveDoc): string
    {
        if ($beforeFence === '') {
            return '';
        }

        $paragraphs = explode("\n\n", str_replace("\r\n", "\n", $beforeFence));
        /** @var list<string> $kept */
        $kept = [];

        foreach ($paragraphs as $para) {
            $lines = explode("\n", $para);
            $header = trim($lines[0]);

            if (\count($lines) <= 1) {
                if ($header !== '') {
                    $kept[] = $para;
                }

                continue;
            }

            $varName = self::extractUpstreamParamVarName($header);
            if ($varName !== null) {
                $liveDesc = $liveDoc['params'][$varName]['description']
                    ?? $liveDoc['paramOuts'][$varName]['description']
                    ?? '';
                $kept[] = self::keepMatchingDescriptionLines($lines, $liveDesc);

                continue;
            }

            if (str_starts_with($header, '**return**')) {
                $liveDesc = $liveDoc['return']['description'] ?? '';
                $kept[] = self::keepMatchingDescriptionLines($lines, $liveDesc);

                continue;
            }

            $kept[] = $para;
        }

        return implode("\n\n", $kept);
    }

    /**
     * @param list<string> $lines
     */
    private static function keepMatchingDescriptionLines(array $lines, string $liveDesc): string
    {
        $headerLine = $lines[0];
        $normLive = self::collapseWhitespace($liveDesc);
        if ($normLive === '') {
            return $headerLine;
        }

        $descLines = \array_slice($lines, 1);
        $normUpstream = self::collapseWhitespace(implode(' ', array_map('trim', $descLines)));
        if ($normUpstream === '') {
            return $headerLine;
        }

        if ($normUpstream === $normLive || str_contains($normLive, $normUpstream) || str_contains($normUpstream, $normLive)) {
            return implode("\n", $lines);
        }

        return $headerLine;
    }

    private static function extractUpstreamParamVarName(string $headerLine): ?string
    {
        $t = trim($headerLine);
        if (! str_starts_with($t, '**$') && ! str_starts_with($t, '`$')) {
            return null;
        }

        $start = strpos($t, '$');
        if ($start === false) {
            return null;
        }

        $len = \strlen($t);
        $end = $start + 1;
        while ($end < $len && (ctype_alnum($t[$end]) || $t[$end] === '_' || \ord($t[$end]) >= 128)) {
            $end++;
        }

        return $end > $start + 1 ? substr($t, $start, $end - $start) : null;
    }

    private static function isBareParamHeader(string $text): bool
    {
        $nonEmpty = 0;
        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            $t = trim($line);
            if ($t === '') {
                continue;
            }
            $nonEmpty++;
            if (! str_starts_with($t, '**$') && ! str_starts_with($t, '`$') && ! str_starts_with($t, '$')) {
                return false;
            }
        }

        return $nonEmpty > 0;
    }

    private static function stripInheritDoc(string $text): string
    {
        $result = $text;
        foreach (['{@inheritdoc}', '@inheritdoc'] as $needle) {
            $needleLen = \strlen($needle);
            while (($pos = stripos($result, $needle)) !== false) {
                $result = substr($result, 0, $pos) . substr($result, $pos + $needleLen);
            }
        }

        return trim($result);
    }

    /**
     * Splits Markdown around the first ```` ```php ... ``` ```` fenced block without regex.
     *
     * @return array{before: string, code: string, after: string}|null
     */
    private static function splitFirstPhpFence(string $markdown): ?array
    {
        $norm = str_replace("\r\n", "\n", $markdown);
        $openPos = strpos($norm, "```php\n");
        if ($openPos === false) {
            return null;
        }

        $codeStart = $openPos + 7;
        $closePos = strpos($norm, "\n```", $codeStart);
        if ($closePos === false) {
            if (str_ends_with($norm, '```')) {
                $closePos = \strlen($norm) - 3;
                $afterStart = \strlen($norm);
            } else {
                return null;
            }
        } else {
            $afterStart = $closePos + 4;
            if ($afterStart < \strlen($norm) && $norm[$afterStart] === "\n") {
                $afterStart++;
            }
        }

        return [
            'before' => substr($norm, 0, $openPos),
            'code' => substr($norm, $codeStart, $closePos - $codeStart),
            'after' => substr($norm, $afterStart),
        ];
    }

    /**
     * Parses the PHP snippet emitted by `phpantom_lsp` inside a hover popup to identify
     * the hovered symbol kind, FQCN, and member name.
     *
     * @return array{
     *     kind: 'classlike'|'constructor'|'method'|'property'|'constant'|'function',
     *     namespace: string,
     *     fqcn: string,
     *     member: ?string
     * }|null
     */
    public static function parseUpstreamHoverCode(string $phpCode): ?array
    {
        $trimmed = ltrim($phpCode);
        if ($trimmed === '') {
            return null;
        }

        $source = str_starts_with($trimmed, '<?') ? $trimmed : ("<?php\n" . $trimmed);
        $stream = TokenStream::fromSource($source);
        $namespace = '';

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_OPEN_TAG) {
                $stream->advance();

                continue;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;

                    continue;
                }
            }

            if (TphpSyntax::isModifierToken($tok)) {
                $stream->advance();

                continue;
            }

            if (isset(self::CLASSLIKE_KIND_MAP[$tok->id])) {
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    return null;
                }

                $fqcn = $namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text;
                $stream->advance();

                while (! $stream->eof()) {
                    $c = $stream->current();
                    if ($c === null || TokenStream::isOpenBrace($c)) {
                        break;
                    }
                    $stream->advance();
                }

                $openBrace = $stream->current();
                if ($openBrace === null || ! TokenStream::isOpenBrace($openBrace)) {
                    return [
                        'kind' => 'classlike',
                        'namespace' => $namespace,
                        'fqcn' => $fqcn,
                        'member' => null,
                    ];
                }

                $stream->advance();
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $m = $stream->current();
                    if ($m === null || TokenStream::isCloseBrace($m)) {
                        break;
                    }
                    if ($m->id === \T_ATTRIBUTE) {
                        $stream->skipAttributeGroups();

                        continue;
                    }
                    if ($m->id === \T_FUNCTION) {
                        $stream->advance();
                        $stream->skipTrivia();
                        if ($stream->currentText() === '&') {
                            $stream->advance();
                            $stream->skipTrivia();
                        }
                        $fnTok = $stream->current();
                        if ($fnTok !== null && TokenStream::isIdentifierLike($fnTok)) {
                            $isCtor = strtolower($fnTok->text) === '__construct';

                            return [
                                'kind' => $isCtor ? 'constructor' : 'method',
                                'namespace' => $namespace,
                                'fqcn' => $fqcn,
                                'member' => $fnTok->text,
                            ];
                        }

                        break;
                    }
                    if ($m->id === \T_CONST) {
                        $stream->advance();
                        $lastIdent = null;
                        while (! $stream->eof()) {
                            $stream->skipTrivia();
                            $ct = $stream->current();
                            if ($ct === null || $ct->text === '=' || $ct->text === ';') {
                                break;
                            }
                            if (TokenStream::isIdentifierLike($ct)) {
                                $lastIdent = $ct->text;
                            }
                            $stream->advance();
                        }
                        if ($lastIdent !== null) {
                            return [
                                'kind' => 'constant',
                                'namespace' => $namespace,
                                'fqcn' => $fqcn,
                                'member' => $lastIdent,
                            ];
                        }

                        break;
                    }
                    if ($m->id === \T_VARIABLE) {
                        return [
                            'kind' => 'property',
                            'namespace' => $namespace,
                            'fqcn' => $fqcn,
                            'member' => ltrim($m->text, '$'),
                        ];
                    }

                    $stream->advance();
                }

                return [
                    'kind' => 'classlike',
                    'namespace' => $namespace,
                    'fqcn' => $fqcn,
                    'member' => null,
                ];
            }

            if ($tok->id === \T_FUNCTION) {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                $fnTok = $stream->current();
                if ($fnTok !== null && TokenStream::isIdentifierLike($fnTok)) {
                    $fqcn = $namespace !== '' ? ($namespace . '\\' . $fnTok->text) : $fnTok->text;

                    return [
                        'kind' => 'function',
                        'namespace' => $namespace,
                        'fqcn' => $fqcn,
                        'member' => null,
                    ];
                }

                return null;
            }

            $stream->advance();
        }

        return null;
    }

    /**
     * @param ClassDecl $decl
     * @param ParsedDocblock $doc
     */
    private static function formatClassHeader(array $decl, array $doc): string
    {
        $out = self::formatClassShortHeader($decl, $doc);

        if ($decl['backedType'] !== null) {
            $out .= ': ' . $decl['backedType'];
        }

        if ($decl['extends'] !== []) {
            $parts = [];
            foreach ($decl['extends'] as $ext) {
                $parts[] = self::formatParentRef($ext['raw'], $ext['generic'], $doc['extends']);
            }
            $out .= ' extends ' . implode(', ', $parts);
        }

        if ($decl['implements'] !== []) {
            $parts = [];
            foreach ($decl['implements'] as $imp) {
                $parts[] = self::formatParentRef($imp['raw'], $imp['generic'], $doc['implements']);
            }
            $out .= ' implements ' . implode(', ', $parts);
        }

        return $out;
    }

    /**
     * @param ClassDecl $decl
     * @param ParsedDocblock $doc
     */
    private static function formatClassShortHeader(array $decl, array $doc): string
    {
        $prefix = $decl['modifiers'] !== '' ? ($decl['modifiers'] . ' ') : '';
        $tpl = self::resolveTemplateAngleSuffix($decl['tphpTemplates'], $doc['templates']);

        return $prefix . $decl['kind'] . ' ' . $decl['name'] . $tpl;
    }

    /**
     * @param array<string, string> $docParents
     */
    private static function formatParentRef(string $raw, ?string $tphpGeneric, array $docParents): string
    {
        if ($tphpGeneric !== null) {
            return $raw . $tphpGeneric;
        }

        $shortLower = strtolower(TphpSyntax::shortName($raw));
        if (isset($docParents[$shortLower])) {
            return $docParents[$shortLower];
        }

        $rawLower = strtolower(ltrim($raw, '\\'));
        if (isset($docParents[$rawLower])) {
            return $docParents[$rawLower];
        }

        return $raw;
    }

    /**
     * @param MethodDecl $decl
     * @param ParsedDocblock $doc
     */
    private static function formatMethodSignature(array $decl, array $doc, bool $isConstructor): string
    {
        $prefix = $decl['modifiers'] !== '' ? ($decl['modifiers'] . ' ') : '';
        $ref = $decl['byRef'] ? '&' : '';
        $tpl = self::resolveTemplateAngleSuffix($decl['tphpTemplates'], $doc['templates']);
        $params = self::formatParamsList($decl['params'], $doc);

        $sig = $prefix . 'function ' . $ref . $decl['name'] . $tpl . '(' . $params . ')';

        if (! $isConstructor) {
            $retType = self::chooseRichType($decl['returnType'] ?? '', $doc['return']['type'] ?? null);
            if ($retType !== '') {
                $sig .= ': ' . $retType;
            }
        }

        if ($decl['mutates'] !== null) {
            $sig .= ' mutates ' . $decl['mutates'];
        } elseif ($doc['selfOut'] !== null) {
            $selfOut = $doc['selfOut'];
            if (str_starts_with($selfOut, 'self<') || str_starts_with($selfOut, 'static<') || str_starts_with($selfOut, '$this<')) {
                $anglePos = strpos($selfOut, '<');
                $sig .= ' mutates ' . ($anglePos !== false ? substr($selfOut, $anglePos) : $selfOut);
            } else {
                $sig .= ' mutates ' . $selfOut;
            }
        }

        return $sig;
    }

    /**
     * @param FunctionDecl $decl
     * @param ParsedDocblock $doc
     */
    private static function formatFunctionSignature(array $decl, array $doc): string
    {
        $ref = $decl['byRef'] ? '&' : '';
        $tpl = self::resolveTemplateAngleSuffix($decl['tphpTemplates'], $doc['templates']);
        $params = self::formatParamsList($decl['params'], $doc);

        $sig = 'function ' . $ref . $decl['name'] . $tpl . '(' . $params . ')';
        $retType = self::chooseRichType($decl['returnType'] ?? '', $doc['return']['type'] ?? null);
        if ($retType !== '') {
            $sig .= ': ' . $retType;
        }

        return $sig;
    }

    /**
     * @param PropertyDecl $decl
     * @param ParsedDocblock $doc
     */
    private static function formatPropertySignature(array $decl, array $doc): string
    {
        $prefix = $decl['modifiers'] !== '' ? ($decl['modifiers'] . ' ') : 'public ';
        $type = self::chooseRichType($decl['type'], $doc['var']['type'] ?? null);
        $typePart = $type !== '' ? ($type . ' ') : '';
        $defaultPart = $decl['default'] !== null ? (' = ' . $decl['default']) : '';

        return $prefix . $typePart . '$' . $decl['name'] . $defaultPart;
    }

    /**
     * @param ConstDecl $decl
     * @param ParsedDocblock $doc
     */
    private static function formatConstSignature(array $decl, array $doc): string
    {
        $prefix = $decl['modifiers'] !== '' ? ($decl['modifiers'] . ' ') : '';
        $type = self::chooseRichType($decl['type'], $doc['var']['type'] ?? null);
        $typePart = $type !== '' ? ($type . ' ') : '';
        $valPart = $decl['value'] !== null ? (' = ' . $decl['value']) : '';

        return $prefix . 'const ' . $typePart . $decl['name'] . $valPart;
    }

    /**
     * @param list<ParamDecl> $params
     * @param ParsedDocblock $doc
     */
    private static function formatParamsList(array $params, array $doc): string
    {
        $parts = [];
        foreach ($params as $p) {
            $item = '';
            if ($p['modifiers'] !== '') {
                $item .= $p['modifiers'] . ' ';
            }

            $varKey = '$' . $p['name'];
            $isOut = $p['isOut'] || isset($doc['paramOuts'][$varKey]);
            if ($isOut) {
                $item .= 'out ';
            }

            $docType = isset($doc['paramOuts'][$varKey])
                ? $doc['paramOuts'][$varKey]['type']
                : ($doc['params'][$varKey]['type'] ?? null);

            $type = self::chooseRichType($p['type'], $docType);
            if ($type !== '') {
                $item .= $type . ' ';
            }

            if ($p['byRef']) {
                $item .= '&';
            }
            if ($p['variadic']) {
                $item .= '...';
            }
            $item .= $varKey;

            if ($p['default'] !== null) {
                $item .= ' = ' . $p['default'];
            }

            $parts[] = $item;
        }

        return implode(', ', $parts);
    }

    private static function chooseRichType(string $sourceType, ?string $docType): string
    {
        $trimmedSrc = trim($sourceType);
        $trimmedDoc = $docType !== null ? trim($docType) : '';

        if ($trimmedSrc !== '' && self::isAlreadyRichTphpType($trimmedSrc)) {
            return $trimmedSrc;
        }

        if ($trimmedDoc !== '') {
            return $trimmedDoc;
        }

        return $trimmedSrc;
    }

    private static function isAlreadyRichTphpType(string $type): bool
    {
        return str_contains($type, '<')
            || str_contains($type, '{')
            || str_contains($type, '=>')
            || str_contains($type, '-')
            || str_contains($type, '\'')
            || str_contains($type, '"')
            || str_contains($type, '[')
            || str_contains($type, '$this');
    }

    /**
     * @param list<string> $docTemplates
     */
    private static function resolveTemplateAngleSuffix(?string $tphpTemplates, array $docTemplates): string
    {
        if ($tphpTemplates !== null && $tphpTemplates !== '') {
            return $tphpTemplates;
        }

        if ($docTemplates !== []) {
            return '<' . implode(', ', $docTemplates) . '>';
        }

        return '';
    }

    /**
     * @param ParsedDocblock $doc
     */
    private static function formatDocblockMarkdown(
        array $doc,
        bool $includeParamDescs,
        bool $includeReturnDesc,
        string $upstreamDescText = '',
    ): string {
        $blocks = [];

        if ($doc['deprecated'] !== []) {
            foreach ($doc['deprecated'] as $dep) {
                $blocks[] = $dep !== '' ? ('**Deprecated:** ' . $dep) : '**Deprecated**';
            }
        }

        if ($doc['prose'] !== '') {
            $blocks[] = $doc['prose'];
        }

        if ($includeParamDescs) {
            $paramLines = [];
            foreach ($doc['params'] as $var => $info) {
                $desc = $info['description'];
                if ($desc !== '' && ! self::descriptionAlreadyShown($upstreamDescText, $desc)) {
                    $paramLines[] = "- `{$var}` — {$desc}";
                }
            }
            foreach ($doc['paramOuts'] as $var => $info) {
                $desc = $info['description'];
                if ($desc !== '' && ! self::descriptionAlreadyShown($upstreamDescText, $desc)) {
                    $paramLines[] = "- `out {$var}` — {$desc}";
                }
            }
            if ($paramLines !== []) {
                $blocks[] = implode("\n", $paramLines);
            }
        }

        if ($includeReturnDesc && $doc['return'] !== null) {
            $retDesc = $doc['return']['description'];
            if ($retDesc !== '' && ! self::descriptionAlreadyShown($upstreamDescText, $retDesc)) {
                $blocks[] = '**Returns:** ' . $retDesc;
            }
        }

        if ($doc['var'] !== null && $doc['var']['description'] !== '') {
            $blocks[] = $doc['var']['description'];
        }

        if ($doc['throws'] !== []) {
            $throwsLines = [];
            foreach ($doc['throws'] as $t) {
                $throwsLines[] = '**Throws:** ' . $t;
            }
            $blocks[] = implode("\n", $throwsLines);
        }

        if ($doc['see'] !== []) {
            $seeLines = [];
            foreach ($doc['see'] as $s) {
                $seeLines[] = '**See:** ' . $s;
            }
            $blocks[] = implode("\n", $seeLines);
        }

        return implode("\n\n", $blocks);
    }

    private static function descriptionAlreadyShown(string $upstreamDescText, string $desc): bool
    {
        if ($upstreamDescText === '') {
            return false;
        }

        $norm = self::collapseWhitespace($desc);

        return $norm !== '' && str_contains($upstreamDescText, $norm);
    }

    /**
     * Parses a PHPDoc comment into prose and structured tags without regexes.
     *
     * @return ParsedDocblock
     */
    public static function parseDocblock(string $docText): array
    {
        $result = self::emptyDocblock();

        $trimmed = trim($docText);
        if (! str_starts_with($trimmed, '/**')) {
            return $result;
        }

        if (stripos($trimmed, '@inheritdoc') !== false) {
            $result['hasInheritDoc'] = true;
        }

        $inner = substr($trimmed, 3);
        if (str_ends_with($inner, '*/')) {
            $inner = substr($inner, 0, -2);
        }

        $rawLines = explode("\n", str_replace("\r\n", "\n", $inner));
        /** @var list<string> $cleanLines */
        $cleanLines = [];
        foreach ($rawLines as $line) {
            $l = ltrim($line, " \t");
            if (str_starts_with($l, '*')) {
                $l = substr($l, 1);
                if (str_starts_with($l, ' ')) {
                    $l = substr($l, 1);
                }
            }
            $cleanLines[] = rtrim($l, " \t");
        }

        /** @var list<string> $proseLines */
        $proseLines = [];
        /** @var list<string> $tagEntries */
        $tagEntries = [];
        $inCodeFence = false;
        $inTags = false;

        foreach ($cleanLines as $line) {
            $t = trim($line);
            if (str_starts_with($t, '```')) {
                $inCodeFence = ! $inCodeFence;
            }

            if (! $inCodeFence && str_starts_with($t, '@')) {
                $inTags = true;
                $tagEntries[] = $t;

                continue;
            }

            if ($inTags) {
                if ($t !== '' && $tagEntries !== []) {
                    $lastIdx = \count($tagEntries) - 1;
                    $tagEntries[$lastIdx] .= ' ' . $t;
                }

                continue;
            }

            if (! $inCodeFence && stripos($line, '@inheritdoc') !== false) {
                $cleanedLine = self::stripInheritDoc($line);
                if ($cleanedLine === '') {
                    continue;
                }
                $line = $cleanedLine;
            }

            $proseLines[] = $line;
        }

        while ($proseLines !== [] && trim($proseLines[0]) === '') {
            array_shift($proseLines);
        }
        while ($proseLines !== [] && trim($proseLines[\count($proseLines) - 1]) === '') {
            array_pop($proseLines);
        }

        $result['prose'] = implode("\n", $proseLines);

        foreach ($tagEntries as $rawEntry) {
            $spacePos = strcspn($rawEntry, " \t");
            $tagName = strtolower(substr($rawEntry, 0, $spacePos));
            $body = trim(substr($rawEntry, $spacePos));

            if (str_starts_with($tagName, '@phpstan-')) {
                $tagName = '@' . substr($tagName, 9);
            } elseif (str_starts_with($tagName, '@psalm-')) {
                $tagName = '@' . substr($tagName, 7);
            }

            if ($tagName === '@inheritdoc') {
                $result['hasInheritDoc'] = true;

                continue;
            }

            if ($tagName === '@template' || $tagName === '@template-covariant' || $tagName === '@template-contravariant') {
                $variance = match ($tagName) {
                    '@template-covariant' => 'covariant ',
                    '@template-contravariant' => 'contravariant ',
                    default => '',
                };
                $parsedTpl = self::parseTemplateTagBody($body);
                if ($parsedTpl !== null) {
                    $result['templates'][] = $variance . $parsedTpl;
                }
            } elseif ($tagName === '@extends' || $tagName === '@implements' || $tagName === '@mixin' || $tagName === '@use') {
                [$typeStr] = self::splitLeadingTypeAndRest($body);
                if ($typeStr !== '') {
                    $baseEnd = strcspn($typeStr, '<{ ');
                    $baseName = substr($typeStr, 0, $baseEnd);
                    if ($baseName !== '') {
                        if (! \in_array($baseName, $result['docParents'], true)) {
                            $result['docParents'][] = $baseName;
                        }
                        $key = strtolower(TphpSyntax::shortName($baseName));
                        if ($tagName === '@extends') {
                            $result['extends'][$key] = $typeStr;
                        } elseif ($tagName === '@implements') {
                            $result['implements'][$key] = $typeStr;
                        }
                    }
                }
            } elseif ($tagName === '@param' || $tagName === '@param-out') {
                $parsedParam = self::splitParamTagBody($body);
                if ($parsedParam !== null) {
                    if ($tagName === '@param-out') {
                        $result['paramOuts'][$parsedParam['var']] = [
                            'type' => $parsedParam['type'],
                            'description' => $parsedParam['description'],
                        ];
                    } else {
                        $result['params'][$parsedParam['var']] = [
                            'type' => $parsedParam['type'],
                            'description' => $parsedParam['description'],
                        ];
                    }
                }
            } elseif ($tagName === '@return') {
                [$typeStr, $desc] = self::splitLeadingTypeAndRest($body);
                if ($typeStr !== '') {
                    $result['return'] = ['type' => $typeStr, 'description' => $desc];
                }
            } elseif ($tagName === '@var') {
                [$typeStr, $rest] = self::splitLeadingTypeAndRest($body);
                if ($typeStr !== '') {
                    $desc = $rest;
                    if (str_starts_with($desc, '$')) {
                        $varEnd = strcspn($desc, " \t");
                        $desc = trim(substr($desc, $varEnd));
                    }
                    $result['var'] = ['type' => $typeStr, 'description' => $desc];
                }
            } elseif ($tagName === '@self-out' || $tagName === '@this-out') {
                [$typeStr] = self::splitLeadingTypeAndRest($body);
                if ($typeStr !== '') {
                    $result['selfOut'] = $typeStr;
                }
            } elseif ($tagName === '@throws') {
                [$typeStr, $desc] = self::splitLeadingTypeAndRest($body);
                if ($typeStr !== '') {
                    $result['throws'][] = $desc !== '' ? ("`{$typeStr}` — {$desc}") : "`{$typeStr}`";
                }
            } elseif ($tagName === '@deprecated') {
                $result['deprecated'][] = $body;
            } elseif ($tagName === '@see') {
                if ($body !== '') {
                    $result['see'][] = $body;
                }
            } elseif ($tagName === '@property' || $tagName === '@property-read' || $tagName === '@property-write') {
                $parsedProp = self::splitParamTagBody($body);
                if ($parsedProp !== null) {
                    $pName = ltrim($parsedProp['var'], '$');
                    if ($pName !== '') {
                        $result['properties'][$pName] = [
                            'type' => $parsedProp['type'],
                            'description' => $parsedProp['description'],
                        ];
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @return ParsedDocblock
     */
    private static function emptyDocblock(): array
    {
        return [
            'prose' => '',
            'hasInheritDoc' => false,
            'docParents' => [],
            'templates' => [],
            'extends' => [],
            'implements' => [],
            'params' => [],
            'paramOuts' => [],
            'return' => null,
            'var' => null,
            'selfOut' => null,
            'throws' => [],
            'deprecated' => [],
            'see' => [],
            'properties' => [],
        ];
    }

    private static function parseTemplateTagBody(string $body): ?string
    {
        $len = \strlen($body);
        $i = 0;
        while ($i < $len && (ctype_alnum($body[$i]) || $body[$i] === '_' || \ord($body[$i]) >= 128)) {
            $i++;
        }
        if ($i === 0) {
            return null;
        }

        $out = substr($body, 0, $i);
        $rest = ltrim(substr($body, $i));

        if ($rest !== '') {
            $kwEnd = strcspn($rest, " \t");
            $kw = strtolower(substr($rest, 0, $kwEnd));
            if ($kw === 'of' || $kw === 'as') {
                $afterKw = ltrim(substr($rest, $kwEnd));
                [$boundType, $rest] = self::splitLeadingTypeAndRest($afterKw);
                if ($boundType !== '') {
                    $out .= ' of ' . $boundType;
                }
            }
        }

        $rest = ltrim($rest);
        if (str_starts_with($rest, '=')) {
            $afterEq = ltrim(substr($rest, 1));
            [$defaultType] = self::splitLeadingTypeAndRest($afterEq);
            if ($defaultType !== '') {
                $out .= ' = ' . $defaultType;
            }
        }

        return $out;
    }

    /**
     * @return array{type: string, var: string, description: string}|null
     */
    private static function splitParamTagBody(string $body): ?array
    {
        $len = \strlen($body);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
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
            } elseif ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            } elseif ($ch === '{') {
                $brace++;
            } elseif ($ch === '}' && $brace > 0) {
                $brace--;
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($ch === '<') {
                $angle++;
            } elseif ($ch === '>' && $angle > 0) {
                $angle--;
            } elseif ($ch === '$' && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                if (substr($body, $i, 5) === '$this') {
                    continue;
                }
                $end = $i + 1;
                while ($end < $len && (ctype_alnum($body[$end]) || $body[$end] === '_' || \ord($body[$end]) >= 128)) {
                    $end++;
                }
                if ($end > $i + 1) {
                    $rawType = trim(substr($body, 0, $i));
                    $rawType = rtrim($rawType, '.& ');

                    return [
                        'type' => $rawType,
                        'var' => substr($body, $i, $end - $i),
                        'description' => trim(substr($body, $end)),
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Splits a leading balanced PHPDoc type expression from any trailing prose description.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitLeadingTypeAndRest(string $body): array
    {
        $body = ltrim($body);
        $len = \strlen($body);
        if ($len === 0) {
            return ['', ''];
        }

        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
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
            } elseif ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            } elseif ($ch === '{') {
                $brace++;
            } elseif ($ch === '}' && $brace > 0) {
                $brace--;
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($ch === '<') {
                $angle++;
            } elseif ($ch === '>' && $angle > 0) {
                $angle--;
            } elseif (($ch === ' ' || $ch === "\t") && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                $prevChar = $i > 0 ? $body[$i - 1] : '';
                $nextStart = $i;
                while ($nextStart < $len && ($body[$nextStart] === ' ' || $body[$nextStart] === "\t")) {
                    $nextStart++;
                }
                $nextChar = $nextStart < $len ? $body[$nextStart] : '';
                $nextTwo = substr($body, $nextStart, 2);

                if (
                    $prevChar === '|'
                    || $prevChar === '&'
                    || $prevChar === ':'
                    || $prevChar === '?'
                    || $prevChar === ','
                    || $nextChar === '|'
                    || $nextChar === '&'
                    || $nextTwo === '=>'
                ) {
                    $i = $nextStart - 1;

                    continue;
                }

                return [
                    trim(substr($body, 0, $i)),
                    trim(substr($body, $nextStart)),
                ];
            }
        }

        return [trim($body), ''];
    }

    /**
     * @param ClassDecl $classDecl
     * @param array<string, string> $openBuffers
     *
     * @return MethodDecl|null
     */
    private static function findMethodInHierarchy(
        array $classDecl,
        string $methodName,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        $lower = strtolower($methodName);
        if (isset($classDecl['methods'][$lower])) {
            return $classDecl['methods'][$lower];
        }

        $queue = self::collectParentFqcns($classDecl);
        /** @var array<string, true> $visited */
        $visited = [];
        $idx = 0;

        while (isset($queue[$idx])) {
            $parentFqcn = $queue[$idx++];
            $parentLower = strtolower($parentFqcn);
            if ($parentFqcn === '' || isset($visited[$parentLower])) {
                continue;
            }
            $visited[$parentLower] = true;

            $parentDecl = self::resolveClassDecl($parentFqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($parentDecl === null) {
                continue;
            }

            if (isset($parentDecl['methods'][$lower])) {
                return $parentDecl['methods'][$lower];
            }

            foreach (self::collectParentFqcns($parentDecl) as $nextParent) {
                $queue[] = $nextParent;
            }
        }

        return null;
    }

    /**
     * @param ClassDecl $classDecl
     * @param array<string, string> $openBuffers
     *
     * @return PropertyDecl|null
     */
    private static function findPropertyInHierarchy(
        array $classDecl,
        string $propName,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        if (isset($classDecl['properties'][$propName])) {
            return $classDecl['properties'][$propName];
        }

        $queue = self::collectParentFqcns($classDecl);
        /** @var array<string, true> $visited */
        $visited = [];
        $idx = 0;

        while (isset($queue[$idx])) {
            $parentFqcn = $queue[$idx++];
            $parentLower = strtolower($parentFqcn);
            if ($parentFqcn === '' || isset($visited[$parentLower])) {
                continue;
            }
            $visited[$parentLower] = true;

            $parentDecl = self::resolveClassDecl($parentFqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($parentDecl === null) {
                continue;
            }

            if (isset($parentDecl['properties'][$propName])) {
                return $parentDecl['properties'][$propName];
            }

            foreach (self::collectParentFqcns($parentDecl) as $nextParent) {
                $queue[] = $nextParent;
            }
        }

        return null;
    }

    /**
     * @param ClassDecl $classDecl
     * @param array<string, string> $openBuffers
     *
     * @return ConstDecl|null
     */
    private static function findConstInHierarchy(
        array $classDecl,
        string $constName,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        if (isset($classDecl['constants'][$constName])) {
            return $classDecl['constants'][$constName];
        }

        $queue = self::collectParentFqcns($classDecl);
        /** @var array<string, true> $visited */
        $visited = [];
        $idx = 0;

        while (isset($queue[$idx])) {
            $parentFqcn = $queue[$idx++];
            $parentLower = strtolower($parentFqcn);
            if ($parentFqcn === '' || isset($visited[$parentLower])) {
                continue;
            }
            $visited[$parentLower] = true;

            $parentDecl = self::resolveClassDecl($parentFqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($parentDecl === null) {
                continue;
            }

            if (isset($parentDecl['constants'][$constName])) {
                return $parentDecl['constants'][$constName];
            }

            foreach (self::collectParentFqcns($parentDecl) as $nextParent) {
                $queue[] = $nextParent;
            }
        }

        return null;
    }

    /**
     * @param ClassDecl $decl
     *
     * @return list<string>
     */
    private static function collectParentFqcns(array $decl): array
    {
        /** @var list<string> $parents */
        $parents = $decl['traits'];
        foreach ($decl['extends'] as $ext) {
            $parents[] = $ext['fqcn'];
        }
        foreach ($decl['implements'] as $imp) {
            $parents[] = $imp['fqcn'];
        }
        foreach ($decl['docParents'] as $docParent) {
            if (! \in_array($docParent, $parents, true)) {
                $parents[] = $docParent;
            }
        }

        return $parents;
    }

    /**
     * @param array<string, string> $openBuffers
     *
     * @return ClassDecl|null
     */
    private static function resolveClassDecl(
        string $fqcn,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        $clean = ltrim($fqcn, '\\');
        if ($clean === '') {
            return null;
        }

        if ($currentSource !== '') {
            $decl = self::extractClassDecl($currentSource, $clean);
            if ($decl !== null) {
                return $decl;
            }
        }

        foreach ($openBuffers as $bufSource) {
            $decl = self::extractClassDecl($bufSource, $clean);
            if ($decl !== null) {
                return $decl;
            }
        }

        $file = self::locateClassFile($clean, $projectRoot);
        if ($file !== null) {
            $norm = UriMapper::normalizePath($file);
            if ($norm === UriMapper::normalizePath($currentFilePath) && $currentSource !== '') {
                return self::extractClassDecl($currentSource, $clean);
            }
            $raw = $openBuffers[$norm] ?? @file_get_contents($norm);
            if (\is_string($raw) && $raw !== '') {
                return self::extractClassDecl($raw, $clean);
            }
        }

        if (class_exists($clean, false) || interface_exists($clean, false) || trait_exists($clean, false)) {
            /** @var class-string $clean */
            $ref = new ReflectionClass($clean);
            if (! $ref->isInternal()) {
                $refFile = $ref->getFileName();
                if (\is_string($refFile) && $refFile !== '' && is_file($refFile)) {
                    $raw = @file_get_contents($refFile);
                    if ($raw !== false) {
                        return self::extractClassDecl($raw, $clean);
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $openBuffers
     *
     * @return FunctionDecl|null
     */
    private static function resolveFunctionDecl(
        string $fqcn,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        $clean = ltrim($fqcn, '\\');
        if ($clean === '') {
            return null;
        }

        if ($currentSource !== '') {
            $decl = self::extractFunctionDecl($currentSource, $clean);
            if ($decl !== null) {
                return $decl;
            }
        }

        foreach ($openBuffers as $bufSource) {
            $decl = self::extractFunctionDecl($bufSource, $clean);
            if ($decl !== null) {
                return $decl;
            }
        }

        if ($projectRoot !== null) {
            $composer = self::getComposerIndex($projectRoot);
            foreach ($composer['files'] as $file) {
                $norm = UriMapper::normalizePath($file);
                if ($norm === UriMapper::normalizePath($currentFilePath)) {
                    continue;
                }
                $raw = $openBuffers[$norm] ?? @file_get_contents($norm);
                if (\is_string($raw) && $raw !== '') {
                    $decl = self::extractFunctionDecl($raw, $clean);
                    if ($decl !== null) {
                        return $decl;
                    }
                }
            }
        }

        if (\function_exists($clean)) {
            $rf = new ReflectionFunction($clean);
            if (! $rf->isInternal()) {
                $fnFile = $rf->getFileName();
                if (\is_string($fnFile) && $fnFile !== '' && is_file($fnFile)) {
                    $raw = @file_get_contents($fnFile);
                    if ($raw !== false) {
                        return self::extractFunctionDecl($raw, $clean);
                    }
                }
            }
        }

        return null;
    }

    /**
     * Extracts a full classlike declaration (header, docblock, parents, traits, methods,
     * properties, and constants) from `.tphp` or `.php` source.
     *
     * @return ClassDecl|null
     */
    public static function extractClassDecl(string $source, string $targetFqcn): ?array
    {
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $shortTarget = TphpSyntax::shortName($targetFqcn);
        if ($shortTarget === '' || stripos($source, $shortTarget) === false) {
            return null;
        }

        $stream = TokenStream::fromSource($source);
        $namespace = '';
        /** @var array<string, string> $classImports */
        $classImports = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;
                    $classImports = [];

                    continue;
                }
            }

            if ($tok->id === \T_USE) {
                TphpSyntax::consumeFileUseImports($stream, $classImports);

                continue;
            }

            $modIdx = $stream->index();
            $modParts = [];
            while (($curr = $stream->current()) !== null && TphpSyntax::isModifierToken($curr) && ! TphpSyntax::startsHyphenatedType($stream)) {
                $modParts[] = $curr->text;
                $stream->advance();
                $stream->skipTrivia();
            }

            $curr = $stream->current();
            if ($curr === null) {
                break;
            }

            if (isset(self::CLASSLIKE_KIND_MAP[$curr->id]) && $stream->rawPeek(1)?->text !== '-') {
                if (TphpSyntax::previousSignificantToken($stream, $modIdx)?->id === \T_DOUBLE_COLON) {
                    $stream->advance();

                    continue;
                }

                $kind = self::CLASSLIKE_KIND_MAP[$curr->id];
                $doc = $stream->findPrecedingDocblock($modIdx);
                $stream->advance();
                $stream->skipTrivia();

                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    continue;
                }

                $fqcn = $namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text;
                $stream->advance();

                if (strtolower($fqcn) !== $targetLower) {
                    while (! $stream->eof()) {
                        $c = $stream->current();
                        if ($c === null || TokenStream::isOpenBrace($c)) {
                            break;
                        }
                        $stream->advance();
                    }
                    if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                        $stream->skipBalanced('{', '}');
                    }

                    continue;
                }

                $tphpTemplates = null;
                if ($stream->rawPeek()?->text === '<') {
                    $tStart = $stream->currentOffset();
                    TphpSyntax::skipAngles($stream);
                    $tphpTemplates = self::collapseWhitespace($stream->slice($tStart, $stream->currentOffset()));
                }

                $stream->skipTrivia();
                $backedType = null;
                if ($stream->currentText() === ':') {
                    $stream->advance();
                    $stream->skipTrivia();
                    $bt = $stream->current();
                    if ($bt !== null) {
                        $backedType = $bt->text;
                        $stream->advance();
                    }
                }

                /** @var list<array{raw: string, fqcn: string, generic: ?string}> $extends */
                $extends = [];
                /** @var list<array{raw: string, fqcn: string, generic: ?string}> $implements */
                $implements = [];

                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $c = $stream->current();
                    if ($c === null || TokenStream::isOpenBrace($c)) {
                        break;
                    }

                    if ($c->id === \T_EXTENDS || $c->id === \T_IMPLEMENTS) {
                        $isExt = $c->id === \T_EXTENDS;
                        $stream->advance();

                        while (! $stream->eof()) {
                            $stream->skipTrivia();
                            $pTok = $stream->current();
                            if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                                break;
                            }
                            $rawParent = $pTok->text;
                            $resolvedParent = HierarchySymbolScanner::resolveName($rawParent, $namespace, $classImports);
                            $stream->advance();

                            $generic = null;
                            if ($stream->rawPeek()?->text === '<') {
                                $gStart = $stream->currentOffset();
                                TphpSyntax::skipAngles($stream);
                                $generic = self::collapseWhitespace($stream->slice($gStart, $stream->currentOffset()));
                            }

                            $entry = ['raw' => $rawParent, 'fqcn' => $resolvedParent, 'generic' => $generic];
                            if ($isExt) {
                                $extends[] = $entry;
                            } else {
                                $implements[] = $entry;
                            }

                            $stream->skipTrivia();
                            if ($stream->currentText() === ',') {
                                $stream->advance();

                                continue;
                            }

                            break;
                        }

                        continue;
                    }

                    $stream->advance();
                }

                /** @var list<string> $docParents */
                $docParents = [];
                if ($doc !== null) {
                    $parsedHeaderDoc = self::parseDocblock($doc->text);
                    foreach ($parsedHeaderDoc['docParents'] as $rawDocParent) {
                        $resolvedDocParent = HierarchySymbolScanner::resolveName($rawDocParent, $namespace, $classImports);
                        if (! \in_array($resolvedDocParent, $docParents, true)) {
                            $docParents[] = $resolvedDocParent;
                        }
                    }
                }

                /** @var list<string> $traits */
                $traits = [];
                /** @var array<string, MethodDecl> $methods */
                $methods = [];
                /** @var array<string, PropertyDecl> $properties */
                $properties = [];
                /** @var array<string, ConstDecl> $constants */
                $constants = [];

                $openBrace = $stream->current();
                if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                    self::extractClassMembers($stream, $namespace, $classImports, $traits, $methods, $properties, $constants);
                }

                return [
                    'docText' => $doc?->text,
                    'namespace' => $namespace,
                    'modifiers' => implode(' ', $modParts),
                    'kind' => $kind,
                    'name' => $nameTok->text,
                    'tphpTemplates' => $tphpTemplates,
                    'backedType' => $backedType,
                    'extends' => $extends,
                    'implements' => $implements,
                    'traits' => $traits,
                    'docParents' => $docParents,
                    'methods' => $methods,
                    'properties' => $properties,
                    'constants' => $constants,
                ];
            }

            if ($modParts === []) {
                if (TokenStream::isOpenBrace($curr)) {
                    $stream->skipBalanced('{', '}');
                } else {
                    $stream->advance();
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $classImports
     * @param list<string> $traits
     * @param array<string, MethodDecl> $methods
     * @param array<string, PropertyDecl> $properties
     * @param array<string, ConstDecl> $constants
     */
    private static function extractClassMembers(
        TokenStream $stream,
        string $namespace,
        array $classImports,
        array &$traits,
        array &$methods,
        array &$properties,
        array &$constants,
    ): void {
        $stream->advance();
        $depth = 1;
        $pendingAttrIdx = null;

        while (! $stream->eof() && $depth > 0) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $pendingAttrIdx ??= $stream->index();
                $stream->skipAttributeGroups();

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $pendingAttrIdx = null;
                $depth++;
                $stream->advance();

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                $pendingAttrIdx = null;
                $depth--;
                $stream->advance();

                continue;
            }

            if ($depth === 1 && $tok->id === \T_USE) {
                $pendingAttrIdx = null;
                $stream->advance();
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $tTok = $stream->current();
                    if ($tTok !== null && TokenStream::isNameToken($tTok)) {
                        $traits[] = HierarchySymbolScanner::resolveName($tTok->text, $namespace, $classImports);
                        $stream->advance();
                        if ($stream->rawPeek()?->text === '<') {
                            TphpSyntax::skipAngles($stream);
                        }
                        $stream->skipTrivia();
                        if ($stream->currentText() === ',') {
                            $stream->advance();

                            continue;
                        }
                    }

                    break;
                }
                $stream->skipTrivia();
                $afterUse = $stream->current();
                if ($afterUse !== null && TokenStream::isOpenBrace($afterUse)) {
                    $stream->skipBalanced('{', '}');
                } elseif ($stream->currentText() === ';') {
                    $stream->advance();
                }

                continue;
            }

            if ($depth === 1 && (TphpSyntax::isModifierToken($tok) || $tok->id === \T_FUNCTION || $tok->id === \T_CONST)) {
                $docSearchIdx = $pendingAttrIdx ?? $stream->index();
                $pendingAttrIdx = null;
                $doc = $stream->findPrecedingDocblock($docSearchIdx);

                $modParts = [];
                while (($m = $stream->current()) !== null && TphpSyntax::isModifierToken($m) && ! TphpSyntax::startsHyphenatedType($stream)) {
                    $modText = $m->text;
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(') {
                        $pStart = $stream->currentOffset();
                        $stream->skipBalanced('(', ')');
                        $modText .= self::collapseWhitespace($stream->slice($pStart, $stream->currentOffset()));
                        $stream->skipTrivia();
                    }
                    $modParts[] = $modText;
                }
                $modifiers = implode(' ', $modParts);
                $after = $stream->current();
                if ($after === null) {
                    break;
                }

                if ($after->id === \T_FUNCTION) {
                    $method = self::parseMethodDecl($stream, $doc?->text, $modifiers);
                    if ($method !== null) {
                        $methods[strtolower($method['name'])] = $method;
                        if (strtolower($method['name']) === '__construct') {
                            $ctorDoc = $doc !== null ? self::parseDocblock($doc->text) : self::emptyDocblock();
                            foreach ($method['params'] as $p) {
                                if ($p['modifiers'] !== '' && ! isset($properties[$p['name']])) {
                                    $varKey = '$' . $p['name'];
                                    $paramType = self::chooseRichType($p['type'], $ctorDoc['params'][$varKey]['type'] ?? null);
                                    $paramDesc = $ctorDoc['params'][$varKey]['description'] ?? '';
                                    $properties[$p['name']] = [
                                        'docText' => $paramDesc !== '' ? ("/** {$paramDesc} */") : null,
                                        'modifiers' => $p['modifiers'],
                                        'type' => $paramType,
                                        'name' => $p['name'],
                                        'default' => $p['default'],
                                    ];
                                }
                            }
                        }
                    }

                    continue;
                }

                if ($after->id === \T_CONST) {
                    $const = self::parseConstDecl($stream, $doc?->text, $modifiers);
                    if ($const !== null) {
                        $constants[$const['name']] = $const;
                    }

                    continue;
                }

                if ($modParts !== []) {
                    self::parsePropertyDecls($stream, $doc?->text, $modifiers, $properties);

                    continue;
                }
            }

            $pendingAttrIdx = null;
            $stream->advance();
        }
    }

    /**
     * @return MethodDecl|null
     */
    private static function parseMethodDecl(TokenStream $stream, ?string $docText, string $modifiers): ?array
    {
        $stream->advance();
        $stream->skipTrivia();

        $byRef = false;
        if ($stream->currentText() === '&') {
            $byRef = true;
            $stream->advance();
            $stream->skipTrivia();
        }

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return null;
        }
        $name = $nameTok->text;
        $stream->advance();

        $tphpTemplates = null;
        if ($stream->rawPeek()?->text === '<') {
            $tStart = $stream->currentOffset();
            TphpSyntax::skipAngles($stream);
            $tphpTemplates = self::collapseWhitespace($stream->slice($tStart, $stream->currentOffset()));
        }

        $stream->skipTrivia();
        $params = $stream->currentText() === '(' ? self::parseParamDecls($stream) : [];

        $stream->skipTrivia();
        $returnType = null;
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();
            $returnType = self::readTypeSliceUntil($stream, ['{', ';'], stopAtMutates: true);
        }

        $stream->skipTrivia();
        $mutates = null;
        $mTok = $stream->current();
        if ($mTok !== null && TokenStream::isIdentifierLike($mTok) && strtolower($mTok->text) === 'mutates') {
            $stream->advance();
            $stream->skipTrivia();
            $mutates = self::readTypeSliceUntil($stream, ['{', ';'], stopAtMutates: false);
        }

        $stream->skipTrivia();
        $body = $stream->current();
        if ($body !== null && TokenStream::isOpenBrace($body)) {
            $stream->skipBalanced('{', '}');
        } elseif ($body !== null && $body->text === ';') {
            $stream->advance();
        }

        return [
            'docText' => $docText,
            'modifiers' => $modifiers,
            'byRef' => $byRef,
            'name' => $name,
            'tphpTemplates' => $tphpTemplates,
            'params' => $params,
            'returnType' => $returnType,
            'mutates' => $mutates,
        ];
    }

    /**
     * @return list<ParamDecl>
     */
    private static function parseParamDecls(TokenStream $stream): array
    {
        if ($stream->currentText() !== '(') {
            return [];
        }

        $stream->advance();
        /** @var list<ParamDecl> $params */
        $params = [];

        while (! $stream->eof()) {
            $stream->skipAttributeGroups();
            $stream->skipTrivia();
            if ($stream->currentText() === ')') {
                $stream->advance();

                break;
            }

            $modParts = [];
            while (($m = $stream->current()) !== null && TphpSyntax::isModifierToken($m) && ! TphpSyntax::startsHyphenatedType($stream)) {
                $modText = $m->text;
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '(') {
                    $pStart = $stream->currentOffset();
                    $stream->skipBalanced('(', ')');
                    $modText .= self::collapseWhitespace($stream->slice($pStart, $stream->currentOffset()));
                    $stream->skipTrivia();
                }
                $modParts[] = $modText;
            }

            $isOut = false;
            $outTok = $stream->current();
            if ($outTok !== null && TokenStream::isIdentifierLike($outTok) && strtolower($outTok->text) === 'out') {
                $afterOut = $stream->peekSignificant(1);
                if ($afterOut !== null && $afterOut->id !== \T_VARIABLE && $afterOut->text !== '=') {
                    $isOut = true;
                    $stream->advance();
                    $stream->skipTrivia();
                }
            }

            $typeStart = $stream->currentOffset();
            $typeEnd = $typeStart;
            $paren = 0;
            $brace = 0;
            $bracket = 0;
            $angle = 0;

            while (! $stream->eof()) {
                $c = $stream->current();
                if ($c === null) {
                    break;
                }
                if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                    if ($c->id === \T_VARIABLE || $c->id === \T_ELLIPSIS || $c->text === ',' || $c->text === ')') {
                        break;
                    }
                    if ($c->text === '&') {
                        $nextSig = $stream->peekSignificant(1);
                        if ($nextSig !== null && ($nextSig->id === \T_VARIABLE || $nextSig->id === \T_ELLIPSIS)) {
                            break;
                        }
                    }
                }

                if ($c->text === '(') {
                    $paren++;
                } elseif ($c->text === ')' && $paren > 0) {
                    $paren--;
                } elseif (TokenStream::isOpenBrace($c)) {
                    $brace++;
                } elseif (TokenStream::isCloseBrace($c) && $brace > 0) {
                    $brace--;
                } elseif ($c->text === '[') {
                    $bracket++;
                } elseif ($c->text === ']' && $bracket > 0) {
                    $bracket--;
                } elseif ($c->text === '<') {
                    $angle++;
                } elseif ($stream->isClosingAngle() && $angle > 0) {
                    $stream->consumeClosingAngle();
                    $angle--;
                    $typeEnd = $stream->currentOffset();

                    continue;
                }

                $stream->advance();
                if (! TokenStream::isTrivia($c)) {
                    $typeEnd = $c->pos + \strlen($c->text);
                }
            }

            $typeStr = self::collapseWhitespace($stream->slice($typeStart, $typeEnd));

            $byRef = false;
            if ($stream->currentText() === '&') {
                $byRef = true;
                $stream->advance();
                $stream->skipTrivia();
            }

            $variadic = false;
            if ($stream->currentId() === \T_ELLIPSIS) {
                $variadic = true;
                $stream->advance();
                $stream->skipTrivia();
            }

            $varTok = $stream->current();
            $varName = '';
            if ($varTok !== null && $varTok->id === \T_VARIABLE) {
                $varName = ltrim($varTok->text, '$');
                $stream->advance();
            }

            $stream->skipTrivia();
            $default = null;
            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();
                $defStart = $stream->currentOffset();
                $defEnd = $defStart;
                $pDepth = 0;
                $bDepth = 0;
                $cDepth = 0;
                while (! $stream->eof()) {
                    $d = $stream->current();
                    if ($d === null) {
                        break;
                    }
                    if ($pDepth === 0 && $bDepth === 0 && $cDepth === 0 && ($d->text === ',' || $d->text === ')' || $d->id === \ord('{'))) {
                        break;
                    }
                    if ($d->text === '(') {
                        $pDepth++;
                    } elseif ($d->text === ')' && $pDepth > 0) {
                        $pDepth--;
                    } elseif ($d->text === '[') {
                        $bDepth++;
                    } elseif ($d->text === ']' && $bDepth > 0) {
                        $bDepth--;
                    } elseif (TokenStream::isOpenBrace($d)) {
                        $cDepth++;
                    } elseif (TokenStream::isCloseBrace($d) && $cDepth > 0) {
                        $cDepth--;
                    }
                    $stream->advance();
                    if (! TokenStream::isTrivia($d)) {
                        $defEnd = $d->pos + \strlen($d->text);
                    }
                }
                $rawDef = self::collapseWhitespace($stream->slice($defStart, $defEnd));
                $default = \strlen($rawDef) <= 60 ? $rawDef : '...';
            }

            $stream->skipTrivia();
            if ($stream->current()?->id === \ord('{')) {
                $stream->skipBalanced('{', '}');
                $stream->skipTrivia();
            }

            if ($varName !== '') {
                $params[] = [
                    'modifiers' => implode(' ', $modParts),
                    'isOut' => $isOut,
                    'type' => $typeStr,
                    'byRef' => $byRef,
                    'variadic' => $variadic,
                    'name' => $varName,
                    'default' => $default,
                ];
            }

            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
            }
            if ($stream->currentText() === ')') {
                $stream->advance();

                break;
            }
            $stream->advance();
        }

        return $params;
    }

    /**
     * @param array<string, PropertyDecl> $properties
     */
    private static function parsePropertyDecls(TokenStream $stream, ?string $docText, string $modifiers, array &$properties): void
    {
        $typeStart = $stream->currentOffset();
        $typeEnd = $typeStart;
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;

        while (! $stream->eof()) {
            $c = $stream->current();
            if ($c === null) {
                return;
            }
            if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                if ($c->id === \T_VARIABLE || $c->text === ';') {
                    break;
                }
            }
            if ($c->text === '(') {
                $paren++;
            } elseif ($c->text === ')' && $paren > 0) {
                $paren--;
            } elseif (TokenStream::isOpenBrace($c)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($c) && $brace > 0) {
                $brace--;
            } elseif ($c->text === '[') {
                $bracket++;
            } elseif ($c->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($c->text === '<') {
                $angle++;
            } elseif ($stream->isClosingAngle() && $angle > 0) {
                $stream->consumeClosingAngle();
                $angle--;
                $typeEnd = $stream->currentOffset();

                continue;
            }

            $stream->advance();
            if (! TokenStream::isTrivia($c)) {
                $typeEnd = $c->pos + \strlen($c->text);
            }
        }

        $typeStr = self::collapseWhitespace($stream->slice($typeStart, $typeEnd));

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $varTok = $stream->current();
            if ($varTok === null || $varTok->id !== \T_VARIABLE) {
                break;
            }
            $propName = ltrim($varTok->text, '$');
            $stream->advance();
            $stream->skipTrivia();

            $default = null;
            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();
                $defStart = $stream->currentOffset();
                $defEnd = $defStart;
                $pDepth = 0;
                $bDepth = 0;
                $cDepth = 0;
                while (! $stream->eof()) {
                    $d = $stream->current();
                    if ($d === null) {
                        break;
                    }
                    if ($pDepth === 0 && $bDepth === 0 && $cDepth === 0 && ($d->text === ';' || $d->text === ',' || $d->id === \ord('{'))) {
                        break;
                    }
                    if ($d->text === '(') {
                        $pDepth++;
                    } elseif ($d->text === ')' && $pDepth > 0) {
                        $pDepth--;
                    } elseif ($d->text === '[') {
                        $bDepth++;
                    } elseif ($d->text === ']' && $bDepth > 0) {
                        $bDepth--;
                    } elseif (TokenStream::isOpenBrace($d)) {
                        $cDepth++;
                    } elseif (TokenStream::isCloseBrace($d) && $cDepth > 0) {
                        $cDepth--;
                    }
                    $stream->advance();
                    if (! TokenStream::isTrivia($d)) {
                        $defEnd = $d->pos + \strlen($d->text);
                    }
                }
                $rawDef = self::collapseWhitespace($stream->slice($defStart, $defEnd));
                $default = \strlen($rawDef) <= 60 ? $rawDef : '...';
            }

            $properties[$propName] = [
                'docText' => $docText,
                'modifiers' => $modifiers,
                'type' => $typeStr,
                'name' => $propName,
                'default' => $default,
            ];

            $stream->skipTrivia();
            if ($stream->current()?->id === \ord('{')) {
                $stream->skipBalanced('{', '}');

                return;
            }
            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
            }
            if ($stream->currentText() === ';') {
                $stream->advance();

                return;
            }

            return;
        }
    }

    /**
     * @return ConstDecl|null
     */
    private static function parseConstDecl(TokenStream $stream, ?string $docText, string $modifiers): ?array
    {
        $stream->advance();
        $stream->skipTrivia();

        $startOffset = $stream->currentOffset();
        /** @var list<PhpToken> $headerTokens */
        $headerTokens = [];
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;

        while (! $stream->eof()) {
            $c = $stream->current();
            if ($c === null) {
                break;
            }
            if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0 && ($c->text === '=' || $c->text === ';')) {
                break;
            }
            if ($c->text === '(') {
                $paren++;
            } elseif ($c->text === ')' && $paren > 0) {
                $paren--;
            } elseif (TokenStream::isOpenBrace($c)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($c) && $brace > 0) {
                $brace--;
            } elseif ($c->text === '[') {
                $bracket++;
            } elseif ($c->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($c->text === '<') {
                $angle++;
            } elseif ($stream->isClosingAngle() && $angle > 0) {
                $stream->consumeClosingAngle();
                $angle--;

                continue;
            }
            if (! TokenStream::isTrivia($c)) {
                $headerTokens[] = $c;
            }
            $stream->advance();
        }

        if ($headerTokens === []) {
            return null;
        }

        $nameTok = $headerTokens[\count($headerTokens) - 1];
        $typeStr = \count($headerTokens) > 1
            ? self::collapseWhitespace($stream->slice($startOffset, $nameTok->pos))
            : '';

        $value = null;
        if ($stream->currentText() === '=') {
            $stream->advance();
            $stream->skipTrivia();
            $valStart = $stream->currentOffset();
            $valEnd = $valStart;
            while (! $stream->eof() && $stream->currentText() !== ';') {
                $t = $stream->current();
                if ($t === null) {
                    break;
                }
                if ($t->text === '[') {
                    $stream->skipBalanced('[', ']');
                    $valEnd = $stream->currentOffset();

                    continue;
                }
                if ($t->text === '(') {
                    $stream->skipBalanced('(', ')');
                    $valEnd = $stream->currentOffset();

                    continue;
                }
                $stream->advance();
                if (! TokenStream::isTrivia($t)) {
                    $valEnd = $t->pos + \strlen($t->text);
                }
            }
            $rawVal = self::collapseWhitespace($stream->slice($valStart, $valEnd));
            $value = \strlen($rawVal) <= 60 ? $rawVal : '...';
        }

        if ($stream->currentText() === ';') {
            $stream->advance();
        }

        return [
            'docText' => $docText,
            'modifiers' => $modifiers,
            'type' => $typeStr,
            'name' => $nameTok->text,
            'value' => $value,
        ];
    }

    /**
     * @return FunctionDecl|null
     */
    public static function extractFunctionDecl(string $source, string $targetFqcn): ?array
    {
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $shortTarget = TphpSyntax::shortName($targetFqcn);
        if ($shortTarget === '' || stripos($source, $shortTarget) === false) {
            return null;
        }

        $stream = TokenStream::fromSource($source);
        $namespace = '';

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;

                    continue;
                }
            }

            if (isset(self::CLASSLIKE_KIND_MAP[$tok->id])) {
                while (! $stream->eof()) {
                    $c = $stream->current();
                    if ($c === null || TokenStream::isOpenBrace($c)) {
                        break;
                    }
                    $stream->advance();
                }
                if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                    $stream->skipBalanced('{', '}');
                }

                continue;
            }

            if ($tok->id === \T_FUNCTION) {
                $fnIdx = $stream->index();
                $doc = $stream->findPrecedingDocblock($fnIdx);
                $method = self::parseMethodDecl($stream, $doc?->text, '');
                if ($method !== null) {
                    $fqcn = $namespace !== '' ? ($namespace . '\\' . $method['name']) : $method['name'];
                    if (strtolower($fqcn) === $targetLower) {
                        return [
                            'docText' => $method['docText'],
                            'namespace' => $namespace,
                            'byRef' => $method['byRef'],
                            'name' => $method['name'],
                            'tphpTemplates' => $method['tphpTemplates'],
                            'params' => $method['params'],
                            'returnType' => $method['returnType'],
                        ];
                    }
                }

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $stream->skipBalanced('{', '}');

                continue;
            }

            $stream->advance();
        }

        return null;
    }

    /**
     * @param list<string> $stopChars
     */
    private static function readTypeSliceUntil(TokenStream $stream, array $stopChars, bool $stopAtMutates): ?string
    {
        $startOffset = $stream->currentOffset();
        $endOffset = $startOffset;
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $prevNonTrivia = null;

        while (! $stream->eof()) {
            $c = $stream->current();
            if ($c === null) {
                break;
            }

            if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                if ($c->text === '{' && \in_array('{', $stopChars, true)) {
                    $isShape = $prevNonTrivia !== null
                        && $prevNonTrivia->pos + \strlen($prevNonTrivia->text) === $c->pos
                        && (isset(TphpSyntax::SHAPE_BASE_WORDS[strtolower($prevNonTrivia->text)]) || TokenStream::isNameToken($prevNonTrivia));
                    if (! $isShape) {
                        break;
                    }
                } elseif (\in_array($c->text, $stopChars, true)) {
                    break;
                }
                if ($stopAtMutates && TokenStream::isIdentifierLike($c) && strtolower($c->text) === 'mutates') {
                    break;
                }
            }

            if ($c->text === '(') {
                $paren++;
            } elseif ($c->text === ')' && $paren > 0) {
                $paren--;
            } elseif (TokenStream::isOpenBrace($c)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($c) && $brace > 0) {
                $brace--;
            } elseif ($c->text === '[') {
                $bracket++;
            } elseif ($c->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($c->text === '<') {
                $angle++;
            } elseif ($stream->isClosingAngle() && $angle > 0) {
                $stream->consumeClosingAngle();
                $angle--;
                $endOffset = $stream->currentOffset();

                continue;
            }

            $stream->advance();
            if (! TokenStream::isTrivia($c)) {
                $prevNonTrivia = $c;
                $endOffset = $c->pos + \strlen($c->text);
            }
        }

        $slice = self::collapseWhitespace($stream->slice($startOffset, $endOffset));

        return $slice !== '' ? $slice : null;
    }

    private static function locateClassFile(string $fqcn, ?string $projectRoot): ?string
    {
        if ($projectRoot !== null) {
            $composer = self::getComposerIndex($projectRoot);
            $relative = str_replace('\\', '/', $fqcn);

            foreach ($composer['psr4'] as $prefix => $dirs) {
                if (! str_starts_with($fqcn, $prefix)) {
                    continue;
                }
                $relSub = str_replace('\\', '/', substr($fqcn, \strlen($prefix)));
                foreach ($dirs as $dir) {
                    $base = $dir . '/' . $relSub;
                    if (is_file($base . '.tphp')) {
                        return $base . '.tphp';
                    }
                    if (is_file($base . '.php')) {
                        return $base . '.php';
                    }
                }
            }

            foreach ($composer['fallback'] as $dir) {
                $base = $dir . '/' . $relative;
                if (is_file($base . '.tphp')) {
                    return $base . '.tphp';
                }
                if (is_file($base . '.php')) {
                    return $base . '.php';
                }
            }

            $lowerFqcn = strtolower($fqcn);
            foreach ($composer['classmap'] as $scanTarget) {
                $tphpMap = ClassMapScanner::scanPath($scanTarget);
                if (isset($tphpMap[$lowerFqcn])) {
                    return $tphpMap[$lowerFqcn];
                }
            }
        }

        $tphpFile = TphpAutoloader::findFile($fqcn);
        if ($tphpFile !== null && is_file($tphpFile)) {
            return $tphpFile;
        }

        foreach (spl_autoload_functions() as $autoloader) {
            if (\is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
                $phpFile = $autoloader[0]->findFile($fqcn);
                if (\is_string($phpFile) && $phpFile !== '' && is_file($phpFile)) {
                    return $phpFile;
                }
            }
        }

        return null;
    }

    /**
     * Indexes PSR-4, classmap, and files autoload entries from both `$projectRoot/composer.json`
     * and `$projectRoot/vendor/composer/installed.json` (pure JSON, mtime-cached).
     *
     * @return ComposerIndex
     */
    private static function getComposerIndex(string $projectRoot): array
    {
        $composerFile = $projectRoot . '/composer.json';
        $installedFile = $projectRoot . '/vendor/composer/installed.json';

        clearstatcache(true, $composerFile);
        clearstatcache(true, $installedFile);
        $cMtime = is_file($composerFile) ? (@filemtime($composerFile) ?: 0) : -1;
        $iMtime = is_file($installedFile) ? (@filemtime($installedFile) ?: 0) : -1;
        $mtimeKey = $cMtime . ':' . $iMtime;

        if (isset(self::$composerIndexCache[$projectRoot]) && self::$composerIndexCache[$projectRoot]['mtimeKey'] === $mtimeKey) {
            return self::$composerIndexCache[$projectRoot];
        }

        /** @var array<string, list<string>> $psr4 */
        $psr4 = [];
        /** @var list<string> $fallback */
        $fallback = [];
        /** @var list<string> $classmap */
        $classmap = [];
        /** @var list<string> $files */
        $files = [];

        if (is_file($composerFile)) {
            $raw = @file_get_contents($composerFile);
            $decoded = \is_string($raw) ? json_decode($raw, true) : null;
            if (\is_array($decoded)) {
                foreach (['autoload', 'autoload-dev'] as $section) {
                    $sectionData = $decoded[$section] ?? null;
                    if (\is_array($sectionData)) {
                        self::mergeAutoloadSection($projectRoot, $sectionData, $psr4, $fallback, $classmap, $files);
                    }
                }
            }
        }

        if (is_file($installedFile)) {
            $raw = @file_get_contents($installedFile);
            $decoded = \is_string($raw) ? json_decode($raw, true) : null;
            $packages = null;
            if (\is_array($decoded)) {
                $packages = \is_array($decoded['packages'] ?? null) ? $decoded['packages'] : $decoded;
            }
            if (\is_array($packages)) {
                $vendorComposerDir = $projectRoot . '/vendor/composer';
                foreach ($packages as $pkg) {
                    if (! \is_array($pkg)) {
                        continue;
                    }
                    $autoload = $pkg['autoload'] ?? null;
                    if (! \is_array($autoload)) {
                        continue;
                    }
                    $pkgDir = null;
                    if (\is_string($pkg['install-path'] ?? null) && trim($pkg['install-path']) !== '') {
                        $candidate = $vendorComposerDir . '/' . str_replace('\\', '/', trim($pkg['install-path']));
                        $realPkg = realpath($candidate);
                        $pkgDir = UriMapper::normalizePath($realPkg !== false ? $realPkg : $candidate);
                    } elseif (\is_string($pkg['name'] ?? null) && trim($pkg['name']) !== '') {
                        $pkgDir = $projectRoot . '/vendor/' . trim($pkg['name']);
                    }

                    if ($pkgDir !== null && is_dir($pkgDir)) {
                        self::mergeAutoloadSection($pkgDir, $autoload, $psr4, $fallback, $classmap, $files);
                    }
                }
            }
        }

        uksort($psr4, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return self::$composerIndexCache[$projectRoot] = [
            'mtimeKey' => $mtimeKey,
            'psr4' => $psr4,
            'fallback' => $fallback,
            'classmap' => $classmap,
            'files' => $files,
        ];
    }

    /**
     * @param array<mixed, mixed> $section
     * @param array<string, list<string>> $psr4
     * @param list<string> $fallback
     * @param list<string> $classmap
     * @param list<string> $files
     */
    private static function mergeAutoloadSection(
        string $baseDir,
        array $section,
        array &$psr4,
        array &$fallback,
        array &$classmap,
        array &$files,
    ): void {
        $rawPsr4 = $section['psr-4'] ?? null;
        if (\is_array($rawPsr4)) {
            foreach ($rawPsr4 as $prefix => $paths) {
                if (! \is_string($prefix)) {
                    continue;
                }
                $pathList = \is_array($paths) ? $paths : [$paths];
                foreach ($pathList as $p) {
                    if (! \is_string($p) || trim($p) === '') {
                        continue;
                    }
                    $absDir = self::joinPath($baseDir, $p);
                    $trimmedPrefix = trim($prefix, '\\');
                    if ($trimmedPrefix === '') {
                        if (! \in_array($absDir, $fallback, true)) {
                            $fallback[] = $absDir;
                        }
                    } else {
                        $normPrefix = $trimmedPrefix . '\\';
                        $existing = $psr4[$normPrefix] ?? [];
                        if (! \in_array($absDir, $existing, true)) {
                            $existing[] = $absDir;
                            $psr4[$normPrefix] = $existing;
                        }
                    }
                }
            }
        }

        $rawClassmap = $section['classmap'] ?? null;
        if (\is_array($rawClassmap)) {
            foreach ($rawClassmap as $entry) {
                if (\is_string($entry) && trim($entry) !== '') {
                    $abs = self::joinPath($baseDir, $entry);
                    if (! \in_array($abs, $classmap, true)) {
                        $classmap[] = $abs;
                    }
                }
            }
        }

        $rawFiles = $section['files'] ?? null;
        if (\is_array($rawFiles)) {
            foreach ($rawFiles as $entry) {
                if (\is_string($entry) && trim($entry) !== '') {
                    $abs = self::joinPath($baseDir, $entry);
                    if (is_file($abs) && ! \in_array($abs, $files, true)) {
                        $files[] = $abs;
                    }
                }
            }
        }
    }

    private static function joinPath(string $baseDir, string $entry): string
    {
        $normEntry = rtrim(str_replace('\\', '/', trim($entry)), '/');
        $isAbs = str_starts_with($normEntry, '/')
            || (\strlen($normEntry) >= 3 && ctype_alpha($normEntry[0]) && $normEntry[1] === ':' && $normEntry[2] === '/');

        if ($isAbs) {
            return $normEntry;
        }

        $rel = ltrim($normEntry, '/');

        return $rel === '' ? $baseDir : ($baseDir . '/' . $rel);
    }

    private static function collapseWhitespace(string $text): string
    {
        $len = \strlen($text);
        $out = '';
        $inQuote = null;
        $inWs = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inQuote !== null) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    $out .= $text[$i];
                } elseif ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
                $inWs = false;
                $out .= $ch;

                continue;
            }
            if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                if (! $inWs && $out !== '') {
                    $out .= ' ';
                    $inWs = true;
                }

                continue;
            }
            $inWs = false;
            $out .= $ch;
        }

        return rtrim($out);
    }
}
