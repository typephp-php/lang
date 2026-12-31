<?php

declare(strict_types=1);

namespace TypePHP\Lang;

use TypePHP\Lang\Internal\Util\Utf16;

/**
 * Bidirectional byte-offset and 0-based LSP (line, column) mapper between `.tphp` source
 * and transpiled PHP output, supporting both UTF-8 byte columns and UTF-16 LSP code units.
 *
 * @phpstan-type SpanMapping array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}
 */
final class SourceMap
{
    /**
     * @var list<int>
     */
    private readonly array $sourceLineStarts;

    /**
     * @var list<int>
     */
    private readonly array $generatedLineStarts;

    private readonly int $sourceLength;

    private readonly int $generatedLength;

    /**
     * Relocations sorted by `genStart` ascending for O(log M) reverse lookups.
     *
     * @var list<SpanMapping>
     */
    private readonly array $relocationsByGen;

    /**
     * Prefix-max of `genEnd` over `$relocationsByGen` for exact early pruning of nested spans.
     *
     * @var list<int>
     */
    private readonly array $relocationsByGenMaxEnd;

    /**
     * Lazily built relocations sorted stably by `srcStart` ascending for O(log M) forward lookups.
     *
     * @var list<SpanMapping>|null
     */
    private ?array $relocationsBySrc = null;

    /**
     * Lazily built prefix-max of `srcEnd` over `$relocationsBySrc`.
     *
     * @var list<int>|null
     */
    private ?array $relocationsBySrcMaxEnd = null;

    /**
     * @param list<SpanMapping> $segments
     * @param list<SpanMapping> $relocations
     */
    private function __construct(
        private readonly string $source,
        private readonly string $generated,
        private readonly array $segments,
        private readonly array $relocations = [],
    ) {
        $this->sourceLength = \strlen($source);
        $this->generatedLength = \strlen($generated);
        $this->sourceLineStarts = self::computeLineStarts($source);
        $this->generatedLineStarts = self::computeLineStarts($generated);
        $this->relocationsByGen = self::ensureSortedByKey($relocations, 'genStart');
        $this->relocationsByGenMaxEnd = self::computePrefixMaxEnd($this->relocationsByGen, 'genEnd');
    }

    /**
     * @param list<SpanMapping> $segments
     * @param list<SpanMapping> $relocations
     */
    public static function fromSegments(
        string $source,
        string $generated,
        array $segments,
        array $relocations = [],
    ): self {
        return new self($source, $generated, $segments, $relocations);
    }

    /**
     * @return list<SpanMapping>
     */
    public function segments(): array
    {
        return $this->segments;
    }

    /**
     * @return list<SpanMapping>
     */
    public function relocations(): array
    {
        return $this->relocations;
    }

    /**
     * Maps a byte offset in `.tphp` source to the corresponding byte offset in transpiled PHP.
     */
    public function toGeneratedOffset(int $sourceOffset): int
    {
        if ($sourceOffset <= 0) {
            return 0;
        }
        if ($sourceOffset >= $this->sourceLength) {
            return $this->generatedLength;
        }

        if ($this->relocations !== []) {
            $relocated = $this->findRelocatedGeneratedOffset($sourceOffset);
            if ($relocated !== null) {
                return $relocated;
            }
        }

        $idx = $this->findLastSegmentBySrcStart($sourceOffset);
        if ($idx < 0) {
            return $sourceOffset;
        }

        $seg = $this->segments[$idx];
        if ($seg['srcStart'] < $seg['srcEnd'] && $sourceOffset < $seg['srcEnd']) {
            if ($seg['genStart'] === $seg['genEnd']) {
                return $seg['genStart'];
            }

            $relative = $sourceOffset - $seg['srcStart'];
            $maxGenerated = $seg['genEnd'] - 1;

            return min($seg['genStart'] + $relative, $maxGenerated);
        }

        return $sourceOffset + ($seg['genEnd'] - $seg['srcEnd']);
    }

