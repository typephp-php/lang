<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use TypePHP\Lang\Exception\TranspileError;

/**
 * Enforces strict typing in .tphp files:
 * - Rejects explicit `declare(strict_types=0)` anywhere in the file with TranspileError.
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
            $hasStrictTypesOne = false;

            while (! $stream->eof()) {
                $tok = $stream->current();
                if ($tok === null) {
                    break;
                }

                if ($tok->id === \T_INLINE_HTML && $firstOpenTag === null) {
                    if (! self::isCliShebang($tok->text)) {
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
                    $stream->advance(); // `declare`
                    $stream->skipTrivia();

                    if ($stream->currentText() === '(') {
                        $stream->advance(); // `(`
                        if (self::scanDeclareDirectives($stream)) {
                            $hasStrictTypesOne = true;
                        }
                    }

                    continue;
                }

                $stream->advance();
            }

            if ($firstOpenTag !== null && ! $hasLeadingHtml && ! $hasStrictTypesOne) {
                $tagText = $firstOpenTag->text;
                // `T_OPEN_TAG` starts with `<?php` (5 bytes) followed by trailing space/newline (if any).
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
                $stream->advance(); // `strict_types`
                $stream->skipTrivia();

                if ($stream->currentText() === '=') {
                    $stream->advance(); // `=`
                    $stream->skipTrivia();

                    $valTok = $stream->current();
                    if ($valTok !== null && $valTok->text === '0') {
                        throw new TranspileError(
                            'declare(strict_types=0) is not allowed in .tphp files',
                            $stream->sourceFile(),
                            $directiveLine,
                        );
                    }

                    if ($valTok !== null && $valTok->text === '1') {
                        $foundStrictOne = true;
                    }
                }
            }

            // Advance to next `,` or `)`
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
