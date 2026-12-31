<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\FeatureRegistry;
use TypePHP\Lang\Internal\Language\WalkerContext;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;
use TypePHP\Lang\Internal\Util\Utf16;

/**
 * Shared recursive-descent `.tphp` grammar walker for LSP analyzers
 * (`GenericArityChecker`, `UnusedTemplateChecker`, and future Tier A linters).
 *
 * @phpstan-type TemplateHeaderEntry array{
 *     name: string,
 *     startOffset: int,
 *     endOffset: int,
 *     bound: ?TypeExpression,
 *     default: ?TypeExpression
 * }
 *
 * @internal
 */
abstract class TphpWalker
{
    protected readonly TokenStream $stream;

    /**
     * @var 'file'|'classlike'|'callable'|'hook'
     */
    protected string $scopeKind = 'file';

    /**
     * @var array<string, true>
     */
    protected array $templates = [];

    /**
     * @var array<string, string>
     */
    protected array $dummyAliasNatives = [];

    /**
     * @var list<array<string, mixed>>
     */
    protected array $diagnostics = [];

    private const array COMPOUND_ASSIGN_TOKENS = [
        \T_COALESCE_EQUAL => true,
        \T_PLUS_EQUAL => true,
        \T_MINUS_EQUAL => true,
        \T_MUL_EQUAL => true,
        \T_DIV_EQUAL => true,
        \T_MOD_EQUAL => true,
        \T_CONCAT_EQUAL => true,
        \T_AND_EQUAL => true,
        \T_OR_EQUAL => true,
        \T_XOR_EQUAL => true,
        \T_SL_EQUAL => true,
        \T_SR_EQUAL => true,
        \T_POW_EQUAL => true,
    ];

    /**
     * @var 'function'|'closure'|'arrow'
     */
    protected string $callableKind = 'function';

    protected int $lastMemberOpIdx = -1;

    protected bool $inBracelessControl = false;

    private bool $inInterface = false;

    /**
     * Lazily computed line start byte offsets (only allocated if diagnostics are emitted).
     *
     * @var list<int>|null
     */
    private ?array $lineStarts = null;

    protected function __construct(
        protected readonly string $source,
        string $filePath = '',
    ) {
        $this->stream = TokenStream::fromSource($source, $filePath);
        $this->walkerContext = new WalkerContext($this);
    }

    private readonly WalkerContext $walkerContext;

    /**
     * @internal
     */
    public function internalStream(): TokenStream
    {
        return $this->stream;
    }

    /**
     * @return 'file'|'classlike'|'callable'|'hook'
     *
     * @internal
     */
    public function internalScopeKind(): string
    {
        return $this->scopeKind;
    }

    /**
     * @internal
     */
    public function internalRunInInitBlockScope(?PhpToken $precedingDoc): void
    {
        $prevScopeKind = $this->scopeKind;
        $prevCallableKind = $this->callableKind;
        $this->scopeKind = 'callable';
        $this->callableKind = 'function';
        $this->onEnterInitBlock($precedingDoc);

        try {
            $this->stream->advance();
            $this->scanBlock(stopAtCloseBrace: true);
        } finally {
            $this->onExitInitBlock();
            $this->scopeKind = $prevScopeKind;
            $this->callableKind = $prevCallableKind;
        }
    }

    protected function skipTrivia(): void
    {
        $this->stream->skipTrivia();
    }

    protected function onNamespaceDeclaration(string $namespace): void
    {
    }

    protected function onBracedNamespaceExit(): void
    {
    }

    protected function onFileUse(): bool
    {
        return false;
    }

    protected function onEnterClassLike(string $name, ?PhpToken $precedingDoc): void
    {
    }

    protected function onAfterClassLikeTemplates(?PhpToken $precedingDoc): void
    {
    }

    protected function onClassLikeParent(bool $isExtends, string $rawParentName): void
    {
    }

    protected function onBeforeClassLikeBody(): void
    {
    }

    protected function onClassLikeBodyOpened(bool $isNonEmpty): void
    {
    }

    protected function onExitClassLike(): void
    {
    }

    protected function onEnterAnonymousClass(): void
    {
    }

    protected function onBeforeAnonymousClassBody(): void
    {
    }

    protected function onExitAnonymousClass(): void
    {
    }

    protected function onEnterCallable(bool $isStatic, ?PhpToken $precedingDoc): void
    {
    }

    protected function onAfterCallableTemplates(?PhpToken $precedingDoc): void
    {
    }

    protected function onBeforeCallableSignature(): void
    {
    }

    protected function onExitCallable(): void
    {
    }

    protected function onPrimaryConstructorParamsFinished(): void
    {
    }

    protected function onEnterInitBlock(?PhpToken $precedingDoc): void
    {
    }

    protected function onExitInitBlock(): void
    {
    }

    /**
     * @param 'classlike'|'callable' $ownerKind
     * @param list<TemplateHeaderEntry> $entries
     */
    protected function onTemplateEntriesCommitted(string $ownerKind, array $entries): void
    {
    }

    /**
     * @param list<TemplateHeaderEntry> $entries
     */
    protected function onEnterTypeAlias(string $aliasName, array $entries): void
    {
    }

    protected function onExitTypeAlias(): void
    {
    }

    /**
     * @param list<string> $localNames
     */
    protected function onImportTypeNames(array $localNames): void
    {
    }

    /**
     * @param list<array{
     *     importedName: string,
     *     importedStart: int,
     *     importedEnd: int,
     *     localName: string,
     *     localStart: int,
     *     localEnd: int
     * }> $entries
     * @param 'class'|'method'|'function'|null $sourceKind
     */
    protected function onImportTypeStatement(
        array $entries,
        ?string $sourceKind,
        ?string $rawTarget,
        ?string $memberName,
    ): void {
    }

    protected function onTypeExpression(TypeExpression $expr): void
    {
    }

    /**
     * @param 'classlike'|'trait_use'|'new'|'static_call'|'member_call'|'direct_call' $context
     * @param list<string> $phpDocArgs
     */
    protected function onGenericArgs(
        string $context,
        ?string $rawTarget,
        ?string $memberName,
        array $phpDocArgs,
        int $genStart,
        int $genEnd,
    ): void {
    }

    /**
     * @param list<string> $phpDocArgs
     */
    protected function onMutatesGenericArgs(bool $isStatic, array $phpDocArgs, int $genStart, int $genEnd): void
    {
    }

    protected function onMutatesType(?TypeExpression $expr): void
    {
    }

    protected function onEnterNestedBlock(): void
    {
    }

    protected function onExitNestedBlock(): void
    {
    }

    protected function onStatementEnd(): void
    {
    }

    protected function onParameterDeclared(string $varName, ?TypeExpression $type): void
    {
    }

    /**
     * @param list<string> $varNames
     */
    protected function onTypedLocalDeclared(array $varNames, TypeExpression $type, bool $hasInitializer): void
    {
    }

    protected function onVariableAssigned(string $varName, int $rhsStartIdx, bool $isConditional): void
    {
    }

    protected function onVariableInvalidated(string $varName): void
    {
    }

    /**
     * @param list<string> $byValueVars
     */
    protected function onCallableUseCapture(array $byValueVars): void
    {
    }

