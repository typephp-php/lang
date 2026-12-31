<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\PrimaryConstructor;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Features\InitBlock\InitBlockSyntax;
use TypePHP\Lang\Internal\Language\ClassHeaderFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\ClosureCaptureScanner;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

/**
 * Lowers primary constructor declarations (`class Foo(...) [extends Parent(...)] {}` or `;`)
 * either in-place (exact 1:1 lines), relocated after `{`, or handed off to `InitBlock`
 * via `PrimaryConstructorState`.
 *
 * @phpstan-import-type RelativeRelocation from TranspilerContext
 * @phpstan-import-type RelocatedSlice from TranspilerContext
 * @phpstan-import-type UnpromotedParam from TranspilerContext
 * @phpstan-import-type ClassHeaderPrescan from ClassHeaderFeatureHandler
 *
 * @internal
 */
final class PrimaryConstructorTranspiler implements ClassHeaderFeatureHandler
{
    /**
     * @param array<string, string> $baseAliases
     *
     * @return ClassHeaderPrescan
     *
     * @throws TranspileError
     */
    public function prescanClassHeader(
        TranspilerContext $ctx,
        string $className,
        PhpToken $openParenTok,
        array $baseAliases,
    ): array {
        $stream = $ctx->stream();
        $cp = $stream->checkpoint();

        try {
            if (! $stream->skipBalanced('(', ')')) {
                throw new TranspileError(
                    'Unclosed `(` in primary constructor',
                    $stream->sourceFile(),
                    $openParenTok->line,
                    'unclosed_primary_constructor',
                    $openParenTok->pos,
                    $openParenTok->pos + 1,
                );
            }

            $stream->skipTrivia();
            $afterParen = $stream->current();
            if ($afterParen !== null && TphpSyntax::isGenericOpenToken($afterParen)) {
                throw new TranspileError(
                    "Generic type parameters `<...>` must be declared before primary constructor `(...)` (use `class {$className}<...>(...)`)",
                    $stream->sourceFile(),
                    $afterParen->line,
                    'invalid_primary_constructor_order',
                    $afterParen->pos,
                    $afterParen->pos + \strlen($afterParen->text),
                );
            }

            $hasExtendsOrImplements = false;
            $hasParentCtorArgs = false;
            /** @var list<string> $parents */
            $parents = [];

            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr) || $curr->text === ';') {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $isExtends = $curr->id === \T_EXTENDS;
                    $hasExtendsOrImplements = true;
                    $stream->advance();

                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $pTok = $stream->current();
                        if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                            break;
                        }
                        $parentName = $pTok->text;
                        $parents[] = HierarchySymbolScanner::resolveName($parentName, $ctx->namespaceName(), $ctx->useImports());
                        $stream->advance();

