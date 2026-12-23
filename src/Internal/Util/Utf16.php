<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Util;

/**
 * UTF-8 byte offset <-> UTF-16 LSP code-unit conversion utilities.
 *
 * @internal
 */
final class Utf16
{
    /**
     * Counts UTF-16 code units in `$text` over byte slice `[$start, $end)`.
     */
    public static function length(string $text, int $start = 0, ?int $end = null): int
    {
        $limit = $end !== null ? min($end, \strlen($text)) : \strlen($text);
        $pos = max(0, $start);
        $units = 0;

        while ($pos < $limit) {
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

        return $units;
    }

    /**
     * Converts a 0-based UTF-16 column within `[$lineStart, $lineEnd)` into a byte offset.
     */
    public static function columnToByteOffset(string $text, int $lineStart, int $lineEnd, int $utf16Column): int
    {
        $pos = max(0, $lineStart);
        $limit = min($lineEnd, \strlen($text));
        $target = max(0, $utf16Column);
        $units = 0;

        while ($pos < $limit && $units < $target) {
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

            if ($units + $charUnits > $target) {
                break;
            }

            $pos = min($limit, $pos + $charBytes);
            $units += $charUnits;
        }

        return $pos;
    }

    /**
     * Converts a byte offset in `$text` to a 0-based LSP `(line, column)` position in UTF-16 units.
     *
     * @return array{line: int, column: int}
     */
    public static function offsetToPosition(string $text, int $byteOffset): array
    {
        $clamped = max(0, min($byteOffset, \strlen($text)));
        $prefix = substr($text, 0, $clamped);
        $line = substr_count($prefix, "\n");
        $lastNl = strrpos($prefix, "\n");
        $lineStart = $lastNl !== false ? $lastNl + 1 : 0;

        return [
            'line' => $line,
            'column' => self::length($text, $lineStart, $clamped),
        ];
    }

    /**
     * Converts a 0-based LSP `(line, utf16Column)` position into a byte offset in `$text`.
     */
    public static function positionToOffset(string $text, int $line, int $utf16Column): int
    {
        $len = \strlen($text);
        $curLine = 0;
        $lineStart = 0;

        while ($curLine < $line && $lineStart < $len) {
            $nl = strpos($text, "\n", $lineStart);
            if ($nl === false) {
                return $len;
            }
            $lineStart = $nl + 1;
            $curLine++;
        }

        $nextNl = strpos($text, "\n", $lineStart);
        $lineEnd = $nextNl !== false ? $nextNl : $len;
        if ($lineEnd > $lineStart && $text[$lineEnd - 1] === "\r") {
            $lineEnd--;
        }

        return self::columnToByteOffset($text, $lineStart, $lineEnd, $utf16Column);
    }
}
