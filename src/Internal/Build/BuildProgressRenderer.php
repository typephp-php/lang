<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use TypePHP\Internal\Cli\CliFormatter;

/**
 * Renders transient ANSI progress bars and spinners to STDERR during `tphp build`
 * and erases the active line cleanly before final output.
 *
 * @phpstan-type BuildProgressEvent array{
 *     phase: 'compile'|'copy'|'autoload'|'audit'|'hooks'|'done',
 *     done?: int,
 *     total?: int,
 *     elapsed?: float
 * }
 *
 * @internal
 */
final class BuildProgressRenderer
{
    private const array SPINNER_FRAMES = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];

    private const int BAR_WIDTH = 22;

    private int $frameIndex = 0;

    private float $lastDrawAt = 0.0;

    private ?string $lastPhase = null;

    private readonly float $startedAt;

    private bool $rendered = false;

    /**
     * @param resource $stream
     */
    public function __construct(
        private $stream = \STDERR,
        private readonly float $initialDelaySec = 0.0,
    ) {
        $this->startedAt = microtime(true);
    }

    /**
     * @param BuildProgressEvent $event
     */
    public function handle(array $event): void
    {
        $phase = $event['phase'];

        if ($phase === 'done') {
            $this->clear();

            return;
        }

        $now = microtime(true);
        if ($this->initialDelaySec > 0.0 && ! $this->rendered && ($now - $this->startedAt) < $this->initialDelaySec) {
            return;
        }

        $done = $event['done'] ?? 0;
        $total = $event['total'] ?? 0;
        $isBoundary = ($phase === 'compile' || $phase === 'copy') && ($done <= 1 || $done >= $total);
        $phaseChanged = $this->lastPhase !== $phase;

        if (! $isBoundary && ! $phaseChanged && $this->rendered && ($now - $this->lastDrawAt) < 0.08) {
            return;
        }

        $this->lastPhase = $phase;
        $this->lastDrawAt = $now;
        $spinner = self::SPINNER_FRAMES[$this->frameIndex % \count(self::SPINNER_FRAMES)];
        $this->frameIndex++;

        $elapsed = $event['elapsed'] ?? ($now - $this->startedAt);
        $elapsedSuffix = $elapsed >= 0.1
            ? ('  ' . CliFormatter::color(number_format($elapsed, 1) . 's', 'dim'))
            : '';

        $line = match ($phase) {
            'compile' => self::formatBarLine($spinner, 'Building', '  ', $done, $total),
            'copy' => self::formatBarLine($spinner, 'Copying', '   ', $done, $total),
            'autoload' => '  ' . CliFormatter::color($spinner, 'cyan') . ' ' . CliFormatter::color('Autoload', 'bold')
                . '  Generating autoloader...',
            'audit' => '  ' . CliFormatter::color($spinner, 'cyan') . ' ' . CliFormatter::color('Auditing', 'bold')
                . '  Checking production readiness...',
            'hooks' => '  ' . CliFormatter::color($spinner, 'cyan') . ' ' . CliFormatter::color('Hooks', 'bold')
                . '     Running after_build hooks...',
        } . $elapsedSuffix;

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

    private static function formatBarLine(
        string $spinner,
        string $label,
        string $gap,
        int $done,
        int $total,
    ): string {
        $safeTotal = max(1, $total);
        $ratio = min(1.0, max(0.0, $done / $safeTotal));
        $filled = (int) round($ratio * self::BAR_WIDTH);
        $empty = self::BAR_WIDTH - $filled;
        $percent = str_pad((string) (int) round($ratio * 100), 3, ' ', \STR_PAD_LEFT);
        $bar = CliFormatter::color(str_repeat('█', $filled), 'cyan')
            . CliFormatter::color(str_repeat('░', $empty), 'dim');

        return '  ' . CliFormatter::color($spinner, 'cyan') . ' ' . CliFormatter::color($label, 'bold')
            . "{$gap}{$bar}  {$percent}%  " . CliFormatter::color("({$done}/{$total} files)", 'dim');
    }
}