    /**
     * Maps a byte offset in transpiled PHP back to the corresponding byte offset in `.tphp` source.
     */
    public function toSourceOffset(int $generatedOffset, bool $isRangeEnd = false): int
    {
        if ($generatedOffset <= 0) {
            return 0;
        }
        if ($generatedOffset > $this->generatedLength) {
            return $this->sourceLength;
        }

        if ($this->relocationsByGen !== []) {
            $relocated = $this->findRelocatedSourceOffset($generatedOffset, $isRangeEnd);
            if ($relocated !== null) {
                return $relocated;
            }
        }

        $idx = $this->findLastSegmentByGenStart($generatedOffset, strictLess: $isRangeEnd);
        if ($idx < 0) {
            return $generatedOffset;
        }

        $seg = $this->segments[$idx];
        if ($generatedOffset < $seg['genEnd']) {
            if ($seg['srcStart'] === $seg['srcEnd']) {
                return $seg['srcStart'];
            }

            $relative = $generatedOffset - $seg['genStart'];
            $maxSource = $seg['srcEnd'] - 1;

            return min($seg['srcStart'] + $relative, $maxSource);
        }

        return $generatedOffset - ($seg['genEnd'] - $seg['srcEnd']);
    }

    /**
     * Maps a 0-based LSP `(line, column)` position in `.tphp` source to transpiled PHP.
     *
     * @return array{line: int, column: int}
     */
    public function toGeneratedPosition(int $line, int $column, bool $utf16 = false): array
    {
        $srcOffset = self::positionToOffset($this->source, $this->sourceLineStarts, $this->sourceLength, $line, $column, $utf16);
        $genOffset = $this->toGeneratedOffset($srcOffset);

        return self::offsetToPosition($this->generated, $this->generatedLineStarts, $genOffset, $utf16);
    }

    /**
     * Maps a 0-based LSP `(line, column)` position in transpiled PHP back to `.tphp` source.
     *
     * @return array{line: int, column: int}
     */
    public function toSourcePosition(int $line, int $column, bool $utf16 = false, bool $isRangeEnd = false): array
    {
        $genOffset = self::positionToOffset($this->generated, $this->generatedLineStarts, $this->generatedLength, $line, $column, $utf16);
        $srcOffset = $this->toSourceOffset($genOffset, $isRangeEnd);

        return self::offsetToPosition($this->source, $this->sourceLineStarts, $srcOffset, $utf16);
    }

    /**
     * Converts a 0-based `(line, column)` position in `.tphp` source to a byte offset.
     */
    public function sourcePositionToOffset(int $line, int $column, bool $utf16 = false): int
    {
        return self::positionToOffset($this->source, $this->sourceLineStarts, $this->sourceLength, $line, $column, $utf16);
    }

    /**
     * Converts a 0-based `(line, column)` position in transpiled PHP to a byte offset.
     */
    public function generatedPositionToOffset(int $line, int $column, bool $utf16 = false): int
    {
        return self::positionToOffset($this->generated, $this->generatedLineStarts, $this->generatedLength, $line, $column, $utf16);
    }

    /**
     * Returns true when `[$genStart, $genEnd)` sits strictly inside a transpiler-inserted
     * synthetic PHP segment (`srcStart === srcEnd`, such as auto-generated `use ($x)` or `@var`)
     * and is not backed by a source relocation span.
     */
    public function isSyntheticInsertion(int $genStart, int $genEnd): bool
    {
        if ($this->findRelocationContaining($genStart, $genEnd) !== null) {
            return false;
        }

        $idx = $this->findLastSegmentByGenStart($genStart, strictLess: false);
        while ($idx >= 0) {
            $seg = $this->segments[$idx];
            if ($seg['genEnd'] < $genEnd) {
                break;
            }
            if ($seg['srcStart'] === $seg['srcEnd'] && $genStart >= $seg['genStart'] && $genEnd <= $seg['genEnd']) {
                return true;
            }
            $idx--;
        }

        return false;
    }