    protected function scanBlock(bool $stopAtCloseBrace): void
    {
        $stream = $this->stream;
        $prevBraceless = $this->inBracelessControl;
        $this->inBracelessControl = false;

        $atStatementStart = true;
        $expectingCaseColon = false;
        $caseParenDepth = 0;
        $caseBracketDepth = 0;
        $caseTernaryDepth = 0;
        $expectingControlParen = false;
        $controlParenDepth = 0;
        $expectingForeachParen = false;
        $foreachParenDepth = 0;
        $inForeachAs = false;

        try {
            while (! $stream->eof()) {
                $this->skipTrivia();
                $tok = $stream->current();
                if ($tok === null) {
                    break;
                }

                if ($stopAtCloseBrace && TokenStream::isCloseBrace($tok)) {
                    $this->onStatementEnd();
                    $stream->advance();

                    return;
                }

                if ($tok->id === \T_ATTRIBUTE) {
                    $stream->skipAttributeGroups();

                    continue;
                }

                if ($this->scopeKind === 'file' && $tok->id === \T_NAMESPACE) {
                    $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                    if ($parsedNs !== null) {
                        $this->onNamespaceDeclaration($parsedNs);
                        $atStatementStart = true;

                        $stream->skipTrivia();
                        $afterNs = $stream->current();
                        if ($afterNs !== null && TokenStream::isOpenBrace($afterNs)) {
                            $stream->advance();
                            $this->scanBlock(stopAtCloseBrace: true);
                            $this->onBracedNamespaceExit();
                        }

                        continue;
                    }
                }

                if ($this->scopeKind === 'file' && $tok->id === \T_USE && $this->onFileUse()) {
                    $atStatementStart = true;

                    continue;
                }

                if (TokenStream::isOpenBrace($tok)) {
                    $expectingCaseColon = false;
                    $caseParenDepth = 0;
                    $caseBracketDepth = 0;
                    $caseTernaryDepth = 0;
                    $this->inBracelessControl = false;
                    $this->onStatementEnd();
                    $this->onEnterNestedBlock();
                    $stream->advance();

                    try {
                        $this->scanBlock(stopAtCloseBrace: true);
                    } finally {
                        $this->onExitNestedBlock();
                    }

                    $atStatementStart = true;

                    continue;
                }

                if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                    $expectingCaseColon = false;
                    $caseParenDepth = 0;
                    $caseBracketDepth = 0;
                    $caseTernaryDepth = 0;
                    $this->inBracelessControl = false;
                    $this->onStatementEnd();
                    $stream->advance();
                    $atStatementStart = true;

                    continue;
                }

                if ($tok->id === \T_CASE || $tok->id === \T_DEFAULT) {
                    $expectingCaseColon = true;
                    $caseParenDepth = 0;
                    $caseBracketDepth = 0;
                    $caseTernaryDepth = 0;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }

                if ($expectingCaseColon) {
                    if ($tok->text === '(') {
                        $caseParenDepth++;
                        $stream->advance();
                        $atStatementStart = false;

                        continue;
                    }
                    if ($tok->text === ')' && $caseParenDepth > 0) {
                        $caseParenDepth--;
                        $stream->advance();
                        $atStatementStart = false;

                        continue;
                    }
                    if ($tok->text === '[') {
                        $caseBracketDepth++;
                        $stream->advance();
                        $atStatementStart = false;

                        continue;
                    }
                    if ($tok->text === ']' && $caseBracketDepth > 0) {
                        $caseBracketDepth--;
                        $stream->advance();
                        $atStatementStart = false;

                        continue;
                    }
                    if ($tok->text === '?' && $caseParenDepth === 0 && $caseBracketDepth === 0) {
                        $caseTernaryDepth++;
                        $stream->advance();
                        $atStatementStart = false;

                        continue;
                    }
                    if ($tok->text === ':') {
                        if ($caseParenDepth === 0 && $caseBracketDepth === 0 && $caseTernaryDepth === 0) {
                            $expectingCaseColon = false;
                            $stream->advance();
                            $atStatementStart = true;

                            continue;
                        }
                        if ($caseParenDepth === 0 && $caseBracketDepth === 0 && $caseTernaryDepth > 0) {
                            $caseTernaryDepth--;
                        }
                        $stream->advance();
                        $atStatementStart = false;

                        continue;
                    }
                }

                if ($atStatementStart && ($tok->id === \T_ELSE || $tok->id === \T_DO)) {
                    $stream->advance();
                    $this->skipTrivia();
                    if ($tok->id === \T_ELSE && $stream->currentText() === ':') {
                        $stream->advance();
                    } else {
                        $afterCtrl = $stream->current();
                        if ($afterCtrl !== null && ! TokenStream::isOpenBrace($afterCtrl) && $afterCtrl->id !== \T_IF) {
                            $this->inBracelessControl = true;
                        }
                    }
                    $atStatementStart = true;

                    continue;
                }

                if (
                    $atStatementStart
                    && ($tok->id === \T_IF || $tok->id === \T_ELSEIF || $tok->id === \T_WHILE || $tok->id === \T_FOR || $tok->id === \T_FOREACH)
                ) {
                    $expectingControlParen = true;
                    $expectingForeachParen = $tok->id === \T_FOREACH;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }

                if ($tok->id === \T_CATCH) {
                    $this->invalidateCatchVariable();
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }

                if ($expectingControlParen) {
                    $expectingControlParen = false;
                    $wasForeach = $expectingForeachParen;
                    $expectingForeachParen = false;
                    if ($tok->text === '(') {
                        $controlParenDepth = 1;
                        if ($wasForeach) {
                            $foreachParenDepth = 1;
                            $inForeachAs = false;
                        }
                        $stream->advance();
                        $atStatementStart = false;

                        continue;
                    }
                } elseif ($controlParenDepth > 0) {
                    if ($tok->text === '(') {
                        $controlParenDepth++;
                        if ($foreachParenDepth > 0) {
                            $foreachParenDepth++;
                        }
                        $stream->advance();
                        $atStatementStart = false;

                        continue;
                    }
                    if ($tok->text === ')') {
                        $controlParenDepth--;
                        if ($foreachParenDepth > 0) {
                            $foreachParenDepth--;
                            if ($foreachParenDepth === 0) {
                                $inForeachAs = false;
                            }
                        }
                        $stream->advance();
                        if ($controlParenDepth === 0) {
                            $this->skipTrivia();
                            if ($stream->currentText() === ':') {
                                $stream->advance();
                            } else {
                                $afterCtrl = $stream->current();
                                if ($afterCtrl !== null && ! TokenStream::isOpenBrace($afterCtrl)) {
                                    $this->inBracelessControl = true;
                                }
                            }
                            $atStatementStart = true;
                        } else {
                            $atStatementStart = false;
                        }

                        continue;
                    }
                    if ($foreachParenDepth === 1 && $tok->id === \T_AS) {
                        $inForeachAs = true;
                    } elseif ($inForeachAs && $tok->id === \T_VARIABLE) {
                        $this->onVariableInvalidated($tok->text);
                    }
                }

                if ($atStatementStart && $tok->id === \T_STRING) {
                    $lower = strtolower($tok->text);
                    if ($lower === 'type' && TphpSyntax::isTypeAliasDeclarationStart($stream)) {
                        $this->processTypeAlias();
                        $atStatementStart = true;

                        continue;
                    }
                    if ($lower === 'import' && TphpSyntax::isImportTypeStart($stream)) {
                        $this->processImportType();
                        $atStatementStart = true;

                        continue;
                    }
                    $walkerByKeyword = FeatureRegistry::walkerHandlersByKeyword();
                    if (isset($walkerByKeyword[$lower])) {
                        foreach ($walkerByKeyword[$lower] as $handler) {
                            if (\in_array($this->scopeKind, $handler::scopes(), true) && $handler->handleStatement($this->walkerContext)) {
                                $atStatementStart = true;

                                continue 2;
                            }
                        }
                    }
                }

                if ($atStatementStart && $this->scopeKind === 'classlike' && $tok->id === \T_USE) {
                    $this->processTraitUse();
                    $atStatementStart = true;

                    continue;
                }

                if ($tok->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                    $this->processAnonymousClass();
                    $atStatementStart = false;

                    continue;
                }

                if ($tok->text === '<' && $this->tryProcessShorthandGenericArrow()) {
                    $atStatementStart = false;

                    continue;
                }

                if (
                    $tok->id === \T_STATIC
                    && ! TphpSyntax::startsHyphenatedType($stream)
                    && $stream->peekSignificant(1)?->text === '<'
                ) {
                    $cp = $stream->checkpoint();
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($this->tryProcessShorthandGenericArrow()) {
                        $atStatementStart = false;

                        continue;
                    }
                    $stream->rollback($cp);
                }

                if (
                    ! TphpSyntax::startsHyphenatedType($stream)
                    && (
                        TphpSyntax::isModifierToken($tok)
                        || isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id])
                        || $tok->id === \T_FUNCTION
                        || $tok->id === \T_FN
                        || $tok->id === \T_CONST
                    )
                ) {
                    if ($this->tryProcessDeclaration()) {
                        $atStatementStart = true;

                        continue;
                    }
                }

