<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use LogicException;

/**
 * Collects non-overlapping byte-offset patches and applies them in a single linear pass.
 *
 * @phpstan-type RelativeRelocation array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}
 * @phpstan-type SpanMapping array{srcStart: int, srcEnd: int, genStart: int, genEnd: int}
 *
 * @internal
 */
final class PatchSet
{
    /**
     * @var list<Patch>
     */
    private array $patches = [];

    private int $sequence = 0;

    private int $prependSequence = -1;

    /**
     * @param list<RelativeRelocation> $relocations
     */
    public function add(int $startOffset, int $endOffset, string $replacement, array $relocations = []): void
    {
        if ($endOffset < $startOffset) {
            throw new LogicException("Invalid patch range [{$startOffset}, {$endOffset})");
        }

        if ($startOffset === $endOffset && $replacement === '') {
            return;
        }

        $this->patches[] = new Patch($startOffset, $endOffset, $replacement, $this->sequence++, $relocations);
    }

    /**
     * @param list<RelativeRelocation> $relocations
     */
    public function prepend(int $startOffset, int $endOffset, string $replacement, array $relocations = []): void
    {
        if ($endOffset < $startOffset) {
            throw new LogicException("Invalid patch range [{$startOffset}, {$endOffset})");
        }

        if ($startOffset === $endOffset && $replacement === '') {
            return;
        }

        $this->patches[] = new Patch($startOffset, $endOffset, $replacement, $this->prependSequence--, $relocations);
    }

    /**
     * @return list<Patch>
     */
    public function all(): array
    {
        return $this->patches;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    public function checkpoint(): array
    {
        return [\count($this->patches), $this->sequence, $this->prependSequence];
    }

    /**
     * @param array{0: int, 1: int, 2: int} $checkpoint
     */
    public function rollback(array $checkpoint): void
    {
        [$count, $this->sequence, $this->prependSequence] = $checkpoint;
        $this->patches = \array_slice($this->patches, 0, $count);
    }

    public function apply(string $source): string
    {
        return $this->applyWithSegments($source)['code'];
    }

    /**
     * Applies all patches in a single linear pass and returns the generated output,
     * sorted in-place mapping segments, and relocated source-to-docblock spans.
     *
     * @return array{
     *     code: string,
     *     segments: list<SpanMapping>,
     *     relocations: list<SpanMapping>
     * }
     */
    public function applyWithSegments(string $source): array
    {
        if ($this->patches === []) {
            return [
                'code' => $source,
                'segments' => [],
                'relocations' => [],
            ];
        }

        $sorted = $this->patches;
        usort($sorted, static function (Patch $a, Patch $b): int {
            if ($a->startOffset !== $b->startOffset) {
                return $a->startOffset <=> $b->startOffset;
            }
            if ($a->endOffset !== $b->endOffset) {
                return $a->endOffset <=> $b->endOffset;
            }

            return $a->priority <=> $b->priority;
        });

        $out = '';
        $cursor = 0;
        /** @var list<SpanMapping> $segments */
        $segments = [];
        /** @var list<SpanMapping> $relocations */
        $relocations = [];

        foreach ($sorted as $patch) {
            if ($patch->startOffset < $cursor) {
                throw new LogicException(
                    "Overlapping transpiler patches at offset {$patch->startOffset} (cursor at {$cursor})"
                );
            }

            if ($patch->startOffset > $cursor) {
                $out .= substr($source, $cursor, $patch->startOffset - $cursor);
            }

            $genStart = \strlen($out);
            $out .= $patch->replacement;
            $genEnd = \strlen($out);

            $segments[] = [
                'srcStart' => $patch->startOffset,
                'srcEnd' => $patch->endOffset,
                'genStart' => $genStart,
                'genEnd' => $genEnd,
            ];

            foreach ($patch->relocations as $rel) {
                $relocations[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'genStart' => $genStart + $rel['relGenStart'],
                    'genEnd' => $genStart + $rel['relGenEnd'],
                ];
            }

            $cursor = $patch->endOffset;
        }

        $sourceLen = \strlen($source);
        if ($cursor < $sourceLen) {
            $out .= substr($source, $cursor);
        }

        return [
            'code' => $out,
            'segments' => $segments,
            'relocations' => $relocations,
        ];
    }
}
