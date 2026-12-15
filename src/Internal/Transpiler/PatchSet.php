<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use LogicException;

/**
 * Collects non-overlapping byte-offset patches and applies them in a single linear pass.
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

    public function add(int $startOffset, int $endOffset, string $replacement): void
    {
        if ($endOffset < $startOffset) {
            throw new LogicException("Invalid patch range [{$startOffset}, {$endOffset})");
        }

        if ($startOffset === $endOffset && $replacement === '') {
            return;
        }

        $this->patches[] = new Patch($startOffset, $endOffset, $replacement, $this->sequence++);
    }

    public function prepend(int $startOffset, int $endOffset, string $replacement): void
    {
        if ($endOffset < $startOffset) {
            throw new LogicException("Invalid patch range [{$startOffset}, {$endOffset})");
        }

        if ($startOffset === $endOffset && $replacement === '') {
            return;
        }

        $this->patches[] = new Patch($startOffset, $endOffset, $replacement, $this->prependSequence--);
    }

    /**
     * @return list<Patch>
     */
    public function all(): array
    {
        return $this->patches;
    }

    public function apply(string $source): string
    {
        if ($this->patches === []) {
            return $source;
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

        foreach ($sorted as $patch) {
            if ($patch->startOffset < $cursor) {
                throw new LogicException(
                    "Overlapping transpiler patches at offset {$patch->startOffset} (cursor at {$cursor})"
                );
            }

            if ($patch->startOffset > $cursor) {
                $out .= substr($source, $cursor, $patch->startOffset - $cursor);
            }

            $out .= $patch->replacement;
            $cursor = $patch->endOffset;
        }

        $sourceLen = \strlen($source);
        if ($cursor < $sourceLen) {
            $out .= substr($source, $cursor);
        }

        return $out;
    }
}
