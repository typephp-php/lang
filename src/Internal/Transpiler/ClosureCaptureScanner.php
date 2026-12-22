<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;

/**
 * Pure `\PhpToken` variable-capture analyzer for multi-line auto-capturing closures (`fn (...) { ... }`).
 *
 * Identifies outer variables referenced inside a closure body (including nested `fn` bubbling,
 * string interpolation, and dynamic `$obj->$prop`) while excluding `$this`, superglobals,
 * parameters, `foreach`/`catch`/`global`/`static` locals, unconditionally assigned locals,
 * static property accesses (`Foo::$bar`), and nested long `function () {}` bodies.
 *
 * @internal
 */
final class ClosureCaptureScanner
{
    private const SUPERGLOBALS = [
        '$GLOBALS' => true,
        '$_SERVER' => true,
        '$_GET' => true,
        '$_POST' => true,
        '$_FILES' => true,
        '$_COOKIE' => true,
        '$_SESSION' => true,
        '$_REQUEST' => true,
        '$_ENV' => true,
    ];

    /**
     * Resolves the exclusive upper token index for outer-variable scanning before a multi-line
     * `fn (...) { ... }` closure at `$fnIdx`. Steps backward past optional `static` and `#[...]`
     * attributes so `$f = static fn () { ... }` excludes the uninitialized LHS variable `$f`
     * while preserving any earlier assignment to `$f` above the statement.
     */
    public static function resolveOuterScanEnd(TokenStream $stream, int $fnIdx): int
    {
        $declStartIdx = $fnIdx;

        while (true) {
            $prevIdx = TphpSyntax::previousSignificantIndex($stream, $declStartIdx);
            if ($prevIdx === null) {
                break;
            }

            $prevTok = $stream->tokenAt($prevIdx);
            if ($prevTok === null) {
                break;
            }

            if ($prevTok->id === \T_STATIC) {
                $declStartIdx = $prevIdx;

                continue;
            }

            if ($prevTok->text === ']') {
                $attrOpenIdx = self::findAttributeGroupStartBackwards($stream, $prevIdx);
                if ($attrOpenIdx !== null) {
                    $declStartIdx = $attrOpenIdx;

                    continue;
                }
            }

            break;
        }

        $eqIdx = TphpSyntax::previousSignificantIndex($stream, $declStartIdx);
        if ($eqIdx !== null && $stream->tokenAt($eqIdx)?->text === '=') {
            $lhsIdx = TphpSyntax::previousSignificantIndex($stream, $eqIdx);
            if ($lhsIdx !== null && $stream->tokenAt($lhsIdx)?->id === \T_VARIABLE) {
                return $lhsIdx;
            }
        }

        return $declStartIdx;
    }

