<?php

declare(strict_types=1);

return [
    'paths' => ['src/**'],
    'exclude' => ['vendor/**'],
    'out_dir' => 'build', // null = side-by-side .php, or 'build' for isolated output
    'hooks' => [
        // Runs once after `tphp build` / `tphp watch` finishes writing compiled .php files.
        // Receives: (list<string> $emittedPhpFiles, ?string $outDir): void
        'after_build' => [
            // static function (array $files, ?string $outDir): void { ... },
        ],
    ],
];
