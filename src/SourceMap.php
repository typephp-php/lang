<?php

declare(strict_types=1);

namespace TypePHP\Lang;

/**
 * Bidirectional byte-offset and 0-based LSP (line, column) mapper between `.tphp` source
 * and transpiled PHP output, supporting both UTF-8 byte columns and UTF-16 LSP code units.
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
     * @param list<array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}> $segments
     * @param list<array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}> $relocations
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
    }

    /**
     * @param list<array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}> $segments
     * @param list<array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}> $relocations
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
     * @return list<array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}>
     */
    public function segments(): array
    {
        return $this->segments;
    }

    /**
     * @return list<array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}>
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

        foreach ($this->relocations as $rel) {
            if ($sourceOffset >= $rel['srcStart'] && $sourceOffset < $rel['srcEnd']) {
                $relative = $sourceOffset - $rel['srcStart'];
                $maxGen = max($rel['genStart'], $rel['genEnd'] - 1);

                return min($rel['genStart'] + $relative, $maxGen);
            }
        }

        if ($this->relocations !== [] && $this->isInsideMutatedSegment($sourceOffset)) {
            foreach ($this->relocations as $rel) {
                if ($sourceOffset === $rel['srcEnd']) {
                    return $rel['genEnd'];
                }
            }
        }

        $delta = 0;

        foreach ($this->segments as $seg) {
            if ($sourceOffset < $seg['srcStart']) {
                return $sourceOffset + $delta;
            }

            if ($seg['srcStart'] === $seg['srcEnd']) {
                $delta += $seg['genEnd'] - $seg['genStart'];

                continue;
            }

            if ($sourceOffset < $seg['srcEnd']) {
                if ($seg['genStart'] === $seg['genEnd']) {
                    return $seg['genStart'];
                }

                $relative = $sourceOffset - $seg['srcStart'];
                $maxGenerated = $seg['genEnd'] - 1;

                return min($seg['genStart'] + $relative, $maxGenerated);
            }

            $delta += ($seg['genEnd'] - $seg['genStart']) - ($seg['srcEnd'] - $seg['srcStart']);
        }

        return $sourceOffset + $delta;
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

        if ($isRangeEnd) {
            foreach ($this->relocations as $rel) {
                if ($generatedOffset === $rel['genEnd']) {
                    return $rel['srcEnd'];
                }
            }
        }

        foreach ($this->relocations as $rel) {
            if ($generatedOffset >= $rel['genStart'] && $generatedOffset < $rel['genEnd']) {
                $relative = $generatedOffset - $rel['genStart'];
                $maxSrc = max($rel['srcStart'], $rel['srcEnd'] - 1);

                return min($rel['srcStart'] + $relative, $maxSrc);
            }
        }

        foreach ($this->relocations as $rel) {
            if ($generatedOffset === $rel['genEnd']) {
                return $rel['srcEnd'];
            }
        }

        $delta = 0;

        foreach ($this->segments as $seg) {
            if ($generatedOffset < $seg['genStart'] || ($isRangeEnd && $generatedOffset === $seg['genStart'])) {
                return $generatedOffset - $delta;
            }

            if ($generatedOffset < $seg['genEnd']) {
                if ($seg['srcStart'] === $seg['srcEnd']) {
                    return $seg['srcStart'];
                }

                $relative = $generatedOffset - $seg['genStart'];
                $maxSource = $seg['srcEnd'] - 1;

                return min($seg['srcStart'] + $relative, $maxSource);
            }

            $delta += ($seg['genEnd'] - $seg['genStart']) - ($seg['srcEnd'] - $seg['srcStart']);
        }

        return $generatedOffset - $delta;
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
        foreach ($this->relocations as $rel) {
            if ($genStart >= $rel['genStart'] && $genEnd <= $rel['genEnd']) {
                return false;
            }
        }

        foreach ($this->segments as $seg) {
            if ($seg['srcStart'] === $seg['srcEnd'] && $genStart >= $seg['genStart'] && $genEnd <= $seg['genEnd']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the relocation span enclosing `[$genStart, $genEnd)` if present.
     *
     * @return array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}|null
     */
    public function findRelocationContaining(int $genStart, int $genEnd): ?array
    {
        foreach ($this->relocations as $rel) {
            if ($genStart >= $rel['genStart'] && $genEnd <= $rel['genEnd']) {
                return $rel;
            }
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

    private function isInsideMutatedSegment(int $sourceOffset): bool
    {
        foreach ($this->segments as $seg) {
            if ($sourceOffset < $seg['srcStart']) {
                return false;
            }
            if ($seg['srcStart'] < $seg['srcEnd'] && $sourceOffset >= $seg['srcStart'] && $sourceOffset < $seg['srcEnd']) {
                return true;
            }
        }

        return false;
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

        $pos = $lineStart;
        $units = 0;

        while ($pos < $lineEnd && $units < $clampedCol) {
            $byte = \ord($text[$pos]);
            if ($byte < 0x80) {
                $charBytes = 1;
                $charUnits = 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $charBytes = 2;
                $charUnits = 1;
            } elseif (($byte & 0xF0) === 0xE0) {
                $charBytes = 3;
                $charUnits = 1;
            } elseif (($byte & 0xF8) === 0xF0) {
                $charBytes = 4;
                $charUnits = 2;
            } else {
                $charBytes = 1;
                $charUnits = 1;
            }

            if ($units + $charUnits > $clampedCol) {
                break;
            }

            $pos = min($lineEnd, $pos + $charBytes);
            $units += $charUnits;
        }

        return $pos;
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

        if (! $utf16) {
            return [
                'line' => $low,
                'column' => max(0, $offset - $lineStart),
            ];
        }

        $pos = $lineStart;
        $units = 0;

        while ($pos < $offset) {
            $byte = \ord($text[$pos]);
            if ($byte < 0x80) {
                $pos += 1;
                $units += 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $pos += 2;
                $units += 1;
            } elseif (($byte & 0xF0) === 0xE0) {
                $pos += 3;
                $units += 1;
            } elseif (($byte & 0xF8) === 0xF0) {
                $pos += 4;
                $units += 2;
            } else {
                $pos += 1;
                $units += 1;
            }
        }

        return [
            'line' => $low,
            'column' => $units,
        ];
    }
}