                if ($atStatementStart && $this->scopeKind !== 'classlike' && $this->tryProcessTypedLocal()) {
                    $atStatementStart = false;

                    continue;
                }

                if ($atStatementStart && $this->scopeKind !== 'classlike' && ($tok->text === '[' || $tok->id === \T_LIST)) {
                    $this->invalidateDestructuringAssignmentTargets();
                }

                if (! $inForeachAs && $tok->id === \T_VARIABLE && $tok->text !== '$this') {
                    $prevSig = TphpSyntax::previousSignificantToken($stream, $stream->index());
                    if (
                        $prevSig === null
                        || (
                            $prevSig->id !== \T_OBJECT_OPERATOR
                            && $prevSig->id !== \T_NULLSAFE_OBJECT_OPERATOR
                            && $prevSig->id !== \T_DOUBLE_COLON
                        )
                    ) {
                        $nextSig = $stream->peekSignificant(1);
                        if ($nextSig !== null && $nextSig->text === '=') {
                            $rhsIdx = $this->findSignificantIndexAfter($stream->index(), 2);
                            if ($rhsIdx !== null) {
                                $this->onVariableAssigned($tok->text, $rhsIdx, $this->inBracelessControl);
                            } else {
                                $this->onVariableInvalidated($tok->text);
                            }
                        } elseif ($nextSig !== null && isset(self::COMPOUND_ASSIGN_TOKENS[$nextSig->id])) {
                            $this->onVariableInvalidated($tok->text);
                        }
                    }
                }

                if ($this->tryProcessExpressionToken()) {
                    $atStatementStart = false;

                    continue;
                }

