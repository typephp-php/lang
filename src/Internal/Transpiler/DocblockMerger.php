<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;

/**
 * Emits or merges PHPDoc tags onto declarations with zero line-number drift (default mode)
 * or standard multi-line PHPDoc formatting (`expandMultiline: true` for IDE/LSP mode),
 * preserving existing descriptions, attributes, @typephp-ignore tags, and @phpstan-* overrides.
 *
 * @phpstan-type RelativeRelocation array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}
 *
 * @internal
 */
final class DocblockMerger
{
    /**
     * Adds a patch to emit or merge `$tags` onto a declaration starting at `$declStartOffset`,
     * preserving any `$existingDocblock` and tracking exact relocation offsets for IDE/LSP mapping.
     *
     * @param list<string|DocblockTag> $tags
     */
    public static function addDocblockPatch(
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDocblock,
        array $tags,
        bool $expandMultiline = false,
        string $lineIndent = '',
        string $nl = "\n",
    ): void {
        if ($tags === []) {
            return;
        }

        /** @var list<DocblockTag> $sanitized */
        $sanitized = [];
        foreach ($tags as $rawTag) {
            $tagObj = $rawTag instanceof DocblockTag ? $rawTag : new DocblockTag($rawTag);
            $clean = self::collapseTagNewlines($tagObj->text);
            if ($clean === '') {
                continue;
            }

            if ($clean === $tagObj->text) {
                $sanitized[] = $tagObj;
            } else {
                $collapsed = self::collapseTagWithOffsetMap($tagObj->text);
                $map = $collapsed['map'];
                $maxIdx = \count($map) - 1;
                $cleanLen = \strlen($collapsed['text']);
                $remapped = [];
                foreach ($tagObj->relocations as $rel) {
                    $startIdx = max(0, min($rel['tagRelStart'], $maxIdx));
                    $endIdx = max($startIdx, min($rel['tagRelEnd'], $maxIdx));
                    $remapped[] = [
                        'srcStart' => $rel['srcStart'],
                        'srcEnd' => $rel['srcEnd'],
                        'tagRelStart' => min($map[$startIdx], $cleanLen),
                        'tagRelEnd' => min($map[$endIdx], $cleanLen),
                    ];
                }
                $sanitized[] = new DocblockTag($collapsed['text'], $remapped);
            }
        }

        if ($sanitized === []) {
            return;
        }

        if ($existingDocblock === null) {
            /** @var list<RelativeRelocation> $patchRels */
            $patchRels = [];

            if ($expandMultiline && \count($sanitized) > 1) {
                $buf = '/**' . $nl;
                self::appendTagsMultiline($buf, $sanitized, $patchRels, $lineIndent . ' * ', $nl);
                $buf .= $lineIndent . ' */' . $nl . $lineIndent;
                $patches->add($declStartOffset, $declStartOffset, $buf, $patchRels);

                return;
            }

            $buf = '/** ';
            self::appendTagsInline($buf, $sanitized, $patchRels);
            $buf .= ' */ ';
            $patches->add($declStartOffset, $declStartOffset, $buf, $patchRels);

            return;
        }

        $docText = $existingDocblock->text;
        $docStart = $existingDocblock->pos;
        $docEnd = $docStart + \strlen($docText);

        $filteredTags = self::filterOverlappingTags($docText, $sanitized);
        if ($filteredTags === []) {
            return;
        }

        /** @var list<RelativeRelocation> $patchRels */
        $patchRels = [];

        if (! str_contains($docText, "\n")) {
            $inner = trim(substr($docText, 3, -2));

            if ($expandMultiline) {
                if ($inner === '' && \count($filteredTags) === 1) {
                    $buf = '/** ';
                    self::appendTagsInline($buf, $filteredTags, $patchRels);
                    $buf .= ' */';
                    $patches->add($docStart, $docEnd, $buf, $patchRels);

                    return;
                }

                $buf = '/**' . $nl;
                if ($inner !== '') {
                    $buf .= $lineIndent . ' * ' . $inner . $nl;
                }
                self::appendTagsMultiline($buf, $filteredTags, $patchRels, $lineIndent . ' * ', $nl);
                $buf .= $lineIndent . ' */';
                $patches->add($docStart, $docEnd, $buf, $patchRels);

                return;
            }

            if ($inner === '') {
                $buf = '/** ';
                self::appendTagsInline($buf, $filteredTags, $patchRels);
                $buf .= ' */';
                $patches->add($docStart, $docEnd, $buf, $patchRels);

                return;
            }

            if (str_starts_with($inner, '@')) {
                $buf = '/** ' . $inner . ' ';
                self::appendTagsInline($buf, $filteredTags, $patchRels);
                $buf .= ' */';
                $patches->add($docStart, $docEnd, $buf, $patchRels);

                return;
            }

            if (str_contains($inner, '@typephp-ignore') || str_contains($inner, '@typephp-disable')) {
                $ignoreTag = str_contains($inner, '@typephp-disable') ? '@typephp-disable' : '@typephp-ignore';
                $prose = trim(str_replace(['@typephp-disable', '@typephp-ignore'], '', $inner));
                $prefix = $prose !== '' ? '/* ' . $prose . ' */ ' : '';
                $buf = $prefix . '/** ' . $ignoreTag . ' ';
                self::appendTagsInline($buf, $filteredTags, $patchRels);
                $buf .= ' */';
                $patches->add($docStart, $docEnd, $buf, $patchRels);

                return;
            }

            $buf = '/* ' . $inner . ' */ /** ';
            self::appendTagsInline($buf, $filteredTags, $patchRels);
            $buf .= ' */';
            $patches->add($docStart, $docEnd, $buf, $patchRels);

            return;
        }

        $lastNlPos = strrpos($docText, "\n");
        $prefixBeforeClose = $lastNlPos !== false ? substr($docText, 0, $lastNlPos + 1) : '';
        $closingLine = $lastNlPos !== false ? substr($docText, $lastNlPos + 1) : $docText;

        $beforeCloseMarker = substr($closingLine, 0, -2);
        $trimmedClosePrefix = ltrim($beforeCloseMarker, " \t");
        $indent = substr($beforeCloseMarker, 0, \strlen($beforeCloseMarker) - \strlen($trimmedClosePrefix));

        if ($expandMultiline) {
            $docNl = str_contains($docText, "\r\n") ? "\r\n" : "\n";
            $buf = $prefixBeforeClose;
            $starPrefix = $indent . '* ';

            if ($trimmedClosePrefix === '' || $trimmedClosePrefix === '*' || rtrim($trimmedClosePrefix, " \t") === '*') {
                self::appendTagsMultiline($buf, $filteredTags, $patchRels, $starPrefix, $docNl);
                $buf .= $closingLine;
            } else {
                $buf .= rtrim($beforeCloseMarker, " \t") . $docNl;
                self::appendTagsMultiline($buf, $filteredTags, $patchRels, $starPrefix, $docNl);
                $buf .= $indent . '*/';
            }

            $patches->add($docStart, $docEnd, $buf, $patchRels);

            return;
        }

        if ($trimmedClosePrefix === '' || $trimmedClosePrefix === '*' || rtrim($trimmedClosePrefix, " \t") === '*') {
            $buf = $prefixBeforeClose . $indent . '* ';
            self::appendTagsInline($buf, $filteredTags, $patchRels);
            $buf .= ' */';
            $patches->add($docStart, $docEnd, $buf, $patchRels);

            return;
        }

        $afterStar = ltrim(substr($trimmedClosePrefix, str_starts_with($trimmedClosePrefix, '*') ? 1 : 0), " \t");
        if (str_starts_with($afterStar, '@')) {
            $buf = $prefixBeforeClose . rtrim($beforeCloseMarker, " \t") . ' ';
            self::appendTagsInline($buf, $filteredTags, $patchRels);
            $buf .= ' */';
            $patches->add($docStart, $docEnd, $buf, $patchRels);

            return;
        }

        $tagLineIdx = self::findLastDocTagLineIndex($docText);
        if ($tagLineIdx === null) {
            $buf = '/*' . substr($docText, 3) . ' /** ';
            self::appendTagsInline($buf, $filteredTags, $patchRels);
            $buf .= ' */';
            $patches->add($docStart, $docEnd, $buf, $patchRels);

            return;
        }

        $lines = explode("\n", $docText);
        $targetLine = $lines[$tagLineIdx];
        $hasCr = str_ends_with($targetLine, "\r");
        $cleanLine = $hasCr ? substr($targetLine, 0, -1) : $targetLine;

        $prefix = $tagLineIdx > 0 ? (implode("\n", \array_slice($lines, 0, $tagLineIdx)) . "\n") : '';
        $buf = $prefix . rtrim($cleanLine, " \t") . ' ';
        self::appendTagsInline($buf, $filteredTags, $patchRels);
        if ($hasCr) {
            $buf .= "\r";
        }
        $tailLines = \array_slice($lines, $tagLineIdx + 1);
        if ($tailLines !== []) {
            $buf .= "\n" . implode("\n", $tailLines);
        }

        $patches->add($docStart, $docEnd, $buf, $patchRels);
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

        return self::collapseTagWithOffsetMap($tag)['text'];
    }

