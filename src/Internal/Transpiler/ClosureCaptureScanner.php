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
    private const array SUPERGLOBALS = [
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

    private const array DYNAMIC_VAR_FUNCTIONS = [
        'compact' => true,
    ];

    private const array DYNAMIC_ARG_FUNCTIONS = [
        'func_get_args' => true,
        'func_get_arg' => true,
        'get_defined_vars' => true,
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
            self::scanOuterVarsRange($stream, $beforeIdx, $vars, stopAtCloseParen: false);

            return $vars;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * @param array<string, true> $vars
     */
    private static function scanOuterVarsRange(
        TokenStream $stream,
        int $beforeIdx,
        array &$vars,
        bool $stopAtCloseParen,
    ): void {
        $parenDepth = 0;

        while (! $stream->eof() && $stream->index() < $beforeIdx) {
            $stream->skipTrivia();
            if ($stream->index() >= $beforeIdx) {
                break;
            }

            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($stopAtCloseParen) {
                if ($tok->text === '(') {
                    $parenDepth++;
                    $stream->advance();

                    continue;
                }

                if ($tok->text === ')') {
                    if ($parenDepth === 0) {
                        $stream->advance();

                        return;
                    }
                    $parenDepth--;
                    $stream->advance();

                    continue;
                }
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $isClass = $tok->id === \T_CLASS;
                $stream->advance();
                $stream->skipTrivia();

                if ($isClass && $stream->index() < $beforeIdx && $stream->currentText() === '(') {
                    $stream->advance();
                    self::scanOuterVarsRange($stream, $beforeIdx, $vars, stopAtCloseParen: true);
                }

                while (! $stream->eof() && $stream->index() < $beforeIdx) {
                    $stream->skipTrivia();
                    if ($stream->index() >= $beforeIdx) {
                        break;
                    }
                    $c = $stream->current();
                    if ($c === null || TokenStream::isOpenBrace($c) || $c->text === ';') {
                        break;
                    }
                    if ($c->text === '<') {
                        TphpSyntax::skipAngles($stream);

                        continue;
                    }
                    $stream->advance();
                }

                $bodyTok = $stream->current();
                if ($stream->index() < $beforeIdx && $bodyTok !== null && TokenStream::isOpenBrace($bodyTok)) {
                    $stream->skipBalanced('{', '}');
                }

                continue;
            }

            if (($tok->id === \T_FUNCTION || $tok->id === \T_FN) && self::isRealClosureKeyword($stream, $tok)) {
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

                if ($stream->index() < $beforeIdx && $stream->currentId() === \T_DOUBLE_ARROW) {
                    self::skipArrowExpr($stream);

                    continue;
                }

                continue;
            }

            if ($tok->text === '<' && self::trySkipShorthandGenericArrow($stream, $beforeIdx)) {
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
     * Scans an arrow-function expression body starting at `=>` and returns the ordered list
     * of outer variable names (e.g. `['$logger', '$prefix']`) to place in `use (...)`.
     *
     * @param list<string> $paramNames Parameter variable names including `$`
     * @param array<string, true> $availableOuterVars Outer variables visible in the enclosing scope
     *
     * @return list<string>
     */
    public static function findCapturesInArrowExpr(
        TokenStream $stream,
        array $paramNames,
        array $availableOuterVars,
    ): array {
        if ($stream->currentId() !== \T_DOUBLE_ARROW || $availableOuterVars === []) {
            return [];
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();

            /** @var array<string, true> $locals */
            $locals = [];
            foreach ($paramNames as $name) {
                $locals[$name] = true;
            }

            /** @var array<string, true> $captures */
            $captures = [];
            self::scanArrowExpr($stream, $locals, $captures);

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
     * Scans a parenthesized call argument list starting at `(` (such as `extends Parent(...)`)
     * and returns the subset of `$availableOuterVars` referenced inside it.
     *
     * @param array<string, true> $availableOuterVars Variable names including `$`
     *
     * @return array<string, true>
     */
    public static function findReferencedVarsInParenArgs(
        TokenStream $stream,
        array $availableOuterVars,
    ): array {
        if ($stream->currentText() !== '(' || $availableOuterVars === []) {
            return [];
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            /** @var array<string, true> $locals */
            $locals = [];
            /** @var array<string, true> $captures */
            $captures = [];
            self::scanExprUntil($stream, [')'], $locals, $captures, consumeStop: false);

            /** @var array<string, true> $referenced */
            $referenced = [];
            foreach (array_keys($captures) as $varName) {
                if (isset($availableOuterVars[$varName])) {
                    $referenced[$varName] = true;
                }
            }

            return $referenced;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Returns true when a parenthesized argument list starting at `(` may read parameters
     * dynamically (`func_get_args()`, `func_get_arg()`, `get_defined_vars()`, `compact()`,
     * `$$var`, or `${$var}`), ignoring calls inside nested long `function` or class bodies.
     */
    public static function hasDynamicVarAccessInParenArgs(TokenStream $stream): bool
    {
        if ($stream->currentText() !== '(') {
            return false;
        }

        $cp = $stream->checkpoint();

        try {
            return self::scanDynamicAccess($stream, 'paren', allowArgFns: true);
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Scans a brace-delimited block starting at `{` (such as a primary constructor `init { ... }`)
     * and returns the subset of `$availableOuterVars` referenced inside it.
     *
     * @param array<string, true> $availableOuterVars Variable names including `$`
     *
     * @return array<string, true>
     */
    public static function findReferencedVarsInBraceBody(
        TokenStream $stream,
        array $availableOuterVars,
    ): array {
        /** @var array<string, true> $referenced */
        $referenced = [];
        foreach (self::findCaptures($stream, [], $availableOuterVars) as $varName) {
            $referenced[$varName] = true;
        }

        return $referenced;
    }

    /**
     * Returns true when a brace-delimited block starting at `{` may read parameters
     * dynamically (`func_get_args()`, `func_get_arg()`, `get_defined_vars()`, `compact()`,
     * `$$var`, or `${$var}`), ignoring calls inside nested long `function` or class bodies.
     */
    public static function hasDynamicVarAccessInBraceBody(TokenStream $stream): bool
    {
        $open = $stream->current();
        if ($open === null || ! TokenStream::isOpenBrace($open)) {
            return false;
        }

        $cp = $stream->checkpoint();

        try {
            return self::scanDynamicAccess($stream, 'brace', allowArgFns: true);
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * @param 'paren'|'brace'|'arrow' $mode
     */
    private static function scanDynamicAccess(
        TokenStream $stream,
        string $mode,
        bool $allowArgFns,
    ): bool {
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $ternary = 0;

        if ($mode === 'paren') {
            if ($stream->currentText() !== '(') {
                return false;
            }
            $stream->advance();
            $paren = 1;
        } elseif ($mode === 'brace') {
            $open = $stream->current();
            if ($open === null || ! TokenStream::isOpenBrace($open)) {
                return false;
            }
            $stream->advance();
            $brace = 1;
        }

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return false;
            }

            if (
                $mode === 'arrow'
                && $paren === 0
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
                return false;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $isClass = $tok->id === \T_CLASS;
                $stream->advance();
                $stream->skipTrivia();
                if ($isClass && $stream->currentText() === '(') {
                    if (self::scanDynamicAccess($stream, 'paren', $allowArgFns)) {
                        return true;
                    }
                    $stream->skipTrivia();
                }
                if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                    $stream->skipBalanced('{', '}');
                }

                continue;
            }

            if ($tok->id === \T_FUNCTION && self::isRealClosureKeyword($stream, $tok)) {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                if (TokenStream::isIdentifierLike($stream->current())) {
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
                if ($stream->currentId() === \T_USE) {
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(') {
                        $stream->skipBalanced('(', ')');
                        $stream->skipTrivia();
                    }
                }
                if ($stream->currentText() === ':') {
                    $stream->advance();
                    self::skipReturnTypeHeader($stream);
                    $stream->skipTrivia();
                }
                $bodyTok = $stream->current();
                if ($bodyTok !== null && TokenStream::isOpenBrace($bodyTok)) {
                    $stream->skipBalanced('{', '}');
                } elseif ($bodyTok !== null && $bodyTok->id === \T_DOUBLE_ARROW) {
                    self::skipArrowExpr($stream);
                }

                continue;
            }

            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $stream->advance();

                continue;
            }

            if ($tok->id === \T_FN && self::isRealClosureKeyword($stream, $tok)) {
                if (self::hasDynamicVarAccessInFn($stream)) {
                    return true;
                }

                continue;
            }

            if ($tok->text === '$') {
                $nextSig = $stream->peekSignificant(1);
                if (
                    $nextSig !== null
                    && ($nextSig->id === \T_VARIABLE || TokenStream::isOpenBrace($nextSig) || $nextSig->text === '$')
                ) {
                    return true;
                }
            } elseif ($tok->id === \T_DOLLAR_OPEN_CURLY_BRACES) {
                $nextSig = $stream->peekSignificant(1);
                if ($nextSig !== null && $nextSig->id === \T_VARIABLE) {
                    return true;
                }
            } elseif (TokenStream::isNameToken($tok) && $stream->peekSignificant(1)?->text === '(') {
                $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
                $isStandaloneCall = $prev === null || (
                    $prev->id !== \T_OBJECT_OPERATOR
                    && $prev->id !== \T_NULLSAFE_OBJECT_OPERATOR
                    && $prev->id !== \T_DOUBLE_COLON
                );
                if ($isStandaloneCall) {
                    $lowerFn = strtolower(ltrim($tok->text, '\\'));
                    if (isset(self::DYNAMIC_VAR_FUNCTIONS[$lowerFn])) {
                        return true;
                    }
                    if ($allowArgFns && isset(self::DYNAMIC_ARG_FUNCTIONS[$lowerFn])) {
                        return true;
                    }
                }
            }

            if ($tok->text === '(') {
                $paren++;
            } elseif ($tok->text === ')') {
                $paren--;
                if ($mode === 'paren' && $paren === 0) {
                    $stream->advance();

                    return false;
                }
            } elseif ($tok->text === '[') {
                $bracket++;
            } elseif ($tok->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif (TokenStream::isOpenBrace($tok)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($tok)) {
                $brace--;
                if ($mode === 'brace' && $brace === 0) {
                    $stream->advance();

                    return false;
                }
            } elseif ($mode === 'arrow' && $paren === 0 && $bracket === 0 && $brace === 0) {
                if ($tok->text === '?') {
                    $ternary++;
                } elseif ($tok->text === ':' && $ternary > 0) {
                    $ternary--;
                }
            }

            $stream->advance();
        }

        return false;
    }

    private static function hasDynamicVarAccessInFn(TokenStream $stream): bool
    {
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

        if ($stream->currentText() === '(' && self::scanDynamicAccess($stream, 'paren', allowArgFns: false)) {
            return true;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            self::skipReturnTypeHeader($stream);
            $stream->skipTrivia();
        }

        $bodyTok = $stream->current();
        if ($bodyTok !== null && TokenStream::isOpenBrace($bodyTok)) {
            return self::scanDynamicAccess($stream, 'brace', allowArgFns: false);
        }

        if ($stream->currentId() === \T_DOUBLE_ARROW) {
            $stream->advance();

            return self::scanDynamicAccess($stream, 'arrow', allowArgFns: false);
        }

        return false;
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
        $initialLocals = $locals;
        $parenDepth = 0;
        $bracketDepth = 0;
        $atStmtStart = true;
        $expectingCaseColon = false;
        $caseTernaryDepth = 0;
        $expectingControlParen = false;
        $controlParenDepth = 0;
        $inBracelessControl = false;
        /** @var list<array{locals: array<string, true>, endId: int}> $altBlockSnapshots */
        $altBlockSnapshots = [];
        $pendingControlKeyword = null;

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

                return;
            }

            if ($parenDepth === 0 && $bracketDepth === 0 && ($tok->id === \T_ENDIF || $tok->id === \T_ENDWHILE)) {
                $snapshotIdx = \count($altBlockSnapshots) - 1;
                if ($snapshotIdx >= 0 && $altBlockSnapshots[$snapshotIdx]['endId'] === $tok->id) {
                    $locals = $altBlockSnapshots[$snapshotIdx]['locals'];
                    array_pop($altBlockSnapshots);
                }
                $stream->advance();
                $atStmtStart = true;
                $expectingCaseColon = false;
                $caseTernaryDepth = 0;
                $inBracelessControl = false;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $blockLocals = $locals;
                self::scanBraceBody($stream, $blockLocals, $captures);
                $atStmtStart = true;
                $expectingCaseColon = false;
                $caseTernaryDepth = 0;
                $inBracelessControl = false;

                continue;
            }

            if ($tok->text === ';') {
                $stream->advance();
                $atStmtStart = true;
                $expectingCaseColon = false;
                $caseTernaryDepth = 0;
                $inBracelessControl = false;

                continue;
            }

            if ($parenDepth === 0 && $bracketDepth === 0 && $tok->id === \T_CASE) {
                $locals = $initialLocals;
                $expectingCaseColon = true;
                $caseTernaryDepth = 0;
                $inBracelessControl = false;
                $stream->advance();
                $atStmtStart = false;

                continue;
            }

            if (
                $parenDepth === 0
                && $bracketDepth === 0
                && $tok->id === \T_DEFAULT
                && $stream->peekSignificant(1)?->text === ':'
            ) {
                $locals = $initialLocals;
                $expectingCaseColon = true;
                $caseTernaryDepth = 0;
                $inBracelessControl = false;
                $stream->advance();
                $atStmtStart = false;

                continue;
            }

            if ($expectingCaseColon && $parenDepth === 0 && $bracketDepth === 0) {
                if ($tok->text === '?') {
                    $caseTernaryDepth++;
                    $stream->advance();
                    $atStmtStart = false;

                    continue;
                }
                if ($tok->text === ':') {
                    if ($caseTernaryDepth === 0) {
                        $expectingCaseColon = false;
                        $stream->advance();
                        $atStmtStart = true;

                        continue;
                    }
                    $caseTernaryDepth--;
                    $stream->advance();
                    $atStmtStart = false;

                    continue;
                }
                if ($tok->id === \T_DOUBLE_ARROW) {
                    $expectingCaseColon = false;
                }
            }

            if ($tok->id === \T_FN && self::isRealClosureKeyword($stream, $tok)) {
                self::scanNestedShortClosure($stream, $locals, $captures);
                $atStmtStart = false;

                continue;
            }

            if ($tok->id === \T_FUNCTION && self::isRealClosureKeyword($stream, $tok)) {
                self::scanNestedLongCallable($stream, $locals, $captures);
                $atStmtStart = false;

                continue;
            }

            if ($tok->text === '<' && self::tryScanNestedShorthandGenericArrow($stream, $locals, $captures)) {
                $atStmtStart = false;

                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                self::scanClassLike($stream, $locals, $captures);
                $atStmtStart = false;

                continue;
            }

            if ($tok->id === \T_FOR && $parenDepth === 0 && $bracketDepth === 0) {
                self::scanForStatement($stream, $locals, $captures, ! $inBracelessControl);
                $inBracelessControl = false;
                $atStmtStart = true;

                continue;
            }

            if ($tok->id === \T_FOREACH && $parenDepth === 0 && $bracketDepth === 0) {
                self::scanForeachStatement($stream, $locals, $captures);
                $inBracelessControl = false;
                $atStmtStart = true;

                continue;
            }

            if ($tok->id === \T_CATCH && $parenDepth === 0 && $bracketDepth === 0) {
                self::scanCatchStatement($stream, $locals, $captures);
                $inBracelessControl = false;
                $atStmtStart = true;

                continue;
            }

            if ($atStmtStart && $parenDepth === 0 && $bracketDepth === 0 && ($tok->id === \T_IF || $tok->id === \T_ELSEIF || $tok->id === \T_WHILE)) {
                $expectingControlParen = true;
                $pendingControlKeyword = $tok->id;
                $stream->advance();
                $atStmtStart = false;

                continue;
            }

            if ($atStmtStart && $parenDepth === 0 && $bracketDepth === 0 && ($tok->id === \T_ELSE || $tok->id === \T_DO)) {
                $stream->advance();
                $stream->skipTrivia();
                if ($tok->id === \T_ELSE && $stream->currentText() === ':') {
                    $snapshotIdx = \count($altBlockSnapshots) - 1;
                    if ($snapshotIdx >= 0 && $altBlockSnapshots[$snapshotIdx]['endId'] === \T_ENDIF) {
                        $locals = $altBlockSnapshots[$snapshotIdx]['locals'];
                    }
                    $stream->advance();
                    $inBracelessControl = false;
                } else {
                    $after = $stream->current();
                    $inBracelessControl = $after !== null && ! TokenStream::isOpenBrace($after) && $after->id !== \T_IF;
                }
                $atStmtStart = true;

                continue;
            }

            if ($expectingControlParen) {
                $expectingControlParen = false;
                if ($tok->text === '(') {
                    $controlParenDepth = 1;
                    $parenDepth++;
                    $stream->advance();
                    $atStmtStart = false;

                    continue;
                }
            } elseif ($controlParenDepth > 0) {
                if ($tok->text === '(') {
                    $controlParenDepth++;
                    $parenDepth++;
                    $stream->advance();
                    $atStmtStart = false;

                    continue;
                }
                if ($tok->text === ')') {
                    $controlParenDepth--;
                    if ($parenDepth > 0) {
                        $parenDepth--;
                    }
                    $stream->advance();
                    if ($controlParenDepth === 0) {
                        $stream->skipTrivia();
                        if ($stream->currentText() === ':') {
                            $stream->advance();
                            if ($pendingControlKeyword === \T_IF || $pendingControlKeyword === \T_WHILE) {
                                $altBlockSnapshots[] = [
                                    'locals' => $locals,
                                    'endId' => $pendingControlKeyword === \T_IF ? \T_ENDIF : \T_ENDWHILE,
                                ];
                            } elseif ($pendingControlKeyword === \T_ELSEIF) {
                                $snapshotIdx = \count($altBlockSnapshots) - 1;
                                if ($snapshotIdx >= 0 && $altBlockSnapshots[$snapshotIdx]['endId'] === \T_ENDIF) {
                                    $locals = $altBlockSnapshots[$snapshotIdx]['locals'];
                                }
                            }
                            $pendingControlKeyword = null;
                            $inBracelessControl = false;
                        } else {
                            $after = $stream->current();
                            $inBracelessControl = $after !== null && ! TokenStream::isOpenBrace($after);
                            $pendingControlKeyword = null;
                        }
                        $atStmtStart = true;
                    } else {
                        $atStmtStart = false;
                    }

                    continue;
                }
            }

            if ($parenDepth === 0 && $bracketDepth === 0) {
                if ($atStmtStart && $tok->id === \T_GLOBAL) {
                    self::consumeVarDeclListIntoLocals($stream, $locals);
                    $inBracelessControl = false;
                    $atStmtStart = true;

                    continue;
                }

                if ($atStmtStart && $tok->id === \T_STATIC && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
                    self::consumeVarDeclListIntoLocals($stream, $locals, $captures);
                    $inBracelessControl = false;
                    $atStmtStart = true;

                    continue;
                }

                if ($atStmtStart && $tok->id === \T_VARIABLE && $stream->peekSignificant(1)?->text === '=') {
                    /** @var list<string> $assignedTargets */
                    $assignedTargets = [];
                    while ($stream->currentId() === \T_VARIABLE && $stream->peekSignificant(1)?->text === '=') {
                        $tTok = $stream->advance();
                        if ($tTok !== null && self::isCapturableVarName($tTok->text)) {
                            $assignedTargets[] = $tTok->text;
                        }
                        $stream->skipTrivia();
                        $stream->advance();
                        $stream->skipTrivia();
                    }

                    self::scanExprUntil($stream, [';'], $locals, $captures);

                    if (! $inBracelessControl) {
                        foreach ($assignedTargets as $targetVar) {
                            $locals[$targetVar] = true;
                        }
                    }
                    $inBracelessControl = false;
                    $atStmtStart = true;

                    continue;
                }

                if ($atStmtStart && ($tok->text === '[' || $tok->id === \T_LIST)) {
                    $targets = self::tryConsumeDestructuringTarget($stream, $locals, $captures);
                    if ($targets !== null) {
                        self::scanExprUntil($stream, [';'], $locals, $captures);
                        if (! $inBracelessControl) {
                            foreach ($targets as $targetVar) {
                                if (self::isCapturableVarName($targetVar)) {
                                    $locals[$targetVar] = true;
                                }
                            }
                        }
                        $inBracelessControl = false;
                        $atStmtStart = true;

                        continue;
                    }
                }

                if ($atStmtStart && self::tryConsumeTypedLocal($stream, ! $inBracelessControl, $locals, $captures)) {
                    $inBracelessControl = false;
                    $atStmtStart = true;

                    continue;
                }
            }

            if ($tok->id === \T_STRING_VARNAME) {
                $varName = '$' . $tok->text;
                if (self::isCapturableVarName($varName) && ! isset($locals[$varName])) {
                    $captures[$varName] = true;
                }
                $stream->advance();
                $atStmtStart = false;

                continue;
            }

            if ($tok->id === \T_VARIABLE) {
                if (! self::isPureWriteTarget($stream, $stream->index())) {
                    self::recordVariableRead($stream, $tok, $locals, $captures);
                }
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
     * added to `$locals` when unconditionally executed in the current block.
     *
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function tryConsumeTypedLocal(
        TokenStream $stream,
        bool $promoteToLocals,
        array &$locals,
        array &$captures,
    ): bool {
        $firstTok = $stream->current();
        if ($firstTok === null || ! TphpSyntax::canStartTypedLocal($stream)) {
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

            if ($promoteToLocals) {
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
        self::scanExprUntil($stream, [';'], $locals, $captures);

        if ($promoteToLocals && self::isCapturableVarName($varTok->text)) {
            $locals[$varTok->text] = true;
        }

        return true;
    }

    /**
     * Scans `for (init; cond; step) body`, promoting init-assigned variables into `$forLocals`
     * (and into `$locals` when the `for` statement is unconditionally executed in the current block).
     *
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanForStatement(
        TokenStream $stream,
        array &$locals,
        array &$captures,
        bool $promoteInitToLocals,
    ): void {
        $stream->advance();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            return;
        }
        $stream->advance();

        $forLocals = $locals;
        /** @var list<string> $initAssigned */
        $initAssigned = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }
            if ($tok->text === ';') {
                $stream->advance();

                break;
            }
            if ($tok->text === ')') {
                $stream->advance();

                break;
            }

            if ($tok->id === \T_VARIABLE && $stream->peekSignificant(1)?->text === '=') {
                /** @var list<string> $targets */
                $targets = [];
                while ($stream->currentId() === \T_VARIABLE && $stream->peekSignificant(1)?->text === '=') {
                    $tTok = $stream->advance();
                    if ($tTok !== null && self::isCapturableVarName($tTok->text)) {
                        $targets[] = $tTok->text;
                    }
                    $stream->skipTrivia();
                    $stream->advance();
                    $stream->skipTrivia();
                }

                self::scanExprUntil($stream, [',', ';', ')'], $forLocals, $captures, consumeStop: false);

                foreach ($targets as $targetVar) {
                    $forLocals[$targetVar] = true;
                    $initAssigned[] = $targetVar;
                }
            } elseif ($tok->text === '[' || $tok->id === \T_LIST) {
                $targets = self::tryConsumeDestructuringTarget($stream, $forLocals, $captures);
                if ($targets !== null) {
                    self::scanExprUntil($stream, [',', ';', ')'], $forLocals, $captures, consumeStop: false);
                    foreach ($targets as $targetVar) {
                        if (self::isCapturableVarName($targetVar)) {
                            $forLocals[$targetVar] = true;
                            $initAssigned[] = $targetVar;
                        }
                    }
                } else {
                    self::scanExprUntil($stream, [',', ';', ')'], $forLocals, $captures, consumeStop: false);
                }
            } else {
                self::scanExprUntil($stream, [',', ';', ')'], $forLocals, $captures, consumeStop: false);
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
            }
            if ($stream->currentText() === ';') {
                $stream->advance();

                break;
            }
            if ($stream->currentText() === ')') {
                $stream->advance();

                goto scanForBody;
            }
        }

        self::scanExprUntil($stream, [')'], $forLocals, $captures);

        scanForBody:
        if ($promoteInitToLocals) {
            foreach ($initAssigned as $varName) {
                $locals[$varName] = true;
            }
        }

        $stream->skipTrivia();
        $bodyTok = $stream->current();
        if ($bodyTok === null) {
            return;
        }

        if (TokenStream::isOpenBrace($bodyTok)) {
            self::scanBraceBody($stream, $forLocals, $captures);
        } elseif ($bodyTok->text === ':') {
            $stream->advance();
            self::scanAlternativeBlock($stream, \T_ENDFOR, $forLocals, $captures);
        } else {
            self::scanSingleStatement($stream, $forLocals, $captures);
        }
    }

    /**
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanForeachStatement(
        TokenStream $stream,
        array $locals,
        array &$captures,
    ): void {
        $foreachLocals = $locals;
        self::scanForeachHeader($stream, $foreachLocals, $captures);

        $stream->skipTrivia();
        $bodyTok = $stream->current();
        if ($bodyTok === null) {
            return;
        }

        if (TokenStream::isOpenBrace($bodyTok)) {
            self::scanBraceBody($stream, $foreachLocals, $captures);
        } elseif ($bodyTok->text === ':') {
            $stream->advance();
            self::scanAlternativeBlock($stream, \T_ENDFOREACH, $foreachLocals, $captures);
        } else {
            self::scanSingleStatement($stream, $foreachLocals, $captures);
        }
    }

    /**
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanCatchStatement(
        TokenStream $stream,
        array $locals,
        array &$captures,
    ): void {
        $catchLocals = $locals;
        self::scanCatchHeader($stream, $catchLocals);

        $stream->skipTrivia();
        $bodyTok = $stream->current();
        if ($bodyTok !== null && TokenStream::isOpenBrace($bodyTok)) {
            self::scanBraceBody($stream, $catchLocals, $captures);
        }
    }

    /**
     * Scans a single braceless body statement (e.g. `for ($i = 0; $i < $n; $i++) $sum += $i;`).
     *
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanSingleStatement(
        TokenStream $stream,
        array $locals,
        array &$captures,
    ): void {
        $stream->skipTrivia();
        $tok = $stream->current();
        if ($tok === null || TokenStream::isCloseBrace($tok)) {
            return;
        }

        if (TokenStream::isOpenBrace($tok)) {
            self::scanBraceBody($stream, $locals, $captures);

            return;
        }

        if ($tok->id === \T_FOR) {
            self::scanForStatement($stream, $locals, $captures, promoteInitToLocals: false);

            return;
        }

        if ($tok->id === \T_FOREACH) {
            self::scanForeachStatement($stream, $locals, $captures);

            return;
        }

        if ($tok->id === \T_IF || $tok->id === \T_WHILE) {
            $stream->advance();
            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $stream->advance();
                self::scanExprUntil($stream, [')'], $locals, $captures);
            }
            self::scanSingleStatement($stream, $locals, $captures);

            return;
        }

        if ($tok->id === \T_VARIABLE && $stream->peekSignificant(1)?->text === '=') {
            while ($stream->currentId() === \T_VARIABLE && $stream->peekSignificant(1)?->text === '=') {
                $stream->advance();
                $stream->skipTrivia();
                $stream->advance();
                $stream->skipTrivia();
            }
            self::scanExprUntil($stream, [';'], $locals, $captures);

            return;
        }

        self::scanExprUntil($stream, [';'], $locals, $captures);
    }

    /**
     * Scans alternative-syntax blocks (`for (...): ... endfor;` / `foreach (...): ... endforeach;`).
     *
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanAlternativeBlock(
        TokenStream $stream,
        int $endTokenId,
        array $locals,
        array &$captures,
    ): void {
        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null || TokenStream::isCloseBrace($tok)) {
                return;
            }
            if ($tok->id === $endTokenId) {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === ';') {
                    $stream->advance();
                }

                return;
            }
            self::scanSingleStatement($stream, $locals, $captures);
        }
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
        } elseif ($bodyTok !== null && $bodyTok->id === \T_DOUBLE_ARROW) {
            self::skipArrowExpr($stream);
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
     * @param list<string> $stopChars
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanExprUntil(
        TokenStream $stream,
        array $stopChars,
        array &$locals,
        array &$captures,
        bool $consumeStop = true,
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

            if ($paren === 0 && $bracket === 0 && $brace === 0 && \in_array($tok->text, $stopChars, true)) {
                if ($consumeStop) {
                    $stream->advance();
                }

                return;
            }

            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $stream->advance();

                continue;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_FN && self::isRealClosureKeyword($stream, $tok)) {
                self::scanNestedShortClosure($stream, $locals, $captures);

                continue;
            }

            if ($tok->id === \T_FUNCTION && self::isRealClosureKeyword($stream, $tok)) {
                self::scanNestedLongCallable($stream, $locals, $captures);

                continue;
            }

            if ($tok->text === '<' && self::tryScanNestedShorthandGenericArrow($stream, $locals, $captures)) {
                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                self::scanClassLike($stream, $locals, $captures);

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
            } elseif ($tok->id === \T_STRING_VARNAME) {
                $varName = '$' . $tok->text;
                if (self::isCapturableVarName($varName) && ! isset($locals[$varName])) {
                    $captures[$varName] = true;
                }
            } elseif ($tok->id === \T_VARIABLE && ! self::isPureWriteTarget($stream, $stream->index())) {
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

            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $stream->advance();

                continue;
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

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_FN && self::isRealClosureKeyword($stream, $tok)) {
                self::scanNestedShortClosure($stream, $locals, $captures);

                continue;
            }

            if ($tok->id === \T_FUNCTION && self::isRealClosureKeyword($stream, $tok)) {
                self::scanNestedLongCallable($stream, $locals, $captures);

                continue;
            }

            if ($tok->text === '<' && self::tryScanNestedShorthandGenericArrow($stream, $locals, $captures)) {
                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                self::scanClassLike($stream, $locals, $captures);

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
            } elseif ($tok->id === \T_STRING_VARNAME) {
                $varName = '$' . $tok->text;
                if (self::isCapturableVarName($varName) && ! isset($locals[$varName])) {
                    $captures[$varName] = true;
                }
            } elseif ($tok->id === \T_VARIABLE && ! self::isPureWriteTarget($stream, $stream->index())) {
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
        $destructureDepth = 0;
        $pendingListOpen = false;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }
            if (! $afterAs && TphpSyntax::isClassLikeDeclaration($stream, $t)) {
                self::scanClassLike($stream, $locals, $captures);

                continue;
            }
            if ($t->text === '(') {
                $depth++;
                if ($pendingListOpen && $afterAs) {
                    $destructureDepth++;
                    $pendingListOpen = false;
                }
            } elseif ($t->text === ')') {
                if ($destructureDepth > 0) {
                    $destructureDepth--;
                }
                $depth--;
                if ($depth === 0) {
                    $stream->advance();

                    return;
                }
            } elseif ($afterAs && $t->text === '[') {
                $destructureDepth++;
            } elseif ($afterAs && $t->text === ']' && $destructureDepth > 0) {
                $destructureDepth--;
            } elseif ($afterAs && $t->id === \T_LIST) {
                $pendingListOpen = true;
            } elseif ($depth === 1 && $t->id === \T_AS) {
                $afterAs = true;
            } elseif ($t->id === \T_VARIABLE) {
                if ($afterAs) {
                    if ($destructureDepth > 0 && $stream->peekSignificant(1)?->id === \T_DOUBLE_ARROW) {
                        self::recordVariableRead($stream, $t, $locals, $captures);
                    } elseif (self::isCapturableVarName($t->text)) {
                        $locals[$t->text] = true;
                    }
                } elseif (! self::isPureWriteTarget($stream, $stream->index())) {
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
        $justClosedParen = false;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $t = $stream->current();
            if ($t === null) {
                return;
            }

            if ($paren === 0 && $bracket === 0 && $brace === 0 && $angle === 0) {
                if ($t->id === \T_DOUBLE_ARROW) {
                    if ($justClosedParen) {
                        $justClosedParen = false;
                        $prevSig = $t;
                        $stream->advance();

                        continue;
                    }

                    return;
                }
                if ($t->text === ';' || $t->id === \T_USE) {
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
                $justClosedParen = false;
            } elseif ($t->text === ')' && $paren > 0) {
                $paren--;
                $justClosedParen = $paren === 0;
            } elseif ($t->text === '[') {
                $bracket++;
                $justClosedParen = false;
            } elseif ($t->text === ']' && $bracket > 0) {
                $bracket--;
                $justClosedParen = false;
            } elseif (TokenStream::isOpenBrace($t)) {
                $brace++;
                $justClosedParen = false;
            } elseif (TokenStream::isCloseBrace($t) && $brace > 0) {
                $brace--;
                $justClosedParen = false;
            } elseif ($t->text === '<') {
                $angle++;
                $justClosedParen = false;
            } elseif ($stream->isClosingAngle() && $angle > 0) {
                $stream->consumeClosingAngle();
                $angle--;
                $justClosedParen = false;

                continue;
            } else {
                $justClosedParen = $paren === 0 && $bracket === 0 && $brace === 0 && $angle === 0 && TphpSyntax::isCastToken($t->id);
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
            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $stream->advance();

                continue;
            }
            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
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
     * Scans a class/interface/trait/enum declaration inside a closure body, capturing outer
     * variables used in anonymous class constructor arguments (`new class($outer) { ... }`)
     * while skipping the isolated class body `{ ... }`.
     *
     * @param array<string, true> $locals
     * @param array<string, true> $captures
     */
    private static function scanClassLike(
        TokenStream $stream,
        array &$locals,
        array &$captures,
    ): void {
        $tok = $stream->current();
        if ($tok === null) {
            return;
        }

        $isClass = $tok->id === \T_CLASS;
        $stream->advance();
        $stream->skipTrivia();

        if ($isClass && $stream->currentText() === '(') {
            $stream->advance();
            self::scanExprUntil($stream, [')'], $locals, $captures);
        }

        if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
            $stream->skipBalanced('{', '}');
        }
    }

    /**
     * Returns true when the variable at `$varIdx` is a direct plain-assignment LHS (`$x = ...`),
     * excluding dynamic property/variable accesses (`$obj->$x =`, `Foo::$x =`, `$$x =`).
     */
    private static function isPureWriteTarget(TokenStream $stream, int $varIdx): bool
    {
        $nextSig = $stream->peekSignificant(1);
        if ($nextSig === null || $nextSig->text !== '=') {
            return false;
        }

        $prev = TphpSyntax::previousSignificantToken($stream, $varIdx);

        return $prev === null
            || (
                $prev->id !== \T_OBJECT_OPERATOR
                && $prev->id !== \T_NULLSAFE_OBJECT_OPERATOR
                && $prev->id !== \T_DOUBLE_COLON
                && $prev->text !== '$'
            );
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

    private static function isRealClosureKeyword(TokenStream $stream, PhpToken $tok): bool
    {
        if ($tok->id !== \T_FN && $tok->id !== \T_FUNCTION) {
            return false;
        }

        $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
        if (
            $prev !== null
            && (
                $prev->id === \T_OBJECT_OPERATOR
                || $prev->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $prev->id === \T_DOUBLE_COLON
            )
        ) {
            return false;
        }

        $next = $stream->peekSignificant(1);

        return $next === null || $next->text !== ':';
    }

    /**
     * Speculatively scans a nested shorthand generic arrow (`<T>(T $x): T => expr`) starting at `<`,
     * keeping its parameters local while still capturing default-value and body reads of outer variables.
     *
     * @param array<string, true> $outerLocals
     * @param array<string, true> $outerCaptures
     */
    private static function tryScanNestedShorthandGenericArrow(
        TokenStream $stream,
        array $outerLocals,
        array &$outerCaptures,
    ): bool {
        if ($stream->currentText() !== '<' || ! self::canStartShorthandGenericArrow($stream)) {
            return false;
        }

        $cp = $stream->checkpoint();

        if (! self::tryConsumeAngleHeaderForShorthandArrow($stream)) {
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $stream->rollback($cp);

            return false;
        }

        $paramCp = $stream->checkpoint();
        if (! $stream->skipBalanced('(', ')')) {
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            self::skipReturnTypeHeader($stream);
            $stream->skipTrivia();
        }

        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            $stream->rollback($cp);

            return false;
        }

        $stream->rollback($paramCp);
        $nestedLocals = $outerLocals;
        foreach (self::consumeParamNamesAndScanDefaults($stream, $outerLocals, $outerCaptures) as $pName) {
            $nestedLocals[$pName] = true;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            self::skipReturnTypeHeader($stream);
            $stream->skipTrivia();
        }

        if ($stream->currentId() === \T_DOUBLE_ARROW) {
            $stream->advance();
            self::scanArrowExpr($stream, $nestedLocals, $outerCaptures);
        }

        return true;
    }

    /**
     * Speculatively skips a completed shorthand generic arrow inside `collectOuterVars()`
     * so its parameter names do not leak into `$availableOuterVars`.
     */
    private static function trySkipShorthandGenericArrow(TokenStream $stream, int $beforeIdx): bool
    {
        if ($stream->currentText() !== '<' || ! self::canStartShorthandGenericArrow($stream)) {
            return false;
        }

        $cp = $stream->checkpoint();

        if (! self::tryConsumeAngleHeaderForShorthandArrow($stream) || $stream->index() >= $beforeIdx) {
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '(' || ! $stream->skipBalanced('(', ')') || $stream->index() >= $beforeIdx) {
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            self::skipReturnTypeHeader($stream);
            $stream->skipTrivia();
        }

        if ($stream->index() >= $beforeIdx || $stream->currentId() !== \T_DOUBLE_ARROW) {
            $stream->rollback($cp);

            return false;
        }

        self::skipArrowExpr($stream);
        if ($stream->index() > $beforeIdx) {
            $stream->rollback($cp);

            return false;
        }

        return true;
    }

    private static function canStartShorthandGenericArrow(TokenStream $stream): bool
    {
        $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
        if ($prev === null) {
            return true;
        }

        return $prev->id !== \T_VARIABLE
            && $prev->id !== \T_LNUMBER
            && $prev->id !== \T_DNUMBER
            && $prev->id !== \T_CONSTANT_ENCAPSED_STRING
            && $prev->id !== \T_STRING
            && $prev->text !== ')'
            && $prev->text !== ']'
            && $prev->text !== '}';
    }

    private static function tryConsumeAngleHeaderForShorthandArrow(TokenStream $stream): bool
    {
        if ($stream->currentText() !== '<') {
            return false;
        }

        $stream->advance();
        $angleDepth = 1;
        $parenDepth = 0;
        $braceDepth = 0;
        $bracketDepth = 0;

        while (! $stream->eof() && $angleDepth > 0) {
            $tok = $stream->current();
            if ($tok === null) {
                return false;
            }

            if (
                $tok->text === ';'
                || $tok->id === \T_DOUBLE_ARROW
                || $tok->id === \T_BOOLEAN_AND
                || $tok->id === \T_BOOLEAN_OR
            ) {
                return false;
            }

            if ($tok->id === \T_VARIABLE && $tok->text !== '$this' && $parenDepth === 0) {
                return false;
            }

            if ($tok->text === '(') {
                $parenDepth++;
                $stream->advance();
            } elseif ($tok->text === ')') {
                if ($parenDepth === 0) {
                    return false;
                }
                $parenDepth--;
                $stream->advance();
            } elseif (TokenStream::isOpenBrace($tok)) {
                $braceDepth++;
                $stream->advance();
            } elseif (TokenStream::isCloseBrace($tok)) {
                if ($braceDepth === 0) {
                    return false;
                }
                $braceDepth--;
                $stream->advance();
            } elseif ($tok->text === '[') {
                $bracketDepth++;
                $stream->advance();
            } elseif ($tok->text === ']') {
                if ($bracketDepth === 0) {
                    return false;
                }
                $bracketDepth--;
                $stream->advance();
            } elseif ($parenDepth === 0 && $braceDepth === 0 && $bracketDepth === 0 && $tok->text === '<') {
                $angleDepth++;
                $stream->advance();
            } elseif ($parenDepth === 0 && $braceDepth === 0 && $bracketDepth === 0 && $stream->isClosingAngle()) {
                $stream->consumeClosingAngle();
                $angleDepth--;
            } else {
                $stream->advance();
            }
        }

        return $angleDepth === 0 && $parenDepth === 0 && $braceDepth === 0 && $bracketDepth === 0;
    }
}