    /**
     * Returns the relocation span enclosing `[$genStart, $genEnd)` if present.
     *
     * @return SpanMapping|null
     */
    public function findRelocationContaining(int $genStart, int $genEnd): ?array
    {
        $rels = $this->relocationsByGen;
        $maxEnds = $this->relocationsByGenMaxEnd;
        $idx = self::findLastSpanByKey($rels, 'genStart', $genStart, strictLess: false);

        while ($idx >= 0) {
            if ($maxEnds[$idx] < $genEnd) {
                break;
            }
            $rel = $rels[$idx];
            if ($genStart >= $rel['genStart'] && $genEnd <= $rel['genEnd']) {
                return $rel;
            }
            $idx--;
        }

        return null;
    }

    /**
     * Converts a `.tphp` source byte offset into a 0-based `(line, column)` position.
     *
     * @return array{line: int, column: int}
     */
    public function offsetToSourcePosition(int $sourceOffset, bool $utf16 = false): array
    {
        $clamped = max(0, min($sourceOffset, $this->sourceLength));

        return self::offsetToPosition($this->source, $this->sourceLineStarts, $clamped, $utf16);
    }

    private function findRelocatedGeneratedOffset(int $sourceOffset): ?int
    {
        if ($this->relocationsBySrc === null) {
            $this->relocationsBySrc = self::ensureSortedByKey($this->relocations, 'srcStart');
            $this->relocationsBySrcMaxEnd = self::computePrefixMaxEnd($this->relocationsBySrc, 'srcEnd');
        }
        $rels = $this->relocationsBySrc;
        /** @var list<int> $maxEnds */
        $maxEnds = $this->relocationsBySrcMaxEnd;
        $idx = self::findLastSpanByKey($rels, 'srcStart', $sourceOffset, strictLess: false);

        if ($idx < 0) {
            return null;
        }

        $match = null;
        for ($i = $idx; $i >= 0; $i--) {
            if ($maxEnds[$i] <= $sourceOffset) {
                break;
            }
            $rel = $rels[$i];
            if ($sourceOffset >= $rel['srcStart'] && $sourceOffset < $rel['srcEnd']) {
                $match = $rel;

                break;
            }
        }

        if ($match !== null) {
            $relative = $sourceOffset - $match['srcStart'];
            $maxGen = max($match['genStart'], $match['genEnd'] - 1);

            return min($match['genStart'] + $relative, $maxGen);
        }

        if ($this->isInsideMutatedSegment($sourceOffset)) {
            for ($i = $idx; $i >= 0; $i--) {
                if ($maxEnds[$i] < $sourceOffset) {
                    break;
                }
                $rel = $rels[$i];
                if ($sourceOffset === $rel['srcEnd']) {
                    return $rel['genEnd'];
                }
            }
        }

        return null;
    }

    private function findRelocatedSourceOffset(int $generatedOffset, bool $isRangeEnd): ?int
    {
        $rels = $this->relocationsByGen;
        $maxEnds = $this->relocationsByGenMaxEnd;

        if ($isRangeEnd) {
            $prevIdx = self::findLastSpanByKey($rels, 'genStart', $generatedOffset, strictLess: true);
            for ($i = $prevIdx; $i >= 0; $i--) {
                if ($maxEnds[$i] < $generatedOffset) {
                    break;
                }
                if ($rels[$i]['genEnd'] === $generatedOffset) {
                    return $rels[$i]['srcEnd'];
                }
            }
        }

        $idx = self::findLastSpanByKey($rels, 'genStart', $generatedOffset, strictLess: false);
        if ($idx < 0) {
            return null;
        }

        $endMatch = null;
        for ($i = $idx; $i >= 0; $i--) {
            if ($maxEnds[$i] < $generatedOffset) {
                break;
            }
            $rel = $rels[$i];
            if ($generatedOffset < $rel['genEnd']) {
                if ($isRangeEnd && $generatedOffset === $rel['genStart']) {
                    continue;
                }

                $relative = $generatedOffset - $rel['genStart'];
                $maxSrc = max($rel['srcStart'], $rel['srcEnd'] - 1);

                return min($rel['srcStart'] + $relative, $maxSrc);
            }
            if ($endMatch === null && $generatedOffset === $rel['genEnd']) {
                $endMatch = $rel['srcEnd'];
            }
        }

        return $endMatch;
    }

