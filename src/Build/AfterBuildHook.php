<?php

declare(strict_types=1);

namespace TypePHP\Lang\Build;

/**
 * Contract for class-based `hooks.after_build` handlers executed after `tphp build`.
 */
interface AfterBuildHook
{
    /**
     * @param list<string> $emittedFiles Compiled `.php` file paths emitted or verified by the build
     */
    public function afterBuild(array $emittedFiles, ?string $outDir): void;
}
