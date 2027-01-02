<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;

/**
 * 100% regex-free Tier A LSP structural warning checker for valid-but-suspicious `.tphp` constructs:
 * - Shadowed template parameter names (`class Box<T> { function m<T>() }`, `shadowed_template_parameter`)
 * - Missing `import type` targets when the source symbol is resolvable (`unknown_imported_type_alias`)
 *
 * Hard structural errors (`duplicate_template_parameter`, `duplicate_type_alias`, `cyclic_type_alias`)
 * are enforced directly in `Transpiler` as `TranspileError` so runtime/AOT and LSP never disagree.
 *
 * @internal
 */
final class TphpStructureChecker extends TphpWalker
{
    private readonly string $normalizedFilePath;

    private readonly ?string $normalizedProjectRoot;

    /**
     * @var array<string, string>
     */
    private readonly array $openBuffers;

    private string $namespace = '';

    /**
     * @var array<string, string>
     */
    private array $classImports = [];

    /**
     * @var array<string, string>
     */
    private array $functionImports = [];

    /**
     * Stack of enclosing template name sets for shadow detection.
     *
     * @var list<array<string, true>>
     */
    private array $templateScopeStack = [];

    /**
     * Saved `$templateScopeStack` snapshots across anonymous classes (which start a fresh class scope).
     *
     * @var list<list<array<string, true>>>
     */
    private array $anonTemplateStackBackup = [];

    /**
     * Tracks whether each classlike / callable / type-alias frame pushed a template scope.
     *
     * @var list<bool>
     */
    private array $pushedTemplateScopeFlags = [];

    /**
     * @param array<string, string> $openBuffers
     */
    private function __construct(
        string $source,
        string $filePath,
        ?string $projectRoot,
        array $openBuffers,
    ) {
        parent::__construct($source, $filePath);

        $this->normalizedFilePath = $filePath !== '' ? UriMapper::normalizePath($filePath) : '';
        $this->normalizedProjectRoot = $projectRoot !== null && $projectRoot !== ''
            ? UriMapper::normalizePath($projectRoot)
            : null;

        /** @var array<string, string> $normBuffers */
        $normBuffers = [];
        foreach ($openBuffers as $path => $buf) {
            $normBuffers[UriMapper::normalizePath($path)] = $buf;
        }
        $this->openBuffers = $normBuffers;
    }

    /**
     * @param array<string, string> $openBuffers Normalized path => unsaved source text
     *
     * @return list<array<string, mixed>>
     */
    public static function check(
        string $source,
        string $filePath = '',
        ?string $projectRoot = null,
        array $openBuffers = [],
    ): array {
        if ($source === '' || (! str_contains($source, '<') && stripos($source, 'import') === false)) {
            return [];
        }

        $checker = new self($source, $filePath, $projectRoot, $openBuffers);
        $checker->scanBlock(stopAtCloseBrace: false);

        usort($checker->diagnostics, static function (array $a, array $b): int {
            /** @var array{start: array{line: int, character: int}} $ra */
            $ra = $a['range'];
            /** @var array{start: array{line: int, character: int}} $rb */
            $rb = $b['range'];

            if ($ra['start']['line'] !== $rb['start']['line']) {
                return $ra['start']['line'] <=> $rb['start']['line'];
            }

            return $ra['start']['character'] <=> $rb['start']['character'];
        });

        return $checker->diagnostics;
    }

    protected function onNamespaceDeclaration(string $namespace): void
    {
        $this->namespace = $namespace;
        $this->classImports = [];
        $this->functionImports = [];
    }

    protected function onBracedNamespaceExit(): void
    {
        $this->namespace = '';
        $this->classImports = [];
        $this->functionImports = [];
    }

    protected function onFileUse(): bool
    {
        TphpSyntax::consumeFileUseImports($this->stream, $this->classImports, $this->functionImports);

        return true;
    }

    protected function onEnterClassLike(string $name, ?PhpToken $precedingDoc): void
    {
        $this->pushedTemplateScopeFlags[] = false;
    }

    protected function onExitClassLike(): void
    {
        if (array_pop($this->pushedTemplateScopeFlags) === true) {
            array_pop($this->templateScopeStack);
        }
    }

    protected function onEnterAnonymousClass(): void
    {
        $this->anonTemplateStackBackup[] = $this->templateScopeStack;
        $this->templateScopeStack = [];
    }

    protected function onExitAnonymousClass(): void
    {
        $restored = array_pop($this->anonTemplateStackBackup);
        if ($restored !== null) {
            $this->templateScopeStack = $restored;
        }
    }

    protected function onEnterCallable(bool $isStatic, ?PhpToken $precedingDoc): void
    {
        $this->pushedTemplateScopeFlags[] = false;
    }

    protected function onExitCallable(): void
    {
        if (array_pop($this->pushedTemplateScopeFlags) === true) {
            array_pop($this->templateScopeStack);
        }
    }

    protected function onTemplateEntriesCommitted(string $ownerKind, array $entries): void
    {
        $names = $this->checkShadowedTemplates($entries);
        if ($names !== []) {
            $this->templateScopeStack[] = $names;
            if ($this->pushedTemplateScopeFlags !== []) {
                array_pop($this->pushedTemplateScopeFlags);
                $this->pushedTemplateScopeFlags[] = true;
            }
        }
    }