    private static function findAttributeGroupStartBackwards(TokenStream $stream, int $closeBracketIdx): ?int
    {
        $depth = 1;

        for ($i = $closeBracketIdx - 1; $i >= 0; $i--) {
            $tok = $stream->tokenAt($i);
            if ($tok === null) {
                return null;
            }
            if ($tok->text === ']') {
                $depth++;
            } elseif ($tok->id === \T_ATTRIBUTE) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            } elseif ($tok->text === '[') {
                $depth--;
                if ($depth === 0) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Collects outer variables declared/visible between `$scopeStartIdx` and `$beforeIdx`
     * (merged with `$inheritedOuterVars` from enclosing `fn` closures), skipping nested
     * class/function/closure bodies.
     *
     * @param array<string, true> $inheritedOuterVars
     *
     * @return array<string, true>
     */
    public static function collectOuterVars(
        TokenStream $stream,
        int $scopeStartIdx,
        int $beforeIdx,
        array $inheritedOuterVars = [],
    ): array {
        $cp = $stream->checkpoint();

        try {
            /** @var array<string, true> $vars */
            $vars = $inheritedOuterVars;
            $stream->seek($scopeStartIdx);

            while (! $stream->eof() && $stream->index() < $beforeIdx) {
                $stream->skipTrivia();
                if ($stream->index() >= $beforeIdx) {
                    break;
                }

                $tok = $stream->current();
                if ($tok === null) {
                    break;
                }

                if ($tok->id === \T_ATTRIBUTE) {
                    $stream->skipAttributeGroups();

                    continue;
                }

                if (isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id]) && ! TphpSyntax::startsHyphenatedType($stream)) {
                    $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
                    if ($prev?->id !== \T_DOUBLE_COLON) {
                        while (! $stream->eof() && $stream->index() < $beforeIdx) {
                            $c = $stream->current();
                            if ($c === null || TokenStream::isOpenBrace($c)) {
                                break;
                            }
                            $stream->advance();
                        }
                        if ($stream->index() < $beforeIdx && $stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                            $stream->skipBalanced('{', '}');
                        }

                        continue;
                    }
                }

                if ($tok->id === \T_FUNCTION || $tok->id === \T_FN) {
                    $isFn = $tok->id === \T_FN;
                    $stream->advance();
                    $stream->skipTrivia();

                    if ($stream->currentText() === '&') {
                        $stream->advance();
                        $stream->skipTrivia();
                    }

                    if (! $isFn && TokenStream::isIdentifierLike($stream->current())) {
                        $stream->advance();
                        $stream->skipTrivia();
                    }

                    if (TphpSyntax::isGenericOpenToken($stream->current())) {
                        TphpSyntax::skipAngles($stream);
                        $stream->skipTrivia();
                    }

                    if ($stream->currentText() === '(') {
                        $stream->skipBalanced('(', ')');
                        $stream->skipTrivia();
                    }

                    if (! $isFn && $stream->currentId() === \T_USE) {
                        $stream->advance();
                        $stream->skipTrivia();
                        if ($stream->currentText() === '(') {
                            $stream->advance();
                            $pDepth = 1;
                            while (! $stream->eof() && $pDepth > 0 && $stream->index() < $beforeIdx) {
                                $ut = $stream->current();
                                if ($ut === null) {
                                    break;
                                }
                                if ($ut->text === '(') {
                                    $pDepth++;
                                } elseif ($ut->text === ')') {
                                    $pDepth--;
                                } elseif ($ut->id === \T_VARIABLE && self::isCapturableVarName($ut->text)) {
                                    $vars[$ut->text] = true;
                                }
                                $stream->advance();
                            }
                            $stream->skipTrivia();
                        }
                    }

                    if ($stream->currentText() === ':') {
                        $stream->advance();
                        self::skipReturnTypeHeader($stream);
                    }

                    $stream->skipTrivia();
                    $bodyTok = $stream->current();
                    if ($stream->index() < $beforeIdx && $bodyTok !== null && TokenStream::isOpenBrace($bodyTok)) {
                        $stream->skipBalanced('{', '}');

                        continue;
                    }

                    if ($isFn && $stream->index() < $beforeIdx && $stream->currentId() === \T_DOUBLE_ARROW) {
                        self::skipArrowExpr($stream);

                        continue;
                    }

                    continue;
                }

                if ($tok->id === \T_VARIABLE && self::isCapturableVarName($tok->text)) {
                    $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
                    if ($prev?->id !== \T_DOUBLE_COLON) {
                        $vars[$tok->text] = true;
                    }
                }

                $stream->advance();
            }

            return $vars;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Scans a multi-line `fn (...) { ... }` body starting at its opening `{` and returns
     * the ordered list of outer variable names (e.g. `['$prefix', '$count']`) to place in `use (...)`.
     *
     * @param list<string> $paramNames Parameter variable names including `$`
     * @param array<string, true> $availableOuterVars Outer variables visible in the enclosing scope
     *
     * @return list<string>
     */
    public static function findCaptures(
        TokenStream $stream,
        array $paramNames,
        array $availableOuterVars,
    ): array {
        $openTok = $stream->current();
        if ($openTok === null || ! TokenStream::isOpenBrace($openTok) || $availableOuterVars === []) {
            return [];
        }

        $cp = $stream->checkpoint();

        try {
            /** @var array<string, true> $locals */
            $locals = [];
            foreach ($paramNames as $name) {
                $locals[$name] = true;
            }

            /** @var array<string, true> $captures */
            $captures = [];
            self::scanBraceBody($stream, $locals, $captures);

            /** @var list<string> $filtered */
            $filtered = [];
            foreach (array_keys($captures) as $varName) {
                if (isset($availableOuterVars[$varName])) {
                    $filtered[] = $varName;
                }
            }

            return $filtered;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanBraceBody(
        TokenStream $stream,
        array &$locals,
        array &$captures,
    ): void {
        if ($stream->current() === null || ! TokenStream::isOpenBrace($stream->current())) {
            return;
        }

        $stream->advance();
        $depth = 0;
        $parenDepth = 0;
        $bracketDepth = 0;
        $atStmtStart = true;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                $stream->advance();
                if ($depth === 0) {
                    return;
                }
                $depth--;
                $atStmtStart = true;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $stream->advance();
                $depth++;
                $atStmtStart = true;

                continue;
            }

            if ($tok->text === ';') {
                $stream->advance();
                $atStmtStart = true;

                continue;
            }

            if ($tok->id === \T_FN) {
                self::scanNestedShortClosure($stream, $locals, $captures);
                $atStmtStart = false;

                continue;
            }

            if ($tok->id === \T_FUNCTION) {
                self::scanNestedLongCallable($stream, $locals, $captures);
                $atStmtStart = false;

                continue;
            }

            if (isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id]) && ! TphpSyntax::startsHyphenatedType($stream)) {
                $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
                if ($prev?->id !== \T_DOUBLE_COLON) {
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
                    $atStmtStart = false;

                    continue;
                }
            }

            if ($depth === 0 && $parenDepth === 0 && $bracketDepth === 0) {
                if ($atStmtStart && $tok->id === \T_GLOBAL) {
                    self::consumeVarDeclListIntoLocals($stream, $locals);
                    $atStmtStart = true;

                    continue;
                }

                if ($atStmtStart && $tok->id === \T_STATIC && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
                    self::consumeVarDeclListIntoLocals($stream, $locals, $captures);
                    $atStmtStart = true;

                    continue;
                }

                if ($atStmtStart && $tok->id === \T_VARIABLE && $stream->peekSignificant(1)?->text === '=') {
                    $targetVar = $tok->text;
                    $stream->advance();
                    $stream->skipTrivia();
                    $stream->advance();
                    self::scanExprUntil($stream, ';', $locals, $captures);
                    if (self::isCapturableVarName($targetVar)) {
                        $locals[$targetVar] = true;
                    }
                    $atStmtStart = true;

                    continue;
                }

                if ($atStmtStart && ($tok->text === '[' || $tok->id === \T_LIST)) {
                    $targets = self::tryConsumeDestructuringTarget($stream, $locals, $captures);
                    if ($targets !== null) {
                        self::scanExprUntil($stream, ';', $locals, $captures);
                        foreach ($targets as $targetVar) {
                            if (self::isCapturableVarName($targetVar)) {
                                $locals[$targetVar] = true;
                            }
                        }
                        $atStmtStart = true;

                        continue;
                    }
                }
            }

            if ($atStmtStart && $parenDepth === 0 && $bracketDepth === 0 && self::tryConsumeTypedLocal($stream, $depth, $locals, $captures)) {
                $atStmtStart = true;

                continue;
            }

            if ($tok->id === \T_FOREACH) {
                self::scanForeachHeader($stream, $locals, $captures);
                $atStmtStart = false;

                continue;
            }

            if ($tok->id === \T_CATCH) {
                self::scanCatchHeader($stream, $locals);
                $atStmtStart = false;

                continue;
            }

            if ($tok->id === \T_VARIABLE) {
                self::recordVariableRead($stream, $tok, $locals, $captures);
                $stream->advance();
                $atStmtStart = false;

                continue;
            }

            if ($tok->text === '(') {
                $parenDepth++;
            } elseif ($tok->text === ')' && $parenDepth > 0) {
                $parenDepth--;
            } elseif ($tok->text === '[') {
                $bracketDepth++;
            } elseif ($tok->text === ']' && $bracketDepth > 0) {
                $bracketDepth--;
            }

            $stream->advance();
            $atStmtStart = false;
        }
    }