    /**
     * Collapses newlines and surrounding indentation into single spaces while building
     * a byte-offset map from the input tag (`0..strlen($tag)`) to the collapsed output.
     *
     * @return array{text: string, map: list<int>}
     */
    private static function collapseTagWithOffsetMap(string $tag): array
    {
        $len = \strlen($tag);
        $out = '';
        /** @var array<int, int> $rawMap */
        $rawMap = [];
        $inQuote = null;
        $inWs = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $tag[$i];

            if ($inQuote !== null) {
                $rawMap[$i] = \strlen($out);
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    $rawMap[$i] = \strlen($out);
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
                $rawMap[$i] = \strlen($out);
                $out .= $ch;

                continue;
            }

            if ($ch === "\r" || $ch === "\n") {
                $rawMap[$i] = \strlen($out);
                if (! $inWs && $out !== '') {
                    $out .= ' ';
                }
                $inWs = true;

                while ($i + 1 < $len && ($tag[$i + 1] === ' ' || $tag[$i + 1] === "\t")) {
                    $i++;
                    $rawMap[$i] = \strlen($out);
                }

                continue;
            }

            if ($ch === ' ' || $ch === "\t") {
                $rawMap[$i] = \strlen($out);
                if (! $inWs && $out !== '') {
                    $out .= ' ';
                    $inWs = true;
                }

                continue;
            }

            $inWs = false;
            $rawMap[$i] = \strlen($out);
            $out .= $ch;
        }

