<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use TypePHP\Lang\Exception\TranspileError;

/**
 * Enforces strict typing in .tphp files:
 * - Rejects explicit `declare(strict_types=0)` (and invalid non-1 values) anywhere in the file with TranspileError.
 * - Strips a leading UTF-8 BOM on pure PHP / shebang scripts so `declare(strict_types=1);` remains valid.
 * - Auto-injects `declare(strict_types=1);` into the opening `<?php` tag when omitted,
 *   preserving exact 1-to-1 line numbers (skipping mixed HTML templates & short echo tags).
 *
 * @internal
 */
final class StrictTypesEnforcer
{
    public static function process(TokenStream $stream, PatchSet $patches): void
    {
        $checkpoint = $stream->checkpoint();

        try {
            $firstOpenTag = null;
            $hasLeadingHtml = false;
            $leadingBomPos = null;
            $hasStrictTypesOne = false;

            while (! $stream->eof()) {
                $tok = $stream->current();
                if ($tok === null) {
                    break;
                }

                if ($tok->id === \T_INLINE_HTML && $firstOpenTag === null) {
                    $html = $tok->text;
                    if ($tok->pos === 0 && str_starts_with($html, "\xEF\xBB\xBF")) {
                        $afterBom = substr($html, 3);
                        if ($afterBom === '' || self::isCliShebang($afterBom)) {
                            $leadingBomPos = 0;
                        } else {
                            $hasLeadingHtml = true;
                        }
                    } elseif (! self::isCliShebang($html)) {
                        $hasLeadingHtml = true;
                    }
                    $stream->advance();

                    continue;
                }

                if ($tok->id === \T_OPEN_TAG) {
                    $firstOpenTag ??= $tok;
                    $stream->advance();

                    continue;
                }

                if ($tok->id === \T_OPEN_TAG_WITH_ECHO) {
                    if ($firstOpenTag === null) {
                        $hasLeadingHtml = true;
                    }
                    $stream->advance();

                    continue;
                }

                if ($tok->id === \T_DECLARE) {
                    $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
                    $isMemberOrDecl = $prev !== null && (
                        $prev->id === \T_OBJECT_OPERATOR
                        || $prev->id === \T_NULLSAFE_OBJECT_OPERATOR
                        || $prev->id === \T_DOUBLE_COLON
                        || $prev->id === \T_FUNCTION
                        || $prev->id === \T_CONST
                    );

                    $stream->advance();
                    if ($isMemberOrDecl) {
                        continue;
                    }

                    $stream->skipTrivia();

                    if ($stream->currentText() === '(') {
                        $stream->advance();
                        if (self::scanDeclareDirectives($stream)) {
                            $hasStrictTypesOne = true;
                        }
                    }

                    continue;
                }

                $stream->advance();
            }

            if ($leadingBomPos !== null && $firstOpenTag !== null && ! $hasLeadingHtml) {
                $patches->add($leadingBomPos, $leadingBomPos + 3, '');
            }

            if ($firstOpenTag !== null && ! $hasLeadingHtml && ! $hasStrictTypesOne) {
                $tagText = $firstOpenTag->text;
                $trailing = strncasecmp($tagText, '<?php', 5) === 0
                    ? substr($tagText, 5)
                    : substr($tagText, 2);
                $replacement = ($trailing === '')
                    ? '<?php declare(strict_types=1); '
                    : '<?php declare(strict_types=1);' . $trailing;

                $patches->add(
                    $firstOpenTag->pos,
                    $firstOpenTag->pos + \strlen($tagText),
                    $replacement,
                );
            }
        } finally {
            $stream->rollback($checkpoint);
        }
    }

    /**
     * Scans comma-separated `key = value` pairs inside `declare(...)`.
     * Returns true if `strict_types=1` was explicitly found.
     *
     * @throws TranspileError If `strict_types=0` or an invalid `strict_types` value is specified
     */
    private static function scanDeclareDirectives(TokenStream $stream): bool
    {
        $foundStrictOne = false;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $curr = $stream->current();
            if ($curr === null || $curr->text === ')') {
                if ($curr !== null) {
                    $stream->advance();
                }

                break;
            }

            if (TokenStream::isIdentifierLike($curr) && strtolower($curr->text) === 'strict_types') {
                $directiveLine = $curr->line;
                $stream->advance();
                $stream->skipTrivia();

                if ($stream->currentText() === '=') {
                    $stream->advance();
                    $stream->skipTrivia();

                    $valTok = $stream->current();
                    $afterVal = $stream->peekSignificant(1);
                    $endsCleanly = $afterVal !== null && ($afterVal->text === ',' || $afterVal->text === ')');

                    if ($valTok !== null && $valTok->text === '0' && $endsCleanly) {
                        throw new TranspileError(
                            'declare(strict_types=0) is not allowed in .tphp files',
                            $stream->sourceFile(),
                            $directiveLine,
                        );
                    }

                    if ($valTok !== null && $valTok->text === '1' && $endsCleanly) {
                        $foundStrictOne = true;
                    } else {
                        throw new TranspileError(
                            'Invalid declare(strict_types=...) value in .tphp files; only strict_types=1 is allowed',
                            $stream->sourceFile(),
                            $directiveLine,
                        );
                    }
                }
            }

            $depth = 0;
            while (! $stream->eof()) {
                $t = $stream->current();
                if ($t === null) {
                    break;
                }
                if ($t->text === '(') {
                    $depth++;
                    $stream->advance();

                    continue;
                }
                if ($t->text === ')') {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                    $stream->advance();

                    continue;
                }
                if ($t->text === ',' && $depth === 0) {
                    $stream->advance();

                    break;
                }
                $stream->advance();
            }
        }

        return $foundStrictOne;
    }

    private static function isCliShebang(string $html): bool
    {
        if (! str_starts_with($html, '#!')) {
            return false;
        }

        $trimmed = rtrim($html, "\r\n");

        return ! str_contains($trimmed, "\n") && ! str_contains($trimmed, "\r");
    }
}
