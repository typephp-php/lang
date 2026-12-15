<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;

/**
 * Emits or merges PHPDoc tags onto declarations with zero line-number drift,
 * preserving existing descriptions, attributes, @typephp-ignore tags, and @phpstan-* overrides.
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

        if ($existingDocblock === null) {
            $patches->add($declStartOffset, $declStartOffset, '/** ' . implode(' ', $sanitized) . ' */ ');

            return;
        }

        $docText = $existingDocblock->text;
        $docStart = $existingDocblock->pos;
        $docEnd = $docStart + \strlen($docText);

        $filteredTags = self::filterOverlappingTags($docText, $sanitized);
        if ($filteredTags === []) {
            return;
        }

        $joined = implode(' ', $filteredTags);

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

            if (str_contains($inner, '@typephp-ignore') || str_contains($inner, '@typephp-disable')) {
                $ignoreTag = str_contains($inner, '@typephp-disable') ? '@typephp-disable' : '@typephp-ignore';
                $prose = trim(str_replace(['@typephp-disable', '@typephp-ignore'], '', $inner));
                $prefix = $prose !== '' ? '/* ' . $prose . ' */ ' : '';
                $patches->add($docStart, $docEnd, $prefix . '/** ' . $ignoreTag . ' ' . $joined . ' */');

                return;
            }

            // Prose-only single-line docblock (`/** Manages users. */`)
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

        $afterStar = ltrim(substr($trimmedClosePrefix, str_starts_with($trimmedClosePrefix, '*') ? 1 : 0), " \t");
        if (str_starts_with($afterStar, '@')) {
            $replacementLine = rtrim($beforeCloseMarker, " \t") . ' ' . $joined . ' */';
            $patches->add($docStart, $docEnd, $prefixBeforeClose . $replacementLine);

            return;
        }

        $tagLineIdx = self::findLastDocTagLineIndex($docText);
        if ($tagLineIdx === null) {
            $demoted = '/*' . substr($docText, 3);
            $patches->add($docStart, $docEnd, $demoted . ' /** ' . $joined . ' */');

            return;
        }

        // Splice onto the last existing `@tag` line so DocblockNormalizer splits it cleanly with zero line drift
        $lines = explode("\n", $docText);
        $targetLine = $lines[$tagLineIdx];
        $hasCr = str_ends_with($targetLine, "\r");
        $cleanLine = $hasCr ? substr($targetLine, 0, -1) : $targetLine;
        $lines[$tagLineIdx] = rtrim($cleanLine, " \t") . ' ' . $joined . ($hasCr ? "\r" : '');

        $patches->add($docStart, $docEnd, implode("\n", $lines));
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

    private static function findLastDocTagLineIndex(string $docText): ?int
    {
        $lines = explode("\n", $docText);
        $lastIdx = null;
        $count = \count($lines);

        for ($i = 0; $i < $count - 1; $i++) {
            $trimmed = ltrim($lines[$i], " \t/*");
            if (str_starts_with($trimmed, '@')) {
                $lastIdx = $i;
            }
        }

        return $lastIdx;
    }

    /**
     * Skips generated tags whose slot is already documented in `$docText`, preserving user
     * descriptions and `@phpstan-*` / `@psalm-*` annotations while preventing duplicates.
     *
     * @param list<string> $tags
     *
     * @return list<string>
     */
    private static function filterOverlappingTags(string $docText, array $tags): array
    {
        if (! str_contains($docText, '@')) {
            return $tags;
        }

        $existingSlots = self::extractExistingDocSlots($docText);
        $result = [];

        foreach ($tags as $tag) {
            $slot = self::classifyTagSlot($tag);
            if ($slot !== null && isset($existingSlots[$slot])) {
                continue;
            }
            if (str_contains($docText, $tag)) {
                continue;
            }
            $result[] = $tag;
        }

        return $result;
    }

    /**
     * @return array<string, true>
     */
    private static function extractExistingDocSlots(string $docText): array
    {
        $slots = [];
        $lines = explode("\n", str_replace("\r\n", "\n", $docText));

        foreach ($lines as $line) {
            $trimmed = ltrim($line, " \t/*");
            if (! str_starts_with($trimmed, '@')) {
                continue;
            }

            $parts = explode(' @', $trimmed);
            foreach ($parts as $idx => $part) {
                $candidate = $idx === 0 ? $part : ('@' . $part);
                $slot = self::classifyTagSlot($candidate);
                if ($slot !== null) {
                    $slots[$slot] = true;
                }
            }
        }

        return $slots;
    }

    private static function classifyTagSlot(string $tag): ?string
    {
        $trimmed = ltrim($tag);
        if (! str_starts_with($trimmed, '@')) {
            return null;
        }

        $spacePos = strpos($trimmed, ' ');
        $tagName = strtolower($spacePos !== false ? substr($trimmed, 0, $spacePos) : $trimmed);
        $rest = $spacePos !== false ? trim(substr($trimmed, $spacePos + 1)) : '';

        $normalized = $tagName;
        if (str_starts_with($normalized, '@phpstan-')) {
            $normalized = '@' . substr($normalized, 9);
        } elseif (str_starts_with($normalized, '@psalm-')) {
            $normalized = '@' . substr($normalized, 7);
        }

        if ($normalized === '@return') {
            return 'return';
        }

        if ($normalized === '@self-out' || $normalized === '@this-out') {
            return 'self-out';
        }

        if ($normalized === '@param' || $normalized === '@param-out') {
            $varName = self::extractVarNameFromTagBody($rest);

            return $varName !== null ? (substr($normalized, 1) . ':' . $varName) : null;
        }

        if ($normalized === '@var') {
            $varName = self::extractVarNameFromTagBody($rest);

            return $varName !== null ? ('var:' . $varName) : 'var';
        }

        if (
            $normalized === '@template'
            || $normalized === '@template-covariant'
            || $normalized === '@template-contravariant'
        ) {
            $tName = self::extractFirstIdentifier($rest);

            return $tName !== null ? ('template:' . $tName) : null;
        }

        if ($normalized === '@phpstan-type' || $normalized === '@type') {
            $aName = self::extractFirstIdentifier($rest);

            return $aName !== null ? ('type:' . $aName) : null;
        }

        if ($normalized === '@import-type') {
            $aName = self::extractImportedTypeAliasName($rest);

            return $aName !== null ? ('type:' . $aName) : null;
        }

        return null;
    }

    private static function extractVarNameFromTagBody(string $body): ?string
    {
        $len = \strlen($body);
        $paren = 0;
        $brace = 0;
        $angle = 0;
        $bracket = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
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
            } elseif ($ch === '$' && $paren === 0 && $brace === 0 && $angle === 0 && $bracket === 0) {
                if (substr($body, $i, 5) === '$this') {
                    continue;
                }
                $end = $i + 1;
                while ($end < $len && (ctype_alnum($body[$end]) || $body[$end] === '_' || \ord($body[$end]) >= 128)) {
                    $end++;
                }
                if ($end > $i + 1) {
                    return substr($body, $i, $end - $i);
                }
            }
        }

        return null;
    }

    private static function extractFirstIdentifier(string $body): ?string
    {
        $body = ltrim($body);
        $len = \strlen($body);
        if ($len === 0) {
            return null;
        }

        $end = 0;
        while ($end < $len && (ctype_alnum($body[$end]) || $body[$end] === '_' || \ord($body[$end]) >= 128)) {
            $end++;
        }

        return $end > 0 ? substr($body, 0, $end) : null;
    }

    private static function extractImportedTypeAliasName(string $body): ?string
    {
        $imported = self::extractFirstIdentifier($body);
        if ($imported === null) {
            return null;
        }

        // Tokenize up to 6 horizontal-whitespace words:
        // `<Imported> from [function] <Source> [as <Alias>]`
        /** @var list<string> $parts */
        $parts = [];
        $len = \strlen($body);
        $i = 0;

        while ($i < $len) {
            while ($i < $len && ($body[$i] === ' ' || $body[$i] === "\t")) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }

            $start = $i;
            while ($i < $len && $body[$i] !== ' ' && $body[$i] !== "\t") {
                $i++;
            }

            $parts[] = substr($body, $start, $i - $start);
            if (\count($parts) >= 6) {
                break;
            }
        }

        if (! isset($parts[1]) || strtolower($parts[1]) !== 'from') {
            return $imported;
        }

        $asIdx = (isset($parts[2]) && strtolower($parts[2]) === 'function') ? 4 : 3;

        if (isset($parts[$asIdx], $parts[$asIdx + 1]) && strtolower($parts[$asIdx]) === 'as') {
            $alias = self::extractFirstIdentifier($parts[$asIdx + 1]);
            if ($alias !== null) {
                return $alias;
            }
        }

        return $imported;
    }
}