                        if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                            TphpSyntax::skipAngles($stream);
                        }

                        $stream->skipTrivia();
                        if ($stream->currentText() === '(') {
                            /** @var PhpToken $argOpen */
                            $argOpen = $stream->current();
                            if (! $isExtends) {
                                throw new TranspileError(
                                    "Interface '{$parentName}' cannot receive constructor arguments in `implements`",
                                    $stream->sourceFile(),
                                    $argOpen->line,
                                    'invalid_implements_constructor_args',
                                    $argOpen->pos,
                                    $argOpen->pos + 1,
                                );
                            }
                            $hasParentCtorArgs = true;
                            if (! $stream->skipBalanced('(', ')')) {
                                throw new TranspileError(
                                    "Unclosed `(` in parent constructor arguments for `extends {$parentName}(...)`",
                                    $stream->sourceFile(),
                                    $argOpen->line,
                                    'unclosed_parent_constructor_args',
                                    $argOpen->pos,
                                    $argOpen->pos + 1,
                                );
                            }
                            $stream->skipTrivia();
                        }

                        if ($stream->currentText() === ',') {
                            $stream->advance();

                            continue;
                        }

                        break;
                    }

                    continue;
                }

                break;
            }

            $stream->skipTrivia();
            $bodyTok = $stream->current();
            if ($bodyTok !== null && $bodyTok->text === ';') {
                return [
                    'hasExtendsOrImplements' => $hasExtendsOrImplements,
                    'hasParentCtorArgs' => $hasParentCtorArgs,
                    'parents' => $parents,
                    'aliases' => $baseAliases,
                    'declaredAliases' => [],
                    'duplicateCtorTok' => null,
                    'initBlocks' => [],
                ];
            }
            if ($bodyTok === null || ! TokenStream::isOpenBrace($bodyTok)) {
                $errTok = $bodyTok ?? $openParenTok;

                throw new TranspileError(
                    "Expected `{` or `;` to open or terminate body of class '{$className}'",
                    $stream->sourceFile(),
                    $errTok->line,
                    'missing_class_body',
                    $errTok->pos,
                    $errTok->pos + \strlen($errTok->text),
                );
            }

            $bodyCp = $stream->checkpoint();
            /** @var array<string, true> $declaredAliases */
            $declaredAliases = [];
            $aliases = $ctx->prescanScopeAliasNatives($ctx->templates(), $baseAliases, $declaredAliases);
            $stream->rollback($bodyCp);
            $duplicateCtorTok = PrimaryConstructorSyntax::findDirectConstructorToken($stream);
            $stream->rollback($bodyCp);
            $initBlocks = InitBlockSyntax::findDirectInitBlocks($stream);

            return [
                'hasExtendsOrImplements' => $hasExtendsOrImplements,
                'hasParentCtorArgs' => $hasParentCtorArgs,
                'parents' => $parents,
                'aliases' => $aliases,
                'declaredAliases' => $declaredAliases,
                'duplicateCtorTok' => $duplicateCtorTok,
                'initBlocks' => $initBlocks,
            ];
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * @param list<UnpromotedParam> $unpromotedParams
     * @param array<string, true> $referencedInParentArgs
     * @param array{0: int, 1: int}|null $firstInitBraceCp
     *
     * @throws TranspileError
     */
    public function validateUnpromotedParams(
        TranspilerContext $ctx,
        array $unpromotedParams,
        ?string $parentName,
        bool $parentArgsDynamic,
        array $referencedInParentArgs,
        ?array $firstInitBraceCp,
    ): void {
        if ($parentArgsDynamic) {
            return;
        }

        $stream = $ctx->stream();
        /** @var array<string, true> $available */
        $available = [];
        foreach ($unpromotedParams as $param) {
            $available[$param['name']] = true;
        }

        $referenced = $referencedInParentArgs;

        if ($firstInitBraceCp !== null) {
            $cp = $stream->checkpoint();

            try {
                $stream->rollback($firstInitBraceCp);
                if (ClosureCaptureScanner::hasDynamicVarAccessInBraceBody($stream)) {
                    return;
                }
                foreach (ClosureCaptureScanner::findReferencedVarsInBraceBody($stream, $available) as $varName => $_) {
                    $referenced[$varName] = true;
                }
            } finally {
                $stream->rollback($cp);
            }
        }

        $hasInit = $firstInitBraceCp !== null;

        foreach ($unpromotedParams as $param) {
            if (isset($referenced[$param['name']])) {
                continue;
            }

            if ($parentName !== null && ! $hasInit) {
                $message = "Primary constructor parameter '{$param['name']}' is not promoted and is not forwarded to `extends {$parentName}(...)`; add a visibility modifier (e.g. `public`) or pass it to `{$parentName}(...)`";
            } elseif ($parentName !== null) {
                $message = "Primary constructor parameter '{$param['name']}' is not promoted and is not used in `extends {$parentName}(...)` or `init {}`; add a visibility modifier (e.g. `public`) or use it in `{$parentName}(...)` or `init {}`";
            } else {
                $message = "Primary constructor parameter '{$param['name']}' is not promoted and is not used in `init {}`; add a visibility modifier (e.g. `public`) or use it in `init {}`";
            }

            $ctx->reportOrThrow(new TranspileError(
                $message,
                $stream->sourceFile(),
                $param['line'],
                'unused_primary_constructor_param',
                $param['startOffset'],
                $param['endOffset'],
            ));
        }
    }

    /**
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
    ): void {
        if ($hasInitBlock && $relocatedParams !== null) {
            $this->stripHeaderForInit(
                $ctx,
                $ctorOpenPos,
                $ctorEnd,
                $relocatedParams['code'],
                $relocatedParentArgs !== null ? $relocatedParentArgs['code'] : null,
                $parentArgsStart,
                $parentArgsEnd,
            );
            $ctx->setFeatureState(
                PrimaryConstructorFeature::STATE_KEY,
                new PrimaryConstructorState(
                    $ctorTags,
                    $ctorParamNames,
                    $ctorTypedVars,
                    $relocatedParams,
                    $relocatedParentArgs,
                    emitted: false,
                ),
            );

            return;
        }

        $this->emitConstructorPatches(
            $ctx,
            $declStartOffset,
            $relocated,
            $ctorOpenPos,
            $ctorClosePos,
            $ctorEnd,
            $hasSpaceBeforeParen,
            $bodyOpenPos,
            $ctorTags,
            $relocatedParams,
            $relocatedParentArgs,
            $parentArgsStart,
            $parentArgsEnd,
            $isBodylessSemi,
        );
    }

    /**
     * @param list<DocblockTag> $ctorTags
     * @param RelocatedSlice|null $relocatedParams
     * @param RelocatedSlice|null $relocatedParentArgs
     */
    private function emitConstructorPatches(
        TranspilerContext $ctx,
        int $declStartOffset,
        bool $relocated,
        int $ctorOpenPos,
        int $ctorClosePos,
        int $ctorEnd,
        bool $hasSpaceBeforeParen,
        int $bodyOpenPos,
        array $ctorTags,
        ?array $relocatedParams,
        ?array $relocatedParentArgs,
        ?int $parentArgsStart,
        ?int $parentArgsEnd,
        bool $isBodylessSemi = false,
    ): void {
        $source = $ctx->source();
        $nl = $ctx->nl();
        $patches = $ctx->patches();
        $lspMode = $ctx->isLspMode();

        $classIndent = $lspMode ? TphpSyntax::extractLineIndent($source, $declStartOffset) : '';
        $memberIndent = $lspMode ? ($classIndent . '    ') : '';
        $doc = $ctx->buildSynthesizedDocblock($ctorTags, $memberIndent);

        if (! $relocated) {
            if ($lspMode) {
                $prefix = $nl . $classIndent . '{' . $nl . $memberIndent;
                $docOffset = \strlen($prefix);
                $replacement = $prefix . $doc['text'] . 'public function __construct(';
            } else {
                $prefix = ($hasSpaceBeforeParen ? '{ ' : ' { ');
                $docOffset = \strlen($prefix);
                $replacement = $prefix . $doc['text'] . 'public function __construct(';
            }

            /** @var list<RelativeRelocation> $openRels */
            $openRels = [];
            foreach ($doc['relocations'] as $rel) {
                $openRels[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $docOffset + $rel['relGenStart'],
                    'relGenEnd' => $docOffset + $rel['relGenEnd'],
                ];
            }

            $patches->add($ctorOpenPos, $ctorOpenPos + 1, $replacement, $openRels);
            $patches->add($ctorClosePos, $ctorClosePos + 1, ') {}');
            if ($isBodylessSemi) {
                if ($lspMode) {
                    $bodyReplacement = $nl . $classIndent . '}';
                } else {
                    $prevBeforeSemi = $bodyOpenPos > 0 ? $source[$bodyOpenPos - 1] : '';
                    $bodyReplacement = ($prevBeforeSemi !== '' && $prevBeforeSemi !== ' ' && $prevBeforeSemi !== "\t" && $prevBeforeSemi !== "\n" && $prevBeforeSemi !== "\r")
                        ? ' }'
                        : '}';
                }
                $patches->add($bodyOpenPos, $bodyOpenPos + 1, $bodyReplacement);

                return;
            }

            $nextAfterBrace = $source[$bodyOpenPos + 1] ?? '';
            $braceReplacement = ($ctorClosePos + 1 === $bodyOpenPos && $nextAfterBrace === '}') ? ' ' : '';
            $patches->add($bodyOpenPos, $bodyOpenPos + 1, $braceReplacement);

            return;
        }

        $paramsCode = $relocatedParams !== null ? $relocatedParams['code'] : '()';
        $parentArgsCode = $relocatedParentArgs !== null ? $relocatedParentArgs['code'] : null;

        if (! $lspMode) {
            $squishedParams = $ctx->collapsePhpSliceToSingleLine($paramsCode);
            $squishedParentArgs = $parentArgsCode !== null
                ? $ctx->collapsePhpSliceToSingleLine($parentArgsCode)
                : null;

            $ctorBody = $squishedParentArgs !== null
                ? (' { parent::__construct' . $squishedParentArgs . '; }')
                : ' {}';
            $nextAfterBrace = $source[$bodyOpenPos + 1] ?? '';
            $trailingSpace = ($nextAfterBrace !== '' && $nextAfterBrace !== ' ' && $nextAfterBrace !== "\t" && $nextAfterBrace !== "\n" && $nextAfterBrace !== "\r")
                ? ' '
                : '';
            $insertion = $isBodylessSemi
                ? ('{ ' . $doc['text'] . 'public function __construct' . $squishedParams . $ctorBody . ' }')
                : (' ' . $doc['text'] . 'public function __construct' . $squishedParams . $ctorBody . $trailingSpace);

            $stream = $ctx->stream();
            $ctorOrigNewlines = substr_count($stream->slice($ctorOpenPos, $ctorEnd), "\n");
            $parentOrigNewlines = ($parentArgsStart !== null && $parentArgsEnd !== null)
                ? substr_count($stream->slice($parentArgsStart, $parentArgsEnd), "\n")
                : 0;
            $remainingBudget = substr_count($insertion, "\n");

            $ctorKeepNewlines = max(0, $ctorOrigNewlines - $remainingBudget);
            $remainingBudget = max(0, $remainingBudget - ($ctorOrigNewlines - $ctorKeepNewlines));
            $parentKeepNewlines = max(0, $parentOrigNewlines - $remainingBudget);

            $patches->add(
                $ctorOpenPos,
                $ctorEnd,
                $ctorKeepNewlines > 0
                    ? str_repeat($nl, $ctorKeepNewlines)
                    : ($ctx->needsBoundarySpace($ctorOpenPos, $ctorEnd) ? ' ' : ''),
            );

            if ($parentArgsStart !== null && $parentArgsEnd !== null) {
                $patches->add(
                    $parentArgsStart,
                    $parentArgsEnd,
                    $parentKeepNewlines > 0
                        ? str_repeat($nl, $parentKeepNewlines)
                        : ($ctx->needsBoundarySpace($parentArgsStart, $parentArgsEnd) ? ' ' : ''),
                );
            }

            if ($isBodylessSemi) {
                $prevBeforeSemi = $bodyOpenPos > 0 ? $source[$bodyOpenPos - 1] : '';
                $parentEmittedNewlineAtSemi = $parentArgsEnd === $bodyOpenPos && $parentKeepNewlines > 0;
                $leadingSpace = (! $parentEmittedNewlineAtSemi && $prevBeforeSemi !== '' && $prevBeforeSemi !== ' ' && $prevBeforeSemi !== "\t" && $prevBeforeSemi !== "\n" && $prevBeforeSemi !== "\r")
                    ? ' '
                    : '';
                $patches->add($bodyOpenPos, $bodyOpenPos + 1, $leadingSpace . $insertion);

                return;
            }

            $patches->add($bodyOpenPos + 1, $bodyOpenPos + 1, $insertion);

            return;
        }

        $ctx->replacePreservingLines($ctorOpenPos, $ctorEnd, '');
        if ($parentArgsStart !== null && $parentArgsEnd !== null) {
            $ctx->replacePreservingLines($parentArgsStart, $parentArgsEnd, '');
        }

        /** @var list<RelativeRelocation> $relocations */
        $relocations = [];
        $buf = ($isBodylessSemi ? ($nl . $classIndent . '{') : '') . $nl . $memberIndent;

        $docOffset = \strlen($buf);
        $buf .= $doc['text'];
        foreach ($doc['relocations'] as $rel) {
            $relocations[] = [
                'srcStart' => $rel['srcStart'],
                'srcEnd' => $rel['srcEnd'],
                'relGenStart' => $docOffset + $rel['relGenStart'],
                'relGenEnd' => $docOffset + $rel['relGenEnd'],
            ];
        }

        $buf .= 'public function __construct';
        $paramsOffset = \strlen($buf);
        $buf .= $paramsCode;
        if ($relocatedParams !== null) {
            foreach ($relocatedParams['relocations'] as $rel) {
                $relocations[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $paramsOffset + $rel['relGenStart'],
                    'relGenEnd' => $paramsOffset + $rel['relGenEnd'],
                ];
            }
        }

        if ($relocatedParentArgs !== null) {
            $buf .= ' { parent::__construct';
            $argsOffset = \strlen($buf);
            $buf .= $relocatedParentArgs['code'];
            foreach ($relocatedParentArgs['relocations'] as $rel) {
                $relocations[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $argsOffset + $rel['relGenStart'],
                    'relGenEnd' => $argsOffset + $rel['relGenEnd'],
                ];
            }
            $buf .= '; }';
        } else {
            $buf .= ' {}';
        }

        if ($isBodylessSemi) {
            $patches->add($bodyOpenPos, $bodyOpenPos + 1, $buf . $nl . $classIndent . '}', $relocations);

            return;
        }

        $patches->add($bodyOpenPos + 1, $bodyOpenPos + 1, $buf, $relocations);
    }

    /**
     * Strips primary constructor `(...)` and optional `extends Parent(...)` from the class header
     * while preserving exact line counts when lowering into an `init { ... }` block.
     */
    private function stripHeaderForInit(
        TranspilerContext $ctx,
        int $ctorOpenPos,
        int $ctorEnd,
        string $paramsCode,
        ?string $parentArgsCode,
        ?int $parentArgsStart,
        ?int $parentArgsEnd,
    ): void {
        if ($ctx->isLspMode()) {
            $ctx->replacePreservingLines($ctorOpenPos, $ctorEnd, '');
            if ($parentArgsStart !== null && $parentArgsEnd !== null) {
                $ctx->replacePreservingLines($parentArgsStart, $parentArgsEnd, '');
            }

            return;
        }

        $nl = $ctx->nl();
        $stream = $ctx->stream();
        $patches = $ctx->patches();

        $squishedParams = $ctx->collapsePhpSliceToSingleLine($paramsCode);
        $squishedParentArgs = $parentArgsCode !== null
            ? $ctx->collapsePhpSliceToSingleLine($parentArgsCode)
            : null;

        $ctorOrigNewlines = substr_count($stream->slice($ctorOpenPos, $ctorEnd), "\n");
        $parentOrigNewlines = ($parentArgsStart !== null && $parentArgsEnd !== null)
            ? substr_count($stream->slice($parentArgsStart, $parentArgsEnd), "\n")
            : 0;
        $remainingBudget = substr_count($squishedParams, "\n")
            + ($squishedParentArgs !== null ? substr_count($squishedParentArgs, "\n") : 0);

        $ctorKeepNewlines = max(0, $ctorOrigNewlines - $remainingBudget);
        $remainingBudget = max(0, $remainingBudget - ($ctorOrigNewlines - $ctorKeepNewlines));
        $parentKeepNewlines = max(0, $parentOrigNewlines - $remainingBudget);

        $patches->add(
            $ctorOpenPos,
            $ctorEnd,
            $ctorKeepNewlines > 0
                ? str_repeat($nl, $ctorKeepNewlines)
                : ($ctx->needsBoundarySpace($ctorOpenPos, $ctorEnd) ? ' ' : ''),
        );

        if ($parentArgsStart !== null && $parentArgsEnd !== null) {
            $patches->add(
                $parentArgsStart,
                $parentArgsEnd,
                $parentKeepNewlines > 0
                    ? str_repeat($nl, $parentKeepNewlines)
                    : ($ctx->needsBoundarySpace($parentArgsStart, $parentArgsEnd) ? ' ' : ''),
            );
        }
    }
}
