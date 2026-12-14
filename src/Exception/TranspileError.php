<?php

declare(strict_types=1);

namespace TypePHP\Lang\Exception;

use ParseError;

/**
 * Thrown when a .tphp source file contains structurally invalid .tphp type or generic syntax.
 * Extends PHP's native \ParseError so syntax errors are never accidentally swallowed by catch (\Exception).
 */
final class TranspileError extends ParseError
{
    public function __construct(
        string $message,
        public readonly string $sourceFile = '',
        public readonly int $sourceLine = 0,
    ) {
        parent::__construct($message);

        if ($sourceFile !== '') {
            $this->file = $sourceFile;
        }
        if ($sourceLine > 0) {
            $this->line = $sourceLine;
        }
    }
}
