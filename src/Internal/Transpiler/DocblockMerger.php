<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;

/**
 * Emits or merges PHPDoc tags onto declarations with zero line-number drift.
 *
 * @internal
 */
final class DocblockMerger
{
    /**
     * Adds a patch to emit or merge `$tags` onto a declaration starting at `$declStartOffset`,
     * preserving any `$existingDocblock` and exact line numbers.
     *
     * @param list<string> $tags
     */
    public static function addDocblockPatch(
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDocblock,
        array $tags,
    ): void {
        if ($tags === []) {
            return;
        }

        $sanitized = [];
        foreach ($tags as $tag) {
            $clean = self::collapseTagNewlines($tag);
            if ($clean !== '') {
                $sanitized[] = $clean;
            }
        }

        if ($sanitized === []) {
            return;
        }

        $joined = implode(' ', $sanitized);

        if ($existingDocblock === null) {
            $patches->add($declStartOffset, $declStartOffset, '/** ' . $joined . ' */ ');

            return;
        }

        $docText = $existingDocblock->text;
        $docStart = $existingDocblock->pos;
        $docEnd = $docStart + \strlen($docText);

        // Single-line docblock
        if (! str_contains($docText, "\n")) {
            $inner = trim(substr($docText, 3, -2));

            if ($inner === '') {
                $patches->add($docStart, $docEnd, '/** ' . $joined . ' */');

                return;
            }

            if (str_starts_with($inner, '@')) {
                $patches->add($docStart, $docEnd, '/** ' . $inner . ' ' . $joined . ' */');

                return;
            }

            // Prose-only single-line docblock (`/** Manages users. */`):
            // Convert prose into a regular block comment and append the PHPDoc on the same line
            // so PhpDocParser doesn't absorb `@tag` into the prose summary.
            $patches->add($docStart, $docEnd, '/* ' . $inner . ' */ /** ' . $joined . ' */');

            return;
        }

        // Multi-line docblock: splice tags onto the closing `*/` line without adding newlines
        $lastNlPos = strrpos($docText, "\n");
        $prefixBeforeClose = $lastNlPos !== false ? substr($docText, 0, $lastNlPos + 1) : '';
        $closingLine = $lastNlPos !== false ? substr($docText, $lastNlPos + 1) : $docText;

        $beforeCloseMarker = substr($closingLine, 0, -2);
        $trimmedClosePrefix = ltrim($beforeCloseMarker, " \t");
        $indent = substr($beforeCloseMarker, 0, \strlen($beforeCloseMarker) - \strlen($trimmedClosePrefix));

        if ($trimmedClosePrefix === '' || $trimmedClosePrefix === '*' || rtrim($trimmedClosePrefix, " \t") === '*') {
            $replacementLine = $indent . '* ' . $joined . ' */';
            $patches->add($docStart, $docEnd, $prefixBeforeClose . $replacementLine);

            return;
        }

        // Closing line ends with ` * @someTag */` or ` * some prose */`
        $afterStar = ltrim(substr($trimmedClosePrefix, str_starts_with($trimmedClosePrefix, '*') ? 1 : 0), " \t");
        if (str_starts_with($afterStar, '@')) {
            $replacementLine = rtrim($beforeCloseMarker, " \t") . ' ' . $joined . ' */';
            $patches->add($docStart, $docEnd, $prefixBeforeClose . $replacementLine);

            return;
        }

        // Multi-line docblock whose closing line itself holds prose text (` * Description. */`):
        // If no `@` tags exist anywhere earlier, demote to `/* ... */` and emit a same-line docblock.
        if (! str_contains($docText, '@')) {
            $demoted = '/*' . substr($docText, 3);
            $patches->add($docStart, $docEnd, $demoted . ' /** ' . $joined . ' */');

            return;
        }

        // Otherwise append tags on the closing line before `*/` (preserving line count)
        $replacementLine = rtrim($beforeCloseMarker, " \t") . ' ' . $joined . ' */';
        $patches->add($docStart, $docEnd, $prefixBeforeClose . $replacementLine);
    }

    /**
     * Collapses newlines and surrounding indentation inside a tag string into single spaces
     * without altering spaces inside single- or double-quoted string literals.
     */
    public static function collapseTagNewlines(string $tag): string
    {
        if (! str_contains($tag, "\n") && ! str_contains($tag, "\r")) {
            return trim($tag);
        }

        $len = \strlen($tag);
        $out = '';
        $inQuote = null;
        $inWs = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $tag[$i];

            if ($inQuote !== null) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    $out .= $tag[$i];

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
                $inWs = false;
                $out .= $ch;

                continue;
            }

            if ($ch === "\r" || $ch === "\n") {
                if (! $inWs && $out !== '') {
                    $out .= ' ';
                }
                $inWs = true;

                // Skip leading horizontal spaces on the next line
                while ($i + 1 < $len && ($tag[$i + 1] === ' ' || $tag[$i + 1] === "\t")) {
                    $i++;
                }

                continue;
            }

            if ($ch === ' ' || $ch === "\t") {
                if (! $inWs && $out !== '') {
                    $out .= ' ';
                    $inWs = true;
                }

                continue;
            }

            $inWs = false;
            $out .= $ch;
        }

        return trim($out);
    }
}
