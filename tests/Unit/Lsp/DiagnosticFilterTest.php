<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Lang;

describe('DiagnosticFilter', function () {
    test('computes UTF-16 code-unit end columns when TranspileError falls back to sourceLine', function () {
        $lfSource = "<?php\n\n    /* café 🚀 */ function bad(positive-innt \$x): void {}\n";
        $crlfSource = str_replace("\n", "\r\n", $lfSource);

        $lfRes = Lang::transpileWithMap($lfSource, 'src/Utf16Err.tphp', tolerant: true);
        $crlfRes = Lang::transpileWithMap($crlfSource, 'src/Utf16Err.tphp', tolerant: true);

        expect($lfRes->diagnostics)->toHaveCount(1)
            ->and($lfRes->diagnostics[0]->startOffset)->toBe(-1)
        ;

        $lfDiags = DiagnosticFilter::fromTranspileErrors($lfRes->diagnostics, $lfSource);
        $crlfDiags = DiagnosticFilter::fromTranspileErrors($crlfRes->diagnostics, $crlfSource);

        // Line 2 is: "    /* café 🚀 */ function bad(positive-innt $x): void {}"
        // UTF-8 byte length is 60, UTF-16 code-unit length is 57 ('é' = 1 unit, '🚀' = 2 units).
        expect($lfDiags[0]['range'])->toBe([
            'start' => ['line' => 2, 'character' => 4],
            'end' => ['line' => 2, 'character' => 57],
        ])->and($crlfDiags[0]['range'])->toBe([
            'start' => ['line' => 2, 'character' => 4],
            'end' => ['line' => 2, 'character' => 57],
        ]);
    });
});