    /**
     * Recognizes initialized (`Type $x = expr;`) and uninitialized (`Type $x, $y;`) `.tphp`
     * typed local declarations so LHS variables are not misread as outer captures and are
     * added to `$locals` at root closure depth (`$depth === 0`).
     *
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function tryConsumeTypedLocal(
        TokenStream $stream,
        int $depth,
        array &$locals,
        array &$captures,
    ): bool {
        $firstTok = $stream->current();
        if ($firstTok === null || $firstTok->id === \T_VARIABLE) {
            return false;
        }

        if (
            isset(TphpSyntax::DISALLOWED_LOCAL_TYPE_STARTERS[$firstTok->id])
            && ! (isset(TphpSyntax::HYPHENATED_KEYWORD_TYPE_STARTERS[$firstTok->id]) && TphpSyntax::startsHyphenatedType($stream))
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
            $localType = TypeParser::parse($stream, [], [], false, false, true);
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        if ($localType === null) {
            $stream->rollback($startCp);

            return false;
        }

        if (
            isset(TphpSyntax::CAST_TOKENS[$firstTok->id])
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

        if ($nextText === ';' || $nextText === ',') {
            /** @var list<string> $varNames */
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

            $stream->advance();

            if ($depth === 0) {
                foreach ($varNames as $vName) {
                    if (self::isCapturableVarName($vName)) {
                        $locals[$vName] = true;
                    }
                }
            }