    protected function onEnterTypeAlias(string $aliasName, array $entries): void
    {
        if ($entries !== []) {
            $names = $this->checkShadowedTemplates($entries);
            $this->templateScopeStack[] = $names;
            $this->pushedTemplateScopeFlags[] = true;
        } else {
            $this->pushedTemplateScopeFlags[] = false;
        }
    }

    protected function onExitTypeAlias(): void
    {
        if (array_pop($this->pushedTemplateScopeFlags) === true) {
            array_pop($this->templateScopeStack);
        }
    }

    protected function onImportTypeStatement(
        array $entries,
        ?string $sourceKind,
        ?string $rawTarget,
        ?string $memberName,
        int $sourceStart = 0,
        int $sourceEnd = 0,
    ): void {
        if ($sourceKind === null || $rawTarget === null) {
            return;
        }

        $exported = CompletionEnricher::inspectExportedAliases(
            $sourceKind,
            $rawTarget,
            $memberName,
            $this->namespace,
            $this->classImports,
            $this->functionImports,
            $this->source,
            $this->normalizedFilePath,
            $this->normalizedProjectRoot,
            $this->openBuffers,
        );

        if (! $exported['found']) {
            if (
                $sourceEnd > $sourceStart
                && $sourceKind !== 'function'
                && $this->namespace !== ''
                && str_contains($rawTarget, '\\')
                && ! str_starts_with($rawTarget, '\\')
            ) {
                [$firstSeg] = explode('\\', $rawTarget, 2);
                if (! isset($this->classImports[$firstSeg])) {
                    $rootCheck = CompletionEnricher::inspectExportedAliases(
                        $sourceKind,
                        '\\' . $rawTarget,
                        $memberName,
                        $this->namespace,
                        $this->classImports,
                        $this->functionImports,
                        $this->source,
                        $this->normalizedFilePath,
                        $this->normalizedProjectRoot,
                        $this->openBuffers,
                    );

                    if ($rootCheck['found']) {
                        $useAlias = null;
                        $lowerRoot = strtolower($rawTarget);
                        foreach ($this->classImports as $alias => $importedFqcn) {
                            if (strtolower(ltrim($importedFqcn, '\\')) === $lowerRoot) {
                                $useAlias = $alias;

                                break;
                            }
                        }

                        $resolvedRelative = $this->namespace . '\\' . $rawTarget;
                        $suggestion = $useAlias !== null
                            ? "`{$useAlias}` (already imported via `use`) or `\\{$rawTarget}`"
                            : "`\\{$rawTarget}`";

                        $this->emitWarning(
                            $sourceStart,
                            $sourceEnd,
                            'relative_import_type_target',
                            "'{$rawTarget}' resolves relative to namespace '{$this->namespace}' as '{$resolvedRelative}'; use {$suggestion}",
                        );
                    }
                }
            }

            return;
        }

        $available = array_fill_keys($exported['aliases'], true);
        $displayTarget = $sourceKind === 'function'
            ? ("function '{$rawTarget}'")
            : ($memberName !== null ? "'{$rawTarget}::{$memberName}()'" : "'{$rawTarget}'");

        foreach ($entries as $entry) {
            if (! isset($available[$entry['importedName']])) {
                $this->emitWarning(
                    $entry['importedStart'],
                    $entry['importedEnd'],
                    'unknown_imported_type_alias',
                    "Type alias '{$entry['importedName']}' is not exported by {$displayTarget}",
                );
            }
        }
    }

    /**
     * @param list<array{name: string, startOffset: int, endOffset: int, bound: ?TypeExpression, default: ?TypeExpression}> $entries
     *
     * @return array<string, true>
     */
    private function checkShadowedTemplates(array $entries): array
    {
        /** @var array<string, true> $seenInList */
        $seenInList = [];

        foreach ($entries as $entry) {
            $name = $entry['name'];
            if (isset($seenInList[$name])) {
                continue;
            }
            $seenInList[$name] = true;

            foreach ($this->templateScopeStack as $scope) {
                if (isset($scope[$name])) {
                    $this->emitWarning(
                        $entry['startOffset'],
                        $entry['endOffset'],
                        'shadowed_template_parameter',
                        "Generic type parameter '{$name}' shadows an outer template parameter",
                    );

                    break;
                }
            }
        }

        return $seenInList;
    }

    private function emitWarning(
        int $startOffset,
        int $endOffset,
        string $code,
        string $message,
    ): void {
        $startPos = $this->offsetToUtf16Position($startOffset);
        $endPos = $this->offsetToUtf16Position($endOffset);

        $this->diagnostics[] = [
            'range' => [
                'start' => ['line' => $startPos['line'], 'character' => $startPos['column']],
                'end' => ['line' => $endPos['line'], 'character' => $endPos['column']],
            ],
            'severity' => 2,
            'source' => 'tphp',
            'code' => $code,
            'message' => $message,
        ];
    }
}
