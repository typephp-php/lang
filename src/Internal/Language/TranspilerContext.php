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
 * @phpstan-type TemplatePart array{name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int, line: int}
 * @phpstan-type CallableParamDoc array{type: ?string, isRich: bool, isByRef: bool, isOut: bool, isVariadic: bool, hasDefault: bool, startOffset: ?int, endOffset: ?int, line: int}
 * @phpstan-type ArrowScopeSnapshot array{
 *     templates: array<string, true>,
 *     hasThisScope: bool,
 *     scopeKind: 'file'|'classlike'|'callable'|'hook',
 *     referencedFileAliases: array<string, true>,
 *     typedVars: array<string, true>,
 *     enclosingScopeStartIdx: int,
 *     inheritedOuterVars: array<string, true>
 * }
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

    public function hasThisScope(): bool
    {
        return $this->transpiler->internalHasThisScope();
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

    /**
     * @return array<string, string>
     */
    public function aliasNativeTypes(): array
    {
        return $this->transpiler->internalAliasNativeTypes();
    }

    public function isReservedTypeName(string $lowerName): bool
    {
        return Transpiler::internalIsReservedTypeName($lowerName);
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

    public function scanBlock(bool $stopAtCloseBrace): void
    {
        $this->transpiler->internalScanBlock($stopAtCloseBrace);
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

    /**
     * @param list<string|DocblockTag> $tags
     */
    public function addDocblock(int $declStartOffset, ?PhpToken $existingDoc, array $tags): void
    {
        $this->transpiler->internalAddDocblock($declStartOffset, $existingDoc, $tags);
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
     * @param array<string, true> $templates
     *
     * @return list<string>
     */
    public function parseAliasTemplateHeader(array &$templates, bool $checkDuplicates = true): array
    {
        return $this->transpiler->internalParseAliasTemplateHeader($templates, $checkDuplicates);
    }

    /**
     * @param array<string, true> $localTemplates
     */
    public function registerTypeAlias(
        string $aliasName,
        int $line,
        int $aliasStart,
        int $aliasEnd,
        string $phpDocRhs,
        string $nativeType,
        bool $isGenericAlias,
        array $localTemplates,
        DocblockTag $tag,
    ): void {
        $this->transpiler->internalRegisterTypeAlias(
            $aliasName,
            $line,
            $aliasStart,
            $aliasEnd,
            $phpDocRhs,
            $nativeType,
            $isGenericAlias,
            $localTemplates,
            $tag,
        );
    }

    public function registerImportedTypeAlias(
        string $localName,
        int $line,
        int $localStart,
        int $localEnd,
        DocblockTag $tag,
    ): void {
        $this->transpiler->internalRegisterImportedTypeAlias($localName, $line, $localStart, $localEnd, $tag);
    }

    /**
     * @param array<string, true> $extraExclude
     */
    public function recordUsedFileAliases(string $phpDoc, array $extraExclude = []): void
    {
        $this->transpiler->internalRecordUsedFileAliases($phpDoc, $extraExclude);
    }

    public function resolvePhpDocForCurrentScope(string $phpDoc, int $line): string
    {
        return $this->transpiler->internalResolvePhpDocForCurrentScope($phpDoc, $line);
    }

    public function assertNotReturnOnlyType(TypeExpression $type, string $slotLabel): void
    {
        $this->transpiler->internalAssertNotReturnOnlyType($type, $slotLabel);
    }

    public function markTypedVar(string $varName): void
    {
        $this->transpiler->internalMarkTypedVar($varName);
    }

    public function isEmptyGenericCallArgs(?PhpToken $targetTok = null, bool $isMemberCall = false): bool
    {
        return $this->transpiler->internalIsEmptyGenericCallArgs($targetTok, $isMemberCall);
    }

    public function isFirstClassCallableParens(): bool
    {
        return $this->transpiler->internalIsFirstClassCallableParens();
    }

    /**
     * @param array<string, true> $inheritedOuterVars
     */
    public function enterCapturedBodyScope(int $enclosingScopeStartIdx, array $inheritedOuterVars): void
    {
        $this->transpiler->internalEnterCapturedBodyScope($enclosingScopeStartIdx, $inheritedOuterVars);
    }

    /**
     * @return ArrowScopeSnapshot
     */
    public function snapshotArrowScope(): array
    {
        return $this->transpiler->internalSnapshotArrowScope();
    }

    /**
     * @param array<string, true> $templates
     */
    public function restoreArrowTemplates(array $templates): void
    {
        $this->transpiler->internalRestoreArrowTemplates($templates);
    }

    public function beginShorthandArrowScope(bool $arrowHasThisScope, bool $isTopLevelDecl): void
    {
        $this->transpiler->internalBeginShorthandArrowScope($arrowHasThisScope, $isTopLevelDecl);
    }

    /**
     * @param ArrowScopeSnapshot $snapshot
     */
    public function restoreArrowScope(array $snapshot, bool $isTopLevelDecl): void
    {
        $this->transpiler->internalRestoreArrowScope($snapshot, $isTopLevelDecl);
    }

    /**
     * @param list<TemplatePart> $templateParts
     *
     * @return array{tags: list<DocblockTag>, endOffset: int, duplicateErrors: list<TranspileError>}
     */
    public function parseTemplateDeclarationList(
        bool $allowVariance = true,
        bool $emitPatch = true,
        array &$templateParts = [],
    ): array {
        return $this->transpiler->internalParseTemplateDeclarationList($allowVariance, $emitPatch, $templateParts);
    }

    /**
     * @param array<int, true> $erasedParamIndices
     * @param list<bool> $paramMixedFlags
     * @param list<string> $paramNames
     * @param list<CallableParamDoc>|null $callableParamDocs
     *
     * @return list<DocblockTag>
     */
    public function processParameterList(
        array $erasedParamIndices,
        array &$paramMixedFlags,
        ?string $propertyRichDocType,
        array &$paramNames,
        ?array &$callableParamDocs = null,
    ): array {
        return $this->transpiler->internalProcessParameterList(
            $erasedParamIndices,
            $paramMixedFlags,
            $propertyRichDocType,
            $paramNames,
            $callableParamDocs,
        );
    }

    public function processReturnType(?TypeExpression &$parsedReturnType = null, bool $allowBodylessReturn = true): ?DocblockTag
    {
        return $this->transpiler->internalProcessReturnType($parsedReturnType, $allowBodylessReturn);
    }

    /**
     * @param list<TemplatePart> $templateParts
     * @param list<CallableParamDoc> $paramDocs
     * @param array<string, true> $closureLocalAliases
     */
    public function buildClosureVarSignature(
        string $varName,
        array $templateParts,
        array $paramDocs,
        ?TypeExpression $parsedReturnType,
        bool $isOuterFileScope,
        array $closureLocalAliases = [],
        bool &$trackVarLine = false,
    ): ?DocblockTag {
        return $this->transpiler->internalBuildClosureVarSignature(
            $varName,
            $templateParts,
            $paramDocs,
            $parsedReturnType,
            $isOuterFileScope,
            $closureLocalAliases,
            $trackVarLine,
        );
    }

    /**
     * @param list<string|DocblockTag> $tags
     */
    public function appendHoistedFileAliases(array &$tags): void
    {
        $this->transpiler->internalAppendHoistedFileAliases($tags);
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