            return true;
        }

        if ($nextText !== '=') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        self::scanExprUntil($stream, ';', $locals, $captures);

        if ($depth === 0 && self::isCapturableVarName($varTok->text)) {
            $locals[$varTok->text] = true;
        }

        return true;
    }

    /**
     * @param array<string, true> $outerLocals
     * @param array<string, true> $outerCaptures
     */
    private static function scanNestedShortClosure(
        TokenStream $stream,
        array $outerLocals,
        array &$outerCaptures,
    ): void {
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        if (TphpSyntax::isGenericOpenToken($stream->current())) {
            TphpSyntax::skipAngles($stream);
            $stream->skipTrivia();
        }

        $nestedLocals = $outerLocals;
        if ($stream->currentText() === '(') {
            foreach (self::consumeParamNamesAndScanDefaults($stream, $outerLocals, $outerCaptures) as $pName) {
                $nestedLocals[$pName] = true;
            }
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            self::skipReturnTypeHeader($stream);
        }

        $stream->skipTrivia();
        $next = $stream->current();
        if ($next !== null && TokenStream::isOpenBrace($next)) {
            self::scanBraceBody($stream, $nestedLocals, $outerCaptures);

            return;
        }

        if ($next !== null && $next->id === \T_DOUBLE_ARROW) {
            $stream->advance();
            self::scanArrowExpr($stream, $nestedLocals, $outerCaptures);
        }
    }

    /**
     * @param array<string, true> $outerLocals
     * @param array<string, true> $outerCaptures
     */
    private static function scanNestedLongCallable(
        TokenStream $stream,
        array $outerLocals,
        array &$outerCaptures,
    ): void {
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $isNamed = TokenStream::isIdentifierLike($stream->current());
        if ($isNamed) {
            $stream->advance();
            $stream->skipTrivia();
        }

        if (TphpSyntax::isGenericOpenToken($stream->current())) {
            TphpSyntax::skipAngles($stream);
            $stream->skipTrivia();
        }

        if ($stream->currentText() === '(') {
            if ($isNamed) {
                $stream->skipBalanced('(', ')');
            } else {
                self::consumeParamNamesAndScanDefaults($stream, $outerLocals, $outerCaptures);
            }
            $stream->skipTrivia();
        }

        if (! $isNamed && $stream->currentId() === \T_USE) {
            $stream->advance();
            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $stream->advance();
                $depth = 1;
                while (! $stream->eof() && $depth > 0) {
                    $ut = $stream->current();
                    if ($ut === null) {
                        break;
                    }
                    if ($ut->text === '(') {
                        $depth++;
                    } elseif ($ut->text === ')') {
                        $depth--;
                    } elseif ($ut->id === \T_VARIABLE) {
                        self::recordVariableRead($stream, $ut, $outerLocals, $outerCaptures);
                    }
                    $stream->advance();
                }
                $stream->skipTrivia();
            }
        }

        if ($stream->currentText() === ':') {
            $stream->advance();
            self::skipReturnTypeHeader($stream);
        }

        $stream->skipTrivia();
        $bodyTok = $stream->current();
        if ($bodyTok !== null && TokenStream::isOpenBrace($bodyTok)) {
            $stream->skipBalanced('{', '}');
        }
    }

    /**
     * @param array<string, true> $outerLocals
     * @param array<string, true> $outerCaptures
     *
     * @return list<string>
     */
    private static function consumeParamNamesAndScanDefaults(
        TokenStream $stream,
        array $outerLocals,
        array &$outerCaptures,
    ): array {
        if ($stream->currentText() !== '(') {
            return [];
        }

        $stream->advance();
        $depth = 1;
        $inDefault = false;
        /** @var list<string> $names */
        $names = [];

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
            } elseif ($depth === 1 && $t->text === ',') {
                $inDefault = false;
            } elseif ($depth === 1 && $t->text === '=') {
                $inDefault = true;
            } elseif ($t->id === \T_VARIABLE) {
                if (! $inDefault && $depth === 1) {
                    $names[] = $t->text;
                } elseif ($inDefault) {
                    self::recordVariableRead($stream, $t, $outerLocals, $outerCaptures);
                }
            }
            $stream->advance();
        }

        return $names;
    }

    /**
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanExprUntil(
        TokenStream $stream,
        string $stopChar,
        array &$locals,
        array &$captures,
    ): void {
        $paren = 0;
        $bracket = 0;
        $brace = 0;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if ($paren === 0 && $bracket === 0 && $brace === 0 && $tok->text === $stopChar) {
                $stream->advance();

                return;
            }

            if ($tok->id === \T_FN) {
                self::scanNestedShortClosure($stream, $locals, $captures);

                continue;
            }

            if ($tok->id === \T_FUNCTION) {
                self::scanNestedLongCallable($stream, $locals, $captures);

                continue;
            }

            if ($tok->text === '(') {
                $paren++;
            } elseif ($tok->text === ')' && $paren > 0) {
                $paren--;
            } elseif ($tok->text === '[') {
                $bracket++;
            } elseif ($tok->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif (TokenStream::isOpenBrace($tok)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($tok)) {
                if ($brace === 0 && $paren === 0 && $bracket === 0) {
                    return;
                }
                if ($brace > 0) {
                    $brace--;
                }
            } elseif ($tok->id === \T_VARIABLE) {
                self::recordVariableRead($stream, $tok, $locals, $captures);
            }

            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanArrowExpr(
        TokenStream $stream,
        array &$locals,
        array &$captures,
    ): void {
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $ternary = 0;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if (
                $paren === 0
                && $bracket === 0
                && $brace === 0
                && (
                    $tok->text === ';'
                    || $tok->text === ','
                    || $tok->text === ')'
                    || $tok->text === ']'
                    || ($tok->text === ':' && $ternary === 0)
                    || TokenStream::isCloseBrace($tok)
                )
            ) {
                return;
            }

            if ($tok->id === \T_FN) {
                self::scanNestedShortClosure($stream, $locals, $captures);

                continue;
            }

            if ($tok->id === \T_FUNCTION) {
                self::scanNestedLongCallable($stream, $locals, $captures);

                continue;
            }

            if ($tok->text === '(') {
                $paren++;
            } elseif ($tok->text === ')' && $paren > 0) {
                $paren--;
            } elseif ($tok->text === '[') {
                $bracket++;
            } elseif ($tok->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif (TokenStream::isOpenBrace($tok)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($tok) && $brace > 0) {
                $brace--;
            } elseif ($paren === 0 && $bracket === 0 && $brace === 0 && $tok->text === '?') {
                $ternary++;
            } elseif ($paren === 0 && $bracket === 0 && $brace === 0 && $tok->text === ':' && $ternary > 0) {
                $ternary--;
            } elseif ($tok->id === \T_VARIABLE) {
                self::recordVariableRead($stream, $tok, $locals, $captures);
            }

            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanForeachHeader(
        TokenStream $stream,
        array &$locals,
        array &$captures,
    ): void {
        $stream->advance();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            return;
        }

        $stream->advance();
        $depth = 1;
        $afterAs = false;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->text === '(') {
                $depth++;
            } elseif ($t->text === ')') {
                $depth--;
                if ($depth === 0) {
                    $stream->advance();

                    return;
                }
            } elseif ($depth === 1 && $t->id === \T_AS) {
                $afterAs = true;
            } elseif ($t->id === \T_VARIABLE) {
                if ($afterAs) {
                    if (self::isCapturableVarName($t->text)) {
                        $locals[$t->text] = true;
                    }
                } else {
                    self::recordVariableRead($stream, $t, $locals, $captures);
                }
            }
            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $locals
     */
    private static function scanCatchHeader(TokenStream $stream, array &$locals): void
    {
        $stream->advance();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            return;
        }

        $stream->advance();
        $depth = 1;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->text === '(') {
                $depth++;
            } elseif ($t->text === ')') {
                $depth--;
                if ($depth === 0) {
                    $stream->advance();

                    return;
                }
            } elseif ($depth === 1 && $t->id === \T_VARIABLE && self::isCapturableVarName($t->text)) {
                $locals[$t->text] = true;
            }
            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function consumeVarDeclListIntoLocals(
        TokenStream $stream,
        array &$locals,
        array &$captures = [],
    ): void {
        $stream->advance();
        $inDefault = false;
        $paren = 0;
        $bracket = 0;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($paren === 0 && $bracket === 0 && $t->text === ';') {
                $stream->advance();

                return;
            }
            if ($paren === 0 && $bracket === 0 && $t->text === ',') {
                $inDefault = false;
                $stream->advance();

                continue;
            }
            if ($paren === 0 && $bracket === 0 && $t->text === '=') {
                $inDefault = true;
                $stream->advance();

                continue;
            }
            if ($t->text === '(') {
                $paren++;
            } elseif ($t->text === ')' && $paren > 0) {
                $paren--;
            } elseif ($t->text === '[') {
                $bracket++;
            } elseif ($t->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($t->id === \T_VARIABLE) {
                if (! $inDefault && $paren === 0 && $bracket === 0) {
                    if (self::isCapturableVarName($t->text)) {
                        $locals[$t->text] = true;
                    }
                } elseif ($inDefault) {
                    self::recordVariableRead($stream, $t, $locals, $captures);
                }
            }
            $stream->advance();
        }
    }

    /**
     * Attempts to consume a destructuring LHS (`[$a, $b] =` or `list($a, $b) =`).
     * Returns target variable names if followed by `=`, or `null` otherwise (rolling back).
     *
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     *
     * @return list<string>|null
     */
    private static function tryConsumeDestructuringTarget(
        TokenStream $stream,
        array $locals,
        array &$captures,
    ): ?array {
        $cp = $stream->checkpoint();
        $first = $stream->current();
        if ($first === null) {
            return null;
        }

        $isList = $first->id === \T_LIST;
        if ($isList) {
            $stream->advance();
            $stream->skipTrivia();
            if ($stream->currentText() !== '(') {
                $stream->rollback($cp);

                return null;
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
                $stream->rollback($cp);

                return null;
            }
            if ($t->text === $openChar) {
                $depth++;
            } elseif ($t->text === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    $stream->advance();

                    break;
                }
            } elseif ($t->id === \T_VARIABLE) {
                $nextSig = $stream->peekSignificant(1);
                if ($nextSig?->id === \T_DOUBLE_ARROW) {
                    self::recordVariableRead($stream, $t, $locals, $captures);
                } else {
                    $targets[] = $t->text;
                }
            }
            $stream->advance();
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '=') {
            $stream->rollback($cp);

            return null;
        }

        $stream->advance();

        return $targets;
    }

    private static function skipReturnTypeHeader(TokenStream $stream): void
    {
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $angle = 0;
        $prevSig = null;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $t = $stream->current();
            if ($t === null) {
                return;
            }

            if ($paren === 0 && $bracket === 0 && $brace === 0 && $angle === 0) {
                if ($t->id === \T_DOUBLE_ARROW || $t->text === ';' || $t->id === \T_USE) {
                    return;
                }
                if ($t->text === '{') {
                    $isShape = $prevSig !== null
                        && $prevSig->pos + \strlen($prevSig->text) === $t->pos
                        && (isset(TphpSyntax::SHAPE_BASE_WORDS[strtolower($prevSig->text)]) || TokenStream::isNameToken($prevSig));
                    if (! $isShape) {
                        return;
                    }
                }
            }

            if ($t->text === '(') {
                $paren++;
            } elseif ($t->text === ')' && $paren > 0) {
                $paren--;
            } elseif ($t->text === '[') {
                $bracket++;
            } elseif ($t->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif (TokenStream::isOpenBrace($t)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($t) && $brace > 0) {
                $brace--;
            } elseif ($t->text === '<') {
                $angle++;
            } elseif ($stream->isClosingAngle() && $angle > 0) {
                $stream->consumeClosingAngle();
                $angle--;

                continue;
            }

            $prevSig = $t;
            $stream->advance();
        }
    }

    private static function skipArrowExpr(TokenStream $stream): void
    {
        $stream->advance();
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $ternary = 0;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }
            if (
                $paren === 0
                && $bracket === 0
                && $brace === 0
                && (
                    $tok->text === ';'
                    || $tok->text === ','
                    || $tok->text === ')'
                    || $tok->text === ']'
                    || ($tok->text === ':' && $ternary === 0)
                    || TokenStream::isCloseBrace($tok)
                )
            ) {
                return;
            }
            if ($tok->text === '(') {
                $paren++;
            } elseif ($tok->text === ')' && $paren > 0) {
                $paren--;
            } elseif ($tok->text === '[') {
                $bracket++;
            } elseif ($tok->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif (TokenStream::isOpenBrace($tok)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($tok) && $brace > 0) {
                $brace--;
            } elseif ($paren === 0 && $bracket === 0 && $brace === 0 && $tok->text === '?') {
                $ternary++;
            } elseif ($paren === 0 && $bracket === 0 && $brace === 0 && $tok->text === ':' && $ternary > 0) {
                $ternary--;
            }
            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function recordVariableRead(
        TokenStream $stream,
        PhpToken $tok,
        array $locals,
        array &$captures,
    ): void {
        if (! self::isCapturableVarName($tok->text) || isset($locals[$tok->text])) {
            return;
        }

        $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
        if ($prev?->id === \T_DOUBLE_COLON) {
            return;
        }

        $captures[$tok->text] = true;
    }

    private static function isCapturableVarName(string $name): bool
    {
        return $name !== '$this' && ! isset(self::SUPERGLOBALS[$name]);
    }
}