        $rawMap[$len] = \strlen($out);
        $trimmed = rtrim($out);
        $trimmedLen = \strlen($trimmed);

        /** @var list<int> $map */
        $map = [];
        for ($i = 0; $i <= $len; $i++) {
            $map[] = min($rawMap[$i], $trimmedLen);
        }

        return ['text' => $trimmed, 'map' => $map];
    }

    /**
     * @param list<DocblockTag> $tags
     * @param list<RelativeRelocation> $patchRels
     */
    private static function appendTagsInline(string &$buffer, array $tags, array &$patchRels): void
    {
        foreach ($tags as $idx => $tag) {
            if ($idx > 0) {
                $buffer .= ' ';
            }
            $tagStart = \strlen($buffer);
            $buffer .= $tag->text;
            foreach ($tag->relocations as $rel) {
                $patchRels[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $tagStart + $rel['tagRelStart'],
                    'relGenEnd' => $tagStart + $rel['tagRelEnd'],
                ];
            }
        }
    }

    /**
     * @param list<DocblockTag> $tags
     * @param list<RelativeRelocation> $patchRels
     */
    private static function appendTagsMultiline(
        string &$buffer,
        array $tags,
        array &$patchRels,
        string $linePrefix,
        string $nl,
    ): void {
        foreach ($tags as $tag) {
            $buffer .= $linePrefix;
            $tagStart = \strlen($buffer);
            $buffer .= $tag->text;
            foreach ($tag->relocations as $rel) {
                $patchRels[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $tagStart + $rel['tagRelStart'],
                    'relGenEnd' => $tagStart + $rel['tagRelEnd'],
                ];
            }
            $buffer .= $nl;
        }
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
     * @param list<DocblockTag> $tags
     *
     * @return list<DocblockTag>
     */
    private static function filterOverlappingTags(string $docText, array $tags): array
    {
        if (! str_contains($docText, '@')) {
            return $tags;
        }

        $existingSlots = self::extractExistingDocSlots($docText);
        /** @var list<DocblockTag> $result */
        $result = [];

        foreach ($tags as $tag) {
            $slot = self::classifyTagSlot($tag->text);
            if ($slot !== null && isset($existingSlots[$slot])) {
                continue;
            }
            if (str_contains($docText, $tag->text)) {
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
            if (str_ends_with(rtrim($trimmed), '*/')) {
                $trimmed = rtrim(substr(rtrim($trimmed), 0, -2));
            }
            if (! str_starts_with($trimmed, '@')) {
                continue;
            }

            foreach (TphpSyntax::splitInlineDocTags($trimmed) as $candidate) {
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

        if ($normalized === '@type') {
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
            } elseif ($ch === ']') {
                if ($bracket > 0) {
                    $bracket--;
                }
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
