<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;

/**
 * Handles class-header syntax extensions (such as primary constructors `class Foo(...)`).
 *
 * @phpstan-import-type RelocatedSlice from TranspilerContext
 * @phpstan-import-type UnpromotedParam from TranspilerContext
 *
 * @phpstan-type ClassHeaderPrescan array{
 *     hasExtendsOrImplements: bool,
 *     hasParentCtorArgs: bool,
 *     parents: list<string>,
 *     aliases: array<string, string>,
 *     declaredAliases: array<string, true>,
 *     duplicateCtorTok: ?PhpToken,
 *     initBlocks: list<array{initTok: PhpToken, braceCheckpoint: array{0: int, 1: int}}>
 * }
 *
 * @internal
 */
interface ClassHeaderFeatureHandler extends TranspilerFeatureHandler
{
    /**
     * Pre-scans a class header construct starting at `$openParenTok` before parameters are emitted.
     *
     * @param array<string, string> $baseAliases
     *
     * @return ClassHeaderPrescan
     */
    public function prescanClassHeader(
        TranspilerContext $ctx,
        string $className,
        PhpToken $openParenTok,
        array $baseAliases,
    ): array;

    /**
     * Validates unpromoted header parameters after inheritance clauses have been scanned.
     *
     * @param list<UnpromotedParam> $unpromotedParams
     * @param array<string, true> $referencedInParentArgs
     * @param array{0: int, 1: int}|null $firstInitBraceCp
     */
    public function validateUnpromotedParams(
        TranspilerContext $ctx,
        array $unpromotedParams,
        ?string $parentName,
        bool $parentArgsDynamic,
        array $referencedInParentArgs,
        ?array $firstInitBraceCp,
    ): void;

    /**
     * Emits class header lowering patches (either stripping the header for `init {}` or lowering
     * the primary constructor directly in-place / relocated).
     *
     * @param list<DocblockTag> $ctorTags
     * @param list<string> $ctorParamNames
     * @param array<string, true> $ctorTypedVars
     * @param RelocatedSlice|null $relocatedParams
     * @param RelocatedSlice|null $relocatedParentArgs
     */
    public function emitClassHeader(
        TranspilerContext $ctx,
        int $declStartOffset,
        bool $hasInitBlock,
        bool $relocated,
        int $ctorOpenPos,
        int $ctorClosePos,
        int $ctorEnd,
        bool $hasSpaceBeforeParen,
        int $bodyOpenPos,
        array $ctorTags,
        array $ctorParamNames,
        array $ctorTypedVars,
        ?array $relocatedParams,
        ?array $relocatedParentArgs,
        ?int $parentArgsStart,
        ?int $parentArgsEnd,
        bool $isBodylessSemi = false,
    ): void;
}
