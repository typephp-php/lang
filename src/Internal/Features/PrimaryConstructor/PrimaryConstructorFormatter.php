<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\PrimaryConstructor;

use PhpToken;
use TypePHP\Lang\Internal\Language\FormatterDirective;
use TypePHP\Lang\Internal\Language\FormatterFeatureHandler;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

/**
 * Shared `primary_constructor_brace` and `primary_constructor_body` formatting policy
 * used by `Formatter` and `LineWrapper`.
 *
 * @internal
 */
final class PrimaryConstructorFormatter implements FormatterFeatureHandler
{
    public static function shouldMoveBraceToNewLineOnInheritance(string $braceOption): bool
    {
        return $braceOption !== 'same_line';
    }

    public static function shouldForceNewLineBrace(string $braceOption): bool
    {
        return $braceOption === 'new_line';
    }

    public static function shouldStopBeforeInheritance(string $braceOption): bool
    {
        return $braceOption === 'auto';
    }

    /**
     * Rewrites empty `{}` bodies to `;` (when `'semicolon'`) or `;` terminators to `{}`
     * (when `'braces'`) on named classes with primary constructors.
     *
     * @param 'preserve'|'semicolon'|'braces' $bodyOption
     */
    public static function normalizeBody(string $source, string $bodyOption): string
    {
        if (
            ($bodyOption !== 'semicolon' && $bodyOption !== 'braces')
            || $source === ''
            || stripos($source, 'class') === false
        ) {
            return $source;
        }
        if ($bodyOption === 'semicolon' && ! str_contains($source, '{')) {
            return $source;
        }
        if ($bodyOption === 'braces' && ! str_contains($source, ';')) {
            return $source;
        }

        $stream = TokenStream::fromSource($source);
        $patches = new PatchSet();

        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                $stream->advance();
                $stream->skipAttributeGroups();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_READONLY) {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                if ($stream->currentId() === \T_CLASS) {
                    $stream->advance();
                }

                continue;
            }

            if ($tok->id === \T_CLASS && TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                self::tryNormalizeClassBody($stream, $patches, $source, $bodyOption);
            }

            $stream->advance();
        }

        return $patches->apply($source);
    }

    /**
     * @param 'semicolon'|'braces' $bodyOption
     */
    private static function tryNormalizeClassBody(
        TokenStream $stream,
        PatchSet $patches,
        string $source,
        string $bodyOption,
    ): void {
        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $stream->skipTrivia();
            $nameTok = $stream->current();
            if (
                $nameTok === null
                || ! TokenStream::isIdentifierLike($nameTok)
                || $nameTok->id === \T_EXTENDS
                || $nameTok->id === \T_IMPLEMENTS
            ) {
                return;
            }

            $stream->advance();
            if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                TphpSyntax::skipAngles($stream);
            }

            $stream->skipTrivia();
            if ($stream->currentText() !== '(') {
                return;
            }

            if (! $stream->skipBalanced('(', ')')) {
                return;
            }

            $lastHeaderEndOffset = $stream->currentOffset();

            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr) || $curr->text === ';') {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $stream->advance();

                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $pTok = $stream->current();
                        if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                            return;
                        }
                        $stream->advance();
                        $lastHeaderEndOffset = $stream->currentOffset();

                        if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                            TphpSyntax::skipAngles($stream);
                            $lastHeaderEndOffset = $stream->currentOffset();
                        }

                        $stream->skipTrivia();
                        if ($stream->currentText() === '(') {
                            if (! $stream->skipBalanced('(', ')')) {
                                return;
                            }
                            $lastHeaderEndOffset = $stream->currentOffset();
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

                return;
            }

            $stream->skipTrivia();
            $bodyTok = $stream->current();
            if ($bodyTok === null) {
                return;
            }

            if ($bodyOption === 'semicolon') {
                if ($bodyTok->id !== \ord('{')) {
                    return;
                }

                $openPos = $bodyTok->pos;
                $stream->advance();
                if (! self::skipWhitespaceOnly($stream)) {
                    return;
                }

                $closeTok = $stream->current();
                if ($closeTok === null || $closeTok->id !== \ord('}')) {
                    return;
                }

                $replaceStart = self::isWhitespaceOnlySlice($source, $lastHeaderEndOffset, $openPos)
                    ? $lastHeaderEndOffset
                    : $openPos;
                $patches->add($replaceStart, $closeTok->pos + 1, ';');

                return;
            }

            if ($bodyTok->text !== ';') {
                return;
            }

            $semiPos = $bodyTok->pos;
            $prevChar = $semiPos > 0 ? $source[$semiPos - 1] : '';
            $replacement = ($prevChar !== '' && ctype_space($prevChar)) ? '{}' : ' {}';
            $patches->add($semiPos, $semiPos + 1, $replacement);
        } finally {
            $stream->rollback($cp);
        }
    }

    private static function skipWhitespaceOnly(TokenStream $stream): bool
    {
        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null) {
                return false;
            }
            if ($tok->id === \T_WHITESPACE) {
                $stream->advance();

                continue;
            }

            return $tok->id !== \T_COMMENT && $tok->id !== \T_DOC_COMMENT;
        }

        return false;
    }

    private static function isWhitespaceOnlySlice(string $source, int $start, int $end): bool
    {
        for ($i = $start; $i < $end; $i++) {
            if (! ctype_space($source[$i])) {
                return false;
            }
        }

        return true;
    }

    public function classifyStatementStart(
        PhpToken $tok,
        ?array $nextItem,
        bool $inClasslike,
    ): ?FormatterDirective {
        return null;
    }

    public function isBraceBlockClassMember(TokenStream $stream, PhpToken $first): bool
    {
        return false;
    }

    public function measureMethodBodyEnd(TokenStream $stream, PhpToken $bodyStart): ?int
    {
        return null;
    }
}
