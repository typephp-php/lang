<?php

declare(strict_types=1);

return [
    'paths' => ['src/**'],
    'exclude' => ['vendor/**'],
    'out_dir' => 'build', // null = side-by-side .php, or 'build' for isolated output
    'hooks' => [
        // Runs once after `tphp build` finishes writing compiled .php files.
        // Accepts: class-string<AfterBuildHook>, AfterBuildHook instances, or callables (list<string> $emittedFiles, ?string $outDir): void.
        'after_build' => [
            // App\Build\OptimizeAutoloadHook::class,
            // static function (array $files, ?string $outDir): void { ... },
        ],
    ],
];
