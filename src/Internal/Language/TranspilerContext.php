<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;

/**
 * Lightweight per-pass facade exposing `Transpiler`'s flat state and helpers to modular
 * feature handlers without closure allocations or reference-boxed scope arrays.
 *
 * @phpstan-type RelativeRelocation array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}
 * @phpstan-type RelocatedSlice array{code: string, relocations: list<RelativeRelocation>}
 * @phpstan-type UnpromotedParam array{name: string, line: int, startOffset: int, endOffset: int}
 *
 * @internal
 */
final class TranspilerContext
{
    /**
     * Feature-owned transient state keyed by feature constant (e.g. `PrimaryConstructorFeature::STATE_KEY`).
     *
     * @var array<string, mixed>
     */
    private array $featureState = [];

    public function __construct(
        private readonly Transpiler $transpiler,
    ) {
    }

    public function stream(): TokenStream
    {
        return $this->transpiler->internalStream();
    }

    public function patches(): PatchSet
    {
        return $this->transpiler->internalPatches();
    }

    public function source(): string
    {
        return $this->transpiler->internalSource();
    }

    public function nl(): string
    {
        return $this->transpiler->internalNl();
    }

    public function isLspMode(): bool
    {
        return $this->transpiler->internalIsLspMode();
    }

    /**
     * @return 'file'|'classlike'|'callable'|'hook'
     */
    public function scopeKind(): string
    {
        return $this->transpiler->internalScopeKind();
    }

    /**
     * @return 'class'|'interface'|'trait'|'enum'|null
     */
    public function currentClassKind(): ?string
    {
        return $this->transpiler->internalCurrentClassKind();
    }

    public function isInAnonymousClass(): bool
    {
        return $this->transpiler->internalInAnonymousClass();
    }

    public function namespaceName(): string
    {
        return $this->transpiler->internalNamespace();
    }

    /**
     * @return array<string, string>
     */
    public function useImports(): array
    {
        return $this->transpiler->internalUseImports();
    }

    /**
     * @return array<string, true>
     */
    public function templates(): array
    {
        return $this->transpiler->internalTemplates();
    }

    public function getFeatureState(string $key): mixed
    {
        return $this->featureState[$key] ?? null;
    }

    public function setFeatureState(string $key, mixed $value): void
    {
        if ($value === null) {
            unset($this->featureState[$key]);

            return;
        }

        $this->featureState[$key] = $value;
    }

    public function reportOrThrow(TranspileError $error): void
    {
        $this->transpiler->internalReportOrThrow($error);
    }

    public function replacePreservingLines(int $startOffset, int $endOffset, string $replacement): void
    {
        $this->transpiler->internalReplacePreservingLines($startOffset, $endOffset, $replacement);
    }

    public function needsBoundarySpace(int $startOffset, int $endOffset): bool
    {
        return $this->transpiler->internalNeedsBoundarySpace($startOffset, $endOffset);
    }

    public function scanArrowBody(?int &$lastExprEndOffset = null): void
    {
        $this->transpiler->internalScanArrowBody($lastExprEndOffset);
    }

    /**
     * @param list<DocblockTag> $tags
     *
     * @return array{text: string, relocations: list<RelativeRelocation>}
     */
    public function buildSynthesizedDocblock(array $tags, string $memberIndent): array
    {
        return $this->transpiler->internalBuildSynthesizedDocblock($tags, $memberIndent);
    }

    public function collapsePhpSliceToSingleLine(string $phpSlice): string
    {
        return $this->transpiler->internalCollapsePhpSliceToSingleLine($phpSlice);
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $baseAliases
     * @param array<string, true> $declaredNames
     *
     * @return array<string, string>
     */
    public function prescanScopeAliasNatives(array $templates, array $baseAliases, array &$declaredNames = []): array
    {
        return $this->transpiler->internalPrescanScopeAliasNatives($templates, $baseAliases, $declaredNames);
    }

    /**
     * Runs the active `init { ... }` body inside a fresh callable scope, saving and restoring
     * all transpiler scope fields in a `finally` block.
     *
     * @param list<string> $inheritedOuterParamNames
     * @param array<string, true> $seededTypedVars
     * @param list<DocblockTag> $prependTags
     */
    public function runInInitBlockScope(
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $inheritedOuterParamNames,
        array $seededTypedVars,
        array $prependTags,
    ): void {
        $this->transpiler->internalRunInInitBlockScope(
            $declStartOffset,
            $existingDoc,
            $inheritedOuterParamNames,
            $seededTypedVars,
            $prependTags,
        );
    }

    public function shouldDiscardShortBodyReturn(?TypeExpression $parsedReturnType): bool
    {
        return $this->transpiler->internalShouldDiscardShortBodyReturn($parsedReturnType);
    }
}
