<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

use TypePHP\Internal\Cli\CliFormatter;

/**
 * Renders transient ANSI progress bars and spinners to STDERR during `tphp check`
 * and erases the active line cleanly before final output.
 *
 * @phpstan-type ProgressEvent array{
 *     phase: 'sync'|'analyze'|'remap'|'done',
 *     done?: int,
 *     total?: int,
 *     tool?: string,
 *     elapsed?: float
 * }
 *
 * @internal
 */
final class CheckProgressRenderer
{
    private const array SPINNER_FRAMES = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];

    private const int BAR_WIDTH = 22;

    private int $frameIndex = 0;

    private float $lastDrawAt = 0.0;

    private bool $rendered = false;

    /**
     * @param resource $stream
     */
    public function __construct(
        private $stream = \STDERR,
    ) {
    }

    /**
     * @param ProgressEvent $event
     */
    public function handle(array $event): void
    {
        $phase = $event['phase'];

        if ($phase === 'done') {
            $this->clear();

            return;
        }

        $now = microtime(true);
        $done = $event['done'] ?? 0;
        $total = $event['total'] ?? 0;
        $isBoundary = $phase === 'sync' && ($done <= 1 || $done >= $total);

        if (! $isBoundary && $this->rendered && ($now - $this->lastDrawAt) < 0.08) {
            return;
        }

        $this->lastDrawAt = $now;
        $c = [CliFormatter::class, 'color'];
        $spinner = self::SPINNER_FRAMES[$this->frameIndex % \count(self::SPINNER_FRAMES)];
        $this->frameIndex++;

        if ($phase === 'sync') {
            $safeTotal = max(1, $total);
            $ratio = min(1.0, max(0.0, $done / $safeTotal));
            $filled = (int) round($ratio * self::BAR_WIDTH);
            $empty = self::BAR_WIDTH - $filled;
            $percent = str_pad((string) (int) round($ratio * 100), 3, ' ', \STR_PAD_LEFT);
            $bar = $c(str_repeat('█', $filled), 'cyan') . $c(str_repeat('░', $empty), 'dim');
            $line = '  ' . $c($spinner, 'cyan') . ' ' . $c('Syncing', 'bold')
                . "   {$bar}  {$percent}%  " . $c("({$done}/{$total} files)", 'dim');
        } elseif ($phase === 'analyze') {
            $tool = $event['tool'] ?? 'analyzer';
            $elapsed = $event['elapsed'] ?? 0.0;
            $timeLabel = number_format($elapsed, 1) . 's';
            $line = '  ' . $c($spinner, 'cyan') . ' ' . $c('Checking', 'bold')
                . "  {$tool}...  " . $c($timeLabel, 'dim');
        } else {
            $line = '  ' . $c($spinner, 'cyan') . ' ' . $c('Mapping', 'bold')
                . '   ' . $c("{$done}/{$total} diagnostics", 'dim');
        }

        @fwrite($this->stream, "\r\033[2K" . $line);
        @fflush($this->stream);
        $this->rendered = true;
    }

    public function clear(): void
    {
        if (! $this->rendered) {
            return;
        }

        @fwrite($this->stream, "\r\033[2K");
        @fflush($this->stream);
        $this->rendered = false;
    }
}