    private function isInsideMutatedSegment(int $sourceOffset): bool
    {
        $idx = $this->findLastSegmentBySrcStart($sourceOffset);
        if ($idx < 0) {
            return false;
        }

        $seg = $this->segments[$idx];

        return $seg['srcStart'] < $seg['srcEnd'] && $sourceOffset < $seg['srcEnd'];
    }

    private function findLastSegmentBySrcStart(int $sourceOffset): int
    {
        return self::findLastSpanByKey($this->segments, 'srcStart', $sourceOffset, strictLess: false);
    }

    private function findLastSegmentByGenStart(int $generatedOffset, bool $strictLess): int
    {
        return self::findLastSpanByKey($this->segments, 'genStart', $generatedOffset, $strictLess);
    }

    /**
     * @param list<SpanMapping> $spans
     * @param 'srcStart'|'genStart' $key
     */
    private static function findLastSpanByKey(array $spans, string $key, int $target, bool $strictLess): int
    {
        $count = \count($spans);
        if ($count === 0) {
            return -1;
        }

        $first = $spans[0][$key];
        if ($strictLess ? ($target <= $first) : ($target < $first)) {
            return -1;
        }

        $low = 0;
        $high = $count - 1;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            $val = $spans[$mid][$key];
            if ($strictLess ? ($val < $target) : ($val <= $target)) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return $low;
    }

    /**
     * @param list<SpanMapping> $spans
     * @param 'srcStart'|'genStart' $key
     *
     * @return list<SpanMapping>
     */
    private static function ensureSortedByKey(array $spans, string $key): array
    {
        $count = \count($spans);
        if ($count <= 1) {
            return $spans;
        }

        $sorted = true;
        for ($i = 1; $i < $count; $i++) {
            if ($spans[$i][$key] < $spans[$i - 1][$key]) {
                $sorted = false;

                break;
            }
        }

        if ($sorted) {
            return $spans;
        }

        $copy = $spans;
        usort($copy, static fn (array $a, array $b): int => $a[$key] <=> $b[$key]);

        return $copy;
    }

    /**
     * @param list<SpanMapping> $spans
     * @param 'srcEnd'|'genEnd' $key
     *
     * @return list<int>
     */
    private static function computePrefixMaxEnd(array $spans, string $key): array
    {
        /** @var list<int> $maxEnds */
        $maxEnds = [];
        $running = 0;

        foreach ($spans as $span) {
            if ($span[$key] > $running) {
                $running = $span[$key];
            }
            $maxEnds[] = $running;
        }

        return $maxEnds;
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
     */
    private static function positionToOffset(
        string $text,
        array $lineStarts,
        int $totalLength,
        int $line,
        int $column,
        bool $utf16,
    ): int {
        $lineCount = \count($lineStarts);
        if ($line < 0) {
            return 0;
        }
        if ($line >= $lineCount) {
            return $totalLength;
        }

        $lineStart = $lineStarts[$line];
        $nextLineStart = $line + 1 < $lineCount ? $lineStarts[$line + 1] : $totalLength;
        $clampedCol = max(0, $column);

        if (! $utf16) {
            return min($lineStart + $clampedCol, $nextLineStart);
        }

        $lineEnd = $nextLineStart;
        if ($lineEnd > $lineStart && $text[$lineEnd - 1] === "\n") {
            $lineEnd--;
        }
        if ($lineEnd > $lineStart && $text[$lineEnd - 1] === "\r") {
            $lineEnd--;
        }

        return Utf16::columnToByteOffset($text, $lineStart, $lineEnd, $clampedCol);
    }

    /**
     * @param list<int> $lineStarts
     *
     * @return array{line: int, column: int}
     */
    private static function offsetToPosition(
        string $text,
        array $lineStarts,
        int $offset,
        bool $utf16,
    ): array {
        $low = 0;
        $high = \count($lineStarts) - 1;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($lineStarts[$mid] <= $offset) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        $lineStart = $lineStarts[$low];

        return [
            'line' => $low,
            'column' => $utf16
                ? Utf16::length($text, $lineStart, $offset)
                : max(0, $offset - $lineStart),
        ];
    }
}
