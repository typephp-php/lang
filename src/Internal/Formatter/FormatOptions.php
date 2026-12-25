<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * Immutable formatter configuration with PER-CS 3.1 defaults and mtime-cached project lookup.
 *
 * @phpstan-type FmtConfig array{
 *     indent_size: int,
 *     use_tabs: bool,
 *     short_closure_space: bool,
 *     not_operator_space: bool,
 *     blank_line_between_enum_cases: bool,
 *     multiline_docblocks: bool,
 *     sort_imports: false|'alpha'|'length',
 *     new_without_parentheses: bool|'auto'
 * }
 *
 * @internal
 */
final class FormatOptions
{
    /**
     * @var array<string, array{
     *     mtime: int,
     *     options: self,
     *     explicitIndentSize: bool,
     *     explicitUseTabs: bool
     * }>
     */
    private static array $projectCache = [];

    /**
     * @param false|'alpha'|'length' $sortImports
     * @param bool|'auto' $newWithoutParentheses
     */
    public function __construct(
        public readonly int $tabSize = 4,
        public readonly bool $insertSpaces = true,
        public readonly bool $shortClosureSpace = false,
        public readonly bool $notOperatorSpace = true,
        public readonly bool $blankLineBetweenEnumCases = false,
        public readonly bool $multilineDocblocks = false,
        public readonly false|string $sortImports = false,
        public readonly bool|string $newWithoutParentheses = false,
    ) {
    }

    public static function reset(): void
    {
        self::$projectCache = [];
    }

    /**
     * @return FmtConfig
     */
    public static function defaultConfigArray(): array
    {
        return [
            'indent_size' => 4,
            'use_tabs' => false,
            'short_closure_space' => false,
            'not_operator_space' => true,
            'blank_line_between_enum_cases' => false,
            'multiline_docblocks' => false,
            'sort_imports' => false,
            'new_without_parentheses' => false,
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

        return [
            'indent_size' => $indentSize,
            'use_tabs' => $useTabs,
            'short_closure_space' => $shortClosureSpace,
            'not_operator_space' => $notOperatorSpace,
            'blank_line_between_enum_cases' => $blankLineBetweenEnumCases,
            'multiline_docblocks' => $multilineDocblocks,
            'sort_imports' => $sortImports,
            'new_without_parentheses' => $newWithoutParens,
        ];
    }

    /**
     * @param FmtConfig $config
     */
    public static function fromConfigArray(array $config): self
    {
        return new self(
            tabSize: max(1, min(16, $config['indent_size'])),
            insertSpaces: ! $config['use_tabs'],
            shortClosureSpace: $config['short_closure_space'],
            notOperatorSpace: $config['not_operator_space'],
            blankLineBetweenEnumCases: $config['blank_line_between_enum_cases'],
            multilineDocblocks: $config['multiline_docblocks'],
            sortImports: $config['sort_imports'],
            newWithoutParentheses: $config['new_without_parentheses'],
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

        if (! isset(self::$projectCache[$normRoot]) || self::$projectCache[$normRoot]['mtime'] !== $mtime) {
            $rawFmt = [];
            if ($mtime >= 0) {
                $loaded = @include $configFile;
                if (\is_array($loaded) && \is_array($loaded['lang'] ?? null) && \is_array($loaded['lang']['fmt'] ?? null)) {
                    $rawFmt = $loaded['lang']['fmt'];
                }
            }

            $normalized = self::normalizeConfigArray(self::defaultConfigArray(), $rawFmt);
            self::$projectCache[$normRoot] = [
                'mtime' => $mtime,
                'options' => self::fromConfigArray($normalized),
                'explicitIndentSize' => \array_key_exists('indent_size', $rawFmt),
                'explicitUseTabs' => \array_key_exists('use_tabs', $rawFmt),
            ];
        }

        $entry = self::$projectCache[$normRoot];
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

        return $opts->withIndentOverrides($effectiveTabSize, $effectiveInsertSpaces);
    }

    public function withIndentOverrides(?int $tabSize = null, ?bool $insertSpaces = null): self
    {
        $nextTabSize = $tabSize !== null ? max(1, min(16, $tabSize)) : $this->tabSize;
        $nextInsertSpaces = $insertSpaces ?? $this->insertSpaces;

        if ($nextTabSize === $this->tabSize && $nextInsertSpaces === $this->insertSpaces) {
            return $this;
        }

        return new self(
            tabSize: $nextTabSize,
            insertSpaces: $nextInsertSpaces,
            shortClosureSpace: $this->shortClosureSpace,
            notOperatorSpace: $this->notOperatorSpace,
            blankLineBetweenEnumCases: $this->blankLineBetweenEnumCases,
            multilineDocblocks: $this->multilineDocblocks,
            sortImports: $this->sortImports,
            newWithoutParentheses: $this->newWithoutParentheses,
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
            multilineDocblocks: $this->multilineDocblocks,
            sortImports: false,
            newWithoutParentheses: $this->newWithoutParentheses,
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
}
