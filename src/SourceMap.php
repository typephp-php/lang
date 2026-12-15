<?php

declare(strict_types=1);

namespace TypePHP\Lang;

/**
 * Bidirectional byte-offset and 0-based LSP (line, column) mapper between `.tphp` source
 * and transpiled PHP output.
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
     */
    private function __construct(
        string $source,
        string $generated,
        private readonly array $segments,
    ) {
        $this->sourceLength = \strlen($source);
        $this->generatedLength = \strlen($generated);
        $this->sourceLineStarts = self::computeLineStarts($source);
        $this->generatedLineStarts = self::computeLineStarts($generated);
    }

    /**
     * @param list<array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}> $segments
     */
    public static function fromSegments(string $source, string $generated, array $segments): self
    {
        return new self($source, $generated, $segments);
    }

    /**
     * @return list<array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}>
     */
    public function segments(): array
    {
        return $this->segments;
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

        $delta = 0;

        foreach ($this->segments as $seg) {
            if ($sourceOffset < $seg['srcStart']) {
                return $sourceOffset + $delta;
            }

            if ($seg['srcStart'] === $seg['srcEnd']) {
                // Pure insertion at `srcStart`: original bytes at `srcStart` shift after the insertion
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
    public function toSourceOffset(int $generatedOffset): int
    {
        if ($generatedOffset <= 0) {
            return 0;
        }
        if ($generatedOffset >= $this->generatedLength) {
            return $this->sourceLength;
        }

        $delta = 0;

        foreach ($this->segments as $seg) {
            if ($generatedOffset < $seg['genStart']) {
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
    public function toGeneratedPosition(int $line, int $column): array
    {
        $srcOffset = self::positionToOffset($this->sourceLineStarts, $this->sourceLength, $line, $column);
        $genOffset = $this->toGeneratedOffset($srcOffset);

        return self::offsetToPosition($this->generatedLineStarts, $genOffset);
    }

    /**
     * Maps a 0-based LSP `(line, column)` position in transpiled PHP back to `.tphp` source.
     *
     * @return array{line: int, column: int}
     */
    public function toSourcePosition(int $line, int $column): array
    {
        $genOffset = self::positionToOffset($this->generatedLineStarts, $this->generatedLength, $line, $column);
        $srcOffset = $this->toSourceOffset($genOffset);

        return self::offsetToPosition($this->sourceLineStarts, $srcOffset);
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
    private static function positionToOffset(array $lineStarts, int $totalLength, int $line, int $column): int
    {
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

        return min($lineStart + $clampedCol, $nextLineStart);
    }

    /**
     * @param list<int> $lineStarts
     *
     * @return array{line: int, column: int}
     */
    private static function offsetToPosition(array $lineStarts, int $offset): array
    {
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

        return [
            'line' => $low,
            'column' => max(0, $offset - $lineStarts[$low]),
        ];
    }
}
