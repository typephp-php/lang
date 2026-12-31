<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;

/**
 * Single source of truth for `.tphp` token-classification sets and zero-allocation
 * `TokenStream` lookahead primitives shared across Transpiler, Formatter, and LSP tools.
 *
 * @internal
 */
final class TphpSyntax
{
    public const array CLASSLIKE_TOKENS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
    ];

    public const array DISALLOWED_CLASSLIKE_PREV_TOKENS = [
        \T_DOUBLE_COLON => true,
        \T_OBJECT_OPERATOR => true,
        \T_NULLSAFE_OBJECT_OPERATOR => true,
        \T_FUNCTION => true,
        \T_CONST => true,
    ];

    public const array VISIBILITY_TOKENS = [
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
    ];

    public const array MODIFIER_TOKENS = [
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_STATIC => true,
        \T_FINAL => true,
        \T_ABSTRACT => true,
        \T_READONLY => true,
        \T_VAR => true,
    ];

    public const array DISALLOWED_LOCAL_TYPE_STARTERS = [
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

    public const array HYPHENATED_KEYWORD_TYPE_STARTERS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_STATIC => true,
    ];

    public const array CAST_TOKENS = [
        \T_INT_CAST => true,
        \T_STRING_CAST => true,
        \T_BOOL_CAST => true,
        \T_DOUBLE_CAST => true,
        \T_ARRAY_CAST => true,
        \T_OBJECT_CAST => true,
        \T_UNSET_CAST => true,
    ];

    public const array SHAPE_BASE_WORDS = [
        'array' => true,
        'list' => true,
        'non-empty-array' => true,
        'non-empty-list' => true,
        'object' => true,
    ];

    public const array CALLABLE_KEYWORDS = [
        'callable' => true,
        'pure-callable' => true,
        'closure' => true,
        '\closure' => true,
        'pure-closure' => true,
        'static-closure' => true,
        'static-pure-closure' => true,
    ];

    private const array KNOWN_DOC_TAGS = [
        '@param' => true,
        '@param-out' => true,
        '@return' => true,
        '@var' => true,
        '@template' => true,
        '@template-covariant' => true,
        '@template-contravariant' => true,
        '@type' => true,
        '@import-type' => true,
        '@extends' => true,
        '@implements' => true,
        '@use' => true,
        '@self-out' => true,
        '@this-out' => true,
        '@throws' => true,
        '@property' => true,
        '@property-read' => true,
        '@property-write' => true,
        '@method' => true,
        '@mixin' => true,
        '@deprecated' => true,
        '@see' => true,
        '@template-bind' => true,
        '@typephp-ignore' => true,
        '@typephp-disable' => true,
    ];

    public static function isModifierToken(PhpToken $tok): bool
    {
        if (isset(self::MODIFIER_TOKENS[$tok->id])) {
            return true;
        }

        return (\defined('T_PUBLIC_SET') && $tok->id === \constant('T_PUBLIC_SET'))
            || (\defined('T_PROTECTED_SET') && $tok->id === \constant('T_PROTECTED_SET'))
            || (\defined('T_PRIVATE_SET') && $tok->id === \constant('T_PRIVATE_SET'));
    }

    public static function isVisibilityToken(PhpToken $tok): bool
    {
        if (isset(self::VISIBILITY_TOKENS[$tok->id])) {
            return true;
        }

        return (\defined('T_PUBLIC_SET') && $tok->id === \constant('T_PUBLIC_SET'))
            || (\defined('T_PROTECTED_SET') && $tok->id === \constant('T_PROTECTED_SET'))
            || (\defined('T_PRIVATE_SET') && $tok->id === \constant('T_PRIVATE_SET'));
    }

    public static function isCastToken(int $tokenId): bool
    {
        return isset(self::CAST_TOKENS[$tokenId])
            || (\defined('T_VOID_CAST') && $tokenId === \constant('T_VOID_CAST'));
    }

    public static function isClassLikeDeclaration(TokenStream $stream, ?PhpToken $tok = null): bool
    {
        $tok ??= $stream->current();
        if ($tok === null || ! isset(self::CLASSLIKE_TOKENS[$tok->id]) || self::startsHyphenatedType($stream)) {
            return false;
        }

        $prev = self::previousSignificantToken($stream, $stream->index());
        if ($prev !== null && isset(self::DISALLOWED_CLASSLIKE_PREV_TOKENS[$prev->id])) {
            return false;
        }

        $next = $stream->peekSignificant(1);

        return $next !== null && $next->text !== ':';
    }

    /**
     * Skips a PHP 8.4 asymmetric visibility `(set)` group (when tokenized separately
     * from `public`/`protected`/`private`) plus trailing trivia.
     */
    public static function skipAsymmetricVisibilityParens(TokenStream $stream): bool
    {
        if (
            $stream->currentText() === '('
            && strtolower((string) $stream->peekSignificant(1)?->text) === 'set'
            && $stream->peekSignificant(2)?->text === ')'
        ) {
            $stream->skipBalanced('(', ')');
            $stream->skipTrivia();

            return true;
        }

        return false;
    }

    /**
     * Fast pre-filter checking whether the current token can plausibly begin a `.tphp`
     * typed local variable declaration.
     */
    public static function canStartTypedLocal(TokenStream $stream): bool
    {
        $firstTok = $stream->current();
        if ($firstTok === null || $firstTok->id === \T_VARIABLE) {
            return false;
        }

        if (
            isset(self::DISALLOWED_LOCAL_TYPE_STARTERS[$firstTok->id])
            && ! (isset(self::HYPHENATED_KEYWORD_TYPE_STARTERS[$firstTok->id]) && self::startsHyphenatedType($stream))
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

        return true;
    }

    /**
     * Advances from after a class/interface/trait/enum keyword (and optional name) to its
     * body opening `{`, skipping `(...)` constructor args and `<...>` generic type lists.
     */
    public static function advanceToClassBodyOpenBrace(TokenStream $stream): bool
    {
        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return false;
            }
            if (TokenStream::isOpenBrace($tok)) {
                return true;
            }
            if ($tok->text === ';') {
                return false;
            }
            if ($tok->text === '(') {
                if (! $stream->skipBalanced('(', ')')) {
                    return false;
                }

                continue;
            }
            if ($tok->text === '<') {
                self::skipAngles($stream);

                continue;
            }
            $stream->advance();
        }

        return false;
    }

    /**
     * Extracts the leading horizontal whitespace of the line containing `$offset`.
     */
    public static function extractLineIndent(string $source, int $offset): string
    {
        if ($offset <= 0) {
            return '';
        }

        $lineStart = $offset;
        while ($lineStart > 0 && $source[$lineStart - 1] !== "\n") {
            $lineStart--;
        }

        $indentEnd = $lineStart;
        while ($indentEnd < $offset && ($source[$indentEnd] === ' ' || $source[$indentEnd] === "\t")) {
            $indentEnd++;
        }

        return $indentEnd > $lineStart ? substr($source, $lineStart, $indentEnd - $lineStart) : '';
    }

    /**
     * Skips a `=> expr` arrow body starting at `T_DOUBLE_ARROW`.
     *
     * When `$consumeTrailingSemicolon` is `true`, requires and consumes the terminating `;`
     * and returns its end byte offset (or `null` if missing). Otherwise stops right before
     * the terminating delimiter and returns the end byte offset of the last expression token.
     */
    public static function skipArrowExpression(TokenStream $stream, bool $consumeTrailingSemicolon = false): ?int
    {
        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            return null;
        }

        $stream->advance();
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $ternary = 0;
        $lastEnd = $stream->currentOffset();

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return $consumeTrailingSemicolon ? null : $lastEnd;
            }

            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $stream->advance();
                $lastEnd = $tok->pos + \strlen($tok->text);

                continue;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();
                $lastEnd = $stream->currentOffset();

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
                    || $tok->id === \T_CLOSE_TAG
                )
            ) {
                if ($consumeTrailingSemicolon) {
                    if ($tok->text !== ';') {
                        return null;
                    }
                    $stream->advance();

                    return $tok->pos + 1;
                }

                return $lastEnd;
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
            $lastEnd = $tok->pos + \strlen($tok->text);
        }

        return $consumeTrailingSemicolon ? null : $lastEnd;
    }

    /**
     * Consumes a single-line trailing comment (`// ...` or single-line `/* ... *\/`) on the same
     * line after `$memberEnd`, returning its trimmed end byte offset (or `$memberEnd` if none).
     */
    public static function consumeSameLineTrailingCommentEnd(TokenStream $stream, int $memberEnd): int
    {
        $cp = $stream->checkpoint();
        $tok = $stream->current();

        if ($tok !== null && $tok->id === \T_WHITESPACE) {
            if (str_contains($tok->text, "\n") || str_contains($tok->text, "\r")) {
                return $memberEnd;
            }
            $stream->advance();
            $tok = $stream->current();
        }

        if ($tok !== null && $tok->id === \T_COMMENT) {
            $trimmed = rtrim($tok->text, "\r\n");
            if (! str_contains($trimmed, "\n") && ! str_contains($trimmed, "\r")) {
                $stream->advance();

                return $tok->pos + \strlen($trimmed);
            }
        }

        $stream->rollback($cp);

        return $memberEnd;
    }

    public static function isGenericOpenToken(?PhpToken $tok): bool
    {
        return $tok !== null
            && ($tok->text === '<' || ($tok->id === \T_IS_NOT_EQUAL && $tok->text === '<>'));
    }

    public static function startsHyphenatedType(TokenStream $stream): bool
    {
        return $stream->rawPeek(1)?->text === '-'
            && TokenStream::isIdentifierLike($stream->rawPeek(2));
    }

    public static function isTypeAliasDeclarationStart(TokenStream $stream): bool
    {
        $second = $stream->peekSignificant(1);
        if ($second === null || ! TokenStream::isIdentifierLike($second)) {
            return false;
        }

        $third = $stream->peekSignificant(2);

        return $third !== null && ($third->text === '=' || self::isGenericOpenToken($third));
    }

    public static function isImportTypeStart(TokenStream $stream): bool
    {
        $second = $stream->peekSignificant(1);
        if ($second === null || strtolower($second->text) !== 'type') {
            return false;
        }

        $third = $stream->peekSignificant(2);

        return $third !== null && (TokenStream::isIdentifierLike($third) || $third->text === '{');
    }

    public static function isAnonymousClassAfterNew(TokenStream $stream): bool
    {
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

    public static function previousSignificantIndex(TokenStream $stream, int $beforeIndex): ?int
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $stream->tokenAt($i);
            if ($tok !== null && ! TokenStream::isTrivia($tok)) {
                return $i;
            }
        }

        return null;
    }

    public static function previousSignificantToken(TokenStream $stream, int $beforeIndex): ?PhpToken
    {
        $idx = self::previousSignificantIndex($stream, $beforeIndex);

        return $idx !== null ? $stream->tokenAt($idx) : null;
    }

    /**
     * Finds the docblock attached to a declaration token, stepping backward across
     * any preceding declaration modifiers (`abstract`, `final`, `readonly`, visibility, etc.)
     * as well as trivia and PHP 8 `#[...]` attribute groups.
     */
    public static function findDeclarationDocblock(TokenStream $stream, int $declTokenIndex): ?PhpToken
    {
        $docSearchIdx = $declTokenIndex;

        while (true) {
            $prevIdx = self::previousSignificantIndex($stream, $docSearchIdx);
            if ($prevIdx === null) {
                break;
            }
            $prevTok = $stream->tokenAt($prevIdx);
            if ($prevTok === null || ! self::isModifierToken($prevTok)) {
                break;
            }
            $docSearchIdx = $prevIdx;
        }

        return $stream->findPrecedingDocblock($docSearchIdx);
    }

    public static function skipAngles(TokenStream $stream): void
    {
        if ($stream->currentText() !== '<') {
            return;
        }

        $stream->advance();
        $depth = 1;

        while (! $stream->eof() && $depth > 0) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->text === '<') {
                $depth++;
                $stream->advance();
            } elseif ($stream->isClosingAngle()) {
                $stream->consumeClosingAngle();
                $depth--;
            } else {
                $stream->advance();
            }
        }
    }

    public static function shortName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');

        return $pos !== false ? substr($fqcn, $pos + 1) : $fqcn;
    }

    /**
     * Parses a namespace-level `use` statement (classes, functions, groups, `as` aliases)
     * using pure tokens with zero regexes.
     *
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     */
    public static function consumeFileUseImports(
        TokenStream $stream,
        array &$classImports,
        array &$functionImports = [],
    ): void {
        $nextSig = $stream->peekSignificant(1);
        if ($nextSig !== null && $nextSig->text === '(') {
            $stream->advance();

            return;
        }

        $stream->advance();
        $stream->skipTrivia();

        $defaultKind = 'class';
        $first = $stream->current();
        if ($first !== null && $first->id === \T_FUNCTION) {
            $defaultKind = 'function';
            $stream->advance();
            $stream->skipTrivia();
        } elseif ($first !== null && $first->id === \T_CONST) {
            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }
            if ($stream->currentText() === ';') {
                $stream->advance();
            }

            return;
        }

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null || $tok->text === ';') {
                if ($tok !== null) {
                    $stream->advance();
                }

                break;
            }

            if (! TokenStream::isNameToken($tok) && $tok->id !== \T_NS_SEPARATOR) {
                $stream->advance();

                continue;
            }

            $baseName = '';
            while (
                ($curr = $stream->current()) !== null
                && (TokenStream::isNameToken($curr) || $curr->id === \T_NS_SEPARATOR)
            ) {
                $baseName .= $curr->text;
                $stream->advance();
            }
            $baseName = ltrim($baseName, '\\');
            $stream->skipTrivia();

            if ($stream->currentText() === '{') {
                $prefix = rtrim($baseName, '\\');
                $stream->advance();

                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    if ($stream->currentText() === '}') {
                        $stream->advance();

                        break;
                    }

                    $entryKind = $defaultKind;
                    $gTok = $stream->current();
                    if ($gTok !== null && $gTok->id === \T_FUNCTION) {
                        $entryKind = 'function';
                        $stream->advance();
                        $stream->skipTrivia();
                        $gTok = $stream->current();
                    } elseif ($gTok !== null && $gTok->id === \T_CONST) {
                        $entryKind = 'const';
                        $stream->advance();
                        $stream->skipTrivia();
                        $gTok = $stream->current();
                    }

                    if ($gTok !== null && TokenStream::isNameToken($gTok)) {
                        $fqcn = $prefix !== ''
                            ? ($prefix . '\\' . ltrim($gTok->text, '\\'))
                            : ltrim($gTok->text, '\\');
                        $stream->advance();
                        $stream->skipTrivia();

                        $alias = self::shortName($fqcn);
                        if ($stream->currentId() === \T_AS) {
                            $stream->advance();
                            $stream->skipTrivia();
                            $asTok = $stream->current();
                            if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                                $alias = $asTok->text;
                                $stream->advance();
                                $stream->skipTrivia();
                            }
                        }

                        if ($entryKind === 'function' && $alias !== '') {
                            $functionImports[strtolower($alias)] = $fqcn;
                        } elseif ($entryKind === 'class' && $alias !== '') {
                            $classImports[$alias] = $fqcn;
                        }
                    } else {
                        $stream->advance();
                    }

                    if ($stream->currentText() === ',') {
                        $stream->advance();
                    }
                }

                while (! $stream->eof() && $stream->currentText() !== ';') {
                    $stream->advance();
                }
                if ($stream->currentText() === ';') {
                    $stream->advance();
                }

                break;
            }

            $fqcn = rtrim($baseName, '\\');
            $alias = self::shortName($fqcn);
            if ($stream->currentId() === \T_AS) {
                $stream->advance();
                $stream->skipTrivia();
                $asTok = $stream->current();
                if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                    $alias = $asTok->text;
                    $stream->advance();
                    $stream->skipTrivia();
                }
            }

            if ($defaultKind === 'function' && $alias !== '') {
                $functionImports[strtolower($alias)] = $fqcn;
            } elseif ($defaultKind === 'class' && $alias !== '') {
                $classImports[$alias] = $fqcn;
            }

            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
            }
        }
    }

    /**
     * Extracts normalized PHPDoc `@tag` chunks (stripping `@phpstan-` / `@psalm-` prefixes)
     * without regexes, keeping `@` mentions inside prose descriptions and quoted literals intact.
     *
     * @return list<array{tag: string, body: string}>
     */
    public static function extractNormalizedDocTags(string $docText): array
    {
        if (! str_contains($docText, '@')) {
            return [];
        }

        /** @var list<array{tag: string, body: string}> $tags */
        $tags = [];
        $lines = explode("\n", str_replace("\r\n", "\n", $docText));

        foreach ($lines as $line) {
            $trimmed = ltrim($line, " \t/*");
            if (str_ends_with(rtrim($trimmed), '*/')) {
                $trimmed = rtrim(substr(rtrim($trimmed), 0, -2));
            }
            if (! str_starts_with($trimmed, '@')) {
                continue;
            }

            foreach (self::splitInlineDocTags($trimmed) as $chunk) {
                $spacePos = strcspn($chunk, " \t");
                $tagName = strtolower(substr($chunk, 0, $spacePos));
                $body = ltrim(substr($chunk, $spacePos));

                if (str_starts_with($tagName, '@phpstan-')) {
                    $tagName = '@' . substr($tagName, 9);
                } elseif (str_starts_with($tagName, '@psalm-')) {
                    $tagName = '@' . substr($tagName, 7);
                }

                $tags[] = ['tag' => $tagName, 'body' => $body];
            }
        }

        return $tags;
    }

    /**
     * Splits a single trimmed PHPDoc tag line into squished `@tag ...` chunks only at valid
     * structured tag boundaries, never splitting inside quoted literals, balanced delimiters,
     * or freeform prose descriptions.
     *
     * @return list<string>
     */
    public static function splitInlineDocTags(string $trimmedLine): array
    {
        $len = \strlen($trimmedLine);
        if ($len === 0 || $trimmedLine[0] !== '@') {
            return [];
        }

        /** @var list<string> $chunks */
        $chunks = [];
        $pos = 0;

        while ($pos < $len) {
            $tagStart = $pos;
            $nameEnd = $pos + 1;
            while ($nameEnd < $len && (ctype_alnum($trimmedLine[$nameEnd]) || $trimmedLine[$nameEnd] === '-' || $trimmedLine[$nameEnd] === '_')) {
                $nameEnd++;
            }

            $rawTag = strtolower(substr($trimmedLine, $tagStart, $nameEnd - $tagStart));
            $normTag = self::normalizeDocTagName($rawTag);
            $cursor = self::skipHorizontalSpaces($trimmedLine, $nameEnd, $len);

            if ($cursor >= $len) {
                $chunks[] = rtrim(substr($trimmedLine, $tagStart));

                break;
            }

            if (self::isKnownDocTagAt($trimmedLine, $cursor, $len)) {
                $chunks[] = rtrim(substr($trimmedLine, $tagStart, $cursor - $tagStart));
                $pos = $cursor;

                continue;
            }

            $afterPayload = self::advancePastStructuredTagPayload($trimmedLine, $normTag, $cursor, $len);
            if ($afterPayload !== null) {
                $nextPos = self::skipHorizontalSpaces($trimmedLine, $afterPayload, $len);
                if ($nextPos < $len && self::isKnownDocTagAt($trimmedLine, $nextPos, $len)) {
                    $chunks[] = rtrim(substr($trimmedLine, $tagStart, $afterPayload - $tagStart));
                    $pos = $nextPos;

                    continue;
                }
            }

            $chunks[] = rtrim(substr($trimmedLine, $tagStart));

            break;
        }

        return $chunks;
    }

    private static function normalizeDocTagName(string $lowerTag): string
    {
        if (str_starts_with($lowerTag, '@phpstan-')) {
            return '@' . substr($lowerTag, 9);
        }
        if (str_starts_with($lowerTag, '@psalm-')) {
            return '@' . substr($lowerTag, 7);
        }

        return $lowerTag;
    }

    private static function isKnownDocTagAt(string $line, int $pos, int $len): bool
    {
        if ($pos >= $len || $line[$pos] !== '@') {
            return false;
        }

        $end = $pos + 1;
        while ($end < $len && (ctype_alnum($line[$end]) || $line[$end] === '-' || $line[$end] === '_')) {
            $end++;
        }

        if ($end <= $pos + 1) {
            return false;
        }

        if ($end < $len && $line[$end] !== ' ' && $line[$end] !== "\t") {
            return false;
        }

        $norm = self::normalizeDocTagName(strtolower(substr($line, $pos, $end - $pos)));

        return isset(self::KNOWN_DOC_TAGS[$norm]);
    }

    private static function advancePastStructuredTagPayload(string $line, string $normTag, int $cursor, int $len): ?int
    {
        if (
            $normTag === '@param'
            || $normTag === '@param-out'
            || $normTag === '@property'
            || $normTag === '@property-read'
            || $normTag === '@property-write'
        ) {
            $afterType = self::skipDocTypeExpr($line, $cursor, $len);
            $c = self::skipHorizontalSpaces($line, $afterType, $len);
            if ($c < $len && $line[$c] === '&') {
                $c++;
            }
            if ($c + 2 < $len && substr($line, $c, 3) === '...') {
                $c += 3;
            }
            if ($c < $len && $line[$c] === '$') {
                return self::skipDocWord($line, $c, $len);
            }

            return $afterType;
        }

        if ($normTag === '@var') {
            $afterType = self::skipDocTypeExpr($line, $cursor, $len);
            $c = self::skipHorizontalSpaces($line, $afterType, $len);
            if ($c < $len && $line[$c] === '$') {
                return self::skipDocWord($line, $c, $len);
            }

            return $afterType;
        }

        if (
            $normTag === '@return'
            || $normTag === '@extends'
            || $normTag === '@implements'
            || $normTag === '@use'
            || $normTag === '@self-out'
            || $normTag === '@this-out'
            || $normTag === '@mixin'
            || $normTag === '@throws'
            || $normTag === '@template-bind'
        ) {
            return self::skipDocTypeExpr($line, $cursor, $len);
        }

        if (
            $normTag === '@template'
            || $normTag === '@template-covariant'
            || $normTag === '@template-contravariant'
        ) {
            $c = self::skipDocWord($line, $cursor, $len);
            $afterName = $c;
            $c = self::skipHorizontalSpaces($line, $c, $len);

            $kwEnd = self::skipDocWord($line, $c, $len);
            $kw = strtolower(substr($line, $c, $kwEnd - $c));
            if ($kw === 'of' || $kw === 'as') {
                $c = self::skipHorizontalSpaces($line, $kwEnd, $len);
                $c = self::skipDocTypeExpr($line, $c, $len);
                $afterName = $c;
                $c = self::skipHorizontalSpaces($line, $c, $len);
            }

            if ($c < $len && $line[$c] === '=') {
                $c = self::skipHorizontalSpaces($line, $c + 1, $len);
                $c = self::skipDocTypeExpr($line, $c, $len);
                $afterName = $c;
            }

            return $afterName;
        }

        if ($normTag === '@type') {
            $c = self::skipDocTypeExpr($line, $cursor, $len);
            $c = self::skipHorizontalSpaces($line, $c, $len);
            if ($c < $len && $line[$c] === '=') {
                $c = self::skipHorizontalSpaces($line, $c + 1, $len);
            }

            return self::skipDocTypeExpr($line, $c, $len);
        }

        if ($normTag === '@import-type') {
            $c = self::skipDocWord($line, $cursor, $len);
            $last = $c;
            $c = self::skipHorizontalSpaces($line, $c, $len);

            $fromEnd = self::skipDocWord($line, $c, $len);
            if (strtolower(substr($line, $c, $fromEnd - $c)) === 'from') {
                $c = self::skipHorizontalSpaces($line, $fromEnd, $len);
                $nextEnd = self::skipDocWord($line, $c, $len);
                if (strtolower(substr($line, $c, $nextEnd - $c)) === 'function') {
                    $c = self::skipHorizontalSpaces($line, $nextEnd, $len);
                    $nextEnd = self::skipDocWord($line, $c, $len);
                }
                $last = $nextEnd;
                $c = self::skipHorizontalSpaces($line, $nextEnd, $len);

                $asEnd = self::skipDocWord($line, $c, $len);
                if (strtolower(substr($line, $c, $asEnd - $c)) === 'as') {
                    $c = self::skipHorizontalSpaces($line, $asEnd, $len);
                    $last = self::skipDocWord($line, $c, $len);
                }
            }

            return $last;
        }

        return null;
    }

    private static function skipDocTypeExpr(string $text, int $pos, int $len): int
    {
        $i = $pos;
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        while ($i < $len) {
            $ch = $text[$i];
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

            if ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            } elseif ($ch === '{') {
                $brace++;
            } elseif ($ch === '}' && $brace > 0) {
                $brace--;
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($ch === '<') {
                $angle++;
            } elseif ($ch === '>' && $angle > 0) {
                $angle--;
            } elseif (($ch === ' ' || $ch === "\t") && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                $prevChar = $i > $pos ? $text[$i - 1] : '';
                $next = self::skipHorizontalSpaces($text, $i, $len);
                $nextChar = $next < $len ? $text[$next] : '';
                $nextTwo = substr($text, $next, 2);

                if (
                    $prevChar === '|'
                    || $prevChar === '&'
                    || $prevChar === ':'
                    || $prevChar === '?'
                    || $prevChar === ','
                    || $nextChar === '|'
                    || $nextChar === '&'
                    || $nextTwo === '=>'
                ) {
                    $i = $next;

                    continue;
                }

                return $i;
            }

            $i++;
        }

        return $len;
    }

    private static function skipDocWord(string $text, int $pos, int $len): int
    {
        $i = $pos;
        while ($i < $len && $text[$i] !== ' ' && $text[$i] !== "\t") {
            $i++;
        }

        return $i;
    }

    private static function skipHorizontalSpaces(string $text, int $pos, int $len): int
    {
        $i = $pos;
        while ($i < $len && ($text[$i] === ' ' || $text[$i] === "\t")) {
            $i++;
        }

        return $i;
    }

    /**
     * Returns true when `$phpDoc` must be wrapped in `(...)` if placed after `:` as the
     * return type of a `Closure(...): ...` or `callable(...): ...` PHPDoc annotation
     * (top-level `|`, `&`, or unparenthesized nested callable signatures).
     */
    public static function shouldWrapCallableReturnType(string $phpDoc): bool
    {
        $trimmed = trim($phpDoc);
        if ($trimmed === '' || self::unwrapOuterParens($trimmed) !== $trimmed) {
            return false;
        }

        $len = \strlen($trimmed);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            } elseif ($ch === '{') {
                $brace++;
            } elseif ($ch === '}' && $brace > 0) {
                $brace--;
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($ch === '<') {
                $angle++;
            } elseif ($ch === '>' && $angle > 0) {
                $angle--;
            } elseif (($ch === '|' || $ch === '&') && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                return true;
            }
        }

        $check = ltrim($trimmed, "? \t");
        $nameEnd = 0;
        $checkLen = \strlen($check);
        while ($nameEnd < $checkLen) {
            $c = $check[$nameEnd];
            if (ctype_alnum($c) || $c === '_' || $c === '\\' || $c === '-') {
                $nameEnd++;
            } else {
                break;
            }
        }

        if ($nameEnd === 0) {
            return false;
        }

        $lowerName = strtolower(substr($check, 0, $nameEnd));
        if (! isset(self::CALLABLE_KEYWORDS[$lowerName]) && $lowerName !== 'pure-closure' && $lowerName !== '\pure-closure') {
            return false;
        }

        $rest = ltrim(substr($check, $nameEnd), " \t");

        return str_starts_with($rest, '(') || str_starts_with($rest, '<');
    }

    public static function unwrapOuterParens(string $text): string
    {
        while (\strlen($text) >= 2 && $text[0] === '(' && $text[\strlen($text) - 1] === ')') {
            $depth = 0;
            $wrapsWhole = true;
            $len = \strlen($text);
            for ($i = 0; $i < $len; $i++) {
                if ($text[$i] === '(') {
                    $depth++;
                } elseif ($text[$i] === ')') {
                    $depth--;
                    if ($depth === 0 && $i < $len - 1) {
                        $wrapsWhole = false;

                        break;
                    }
                }
            }
            if (! $wrapsWhole) {
                break;
            }
            $text = trim(substr($text, 1, -1));
        }

        return $text;
    }

    public static function isFollowedByShapeColon(string $text, int $from, int $len): bool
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
     * Extracts bare type identifiers referenced in a PHPDoc type string, ignoring quoted
     * literals, `$vars`, `\qualified` names, `::CONST` suffixes, hyphenated refinements,
     * and array/object shape keys.
     *
     * @param array<string, true> $excluded
     *
     * @return list<string>
     */
    public static function extractPhpDocTypeIdentifiers(string $phpDoc, array $excluded = []): array
    {
        $len = \strlen($phpDoc);
        if ($len === 0) {
            return [];
        }

        $inQuote = null;
        /** @var list<string> $delimStack */
        $delimStack = [];
        /** @var array<string, true> $found */
        $found = [];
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
                if (isset($excluded[$ident]) || str_contains($ident, '-')) {
                    continue;
                }

                $prevChar = $start > 0 ? $phpDoc[$start - 1] : '';
                $prevTwo = $start > 1 ? substr($phpDoc, $start - 2, 2) : '';
                $nextChar = $i < $len ? $phpDoc[$i] : '';

                $inShapeBrace = $delimStack !== [] && $delimStack[\count($delimStack) - 1] === '{';
                $isShapeKey = $inShapeBrace && self::isFollowedByShapeColon($phpDoc, $i, $len);

                if ($prevChar !== '\\' && $nextChar !== '\\' && $prevTwo !== '::' && ! $isShapeKey) {
                    $found[$ident] = true;
                }

                continue;
            }

            $i++;
        }

        return array_keys($found);
    }
}
