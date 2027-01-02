<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use TypePHP\Internal\Util\PathMatcher;
use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * Immutable formatter configuration with PER-CS 3.1 defaults and mtime-cached project lookup.
 *
 * @phpstan-type MethodSortBucket 'construct'|'destruct'|'magic'|'magic_short'|'magic_long'|'abstract'|'static'|'static_short'|'static_long'|'public_static'|'public_static_short'|'public_static_long'|'protected_static'|'protected_static_short'|'protected_static_long'|'private_static'|'private_static_short'|'private_static_long'|'public'|'public_short'|'public_long'|'protected'|'protected_short'|'protected_long'|'private'|'private_short'|'private_long'|'short'|'long'
 * @phpstan-type PropertySortBucket 'static'|'public_static'|'protected_static'|'private_static'|'public'|'protected'|'private'
 * @phpstan-type FmtConfig array{
 *     indent_size: int,
 *     use_tabs: bool,
 *     max_line_length: int|false,
 *     multiline_semicolon: 'same_line'|'new_line'|'preserve',
 *     short_closure_space: bool,
 *     not_operator_space: bool,
 *     blank_line_between_enum_cases: bool,
 *     blank_line_between_constants: bool,
 *     blank_line_between_properties: bool,
 *     multiline_docblocks: bool,
 *     sort_imports: false|'alpha'|'length',
 *     new_without_parentheses: bool|'auto',
 *     sort_methods: false|list<MethodSortBucket>,
 *     sort_properties: false|list<PropertySortBucket>,
 *     exclude: list<string>,
 *     primary_constructor_brace: 'auto'|'new_line'|'same_line',
 *     primary_constructor_body: 'preserve'|'semicolon'|'braces'
 * }
 *
 * @internal
 */
