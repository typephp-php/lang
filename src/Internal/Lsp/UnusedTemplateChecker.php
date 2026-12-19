<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * 100% regex-free LSP linter warning when a declared `.tphp` generic template parameter (`<T>`)
 * on a function, method, closure, arrow, non-empty classlike, or generic `type` alias is never used.
 *
 * Respects inner template shadowing, cross-template bounds/defaults, PHPDoc tag usages
 * (`@param`, `@var`, `@property`, `@method`, etc.), typestate `mutates` / `@self-out`,
 * and empty phantom/marker classes (`class Marker<T> {}`).
 *
 * @phpstan-type TemplateDecl array{
 *     name: string,
 *     startOffset: int,
 *     endOffset: int,
 *     used: bool
 * }
 * @phpstan-type TemplateScope array{
 *     kind: 'classlike'|'callable'|'alias',
 *     isNonEmpty: bool,
 *     params: list<TemplateDecl>
 * }
 *
 * @internal
 */
final class UnusedTemplateChecker
{
    private const CLASSLIKE_TOKENS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
    ];

    private const MODIFIER_TOKENS = [
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_STATIC => true,
        \T_FINAL => true,
        \T_ABSTRACT => true,
        \T_READONLY => true,
        \T_VAR => true,
    ];

    private const DISALLOWED_LOCAL_TYPE_STARTERS = [
        \T_RETURN => true,
        \T_ECHO => true,
        \T_PRINT => true,
        \T_THROW => true,
        \T_YIELD => true,
        \T_YIELD_FROM => true,
        \T_STATIC => true,
        \T_CASE => true,
        \T_DEFAULT => true,
        \T_CLONE => true,
        \T_NEW => true,
        \T_GLOBAL => true,
        \T_INCLUDE => true,
        \T_INCLUDE_ONCE => true,
        \T_REQUIRE => true,
        \T_REQUIRE_ONCE => true,
        \T_EXIT => true,
        \T_BREAK => true,
        \T_CONTINUE => true,
        \T_GOTO => true,
        \T_IF => true,
        \T_ELSE => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_DO => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_SWITCH => true,
        \T_MATCH => true,
        \T_TRY => true,
        \T_CATCH => true,
        \T_FINALLY => true,
        \T_NAMESPACE => true,
        \T_USE => true,
        \T_CONST => true,
        \T_FUNCTION => true,
        \T_FN => true,
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_ABSTRACT => true,
        \T_FINAL => true,
        \T_READONLY => true,
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_VAR => true,
        \T_DECLARE => true,
        \T_UNSET => true,
        \T_ISSET => true,
        \T_EMPTY => true,
        \T_EVAL => true,
        \T_ENDIF => true,
        \T_ENDFOR => true,
        \T_ENDFOREACH => true,
        \T_ENDWHILE => true,
        \T_ENDSWITCH => true,
        \T_ENDDECLARE => true,
        \T_INSTANCEOF => true,
        \T_EXTENDS => true,
        \T_IMPLEMENTS => true,
    ];

    private const HYPHENATED_KEYWORD_TYPE_STARTERS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_STATIC => true,
    ];

    private const CAST_TOKENS = [
        \T_INT_CAST => true,
        \T_STRING_CAST => true,
        \T_BOOL_CAST => true,
        \T_DOUBLE_CAST => true,
        \T_ARRAY_CAST => true,
        \T_OBJECT_CAST => true,
        \T_UNSET_CAST => true,
    ];

    /**
     * @var list<int>
     */
    private readonly array $lineStarts;

    private readonly TokenStream $stream;

    /**
     * @var 'file'|'classlike'|'callable'|'hook'
     */
    private string $scopeKind = 'file';

    /**
     * @var list<TemplateScope>
     */
    private array $templateScopes = [];

    /**
     * @var array<string, true>
     */
    private array $activeTemplateNames = [];

    /**
     * @var array<string, string>
     */
    private array $dummyAliasNatives = [];

    /**
     * @var list<array<string, mixed>>
     */
    private array $diagnostics = [];

    private function __construct(
        private readonly string $source,
    ) {
        $this->lineStarts = self::computeLineStarts($source);
        $this->stream = TokenStream::fromSource($source);
    }

    /**
     * Scans `$source` and returns yellow warning diagnostics for unused `.tphp` `<T>` template parameters.
     *
     * @return list<array<string, mixed>>
     */
    public static function check(string $source): array
    {
        if ($source === '' || ! str_contains($source, '<')) {
            return [];
        }

        $checker = new self($source);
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

    private function scanBlock(bool $stopAtCloseBrace): void
    {
        $stream = $this->stream;
        $atStatementStart = true;
        $expectingCaseColon = false;
        $expectingControlParen = false;
        $controlParenDepth = 0;

        while (! $stream->eof()) {
            $this->skipTriviaInspectingDocblocks();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($stopAtCloseBrace && TokenStream::isCloseBrace($tok)) {
                $stream->advance();

                return;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $expectingCaseColon = false;
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
                $atStatementStart = true;

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                $expectingCaseColon = false;
                $stream->advance();
                $atStatementStart = true;

                continue;
            }

            if ($tok->id === \T_CASE || $tok->id === \T_DEFAULT) {
                $expectingCaseColon = true;
                $stream->advance();
                $atStatementStart = false;

                continue;
            }

            if ($tok->text === ':' && $expectingCaseColon) {
                $expectingCaseColon = false;
                $stream->advance();
                $atStatementStart = true;

                continue;
            }

            if ($atStatementStart && ($tok->id === \T_ELSE || $tok->id === \T_DO)) {
                $stream->advance();
                $this->skipTriviaInspectingDocblocks();
                if ($tok->id === \T_ELSE && $stream->currentText() === ':') {
                    $stream->advance();
                }
                $atStatementStart = true;

                continue;
            }

            if ($atStatementStart && ($tok->id === \T_IF || $tok->id === \T_ELSEIF || $tok->id === \T_WHILE || $tok->id === \T_FOR || $tok->id === \T_FOREACH)) {
                $expectingControlParen = true;
                $stream->advance();
                $atStatementStart = false;

                continue;
            }

            if ($expectingControlParen) {
                $expectingControlParen = false;
                if ($tok->text === '(') {
                    $controlParenDepth = 1;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
            } elseif ($controlParenDepth > 0) {
                if ($tok->text === '(') {
                    $controlParenDepth++;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
                if ($tok->text === ')') {
                    $controlParenDepth--;
                    $stream->advance();
                    if ($controlParenDepth === 0) {
                        $this->skipTriviaInspectingDocblocks();
                        if ($stream->currentText() === ':') {
                            $stream->advance();
                        }
                        $atStatementStart = true;
                    } else {
                        $atStatementStart = false;
                    }

                    continue;
                }
            }

            if ($atStatementStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type' && $this->isTypeAliasDeclarationStart()) {
                    $this->processTypeAlias();
                    $atStatementStart = true;

                    continue;
                }
                if ($lower === 'import' && $this->isImportTypeStart()) {
                    $this->skipImportType();
                    $atStatementStart = true;

                    continue;
                }
            }

            if ($atStatementStart && $this->scopeKind === 'classlike' && $tok->id === \T_USE) {
                $this->processTraitUse();
                $atStatementStart = true;

                continue;
            }

            if ($tok->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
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
                && ! $this->startsHyphenatedType()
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
                ! $this->startsHyphenatedType()
                && (self::isModifierToken($tok) || isset(self::CLASSLIKE_TOKENS[$tok->id]) || $tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_CONST)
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

            if ($this->tryProcessExpressionToken()) {
                $atStatementStart = false;

                continue;
            }

            $stream->advance();
            $atStatementStart = false;
        }
    }

    private function scanArrowBody(): void
    {
        $stream = $this->stream;
        $stream->skipTrivia();
        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            return;
        }
        $stream->advance();

        $parenDepth = 0;
        $bracketDepth = 0;

        while (! $stream->eof()) {
            $this->skipTriviaInspectingDocblocks();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if (
                $parenDepth === 0
                && $bracketDepth === 0
                && (
                    $tok->text === ';'
                    || $tok->text === ','
                    || $tok->text === ')'
                    || $tok->text === ']'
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

            if ($tok->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                $this->processAnonymousClass();

                continue;
            }

            if ($tok->text === '<' && $this->tryProcessShorthandGenericArrow()) {
                continue;
            }

            if (($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC) && ! $this->startsHyphenatedType()) {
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

    private function tryProcessDeclaration(): bool
    {
        $stream = $this->stream;
        $startCp = $stream->checkpoint();
        $firstTokenIdx = $stream->index();
        $firstTok = $stream->current();
        if ($firstTok === null) {
            return false;
        }

        $prevSig = $this->previousSignificantToken($firstTokenIdx);
        if ($prevSig !== null && $prevSig->id === \T_DOUBLE_COLON) {
            return false;
        }

        $isStatic = false;
        $hasModifiers = false;

        while (true) {
            $curr = $stream->current();
            if ($curr === null) {
                break;
            }
            if (self::isModifierToken($curr) && ! $this->startsHyphenatedType()) {
                $hasModifiers = true;
                if ($curr->id === \T_STATIC) {
                    $isStatic = true;
                }
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '(') {
                    $stream->skipBalanced('(', ')');
                    $stream->skipTrivia();
                }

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

        if (isset(self::CLASSLIKE_TOKENS[$targetTok->id]) && ! $this->startsHyphenatedType()) {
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
                $this->processFunctionOrMethod($existingDoc);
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
                $this->processUntypedProperty();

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
        $stream->advance();
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $stream->advance();

        $prevScopeKind = $this->scopeKind;
        $prevActiveNames = $this->activeTemplateNames;
        $this->scopeKind = 'classlike';

        $pushedScope = false;

        try {
            if ($stream->rawPeek()?->text === '<') {
                $pushedScope = $this->parseAndPushTemplateScope('classlike');
            }

            if ($existingDoc !== null) {
                $this->markUsedInDocblock($existingDoc->text);
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->current() !== null) {
                    $stream->advance();
                }
            }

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
                            $this->consumeAndMarkGenericArgs(allowVariance: false);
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
                $stream->advance();
                $stream->skipTrivia();
                $isNonEmpty = $stream->current() !== null && ! TokenStream::isCloseBrace($stream->current());

                if ($pushedScope && $this->templateScopes !== []) {
                    $topIdx = \count($this->templateScopes) - 1;
                    $topScope = $this->templateScopes[$topIdx];
                    $topScope['isNonEmpty'] = $isNonEmpty;
                    $this->templateScopes[$topIdx] = $topScope;
                }

                $this->scanBlock(stopAtCloseBrace: true);
            }
        } finally {
            if ($pushedScope) {
                $this->popAndReportTemplateScope();
            }
            $this->scopeKind = $prevScopeKind;
            $this->activeTemplateNames = $prevActiveNames;
        }
    }

    private function isAnonymousClassAfterNew(): bool
    {
        $stream = $this->stream;
        if ($stream->currentId() !== \T_NEW) {
            return false;
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $stream->skipAttributeGroups();
            $stream->skipTrivia();

            if ($stream->currentId() === \T_READONLY) {
                $stream->advance();
                $stream->skipTrivia();
            }

            return $stream->currentId() === \T_CLASS;
        } finally {
            $stream->rollback($cp);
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
            $this->scanParenArgs();
        }

        $prevScopeKind = $this->scopeKind;
        $this->scopeKind = 'classlike';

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
                        $pTok = $stream->current();
                        if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                            break;
                        }
                        $stream->advance();
                        if ($stream->rawPeek()?->text === '<') {
                            $this->consumeAndMarkGenericArgs(allowVariance: false);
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
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            }
        } finally {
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
                $this->consumeAndMarkGenericArgs(allowVariance: false);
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

    private function processFunctionOrMethod(?PhpToken $existingDoc): void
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
        $prevActiveNames = $this->activeTemplateNames;
        $this->scopeKind = 'callable';
        $pushedScope = false;

        try {
            if ($stream->rawPeek()?->text === '<') {
                $pushedScope = $this->parseAndPushTemplateScope('callable');
            }

            if ($existingDoc !== null) {
                $this->markUsedInDocblock($existingDoc->text);
            }

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType();
            }

            $stream->skipTrivia();
            $mutTok = $stream->current();
            if ($mutTok !== null && TokenStream::isIdentifierLike($mutTok) && strtolower($mutTok->text) === 'mutates') {
                $this->processMutatesClause();
            }

            $stream->skipTrivia();
            $afterSig = $stream->current();
            if ($afterSig !== null && TokenStream::isOpenBrace($afterSig)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } elseif ($afterSig !== null && $afterSig->text === ';') {
                $stream->advance();
            }
        } finally {
            if ($pushedScope) {
                $this->popAndReportTemplateScope();
            }
            $this->scopeKind = $prevScopeKind;
            $this->activeTemplateNames = $prevActiveNames;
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
        $prevActiveNames = $this->activeTemplateNames;
        $this->scopeKind = 'callable';
        $pushedScope = false;

        try {
            if ($stream->currentText() === '<') {
                $pushedScope = $this->parseAndPushTemplateScope('callable');
            }

            if ($existingDoc !== null) {
                $this->markUsedInDocblock($existingDoc->text);
            }

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentId() === \T_USE) {
                $stream->advance();
                $stream->skipTrivia();
                $stream->skipBalanced('(', ')');
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType();
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            }
        } finally {
            if ($pushedScope) {
                $this->popAndReportTemplateScope();
            }
            $this->scopeKind = $prevScopeKind;
            $this->activeTemplateNames = $prevActiveNames;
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
        $prevActiveNames = $this->activeTemplateNames;
        $this->scopeKind = 'callable';
        $pushedScope = false;

        try {
            if ($stream->currentText() === '<') {
                $pushedScope = $this->parseAndPushTemplateScope('callable');
            }

            if ($existingDoc !== null) {
                $this->markUsedInDocblock($existingDoc->text);
            }

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType();
            }

            $this->scanArrowBody();
        } finally {
            if ($pushedScope) {
                $this->popAndReportTemplateScope();
            }
            $this->scopeKind = $prevScopeKind;
            $this->activeTemplateNames = $prevActiveNames;
        }
    }

    private function tryProcessShorthandGenericArrow(): bool
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();
        if ($stream->currentText() !== '<') {
            return false;
        }

        $prevActiveNames = $this->activeTemplateNames;
        $parsed = $this->parseTemplateEntriesSpeculative();
        if ($parsed === null) {
            $this->activeTemplateNames = $prevActiveNames;
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $this->activeTemplateNames = $prevActiveNames;
            $stream->rollback($cp);

            return false;
        }

        $paramCp = $stream->checkpoint();
        if (! $stream->skipBalanced('(', ')')) {
            $this->activeTemplateNames = $prevActiveNames;
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();

            try {
                $retTest = TypeParser::parse($stream, $this->activeTemplateNames, $this->dummyAliasNatives, false, true, true);
            } catch (TranspileError) {
                $retTest = null;
            }
            if ($retTest === null) {
                $this->activeTemplateNames = $prevActiveNames;
                $stream->rollback($cp);

                return false;
            }
            $stream->skipTrivia();
        }

        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            $this->activeTemplateNames = $prevActiveNames;
            $stream->rollback($cp);

            return false;
        }

        $prevScopeKind = $this->scopeKind;
        $this->scopeKind = 'callable';
        $this->pushParsedTemplateEntries('callable', $parsed);

        try {
            $stream->rollback($paramCp);
            $this->processParameterList();
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType();
            }
            $this->scanArrowBody();

            return true;
        } finally {
            $this->popAndReportTemplateScope();
            $this->scopeKind = $prevScopeKind;
            $this->activeTemplateNames = $prevActiveNames;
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
        $stream->advance();
        $stream->skipTrivia();

        $prevActiveNames = $this->activeTemplateNames;
        $pushedScope = false;

        try {
            if ($stream->currentText() === '<') {
                $pushedScope = $this->parseAndPushTemplateScope('alias');
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== '=') {
                return;
            }
            $stream->advance();
            $stream->skipTrivia();

            $this->parseAndMarkType(false, false);

            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }
            if ($stream->currentText() === ';') {
                $stream->advance();
            }
        } finally {
            if ($pushedScope) {
                $this->popAndReportTemplateScope();
            }
            $this->activeTemplateNames = $prevActiveNames;
        }
    }

    private function skipImportType(): void
    {
        $stream = $this->stream;
        while (! $stream->eof() && $stream->currentText() !== ';') {
            $stream->advance();
        }
        if ($stream->currentText() === ';') {
            $stream->advance();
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
                if ($curr !== null && self::isModifierToken($curr)) {
                    $isPromoted = true;
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(') {
                        $stream->skipBalanced('(', ')');
                        $stream->skipTrivia();
                    }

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

            $curr = $stream->current();
            if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                $this->parseAndMarkType($isPromoted, false);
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
            if ($stream->currentId() === \T_VARIABLE) {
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

    private function processReturnType(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $this->parseAndMarkType(false, true);
    }

    private function processMutatesClause(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '<') {
            $argCount = $this->consumeAndMarkGenericArgs(allowVariance: false);
            $this->markEnclosingClassTypestateSlots($argCount);

            return;
        }

        $this->parseAndMarkType(false, true);
        $this->markEnclosingClassTypestateSlots(null);
    }

    private function tryProcessTypedProperty(): bool
    {
        $stream = $this->stream;
        $propType = $this->parseAndMarkType(true, false);
        if ($propType === null) {
            return false;
        }

        $stream->skipTrivia();
        $firstVar = $stream->current();
        if ($firstVar === null || $firstVar->id !== \T_VARIABLE) {
            return false;
        }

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
            if ($parenDepth === 0 && $bracketDepth === 0 && $t->text === ',' && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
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
                if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                    $this->processAnonymousClass();

                    continue;
                }
                if ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! $this->startsHyphenatedType())) {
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
                if ($t->id === \ord('{')) {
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

        return true;
    }

    private function processUntypedProperty(): void
    {
        $stream = $this->stream;
        $firstVar = $stream->current();
        if ($firstVar === null || $firstVar->id !== \T_VARIABLE) {
            return;
        }

        $stream->advance();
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
            if ($parenDepth === 0 && $bracketDepth === 0 && $t->text === ',' && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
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
                if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                    $this->processAnonymousClass();

                    continue;
                }
                if ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! $this->startsHyphenatedType())) {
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
                $this->skipTriviaInspectingDocblocks();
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

        $constType = $this->parseAndMarkType(false, false);
        $stream->skipTrivia();
        $nameTok = $stream->current();
        if ($constType === null || $nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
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
        if ($firstTok === null || $firstTok->id === \T_VARIABLE) {
            return false;
        }

        if (
            isset(self::DISALLOWED_LOCAL_TYPE_STARTERS[$firstTok->id])
            && ! (isset(self::HYPHENATED_KEYWORD_TYPE_STARTERS[$firstTok->id]) && $this->startsHyphenatedType())
        ) {
            return false;
        }

        if (
            $firstTok->id === \T_STRING
            && $stream->rawPeek(1)?->text === '('
            && strtolower($firstTok->text) !== 'closure'
        ) {
            return false;
        }

        $startCp = $stream->checkpoint();

        try {
            $localType = TypeParser::parse($stream, $this->activeTemplateNames, $this->dummyAliasNatives, false, false, true);
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        if ($localType === null) {
            $stream->rollback($startCp);

            return false;
        }

        if (
            isset(self::CAST_TOKENS[$firstTok->id])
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
            $this->markUsedInPhpDoc($localType->phpDocType);

            return true;
        }

        if ($nextText === ',') {
            $afterVarsCp = $stream->checkpoint();
            while ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();
                $extraVar = $stream->current();
                if ($extraVar === null || $extraVar->id !== \T_VARIABLE || $extraVar->text === '$this') {
                    $stream->rollback($startCp);

                    return false;
                }
                $stream->advance();
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== ';') {
                $stream->rollback($startCp);

                return false;
            }

            $stream->rollback($afterVarsCp);
            $this->markUsedInPhpDoc($localType->phpDocType);

            return true;
        }

        if ($nextText !== '=') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $this->markUsedInPhpDoc($localType->phpDocType);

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
        $this->consumeAndMarkGenericArgs(allowVariance: false);

        return true;
    }

    private function tryProcessMemberCallGeneric(): bool
    {
        $stream = $this->stream;
        $startCp = $stream->checkpoint();

        $stream->advance();
        $stream->skipTrivia();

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

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->activeTemplateNames,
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

        $this->markUsedInPhpDoc(implode(', ', $gen['phpDocArgs']));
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

        $prevSig = $this->previousSignificantToken($stream->index());
        if (
            $prevSig !== null
            && (
                $prevSig->id === \T_OBJECT_OPERATOR
                || $prevSig->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $prevSig->id === \T_DOUBLE_COLON
                || $prevSig->id === \T_NEW
                || $prevSig->id === \T_FUNCTION
                || isset(self::CLASSLIKE_TOKENS[$prevSig->id])
            )
        ) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $stream->advance();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->activeTemplateNames,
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

        $this->markUsedInPhpDoc(implode(', ', $gen['phpDocArgs']));
        $stream->rollback($afterGenCp);

        return true;
    }

    /**
     * @param 'classlike'|'callable'|'alias' $kind
     */
    private function parseAndPushTemplateScope(string $kind): bool
    {
        $entries = $this->parseTemplateEntriesSpeculative();
        if ($entries === null || $entries === []) {
            return false;
        }

        $this->pushParsedTemplateEntries($kind, $entries);

        return true;
    }

    /**
     * @return list<array{name: string, startOffset: int, endOffset: int, boundDoc: ?string, defaultDoc: ?string}>|null
     */
    private function parseTemplateEntriesSpeculative(): ?array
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

        /** @var list<array{name: string, startOffset: int, endOffset: int, boundDoc: ?string, defaultDoc: ?string}> $entries */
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
            $this->activeTemplateNames[$tName] = true;
            $stream->advance();
            $stream->skipTrivia();

            $boundDoc = null;
            if ($stream->currentText() !== null && strtolower($stream->currentText()) === 'of') {
                $stream->advance();
                $stream->skipTrivia();

                try {
                    $bound = TypeParser::parse($stream, $this->activeTemplateNames, $this->dummyAliasNatives, false, false, true);
                } catch (TranspileError) {
                    return null;
                }
                if ($bound === null) {
                    return null;
                }
                $boundDoc = $bound->phpDocType;
                $stream->skipTrivia();
            }

            $defaultDoc = null;
            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();

                try {
                    $default = TypeParser::parse($stream, $this->activeTemplateNames, $this->dummyAliasNatives, false, false, true);
                } catch (TranspileError) {
                    return null;
                }
                if ($default === null) {
                    return null;
                }
                $defaultDoc = $default->phpDocType;
                $stream->skipTrivia();
            }

            $entries[] = [
                'name' => $tName,
                'startOffset' => $tStart,
                'endOffset' => $tEnd,
                'boundDoc' => $boundDoc,
                'defaultDoc' => $defaultDoc,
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

    /**
     * @param 'classlike'|'callable'|'alias' $kind
     * @param list<array{name: string, startOffset: int, endOffset: int, boundDoc: ?string, defaultDoc: ?string}> $entries
     */
    private function pushParsedTemplateEntries(string $kind, array $entries): void
    {
        /** @var list<TemplateDecl> $params */
        $params = [];
        foreach ($entries as $entry) {
            $params[] = [
                'name' => $entry['name'],
                'startOffset' => $entry['startOffset'],
                'endOffset' => $entry['endOffset'],
                'used' => false,
            ];
        }

        $this->templateScopes[] = [
            'kind' => $kind,
            'isNonEmpty' => $kind !== 'classlike',
            'params' => $params,
        ];

        foreach ($entries as $entry) {
            if ($entry['boundDoc'] !== null) {
                $this->markUsedInPhpDoc($entry['boundDoc'], excludeSelf: $entry['name']);
            }
            if ($entry['defaultDoc'] !== null) {
                $this->markUsedInPhpDoc($entry['defaultDoc'], excludeSelf: $entry['name']);
            }
        }
    }

    private function popAndReportTemplateScope(): void
    {
        $scope = array_pop($this->templateScopes);
        if ($scope === null) {
            return;
        }

        if ($scope['kind'] === 'classlike' && ! $scope['isNonEmpty']) {
            return;
        }

        foreach ($scope['params'] as $param) {
            if ($param['used']) {
                continue;
            }

            $startPos = self::offsetToUtf16Position($this->source, $this->lineStarts, $param['startOffset']);
            $endPos = self::offsetToUtf16Position($this->source, $this->lineStarts, $param['endOffset']);

            $this->diagnostics[] = [
                'range' => [
                    'start' => ['line' => $startPos['line'], 'character' => $startPos['column']],
                    'end' => ['line' => $endPos['line'], 'character' => $endPos['column']],
                ],
                'severity' => 2,
                'source' => 'tphp',
                'code' => 'unused_template_parameter',
                'message' => "Generic type parameter '{$param['name']}' is declared but never used",
            ];
        }
    }

    private function parseAndMarkType(bool $isProperty, bool $isReturn): ?\TypePHP\Lang\Internal\Transpiler\TypeExpression
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            $expr = TypeParser::parse($stream, $this->activeTemplateNames, $this->dummyAliasNatives, $isProperty, $isReturn, true);
        } catch (TranspileError) {
            $stream->rollback($cp);

            return null;
        }

        if ($expr === null) {
            return null;
        }

        $this->markUsedInPhpDoc($expr->phpDocType);

        return $expr;
    }

    private function consumeAndMarkGenericArgs(bool $allowVariance): int
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '<') {
            return 0;
        }

        $cp = $stream->checkpoint();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->activeTemplateNames,
                $this->dummyAliasNatives,
                allowVariance: $allowVariance,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($cp);

            return 0;
        }

        $this->markUsedInPhpDoc(implode(', ', $gen['phpDocArgs']));

        return \count($gen['phpDocArgs']);
    }

    private function markEnclosingClassTypestateSlots(?int $argCount): void
    {
        for ($i = \count($this->templateScopes) - 1; $i >= 0; $i--) {
            if ($this->templateScopes[$i]['kind'] !== 'classlike') {
                continue;
            }

            $scope = $this->templateScopes[$i];
            /** @var list<TemplateDecl> $updatedParams */
            $updatedParams = [];
            foreach ($scope['params'] as $pIdx => $param) {
                if ($argCount === null || $pIdx < $argCount) {
                    $param['used'] = true;
                }
                $updatedParams[] = $param;
            }
            $scope['params'] = $updatedParams;
            $this->templateScopes[$i] = $scope;

            return;
        }
    }

    private function markTemplateNameUsed(string $name): void
    {
        for ($i = \count($this->templateScopes) - 1; $i >= 0; $i--) {
            $scope = $this->templateScopes[$i];
            foreach ($scope['params'] as $pIdx => $param) {
                if ($param['name'] === $name) {
                    $scope['params'][$pIdx]['used'] = true;
                    $this->templateScopes[$i] = $scope;

                    return;
                }
            }
        }
    }

    private function markUsedInPhpDoc(string $phpDoc, ?string $excludeSelf = null): void
    {
        if ($this->templateScopes === [] || $phpDoc === '') {
            return;
        }

        $len = \strlen($phpDoc);
        $inQuote = null;
        /** @var list<string> $delimStack */
        $delimStack = [];
        $i = 0;

        while ($i < $len) {
            $ch = $phpDoc[$i];

            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i += 2;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                $i++;

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
                $i++;

                continue;
            }

            if ($ch === '{' || $ch === '(' || $ch === '<' || $ch === '[') {
                $delimStack[] = $ch;
                $i++;

                continue;
            }

            if ($ch === '}' || $ch === ')' || $ch === '>' || $ch === ']') {
                if ($delimStack !== []) {
                    array_pop($delimStack);
                }
                $i++;

                continue;
            }

            if ($ch === '$') {
                $i++;
                while ($i < $len && (ctype_alnum($phpDoc[$i]) || $phpDoc[$i] === '_' || \ord($phpDoc[$i]) >= 128)) {
                    $i++;
                }

                continue;
            }

            if (ctype_alpha($ch) || $ch === '_' || \ord($ch) >= 128) {
                $start = $i;
                $i++;
                while ($i < $len) {
                    $c = $phpDoc[$i];
                    if (ctype_alnum($c) || $c === '_' || \ord($c) >= 128) {
                        $i++;

                        continue;
                    }
                    if ($c === '-' && $i + 1 < $len && (ctype_alpha($phpDoc[$i + 1]) || $phpDoc[$i + 1] === '_')) {
                        $i++;

                        continue;
                    }

                    break;
                }

                $ident = substr($phpDoc, $start, $i - $start);
                if (str_contains($ident, '-') || ($excludeSelf !== null && $ident === $excludeSelf)) {
                    continue;
                }

                $prevChar = $start > 0 ? $phpDoc[$start - 1] : '';
                $prevTwo = $start > 1 ? substr($phpDoc, $start - 2, 2) : '';
                $nextChar = $i < $len ? $phpDoc[$i] : '';

                $inShapeBrace = $delimStack !== [] && $delimStack[\count($delimStack) - 1] === '{';
                $isShapeKey = $inShapeBrace && self::isFollowedByShapeColon($phpDoc, $i, $len);

                if ($prevChar !== '\\' && $nextChar !== '\\' && $prevTwo !== '::' && ! $isShapeKey) {
                    $this->markTemplateNameUsed($ident);
                }

                continue;
            }

            $i++;
        }
    }

    private function markUsedInDocblock(string $docText): void
    {
        if ($this->templateScopes === [] || ! str_contains($docText, '@')) {
            return;
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $docText));
        foreach ($lines as $line) {
            $trimmed = ltrim($line, " \t/*");
            if (str_ends_with(rtrim($trimmed), '*/')) {
                $trimmed = rtrim(substr(rtrim($trimmed), 0, -2));
            }
            if (! str_starts_with($trimmed, '@')) {
                continue;
            }

            foreach (explode(' @', $trimmed) as $idx => $part) {
                $chunk = $idx === 0 ? $part : ('@' . $part);
                $spacePos = strcspn($chunk, " \t");
                $tagName = strtolower(substr($chunk, 0, $spacePos));
                $body = ltrim(substr($chunk, $spacePos));

                if (str_starts_with($tagName, '@phpstan-')) {
                    $tagName = '@' . substr($tagName, 9);
                } elseif (str_starts_with($tagName, '@psalm-')) {
                    $tagName = '@' . substr($tagName, 7);
                }

                if (
                    $tagName === '@template'
                    || $tagName === '@template-covariant'
                    || $tagName === '@template-contravariant'
                ) {
                    continue;
                }

                if ($tagName === '@self-out' || $tagName === '@this-out') {
                    $this->markEnclosingClassTypestateSlots(null);
                }

                if ($body !== '') {
                    $this->markUsedInPhpDoc($body);
                }
            }
        }
    }

    private function skipTriviaInspectingDocblocks(): void
    {
        $stream = $this->stream;
        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null || ! TokenStream::isTrivia($tok)) {
                return;
            }
            if ($tok->id === \T_DOC_COMMENT && $this->templateScopes !== []) {
                $this->markUsedInDocblock($tok->text);
            }
            $stream->advance();
        }
    }

    private function scanParenArgs(): void
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '(') {
            return;
        }
        $stream->advance();
        $depth = 1;

        while (! $stream->eof() && $depth > 0) {
            $this->skipTriviaInspectingDocblocks();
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
            if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                $this->processAnonymousClass();

                continue;
            }
            if (($t->id === \T_FUNCTION || $t->id === \T_FN || $t->id === \T_STATIC) && ! $this->startsHyphenatedType()) {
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
            if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                $this->processAnonymousClass();

                continue;
            }
            if (
                $t->id === \T_FUNCTION
                || $t->id === \T_FN
                || ($t->id === \T_STATIC && ! $this->startsHyphenatedType())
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

    private function startsHyphenatedType(): bool
    {
        return $this->stream->rawPeek(1)?->text === '-'
            && TokenStream::isIdentifierLike($this->stream->rawPeek(2));
    }

    private function isTypeAliasDeclarationStart(): bool
    {
        $second = $this->stream->peekSignificant(1);
        if ($second === null || ! TokenStream::isIdentifierLike($second)) {
            return false;
        }
        $third = $this->stream->peekSignificant(2);

        return $third !== null && ($third->text === '=' || $third->text === '<');
    }

    private function isImportTypeStart(): bool
    {
        $second = $this->stream->peekSignificant(1);
        if ($second === null || strtolower($second->text) !== 'type') {
            return false;
        }
        $third = $this->stream->peekSignificant(2);

        return $third !== null && (TokenStream::isIdentifierLike($third) || $third->text === '{');
    }

    private function previousSignificantToken(int $beforeIndex): ?PhpToken
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $this->stream->tokenAt($i);
            if ($tok !== null && ! TokenStream::isTrivia($tok)) {
                return $tok;
            }
        }

        return null;
    }

    private static function isModifierToken(PhpToken $tok): bool
    {
        if (isset(self::MODIFIER_TOKENS[$tok->id])) {
            return true;
        }

        return (\defined('T_PUBLIC_SET') && $tok->id === \constant('T_PUBLIC_SET'))
            || (\defined('T_PROTECTED_SET') && $tok->id === \constant('T_PROTECTED_SET'))
            || (\defined('T_PRIVATE_SET') && $tok->id === \constant('T_PRIVATE_SET'));
    }

    private static function isFollowedByShapeColon(string $text, int $from, int $len): bool
    {
        $j = $from;
        while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t")) {
            $j++;
        }
        if ($j < $len && $text[$j] === '?') {
            $j++;
            while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t")) {
                $j++;
            }
        }

        return $j < $len && $text[$j] === ':' && ($j + 1 >= $len || $text[$j + 1] !== ':');
    }

    /**
     * @return list<int>
     */
    private static function computeLineStarts(string $text): array
    {
        /** @var list<int> $starts */
        $starts = [0];
        $offset = 0;

        while (($nlPos = strpos($text, "\n", $offset)) !== false) {
            $starts[] = $nlPos + 1;
            $offset = $nlPos + 1;
        }

        return $starts;
    }

    /**
     * @param list<int> $lineStarts
     *
     * @return array{line: int, column: int}
     */
    private static function offsetToUtf16Position(string $text, array $lineStarts, int $offset): array
    {
        $clamped = max(0, min($offset, \strlen($text)));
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

        $lineStart = $lineStarts[$low];
        $pos = $lineStart;
        $units = 0;

        while ($pos < $clamped) {
            $byte = \ord($text[$pos]);
            if ($byte < 0x80) {
                $pos += 1;
                $units += 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $pos += 2;
                $units += 1;
            } elseif (($byte & 0xF0) === 0xE0) {
                $pos += 3;
                $units += 1;
            } elseif (($byte & 0xF8) === 0xF0) {
                $pos += 4;
                $units += 2;
            } else {
                $pos += 1;
                $units += 1;
            }
        }

        return ['line' => $low, 'column' => $units];
    }
}