                $stream->advance();
                $atStatementStart = false;
            }

            $this->onStatementEnd();
        } finally {
            $this->inBracelessControl = $prevBraceless;
        }
    }

    protected function scanArrowBody(): void
    {
        $stream = $this->stream;
        $stream->skipTrivia();
        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            return;
        }
        $stream->advance();

        $parenDepth = 0;
        $bracketDepth = 0;
        $ternaryDepth = 0;

        while (! $stream->eof()) {
            $this->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $stream->advance();

                continue;
            }

            if (
                $parenDepth === 0
                && $bracketDepth === 0
                && (
                    $tok->text === ';'
                    || $tok->text === ','
                    || $tok->text === ')'
                    || $tok->text === ']'
                    || ($tok->text === ':' && $ternaryDepth === 0)
                    || TokenStream::isCloseBrace($tok)
                    || $tok->id === \T_CLOSE_TAG
                )
            ) {
                return;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->text === '(') {
                $parenDepth++;
                $stream->advance();

                continue;
            }
            if ($tok->text === ')') {
                $parenDepth--;
                $stream->advance();

                continue;
            }
            if ($tok->text === '[') {
                $bracketDepth++;
                $stream->advance();

                continue;
            }
            if ($tok->text === ']') {
                $bracketDepth--;
                $stream->advance();

                continue;
            }
            if ($parenDepth === 0 && $bracketDepth === 0 && $tok->text === '?') {
                $ternaryDepth++;
                $stream->advance();

                continue;
            }
            if ($parenDepth === 0 && $bracketDepth === 0 && $tok->text === ':' && $ternaryDepth > 0) {
                $ternaryDepth--;
                $stream->advance();

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $stream->advance();
                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    $this->scanBlock(stopAtCloseBrace: true);
                } finally {
                    $this->scopeKind = $prevScope;
                }

                continue;
            }

            if ($tok->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                $this->processAnonymousClass();

                continue;
            }

            if ($tok->text === '<' && $this->tryProcessShorthandGenericArrow()) {
                continue;
            }

            if (
                $tok->id === \T_STATIC
                && ! TphpSyntax::startsHyphenatedType($stream)
                && $stream->peekSignificant(1)?->text === '<'
            ) {
                $cp = $stream->checkpoint();
                $stream->advance();
                $stream->skipTrivia();
                if ($this->tryProcessShorthandGenericArrow()) {
                    continue;
                }
                $stream->rollback($cp);
            }

            if (
                ($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC)
                && ! TphpSyntax::startsHyphenatedType($stream)
            ) {
                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    if ($this->tryProcessDeclaration()) {
                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
                }
            }

            if ($this->tryProcessExpressionToken()) {
                continue;
            }

            $stream->advance();
        }
    }

    protected function tryProcessDeclaration(): bool
    {
        $stream = $this->stream;
        $startCp = $stream->checkpoint();
        $firstTokenIdx = $stream->index();
        $firstTok = $stream->current();
        if ($firstTok === null) {
            return false;
        }

        $prevSig = TphpSyntax::previousSignificantToken($stream, $firstTokenIdx);
        if (
            $prevSig !== null
            && (
                $prevSig->id === \T_DOUBLE_COLON
                || $prevSig->id === \T_OBJECT_OPERATOR
                || $prevSig->id === \T_NULLSAFE_OBJECT_OPERATOR
            )
        ) {
            return false;
        }

        if ($stream->peekSignificant(1)?->text === ':') {
            return false;
        }

        $isStatic = false;
        $isAbstract = false;
        $hasModifiers = false;

        while (true) {
            $curr = $stream->current();
            if ($curr === null) {
                break;
            }
            if (TphpSyntax::isModifierToken($curr) && ! TphpSyntax::startsHyphenatedType($stream)) {
                $hasModifiers = true;
                if ($curr->id === \T_STATIC) {
                    $isStatic = true;
                } elseif ($curr->id === \T_ABSTRACT) {
                    $isAbstract = true;
                }
                $stream->advance();
                $stream->skipTrivia();
                TphpSyntax::skipAsymmetricVisibilityParens($stream);

                continue;
            }

            break;
        }

        $targetTok = $stream->current();
        if ($targetTok === null) {
            $stream->rollback($startCp);

            return false;
        }

        $existingDoc = $stream->findPrecedingDocblock($firstTokenIdx);

        if (isset(TphpSyntax::CLASSLIKE_TOKENS[$targetTok->id]) && ! TphpSyntax::startsHyphenatedType($stream)) {
            $this->processClassLike($existingDoc);

            return true;
        }

        if ($targetTok->id === \T_FUNCTION) {
            $nextSig = $stream->peekSignificant(1);
            $afterAmp = ($nextSig !== null && $nextSig->text === '&') ? $stream->peekSignificant(2) : $nextSig;
            $isClosure = $afterAmp !== null && ($afterAmp->text === '(' || $afterAmp->text === '<');

            if ($isClosure) {
                $this->processClosure($existingDoc);
            } else {
                $this->processFunctionOrMethod($isStatic, $existingDoc, $isAbstract);
            }

            return true;
        }

        if ($targetTok->id === \T_FN) {
            $this->processArrowFunction($existingDoc);

            return true;
        }

        if ($targetTok->id === \T_CONST) {
            $this->processConst();

            return true;
        }

        if ($hasModifiers && $this->scopeKind === 'classlike') {
            if ($targetTok->id === \T_VARIABLE) {
                $stream->advance();
                $this->scanPropertyRest();

                return true;
            }
            if ($isStatic && $targetTok->id === \T_DOUBLE_COLON) {
                $stream->rollback($startCp);

                return false;
            }
            if ($this->tryProcessTypedProperty()) {
                return true;
            }
        }

        $stream->rollback($startCp);

        return false;
    }

    private function processClassLike(?PhpToken $existingDoc): void
    {
        $stream = $this->stream;
        $kindTok = $stream->advance();
        $isClass = $kindTok !== null && $kindTok->id === \T_CLASS;
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $stream->advance();

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevInInterface = $this->inInterface;
        $this->inInterface = $kindTok !== null && $kindTok->id === \T_INTERFACE;
        $this->scopeKind = 'classlike';
        $this->onEnterClassLike($nameTok->text, $existingDoc);

        try {
            if ($stream->rawPeek()?->text === '<') {
                $entries = $this->parseTemplateHeaderEntries();
                if ($entries !== null && $entries !== []) {
                    $this->onTemplateEntriesCommitted('classlike', $entries);
                }
            }

            $this->onAfterClassLikeTemplates($existingDoc);

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->current() !== null) {
                    $stream->advance();
                }
            }

            $hasPrimaryCtorParams = false;
            $prescannedBody = false;

            $stream->skipTrivia();
            if ($isClass && $stream->currentText() === '(') {
                $ctorCp = $stream->checkpoint();
                if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                    $this->onBeforeClassLikeBody();
                    $prescannedBody = true;
                }
                $stream->rollback($ctorCp);

                $hasPrimaryCtorParams = $stream->peekSignificant(1)?->text !== ')';
                $this->processParameterList();
                $this->onPrimaryConstructorParamsFinished();
            }

            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr)) {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $isExtends = $curr->id === \T_EXTENDS;
                    $stream->advance();

                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $parentTok = $stream->current();
                        if ($parentTok === null || ! TokenStream::isNameToken($parentTok)) {
                            break;
                        }

                        $this->onClassLikeParent($isExtends, $parentTok->text);
                        $stream->advance();

                        if ($stream->rawPeek()?->text === '<') {
                            $this->consumeGenericArgs('classlike', $parentTok->text, null, allowVariance: false);
                        }

                        $stream->skipTrivia();
                        if ($isExtends && $stream->currentText() === '(') {
                            $this->scanParenExpressionArgs();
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
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                if (! $prescannedBody) {
                    $this->onBeforeClassLikeBody();
                }
                $stream->advance();
                $stream->skipTrivia();
                $isNonEmpty = $hasPrimaryCtorParams || ($stream->current() !== null && ! TokenStream::isCloseBrace($stream->current()));
                $this->onClassLikeBodyOpened($isNonEmpty);
                $this->scanBlock(stopAtCloseBrace: true);
            }
        } finally {
            $this->onExitClassLike();
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->inInterface = $prevInInterface;
        }
    }

    private function processAnonymousClass(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipAttributeGroups();
        $stream->skipTrivia();

        if ($stream->currentId() === \T_READONLY) {
            $stream->advance();
            $stream->skipTrivia();
        }
        if ($stream->currentId() !== \T_CLASS) {
            return;
        }
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '(') {
            $this->scanParenExpressionArgs();
        }

        $prevScopeKind = $this->scopeKind;
        $this->scopeKind = 'classlike';
        $this->onEnterAnonymousClass();

        try {
            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr)) {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $stream->advance();
                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $parentTok = $stream->current();
                        if ($parentTok === null || ! TokenStream::isNameToken($parentTok)) {
                            break;
                        }
                        $stream->advance();
                        if ($stream->rawPeek()?->text === '<') {
                            $this->consumeGenericArgs('classlike', $parentTok->text, null, allowVariance: false);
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

                break;
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                $this->onBeforeAnonymousClassBody();
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            }
        } finally {
            $this->onExitAnonymousClass();
            $this->scopeKind = $prevScopeKind;
        }
    }

    private function processTraitUse(): void
    {
        $stream = $this->stream;
        $stream->advance();

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $traitTok = $stream->current();
            if ($traitTok === null || ! TokenStream::isNameToken($traitTok)) {
                break;
            }
            $stream->advance();

            if ($stream->rawPeek()?->text === '<') {
                $this->consumeGenericArgs('trait_use', $traitTok->text, null, allowVariance: false);
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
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
    }

    private function processFunctionOrMethod(bool $isStatic, ?PhpToken $existingDoc, bool $isAbstract = false): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $stream->advance();

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevCallableKind = $this->callableKind;
        $this->callableKind = 'function';
        $this->scopeKind = 'callable';
        $this->onEnterCallable($isStatic, $existingDoc);

        try {
            if ($stream->rawPeek()?->text === '<') {
                $entries = $this->parseTemplateHeaderEntries();
                if ($entries !== null && $entries !== []) {
                    $this->onTemplateEntriesCommitted('callable', $entries);
                }
            }

            $this->onAfterCallableTemplates($existingDoc);
            $this->onBeforeCallableSignature();

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType($isAbstract || $this->inInterface);
            }

            $stream->skipTrivia();
            $mutTok = $stream->current();
            if ($mutTok !== null && TokenStream::isIdentifierLike($mutTok) && strtolower($mutTok->text) === 'mutates') {
                $this->processMutatesClause($isStatic);
            }

            $stream->skipTrivia();
            $afterSig = $stream->current();
            if ($afterSig !== null && TokenStream::isOpenBrace($afterSig)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } elseif ($afterSig !== null && $afterSig->text === ';') {
                $stream->advance();
            } elseif ($afterSig !== null && $afterSig->id === \T_DOUBLE_ARROW) {
                $this->scanArrowBody();
                if ($stream->currentText() === ';') {
                    $stream->advance();
                }
            }
        } finally {
            $this->onExitCallable();
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->callableKind = $prevCallableKind;
        }
    }

    private function processClosure(?PhpToken $existingDoc): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevCallableKind = $this->callableKind;
        $this->callableKind = 'closure';
        $this->scopeKind = 'callable';
        $this->onEnterCallable(false, $existingDoc);

        try {
            if ($stream->currentText() === '<') {
                $entries = $this->parseTemplateHeaderEntries();
                if ($entries !== null && $entries !== []) {
                    $this->onTemplateEntriesCommitted('callable', $entries);
                }
            }

            $this->onAfterCallableTemplates($existingDoc);
            $this->onBeforeCallableSignature();

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentId() === \T_USE) {
                $stream->advance();
                $stream->skipTrivia();
                $byValueVars = $this->consumeClosureUseCaptures();
                if ($byValueVars !== []) {
                    $this->onCallableUseCapture($byValueVars);
                }
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType(false);
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } elseif ($openBrace !== null && $openBrace->id === \T_DOUBLE_ARROW) {
                $this->scanArrowBody();
            }
        } finally {
            $this->onExitCallable();
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->callableKind = $prevCallableKind;
        }
    }

    private function processArrowFunction(?PhpToken $existingDoc): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevCallableKind = $this->callableKind;
        $this->callableKind = 'arrow';
        $this->scopeKind = 'callable';
        $this->onEnterCallable(false, $existingDoc);

        try {
            if ($stream->currentText() === '<') {
                $entries = $this->parseTemplateHeaderEntries();
                if ($entries !== null && $entries !== []) {
                    $this->onTemplateEntriesCommitted('callable', $entries);
                }
            }

            $this->onAfterCallableTemplates($existingDoc);

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType(false);
            }

            $stream->skipTrivia();
            $bodyStart = $stream->current();
            if ($bodyStart !== null && TokenStream::isOpenBrace($bodyStart)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } else {
                $this->scanArrowBody();
            }
        } finally {
            $this->onExitCallable();
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->callableKind = $prevCallableKind;
        }
    }

    private function tryProcessShorthandGenericArrow(): bool
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();
        if ($stream->currentText() !== '<') {
            return false;
        }

        $prevTemplates = $this->templates;
        $entries = $this->parseTemplateHeaderEntries();
        if ($entries === null || $entries === []) {
            $this->templates = $prevTemplates;
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $this->templates = $prevTemplates;
            $stream->rollback($cp);

            return false;
        }

        $paramCp = $stream->checkpoint();
        if (! $stream->skipBalanced('(', ')')) {
            $this->templates = $prevTemplates;
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();

            try {
                $retTest = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, true, true, allowBodylessReturn: false);
            } catch (TranspileError) {
                $retTest = null;
            }
            if ($retTest === null) {
                $this->templates = $prevTemplates;
                $stream->rollback($cp);

                return false;
            }
            $stream->skipTrivia();
        }

        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            $this->templates = $prevTemplates;
            $stream->rollback($cp);

            return false;
        }

        $prevScopeKind = $this->scopeKind;
        $prevCallableKind = $this->callableKind;
        $this->callableKind = 'arrow';
        $this->scopeKind = 'callable';
        $this->onEnterCallable(false, null);
        $this->onTemplateEntriesCommitted('callable', $entries);

        try {
            $stream->rollback($paramCp);
            $this->processParameterList();
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType(false);
            }
            $this->scanArrowBody();

            return true;
        } finally {
            $this->onExitCallable();
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->callableKind = $prevCallableKind;
        }
    }

    private function processTypeAlias(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $aliasName = $nameTok->text;
        $stream->advance();
        $stream->skipTrivia();

        $prevTemplates = $this->templates;
        $entered = false;

        try {
            $entries = [];
            if ($stream->currentText() === '<') {
                $parsedEntries = $this->parseTemplateHeaderEntries();
                if ($parsedEntries !== null) {
                    $entries = $parsedEntries;
                }
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== '=') {
                return;
            }
            $stream->advance();
            $stream->skipTrivia();

            $this->onEnterTypeAlias($aliasName, $entries);
            $entered = true;

            $this->parseAndInspectType(false, false);

            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }
            if ($stream->currentText() === ';') {
                $stream->advance();
            }
        } finally {
            if ($entered) {
                $this->onExitTypeAlias();
            }
            $this->templates = $prevTemplates;
        }
    }

    private function processImportType(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<string> $localNames */
        $localNames = [];
        /** @var list<array{importedName: string, importedStart: int, importedEnd: int, localName: string, localStart: int, localEnd: int}> $entries */
        $entries = [];

        if ($stream->currentText() === '{') {
            $stream->advance();
            while (! $stream->eof() && $stream->currentText() !== '}') {
                $t = $stream->current();
                if ($t !== null && TokenStream::isIdentifierLike($t)) {
                    $importedName = $t->text;
                    $importedStart = $t->pos;
                    $importedEnd = $importedStart + \strlen($importedName);
                    $localName = $importedName;
                    $localStart = $importedStart;
                    $localEnd = $importedEnd;
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentId() === \T_AS) {
                        $stream->advance();
                        $stream->skipTrivia();
                        $as = $stream->current();
                        if ($as !== null && TokenStream::isIdentifierLike($as)) {
                            $localName = $as->text;
                            $localStart = $as->pos;
                            $localEnd = $localStart + \strlen($localName);
                            $stream->advance();
                        }
                    }
                    $localNames[] = $localName;
                    $entries[] = [
                        'importedName' => $importedName,
                        'importedStart' => $importedStart,
                        'importedEnd' => $importedEnd,
                        'localName' => $localName,
                        'localStart' => $localStart,
                        'localEnd' => $localEnd,
                    ];

                    continue;
                }
                $stream->advance();
            }
            if ($stream->currentText() === '}') {
                $stream->advance();
            }
        } else {
            $t = $stream->current();
            if ($t !== null && TokenStream::isIdentifierLike($t)) {
                $importedName = $t->text;
                $importedStart = $t->pos;
                $importedEnd = $importedStart + \strlen($importedName);
                $localName = $importedName;
                $localStart = $importedStart;
                $localEnd = $importedEnd;
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $as = $stream->current();
                    if ($as !== null && TokenStream::isIdentifierLike($as)) {
                        $localName = $as->text;
                        $localStart = $as->pos;
                        $localEnd = $localStart + \strlen($localName);
                        $stream->advance();
                    }
                }
                $localNames[] = $localName;
                $entries[] = [
                    'importedName' => $importedName,
                    'importedStart' => $importedStart,
                    'importedEnd' => $importedEnd,
                    'localName' => $localName,
                    'localStart' => $localStart,
                    'localEnd' => $localEnd,
                ];
            }
        }

        $sourceKind = null;
        $rawTarget = null;
        $memberName = null;

        $stream->skipTrivia();
        $fromTok = $stream->current();
        if ($fromTok !== null && strtolower($fromTok->text) === 'from') {
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentId() === \T_FUNCTION) {
                $stream->advance();
                $stream->skipTrivia();
                $fnTok = $stream->current();
                if ($fnTok !== null && (TokenStream::isNameToken($fnTok) || TokenStream::isIdentifierLike($fnTok))) {
                    $sourceKind = 'function';
                    $rawTarget = $fnTok->text;
                    $stream->advance();
                }
            } else {
                $targetTok = $stream->current();
                if ($targetTok !== null && (TokenStream::isNameToken($targetTok) || TokenStream::isIdentifierLike($targetTok))) {
                    $sourceKind = 'class';
                    $rawTarget = $targetTok->text;
                    $stream->advance();

                    if ($stream->rawPeek()?->id === \T_DOUBLE_COLON) {
                        $stream->advance();
                        $mTok = $stream->current();
                        if ($mTok !== null && TokenStream::isIdentifierLike($mTok)) {
                            $sourceKind = 'method';
                            $memberName = $mTok->text;
                            $stream->advance();
                        }
                    }
                }
            }
        }

        while (! $stream->eof() && $stream->currentText() !== ';') {
            $stream->advance();
        }
        if ($stream->currentText() === ';') {
            $stream->advance();
        }

        if ($localNames !== []) {
            $this->onImportTypeNames($localNames);
        }

        if ($entries !== []) {
            $this->onImportTypeStatement($entries, $sourceKind, $rawTarget, $memberName);
        }
    }

    private function processParameterList(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === ')') {
            $stream->advance();

            return;
        }

        while (! $stream->eof()) {
            $stream->skipAttributeGroups();
            $stream->skipTrivia();

            if ($stream->currentText() === ')') {
                break;
            }

            $isPromoted = false;
            while (true) {
                $curr = $stream->current();
                if ($curr !== null && TphpSyntax::isModifierToken($curr) && ! TphpSyntax::startsHyphenatedType($stream)) {
                    $isPromoted = true;
                    $stream->advance();
                    $stream->skipTrivia();
                    TphpSyntax::skipAsymmetricVisibilityParens($stream);

                    continue;
                }

                break;
            }

            $outTok = $stream->current();
            if ($outTok !== null && TokenStream::isIdentifierLike($outTok) && strtolower($outTok->text) === 'out') {
                $afterOut = $stream->peekSignificant(1);
                if ($afterOut !== null && $afterOut->id !== \T_VARIABLE && $afterOut->text !== '=') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
            }

            $paramType = null;
            $curr = $stream->current();
            if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                $paramType = $this->parseAndInspectType($isPromoted, false);
                $stream->skipTrivia();
            }

            if ($stream->currentText() === '&') {
                $stream->advance();
                $stream->skipTrivia();
            }
            if ($stream->currentId() === \T_ELLIPSIS) {
                $stream->advance();
                $stream->skipTrivia();
            }
            $varTok = $stream->current();
            if ($varTok !== null && $varTok->id === \T_VARIABLE) {
                $this->onParameterDeclared($varTok->text, $paramType);
                $stream->advance();
            }

            $this->skipToParamEnd($isPromoted);

            if ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === ')') {
                    break;
                }

                continue;
            }

            break;
        }

        if ($stream->currentText() === ')') {
            $stream->advance();
        }
    }

    private function processReturnType(bool $allowBodylessReturn = true): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $this->parseAndInspectType(false, true, $allowBodylessReturn);
    }

    private function processMutatesClause(bool $isStatic): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '<') {
            $genStart = $stream->currentOffset();
            $cp = $stream->checkpoint();

            try {
                $gen = TypeParser::parseGenericArgumentList(
                    $stream,
                    $this->templates,
                    $this->dummyAliasNatives,
                    allowVariance: false,
                    deferUnknownError: true,
                );
            } catch (TranspileError) {
                $stream->rollback($cp);

                return;
            }

            $afterCp = $stream->checkpoint();
            $this->onMutatesGenericArgs($isStatic, $gen['phpDocArgs'], $genStart, $gen['endOffset']);
            $stream->rollback($afterCp);

            return;
        }

        $expr = $this->parseAndInspectType(false, true);
        $this->onMutatesType($expr);
    }

    private function tryProcessTypedProperty(): bool
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            $propType = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, true, false, true);
        } catch (TranspileError) {
            $stream->rollback($cp);

            return false;
        }

        if ($propType === null) {
            return false;
        }

        $stream->skipTrivia();
        $firstVar = $stream->current();
        if ($firstVar === null || $firstVar->id !== \T_VARIABLE) {
            return false;
        }

        $stream->advance();
        $afterVarCp = $stream->checkpoint();
        $this->onTypeExpression($propType);
        $stream->rollback($afterVarCp);

        $this->scanPropertyRest();

        return true;
    }

    private function scanPropertyRest(): void
    {
        $stream = $this->stream;
        $seenEquals = false;
        $parenDepth = 0;
        $bracketDepth = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }
            if ($t->text === ';' && $parenDepth === 0 && $bracketDepth === 0) {
                $stream->advance();

                break;
            }
            if ($t->text === '=' && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $seenEquals = true;
                $stream->advance();

                continue;
            }
            if (
                $parenDepth === 0
                && $bracketDepth === 0
                && $t->text === ','
                && $stream->peekSignificant(1)?->id === \T_VARIABLE
            ) {
                $seenEquals = false;
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_VARIABLE) {
                    $stream->advance();
                }

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $this->processPropertyHooks();

                break;
            }
            if ($seenEquals) {
                if ($t->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                    $this->processAnonymousClass();

                    continue;
                }
                if (
                    $t->id === \T_FUNCTION
                    || $t->id === \T_FN
                    || ($t->id === \T_STATIC && ! TphpSyntax::startsHyphenatedType($stream))
                ) {
                    $prevScope = $this->scopeKind;
                    $this->scopeKind = 'callable';

                    try {
                        if ($this->tryProcessDeclaration()) {
                            continue;
                        }
                    } finally {
                        $this->scopeKind = $prevScope;
                    }
                }
                if ($this->tryProcessExpressionToken()) {
                    continue;
                }
                if ($t->id === \ord('{') && $parenDepth === 0 && $bracketDepth === 0) {
                    $this->processPropertyHooks();

                    break;
                }
                if (TokenStream::isOpenBrace($t)) {
                    $stream->advance();
                    $prevScope = $this->scopeKind;
                    $this->scopeKind = 'callable';

                    try {
                        $this->scanBlock(stopAtCloseBrace: true);
                    } finally {
                        $this->scopeKind = $prevScope;
                    }

                    continue;
                }
            }

            if ($t->text === '(') {
                $parenDepth++;
            } elseif ($t->text === ')' && $parenDepth > 0) {
                $parenDepth--;
            } elseif ($t->text === '[') {
                $bracketDepth++;
            } elseif ($t->text === ']' && $bracketDepth > 0) {
                $bracketDepth--;
            }

            $stream->advance();
        }
    }

    private function processPropertyHooks(): void
    {
        $stream = $this->stream;
        $stream->advance();

        $prevScope = $this->scopeKind;
        $this->scopeKind = 'hook';

        try {
            while (! $stream->eof()) {
                $this->skipTrivia();
                $tok = $stream->current();
                if ($tok === null) {
                    return;
                }
                if (TokenStream::isCloseBrace($tok)) {
                    $stream->advance();

                    return;
                }
                if ($tok->id === \T_ATTRIBUTE) {
                    $stream->skipAttributeGroups();

                    continue;
                }
                if ($tok->id === \T_FINAL || $tok->text === '&') {
                    $stream->advance();

                    continue;
                }
                if (TokenStream::isIdentifierLike($tok) && \in_array(strtolower($tok->text), ['get', 'set'], true)) {
                    $stream->advance();
                    $stream->skipTrivia();

                    if ($stream->currentText() === '(') {
                        $this->processParameterList();
                        $stream->skipTrivia();
                    }

                    $bodyStart = $stream->current();
                    if ($bodyStart === null) {
                        return;
                    }

                    if ($bodyStart->id === \T_DOUBLE_ARROW) {
                        $this->scanArrowBody();
                        $stream->skipTrivia();
                        if ($stream->currentText() === ';') {
                            $stream->advance();
                        }

                        continue;
                    }

                    if (TokenStream::isOpenBrace($bodyStart)) {
                        $stream->advance();
                        $this->scanBlock(stopAtCloseBrace: true);

                        continue;
                    }

                    if ($bodyStart->text === ';') {
                        $stream->advance();

                        continue;
                    }
                }

                $stream->advance();
            }
        } finally {
            $this->scopeKind = $prevScope;
        }
    }

    private function processConst(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $cp = $stream->checkpoint();
        $afterConst = $stream->current();
        $secondSig = $stream->peekSignificant(1);

        if ($afterConst !== null && TokenStream::isIdentifierLike($afterConst) && $secondSig !== null && $secondSig->text === '=') {
            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }

            return;
        }

        $constType = null;

        try {
            $constType = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, false, true);
        } catch (TranspileError) {
            $constType = null;
        }

        $stream->skipTrivia();
        $nameTok = $stream->current();

        if ($constType !== null && $nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
            $afterCp = $stream->checkpoint();
            $this->onTypeExpression($constType);
            $stream->rollback($afterCp);
        } else {
            $stream->rollback($cp);
        }

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null || $t->text === ';') {
                if ($t !== null) {
                    $stream->advance();
                }

                break;
            }
            if ($t->text === '[') {
                $stream->skipBalanced('[', ']');

                continue;
            }
            if ($t->text === '(') {
                $stream->skipBalanced('(', ')');

                continue;
            }
            $stream->advance();
        }
    }

    private function tryProcessTypedLocal(): bool
    {
        $stream = $this->stream;
        $firstTok = $stream->current();
        if ($firstTok === null || ! TphpSyntax::canStartTypedLocal($stream)) {
            return false;
        }

        $startCp = $stream->checkpoint();

        try {
            $localType = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, false, true);
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        if ($localType === null) {
            $stream->rollback($startCp);

            return false;
        }

        if (
            TphpSyntax::isCastToken($firstTok->id)
            && $localType->endOffset === $firstTok->pos + \strlen($firstTok->text)
        ) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->skipTrivia();
        $varTok = $stream->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE || $varTok->text === '$this') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $stream->skipTrivia();

        $nextText = $stream->currentText();
        if ($nextText === ';') {
            $afterCp = $stream->checkpoint();
            $this->onTypeExpression($localType);
            $stream->rollback($afterCp);
            $this->onTypedLocalDeclared([$varTok->text], $localType, false);

            return true;
        }

        if ($nextText === ',') {
            $afterVarsCp = $stream->checkpoint();
            $varNames = [$varTok->text];
            while ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();
                $extraVar = $stream->current();
                if ($extraVar === null || $extraVar->id !== \T_VARIABLE || $extraVar->text === '$this') {
                    $stream->rollback($startCp);

                    return false;
                }
                $varNames[] = $extraVar->text;
                $stream->advance();
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== ';') {
                $stream->rollback($startCp);

                return false;
            }

            $stream->rollback($afterVarsCp);
            $this->onTypeExpression($localType);
            $stream->rollback($afterVarsCp);
            $this->onTypedLocalDeclared($varNames, $localType, false);

            return true;
        }

        if ($nextText !== '=') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $afterEqCp = $stream->checkpoint();
        $this->onTypeExpression($localType);
        $stream->rollback($afterEqCp);
        $this->onTypedLocalDeclared([$varTok->text], $localType, true);

        return true;
    }

    private function tryProcessExpressionToken(): bool
    {
        $tok = $this->stream->current();
        if ($tok === null) {
            return false;
        }

        if ($tok->id === \T_NEW) {
            return $this->tryProcessGenericNew();
        }

        if (
            $tok->id === \T_OBJECT_OPERATOR
            || $tok->id === \T_NULLSAFE_OBJECT_OPERATOR
            || $tok->id === \T_DOUBLE_COLON
        ) {
            return $this->tryProcessMemberCallGeneric();
        }

        if (TokenStream::isNameToken($tok) || $tok->id === \T_VARIABLE) {
            return $this->tryProcessDirectCallGeneric();
        }

        return false;
    }

    private function tryProcessGenericNew(): bool
    {
        $stream = $this->stream;
        $startCp = $stream->checkpoint();

        $stream->advance();
        $stream->skipTrivia();

        $classTok = $stream->current();
        if ($classTok === null || (! TokenStream::isNameToken($classTok) && $classTok->id !== \T_STATIC)) {
            $stream->rollback($startCp);

            return false;
        }

        if ($stream->rawPeek(1)?->text !== '<') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $genStart = $stream->currentOffset();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->dummyAliasNatives,
                allowVariance: false,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        $afterGenCp = $stream->checkpoint();
        $this->onGenericArgs(
            'new',
            $classTok->id !== \T_STATIC ? $classTok->text : null,
            null,
            $gen['phpDocArgs'],
            $genStart,
            $gen['endOffset'],
        );
        $stream->rollback($afterGenCp);

        return true;
    }

    private function tryProcessMemberCallGeneric(): bool
    {
        $stream = $this->stream;
        $opTok = $stream->current();
        if ($opTok === null) {
            return false;
        }

        $opIdx = $stream->index();
        $startCp = $stream->checkpoint();

        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '<') {
            $stream->rollback($startCp);

            return false;
        }

        $methodTok = $stream->current();
        if ($methodTok === null || ! TokenStream::isIdentifierLike($methodTok)) {
            $stream->rollback($startCp);

            return false;
        }

        if ($stream->rawPeek(1)?->text !== '<') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $genStart = $stream->currentOffset();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->dummyAliasNatives,
                allowVariance: false,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        $afterGenCp = $stream->checkpoint();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $stream->rollback($startCp);

            return false;
        }

        $rawClass = null;
        if ($opTok->id === \T_DOUBLE_COLON) {
            $classTok = TphpSyntax::previousSignificantToken($stream, $opIdx);
            if ($classTok !== null && TokenStream::isNameToken($classTok)) {
                $rawClass = $classTok->text;
            }
        }

        $this->lastMemberOpIdx = $opIdx;
        $this->onGenericArgs(
            $opTok->id === \T_DOUBLE_COLON ? 'static_call' : 'member_call',
            $rawClass,
            $methodTok->text,
            $gen['phpDocArgs'],
            $genStart,
            $gen['endOffset'],
        );
        $stream->rollback($afterGenCp);

        return true;
    }

    private function tryProcessDirectCallGeneric(): bool
    {
        $stream = $this->stream;
        $tok = $stream->current();
        if ($tok === null) {
            return false;
        }

        if ($tok->id === \T_STRING && \in_array(strtolower($tok->text), ['true', 'false', 'null'], true)) {
            return false;
        }

        if ($stream->rawPeek(1)?->text !== '<') {
            return false;
        }

        $prevSig = TphpSyntax::previousSignificantToken($stream, $stream->index());
        if (
            $prevSig !== null
            && (
                $prevSig->id === \T_OBJECT_OPERATOR
                || $prevSig->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $prevSig->id === \T_DOUBLE_COLON
                || $prevSig->id === \T_NEW
                || $prevSig->id === \T_FUNCTION
                || isset(TphpSyntax::CLASSLIKE_TOKENS[$prevSig->id])
            )
        ) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $stream->advance();
        $genStart = $stream->currentOffset();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->dummyAliasNatives,
                allowVariance: false,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        $afterGenCp = $stream->checkpoint();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $stream->rollback($startCp);

            return false;
        }

        $this->onGenericArgs(
            'direct_call',
            TokenStream::isNameToken($tok) ? $tok->text : null,
            null,
            $gen['phpDocArgs'],
            $genStart,
            $gen['endOffset'],
        );
        $stream->rollback($afterGenCp);

        return true;
    }

    /**
     * Speculatively parses `<[covariant|contravariant] T [of Bound] [= Default], ...>`
     * without emitting diagnostics, registering template names into `$this->templates`.
     *
     * @return list<TemplateHeaderEntry>|null
     */
    protected function parseTemplateHeaderEntries(): ?array
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '<') {
            return null;
        }

        $stream->advance();
        $stream->skipTrivia();
        if ($stream->isClosingAngle()) {
            return null;
        }

        /** @var list<TemplateHeaderEntry> $entries */
        $entries = [];

        while (true) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return null;
            }

            $lower = strtolower($tok->text);
            if ($lower === 'covariant' || $lower === 'contravariant') {
                $stream->advance();
                $stream->skipTrivia();
                $tok = $stream->current();
            }

            if ($tok === null || ! TokenStream::isIdentifierLike($tok)) {
                return null;
            }

            $tName = $tok->text;
            $tStart = $tok->pos;
            $tEnd = $tok->pos + \strlen($tName);
            $this->templates[$tName] = true;
            $stream->advance();
            $stream->skipTrivia();

            $bound = null;
            if ($stream->currentText() !== null && strtolower($stream->currentText()) === 'of') {
                $stream->advance();
                $stream->skipTrivia();

                try {
                    $bound = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, false, true);
                } catch (TranspileError) {
                    return null;
                }
                if ($bound === null) {
                    return null;
                }
                $stream->skipTrivia();
            }

            $default = null;
            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();

                try {
                    $default = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, false, true);
                } catch (TranspileError) {
                    return null;
                }
                if ($default === null) {
                    return null;
                }
                $stream->skipTrivia();
            }

            $entries[] = [
                'name' => $tName,
                'startOffset' => $tStart,
                'endOffset' => $tEnd,
                'bound' => $bound,
                'default' => $default,
            ];

            if ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->isClosingAngle()) {
                    break;
                }

                continue;
            }

            if ($stream->isClosingAngle()) {
                break;
            }

            return null;
        }

        if ($stream->consumeClosingAngle() === null) {
            return null;
        }

        return $entries;
    }

    protected function parseAndInspectType(bool $isProperty, bool $isReturn, bool $allowBodylessReturn = true): ?TypeExpression
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            $expr = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, $isProperty, $isReturn, true, allowBodylessReturn: $allowBodylessReturn);
        } catch (TranspileError) {
            $stream->rollback($cp);

            return null;
        }

        if ($expr === null) {
            return null;
        }

        $afterCp = $stream->checkpoint();
        $this->onTypeExpression($expr);
        $stream->rollback($afterCp);

        return $expr;
    }

    /**
     * @param 'classlike'|'trait_use' $context
     */
    private function consumeGenericArgs(
        string $context,
        string $rawTargetName,
        ?string $memberName,
        bool $allowVariance,
    ): void {
        $stream = $this->stream;
        if ($stream->currentText() !== '<') {
            return;
        }

        $genStart = $stream->currentOffset();
        $cp = $stream->checkpoint();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->dummyAliasNatives,
                allowVariance: $allowVariance,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($cp);

            return;
        }

        $afterCp = $stream->checkpoint();
        $this->onGenericArgs($context, $rawTargetName, $memberName, $gen['phpDocArgs'], $genStart, $gen['endOffset']);
        $stream->rollback($afterCp);
    }

    private function scanParenExpressionArgs(): void
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '(') {
            return;
        }

        $stream->advance();
        $depth = 1;

        while (! $stream->eof() && $depth > 0) {
            $this->skipTrivia();
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->text === '(') {
                $depth++;
                $stream->advance();

                continue;
            }
            if ($t->text === ')') {
                $depth--;
                $stream->advance();

                continue;
            }
            if ($t->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                $this->processAnonymousClass();

                continue;
            }
            if (
                ($t->id === \T_FUNCTION || $t->id === \T_FN || $t->id === \T_STATIC)
                && ! TphpSyntax::startsHyphenatedType($stream)
            ) {
                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    if ($this->tryProcessDeclaration()) {
                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
                }
            }
            if ($this->tryProcessExpressionToken()) {
                continue;
            }
            $stream->advance();
        }
    }

    private function skipToParamEnd(bool $isPromoted = false): void
    {
        $stream = $this->stream;
        $paren = 0;
        $bracket = 0;
        $brace = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                $this->processAnonymousClass();

                continue;
            }
            if (
                $t->id === \T_FUNCTION
                || $t->id === \T_FN
                || ($t->id === \T_STATIC && ! TphpSyntax::startsHyphenatedType($stream))
            ) {
                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    if ($this->tryProcessDeclaration()) {
                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
                }
            }
            if ($isPromoted && $paren === 0 && $bracket === 0 && $brace === 0 && $t->id === \ord('{')) {
                $this->processPropertyHooks();

                continue;
            }
            if ($t->text === '(') {
                $paren++;
            } elseif ($t->text === ')') {
                if ($paren === 0 && $bracket === 0 && $brace === 0) {
                    return;
                }
                if ($paren > 0) {
                    $paren--;
                }
            } elseif ($t->text === '[') {
                $bracket++;
            } elseif ($t->text === ']') {
                if ($bracket > 0) {
                    $bracket--;
                }
            } elseif (TokenStream::isOpenBrace($t)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($t)) {
                if ($brace > 0) {
                    $brace--;
                }
            } elseif ($t->text === ',' && $paren === 0 && $bracket === 0 && $brace === 0) {
                return;
            } elseif ($this->tryProcessExpressionToken()) {
                continue;
            }

            $stream->advance();
        }
    }

    /**
     * @return array{line: int, column: int}
     */
    protected function offsetToUtf16Position(int $offset): array
    {
        if ($this->lineStarts === null) {
            /** @var list<int> $starts */
            $starts = [0];
            $pos = 0;
            while (($nlPos = strpos($this->source, "\n", $pos)) !== false) {
                $starts[] = $nlPos + 1;
                $pos = $nlPos + 1;
            }
            $this->lineStarts = $starts;
        }

        $lineStarts = $this->lineStarts;
        $clamped = max(0, min($offset, \strlen($this->source)));
        $low = 0;
        $high = \count($lineStarts) - 1;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($lineStarts[$mid] <= $clamped) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return ['line' => $low, 'column' => Utf16::length($this->source, $lineStarts[$low], $clamped)];
    }

    /**
     * @return list<string>
     */
    private function consumeClosureUseCaptures(): array
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '(') {
            return [];
        }

        $stream->advance();
        $depth = 1;
        /** @var list<string> $byValueVars */
        $byValueVars = [];
        $sawAmp = false;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }
            if ($t->text === '(') {
                $depth++;
            } elseif ($t->text === ')') {
                $depth--;
                if ($depth === 0) {
                    $stream->advance();

                    break;
                }
            } elseif ($depth === 1 && ! TokenStream::isTrivia($t)) {
                if ($t->text === ',') {
                    $sawAmp = false;
                } elseif ($t->text === '&') {
                    $sawAmp = true;
                } elseif ($t->id === \T_VARIABLE) {
                    if (! $sawAmp) {
                        $byValueVars[] = $t->text;
                    }
                    $sawAmp = false;
                }
            }
            $stream->advance();
        }

        return $byValueVars;
    }

    private function invalidateCatchVariable(): void
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $stream->skipTrivia();
            if ($stream->currentText() !== '(') {
                return;
            }
            $stream->advance();
            $depth = 1;
            while (! $stream->eof() && $depth > 0) {
                $t = $stream->current();
                if ($t === null) {
                    return;
                }
                if ($t->text === '(') {
                    $depth++;
                } elseif ($t->text === ')') {
                    $depth--;
                } elseif ($depth === 1 && $t->id === \T_VARIABLE) {
                    $this->onVariableInvalidated($t->text);
                }
                $stream->advance();
            }
        } finally {
            $stream->rollback($cp);
        }
    }

    private function invalidateDestructuringAssignmentTargets(): void
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            $first = $stream->current();
            if ($first === null) {
                return;
            }
            $isList = $first->id === \T_LIST;
            if ($isList) {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() !== '(') {
                    return;
                }
            }

            $openChar = $isList ? '(' : '[';
            $closeChar = $isList ? ')' : ']';
            $stream->advance();
            $depth = 1;
            /** @var list<string> $targets */
            $targets = [];

            while (! $stream->eof()) {
                $t = $stream->current();
                if ($t === null) {
                    return;
                }
                if ($t->text === $openChar) {
                    $depth++;
                } elseif ($t->text === $closeChar) {
                    $depth--;
                    if ($depth === 0) {
                        $stream->advance();

                        break;
                    }
                } elseif ($t->id === \T_VARIABLE && $stream->peekSignificant(1)?->id !== \T_DOUBLE_ARROW) {
                    $targets[] = $t->text;
                }
                $stream->advance();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === '=') {
                foreach ($targets as $varName) {
                    $this->onVariableInvalidated($varName);
                }
            }
        } finally {
            $stream->rollback($cp);
        }
    }

    private function findSignificantIndexAfter(int $fromIdx, int $nth): ?int
    {
        $count = $this->stream->count();
        $seen = 0;

        for ($i = $fromIdx + 1; $i < $count; $i++) {
            $t = $this->stream->tokenAt($i);
            if ($t === null || TokenStream::isTrivia($t)) {
                continue;
            }
            $seen++;
            if ($seen === $nth) {
                return $i;
            }
        }

        return null;
    }
}