final readonly class FormatOptions
{
    public const string FORMATTER_VERSION = '8';

    private const array VALID_METHOD_SORT_BUCKETS = [
        'construct' => true,
        'destruct' => true,
        'magic' => true,
        'magic_short' => true,
        'magic_long' => true,
        'abstract' => true,
        'static' => true,
        'static_short' => true,
        'static_long' => true,
        'public_static' => true,
        'public_static_short' => true,
        'public_static_long' => true,
        'protected_static' => true,
        'protected_static_short' => true,
        'protected_static_long' => true,
        'private_static' => true,
        'private_static_short' => true,
        'private_static_long' => true,
        'public' => true,
        'public_short' => true,
        'public_long' => true,
        'protected' => true,
        'protected_short' => true,
        'protected_long' => true,
        'private' => true,
        'private_short' => true,
        'private_long' => true,
        'short' => true,
        'long' => true,
    ];

    /**
     * @var list<MethodSortBucket>
     */
    private const array DEFAULT_SORT_METHODS_ORDER = [
        'construct',
        'magic',
        'public',
        'protected',
        'private',
    ];

    private const array VALID_PROPERTY_SORT_BUCKETS = [
        'static' => true,
        'public_static' => true,
        'protected_static' => true,
        'private_static' => true,
        'public' => true,
        'protected' => true,
        'private' => true,
    ];

    /**
     * @var list<PropertySortBucket>
     */
    private const array DEFAULT_SORT_PROPERTIES_ORDER = [
        'public',
        'protected',
        'private',
    ];

    /**
     * @param false|'alpha'|'length' $sortImports
     * @param bool|'auto' $newWithoutParentheses
     * @param false|list<MethodSortBucket> $sortMethods
     * @param false|list<PropertySortBucket> $sortProperties
     * @param list<string> $exclude
     * @param array<string, true> $explicitKeys
     * @param 'same_line'|'new_line'|'preserve' $multilineSemicolon
     * @param 'auto'|'new_line'|'same_line' $primaryConstructorBrace
     * @param 'preserve'|'semicolon'|'braces' $primaryConstructorBody
     */
    public function __construct(
        public int $tabSize = 4,
        public bool $insertSpaces = true,
        public bool $shortClosureSpace = false,
        public bool $notOperatorSpace = true,
        public bool $blankLineBetweenEnumCases = false,
        public bool $blankLineBetweenConstants = true,
        public bool $blankLineBetweenProperties = true,
        public bool $multilineDocblocks = false,
        public false|string $sortImports = false,
        public bool|string $newWithoutParentheses = false,
        public false|array $sortMethods = false,
        public false|array $sortProperties = false,
        public array $exclude = [],
        public int|false $maxLineLength = 120,
        private array $explicitKeys = [],
        public string $multilineSemicolon = 'same_line',
        public string $primaryConstructorBrace = 'auto',
        public string $primaryConstructorBody = 'preserve',
    ) {
    }

    public static function reset(): void
    {
        FormatOptionsCache::clear();
        EditorConfigReader::reset();
    }

    /**
     * @return FmtConfig
     */
    public static function defaultConfigArray(): array
    {
        return [
            'indent_size' => 4,
            'use_tabs' => false,
            'max_line_length' => 120,
            'multiline_semicolon' => 'same_line',
            'short_closure_space' => false,
            'not_operator_space' => true,
            'blank_line_between_enum_cases' => false,
            'blank_line_between_constants' => true,
            'blank_line_between_properties' => true,
            'multiline_docblocks' => false,
            'sort_imports' => false,
            'new_without_parentheses' => false,
            'sort_methods' => false,
            'sort_properties' => false,
            'exclude' => [],
            'primary_constructor_brace' => 'auto',
            'primary_constructor_body' => 'preserve',
        ];
    }

    /**
     * Normalizes a partial `lang.fmt` array onto `$base`.
     *
     * @param FmtConfig $base
     * @param array<mixed, mixed> $overrides
     *
     * @return FmtConfig
     */
    public static function normalizeConfigArray(array $base, array $overrides): array
    {
        $indentSize = $base['indent_size'];
        if (\array_key_exists('indent_size', $overrides) && \is_int($overrides['indent_size']) && $overrides['indent_size'] >= 1) {
            $indentSize = min(16, $overrides['indent_size']);
        }

        $useTabs = $base['use_tabs'];
        if (\array_key_exists('use_tabs', $overrides) && \is_bool($overrides['use_tabs'])) {
            $useTabs = $overrides['use_tabs'];
        }

        $maxLineLength = $base['max_line_length'];
        if (\array_key_exists('max_line_length', $overrides)) {
            $rawMax = $overrides['max_line_length'];
            if ($rawMax === false || (\is_string($rawMax) && strtolower(trim($rawMax)) === 'off')) {
                $maxLineLength = false;
            } elseif (\is_int($rawMax) && $rawMax >= 1) {
                $maxLineLength = $rawMax;
            }
        }

        $multilineSemicolon = $base['multiline_semicolon'];
        if (\array_key_exists('multiline_semicolon', $overrides) && \is_string($overrides['multiline_semicolon'])) {
            $lowerSemi = strtolower(trim($overrides['multiline_semicolon']));
            if ($lowerSemi === 'same_line' || $lowerSemi === 'new_line' || $lowerSemi === 'preserve') {
                $multilineSemicolon = $lowerSemi;
            }
        }

        $primaryConstructorBrace = $base['primary_constructor_brace'];
        if (\array_key_exists('primary_constructor_brace', $overrides) && \is_string($overrides['primary_constructor_brace'])) {
            $lowerBrace = strtolower(trim($overrides['primary_constructor_brace']));
            if ($lowerBrace === 'auto' || $lowerBrace === 'new_line' || $lowerBrace === 'same_line') {
                $primaryConstructorBrace = $lowerBrace;
            }
        }

        $primaryConstructorBody = $base['primary_constructor_body'];
        if (\array_key_exists('primary_constructor_body', $overrides) && \is_string($overrides['primary_constructor_body'])) {
            $lowerBody = strtolower(trim($overrides['primary_constructor_body']));
            if ($lowerBody === 'preserve' || $lowerBody === 'semicolon' || $lowerBody === 'braces') {
                $primaryConstructorBody = $lowerBody;
            }
        }

        $shortClosureSpace = $base['short_closure_space'];
        if (\array_key_exists('short_closure_space', $overrides) && \is_bool($overrides['short_closure_space'])) {
            $shortClosureSpace = $overrides['short_closure_space'];
        }

        $notOperatorSpace = $base['not_operator_space'];
        if (\array_key_exists('not_operator_space', $overrides) && \is_bool($overrides['not_operator_space'])) {
            $notOperatorSpace = $overrides['not_operator_space'];
        }

        $blankLineBetweenEnumCases = $base['blank_line_between_enum_cases'];
        if (\array_key_exists('blank_line_between_enum_cases', $overrides) && \is_bool($overrides['blank_line_between_enum_cases'])) {
            $blankLineBetweenEnumCases = $overrides['blank_line_between_enum_cases'];
        }

        $blankLineBetweenConstants = $base['blank_line_between_constants'];
        if (\array_key_exists('blank_line_between_constants', $overrides) && \is_bool($overrides['blank_line_between_constants'])) {
            $blankLineBetweenConstants = $overrides['blank_line_between_constants'];
        }

        $blankLineBetweenProperties = $base['blank_line_between_properties'];
        if (\array_key_exists('blank_line_between_properties', $overrides) && \is_bool($overrides['blank_line_between_properties'])) {
            $blankLineBetweenProperties = $overrides['blank_line_between_properties'];
        }

        $multilineDocblocks = $base['multiline_docblocks'];
        if (\array_key_exists('multiline_docblocks', $overrides) && \is_bool($overrides['multiline_docblocks'])) {
            $multilineDocblocks = $overrides['multiline_docblocks'];
        }

        $sortImports = $base['sort_imports'];
        if (\array_key_exists('sort_imports', $overrides)) {
            $rawSort = $overrides['sort_imports'];
            if ($rawSort === true) {
                $sortImports = 'alpha';
            } elseif ($rawSort === false) {
                $sortImports = false;
            } elseif (\is_string($rawSort)) {
                $lower = strtolower(trim($rawSort));
                if ($lower === 'alpha' || $lower === 'length') {
                    $sortImports = $lower;
                }
            }
        }

        $newWithoutParens = $base['new_without_parentheses'];
        if (\array_key_exists('new_without_parentheses', $overrides)) {
            $rawNew = $overrides['new_without_parentheses'];
            if (\is_bool($rawNew)) {
                $newWithoutParens = $rawNew;
            } elseif (\is_string($rawNew) && strtolower(trim($rawNew)) === 'auto') {
                $newWithoutParens = 'auto';
            }
        }

        $sortMethods = $base['sort_methods'];
        if (\array_key_exists('sort_methods', $overrides)) {
            $rawMethods = $overrides['sort_methods'];
            if ($rawMethods === true) {
                $sortMethods = self::DEFAULT_SORT_METHODS_ORDER;
            } elseif ($rawMethods === false) {
                $sortMethods = false;
            } elseif (\is_array($rawMethods)) {
                /** @var list<MethodSortBucket> $parsedBuckets */
                $parsedBuckets = [];
                foreach ($rawMethods as $bucket) {
                    if (! \is_string($bucket)) {
                        continue;
                    }
                    $lowerBucket = strtolower(trim($bucket));
                    if (isset(self::VALID_METHOD_SORT_BUCKETS[$lowerBucket]) && ! \in_array($lowerBucket, $parsedBuckets, true)) {
                        /** @var MethodSortBucket $lowerBucket */
                        $parsedBuckets[] = $lowerBucket;
                    }
                }
                $sortMethods = $parsedBuckets !== [] ? $parsedBuckets : false;
            }
        }

        $sortProperties = $base['sort_properties'];
        if (\array_key_exists('sort_properties', $overrides)) {
            $rawProps = $overrides['sort_properties'];
            if ($rawProps === true) {
                $sortProperties = self::DEFAULT_SORT_PROPERTIES_ORDER;
            } elseif ($rawProps === false) {
                $sortProperties = false;
            } elseif (\is_array($rawProps)) {
                /** @var list<PropertySortBucket> $parsedPropBuckets */
                $parsedPropBuckets = [];
                foreach ($rawProps as $bucket) {
                    if (! \is_string($bucket)) {
                        continue;
                    }
                    $lowerBucket = strtolower(trim($bucket));
                    if (isset(self::VALID_PROPERTY_SORT_BUCKETS[$lowerBucket]) && ! \in_array($lowerBucket, $parsedPropBuckets, true)) {
                        /** @var PropertySortBucket $lowerBucket */
                        $parsedPropBuckets[] = $lowerBucket;
                    }
                }
                $sortProperties = $parsedPropBuckets !== [] ? $parsedPropBuckets : false;
            }
        }

        $exclude = $base['exclude'];
        if (\array_key_exists('exclude', $overrides) && \is_array($overrides['exclude'])) {
            /** @var list<string> $exclude */
            $exclude = [];
            foreach ($overrides['exclude'] as $item) {
                if (\is_string($item) && trim($item) !== '') {
                    $normalized = str_replace('\\', '/', trim($item));
                    if (! \in_array($normalized, $exclude, true)) {
                        $exclude[] = $normalized;
                    }
                }
            }
        }

        return [
            'indent_size' => $indentSize,
            'use_tabs' => $useTabs,
            'max_line_length' => $maxLineLength,
            'multiline_semicolon' => $multilineSemicolon,
            'short_closure_space' => $shortClosureSpace,
            'not_operator_space' => $notOperatorSpace,
            'blank_line_between_enum_cases' => $blankLineBetweenEnumCases,
            'blank_line_between_constants' => $blankLineBetweenConstants,
            'blank_line_between_properties' => $blankLineBetweenProperties,
            'multiline_docblocks' => $multilineDocblocks,
            'sort_imports' => $sortImports,
            'new_without_parentheses' => $newWithoutParens,
            'sort_methods' => $sortMethods,
            'sort_properties' => $sortProperties,
            'exclude' => $exclude,
            'primary_constructor_brace' => $primaryConstructorBrace,
            'primary_constructor_body' => $primaryConstructorBody,
        ];
    }

    /**
     * @param FmtConfig $config
     * @param array<string, true> $explicitKeys
     */
    public static function fromConfigArray(array $config, array $explicitKeys = []): self
    {
        return new self(
            tabSize: max(1, min(16, $config['indent_size'])),
            insertSpaces: ! $config['use_tabs'],
            shortClosureSpace: $config['short_closure_space'],
            notOperatorSpace: $config['not_operator_space'],
            blankLineBetweenEnumCases: $config['blank_line_between_enum_cases'],
            blankLineBetweenConstants: $config['blank_line_between_constants'],
            blankLineBetweenProperties: $config['blank_line_between_properties'],
            multilineDocblocks: $config['multiline_docblocks'],
            sortImports: $config['sort_imports'],
            newWithoutParentheses: $config['new_without_parentheses'],
            sortMethods: $config['sort_methods'],
            sortProperties: $config['sort_properties'],
            exclude: $config['exclude'],
            maxLineLength: $config['max_line_length'],
            explicitKeys: $explicitKeys,
            multilineSemicolon: $config['multiline_semicolon'],
            primaryConstructorBrace: $config['primary_constructor_brace'],
            primaryConstructorBody: $config['primary_constructor_body'],
        );
    }

    /**
     * Loads and memoizes `lang.fmt` directly from `$projectRoot/typephp.php` with `filemtime()`
     * invalidation (for LSP servers where `typephp.php` may be edited live).
     */
    public static function forProjectRoot(
        ?string $projectRoot,
        ?int $fallbackTabSize = null,
        ?bool $fallbackInsertSpaces = null,
    ): self {
        if ($projectRoot === null || trim($projectRoot) === '') {
            return new self(
                tabSize: max(1, min(16, $fallbackTabSize ?? 4)),
                insertSpaces: $fallbackInsertSpaces ?? true,
            );
        }

        $normRoot = PathUtil::canonicalize($projectRoot);
        $configFile = $normRoot . '/typephp.php';
        clearstatcache(true, $configFile);
        $mtime = is_file($configFile) ? (@filemtime($configFile) ?: 0) : -1;

        $entry = FormatOptionsCache::get($normRoot);
        if ($entry === null || $entry['mtime'] !== $mtime) {
            $rawFmt = [];
            if ($mtime >= 0) {
                $loaded = @include $configFile;
                if (\is_array($loaded) && \is_array($loaded['lang'] ?? null) && \is_array($loaded['lang']['fmt'] ?? null)) {
                    $rawFmt = $loaded['lang']['fmt'];
                }
            }

            $explicitKeys = [];
            foreach (['indent_size', 'use_tabs', 'max_line_length'] as $key) {
                if (\array_key_exists($key, $rawFmt)) {
                    $explicitKeys[$key] = true;
                }
            }

            $normalized = self::normalizeConfigArray(self::defaultConfigArray(), $rawFmt);
            $entry = [
                'mtime' => $mtime,
                'options' => self::fromConfigArray($normalized, $explicitKeys),
                'explicitIndentSize' => isset($explicitKeys['indent_size']),
                'explicitUseTabs' => isset($explicitKeys['use_tabs']),
            ];
            FormatOptionsCache::set($normRoot, $entry);
        }

        $opts = $entry['options'];

        $effectiveTabSize = (! $entry['explicitIndentSize'] && $fallbackTabSize !== null)
            ? max(1, min(16, $fallbackTabSize))
            : null;
        $effectiveInsertSpaces = (! $entry['explicitUseTabs'] && $fallbackInsertSpaces !== null)
            ? $fallbackInsertSpaces
            : null;

        if ($effectiveTabSize === null && $effectiveInsertSpaces === null) {
            return $opts;
        }

        return $opts->withIndentOverrides($effectiveTabSize, $effectiveInsertSpaces, markExplicit: false);
    }

    public function withIndentOverrides(?int $tabSize = null, ?bool $insertSpaces = null, bool $markExplicit = true): self
    {
        $nextTabSize = $tabSize !== null ? max(1, min(16, $tabSize)) : $this->tabSize;
        $nextInsertSpaces = $insertSpaces ?? $this->insertSpaces;
        $explicit = $this->explicitKeys;
        if ($markExplicit) {
            if ($tabSize !== null) {
                $explicit['indent_size'] = true;
            }
            if ($insertSpaces !== null) {
                $explicit['use_tabs'] = true;
            }
        }

        if (
            $nextTabSize === $this->tabSize
            && $nextInsertSpaces === $this->insertSpaces
            && $explicit === $this->explicitKeys
        ) {
            return $this;
        }

        return new self(
            tabSize: $nextTabSize,
            insertSpaces: $nextInsertSpaces,
            shortClosureSpace: $this->shortClosureSpace,
            notOperatorSpace: $this->notOperatorSpace,
            blankLineBetweenEnumCases: $this->blankLineBetweenEnumCases,
            blankLineBetweenConstants: $this->blankLineBetweenConstants,
            blankLineBetweenProperties: $this->blankLineBetweenProperties,
            multilineDocblocks: $this->multilineDocblocks,
            sortImports: $this->sortImports,
            newWithoutParentheses: $this->newWithoutParentheses,
            sortMethods: $this->sortMethods,
            sortProperties: $this->sortProperties,
            exclude: $this->exclude,
            maxLineLength: $this->maxLineLength,
            explicitKeys: $explicit,
            multilineSemicolon: $this->multilineSemicolon,
            primaryConstructorBrace: $this->primaryConstructorBrace,
            primaryConstructorBody: $this->primaryConstructorBody,
        );
    }

    /**
     * Merges `.editorconfig` settings governing `$filePath` for any key not explicitly
     * set in `typephp.php` `lang.fmt` or via CLI flags.
     */
    public function withEditorConfigForFile(string $filePath): self
    {
        $ec = EditorConfigReader::forFile($filePath);
        if ($ec === []) {
            return $this;
        }

        $nextTabSize = (! isset($this->explicitKeys['indent_size']) && isset($ec['indent_size']))
            ? $ec['indent_size']
            : $this->tabSize;
        $nextInsertSpaces = (! isset($this->explicitKeys['use_tabs']) && isset($ec['use_tabs']))
            ? ! $ec['use_tabs']
            : $this->insertSpaces;
        $nextMaxLineLength = (! isset($this->explicitKeys['max_line_length']) && \array_key_exists('max_line_length', $ec))
            ? $ec['max_line_length']
            : $this->maxLineLength;

        if (
            $nextTabSize === $this->tabSize
            && $nextInsertSpaces === $this->insertSpaces
            && $nextMaxLineLength === $this->maxLineLength
        ) {
            return $this;
        }

        return new self(
            tabSize: $nextTabSize,
            insertSpaces: $nextInsertSpaces,
            shortClosureSpace: $this->shortClosureSpace,
            notOperatorSpace: $this->notOperatorSpace,
            blankLineBetweenEnumCases: $this->blankLineBetweenEnumCases,
            blankLineBetweenConstants: $this->blankLineBetweenConstants,
            blankLineBetweenProperties: $this->blankLineBetweenProperties,
            multilineDocblocks: $this->multilineDocblocks,
            sortImports: $this->sortImports,
            newWithoutParentheses: $this->newWithoutParentheses,
            sortMethods: $this->sortMethods,
            sortProperties: $this->sortProperties,
            exclude: $this->exclude,
            maxLineLength: $nextMaxLineLength,
            explicitKeys: $this->explicitKeys,
            multilineSemicolon: $this->multilineSemicolon,
            primaryConstructorBrace: $this->primaryConstructorBrace,
            primaryConstructorBody: $this->primaryConstructorBody,
        );
    }

    public function withoutImportSorting(): self
    {
        if ($this->sortImports === false) {
            return $this;
        }

        return new self(
            tabSize: $this->tabSize,
            insertSpaces: $this->insertSpaces,
            shortClosureSpace: $this->shortClosureSpace,
            notOperatorSpace: $this->notOperatorSpace,
            blankLineBetweenEnumCases: $this->blankLineBetweenEnumCases,
            blankLineBetweenConstants: $this->blankLineBetweenConstants,
            blankLineBetweenProperties: $this->blankLineBetweenProperties,
            multilineDocblocks: $this->multilineDocblocks,
            sortImports: false,
            newWithoutParentheses: $this->newWithoutParentheses,
            sortMethods: $this->sortMethods,
            sortProperties: $this->sortProperties,
            exclude: $this->exclude,
            maxLineLength: $this->maxLineLength,
            explicitKeys: $this->explicitKeys,
            multilineSemicolon: $this->multilineSemicolon,
            primaryConstructorBrace: $this->primaryConstructorBrace,
            primaryConstructorBody: $this->primaryConstructorBody,
        );
    }

    public function withoutRangeUnsafeTransforms(): self
    {
        if ($this->sortImports === false && $this->sortMethods === false && $this->sortProperties === false) {
            return $this;
        }

        return new self(
            tabSize: $this->tabSize,
            insertSpaces: $this->insertSpaces,
            shortClosureSpace: $this->shortClosureSpace,
            notOperatorSpace: $this->notOperatorSpace,
            blankLineBetweenEnumCases: $this->blankLineBetweenEnumCases,
            blankLineBetweenConstants: $this->blankLineBetweenConstants,
            blankLineBetweenProperties: $this->blankLineBetweenProperties,
            multilineDocblocks: $this->multilineDocblocks,
            sortImports: false,
            newWithoutParentheses: $this->newWithoutParentheses,
            sortMethods: false,
            sortProperties: false,
            exclude: $this->exclude,
            maxLineLength: $this->maxLineLength,
            explicitKeys: $this->explicitKeys,
            multilineSemicolon: $this->multilineSemicolon,
            primaryConstructorBrace: $this->primaryConstructorBrace,
            primaryConstructorBody: $this->primaryConstructorBody,
        );
    }

    public function shouldRemoveNewParentheses(?int $phpVersionId = null): bool
    {
        if (\is_bool($this->newWithoutParentheses)) {
            return $this->newWithoutParentheses;
        }

        return ($phpVersionId ?? \PHP_VERSION_ID) >= 80400;
    }

    public function indentUnit(): string
    {
        return $this->insertSpaces ? str_repeat(' ', max(1, min(16, $this->tabSize))) : "\t";
    }

    public function isPathExcluded(string $filePath, string $projectRoot): bool
    {
        if ($this->exclude === [] || $filePath === '' || $projectRoot === '') {
            return false;
        }

        return ! PathMatcher::isPathIncluded(
            PathUtil::canonicalize($filePath),
            ['**'],
            $this->exclude,
            '',
            PathUtil::canonicalize($projectRoot),
        );
    }

    public function cacheHash(?int $phpVersionId = null): string
    {
        $explicitKeys = array_keys($this->explicitKeys);
        sort($explicitKeys);

        $payload = json_encode([
            'formatter_version' => self::FORMATTER_VERSION,
            'tab_size' => $this->tabSize,
            'insert_spaces' => $this->insertSpaces,
            'max_line_length' => $this->maxLineLength,
            'multiline_semicolon' => $this->multilineSemicolon,
            'primary_constructor_brace' => $this->primaryConstructorBrace,
            'primary_constructor_body' => $this->primaryConstructorBody,
            'short_closure_space' => $this->shortClosureSpace,
            'not_operator_space' => $this->notOperatorSpace,
            'blank_line_between_enum_cases' => $this->blankLineBetweenEnumCases,
            'blank_line_between_constants' => $this->blankLineBetweenConstants,
            'blank_line_between_properties' => $this->blankLineBetweenProperties,
            'multiline_docblocks' => $this->multilineDocblocks,
            'sort_imports' => $this->sortImports,
            'new_without_parentheses' => $this->shouldRemoveNewParentheses($phpVersionId),
            'sort_methods' => $this->sortMethods,
            'sort_properties' => $this->sortProperties,
            'explicit_keys' => $explicitKeys,
        ]);

        return sha1($payload !== false ? $payload : '');
    }
}
