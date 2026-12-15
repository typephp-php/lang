<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

/**
 * Finds the 1-based line number of the first line containing `$needle`.
 */
function findLineContaining(string $code, string $needle): int
{
    foreach (explode("\n", $code) as $idx => $line) {
        if (str_contains($line, $needle)) {
            return $idx + 1;
        }
    }

    throw new RuntimeException("Needle not found: {$needle}");
}

describe('LineNumberPreservation (Phase 1 -> Phase 2)', function () {
    test('preserves exact 1-to-1 line numbers across Phase 1 Transpiler and Phase 2 TypePHP StreamWrapper', function () {
        $fixturePath = __DIR__ . '/../../Fixtures/Transpiler/OrderPipeline.tphp';
        $tphp = (string) file_get_contents($fixturePath);
        $phase1 = Transpiler::transpile($tphp, $fixturePath);

        $phase1Ast = StreamWrapper::getParser()->parse($phase1);
        expect($phase1Ast)->not()->toBeNull()
            ->and(substr_count($phase1, "\n"))->toBe(substr_count($tphp, "\n"))
        ;

        $phase2 = StreamWrapper::transformSource($phase1, '');
        $phase2Ast = StreamWrapper::getParser()->parse($phase2);
        expect($phase2Ast)->not()->toBeNull()
            ->and(substr_count($phase2, "\n"))->toBe(substr_count($tphp, "\n"))
        ;

        expect($phase2)->toContain('checkSelfOut')
            ->and($phase2)->toContain('checkParamOut')
            ->and($phase2)->toContain('beginPendingGeneric')
            ->and($phase2)->toContain('beginPendingTemplateBind')
        ;

        $landmarks = [
            'namespace TypePHP\Lang\Tests\Fixtures\Transpiler;',
            'class OrderPipeline',
            'use AuditTrait',
            '$stats;',
            'public function __construct(',
            '$limit,',
            '$hook,',
            'public function pay(',
            '$fee = 5;',
            '$box =',
            '$copy =',
            '$mapped =',
            '$receipt = $id + $fee;',
            '        return ',
        ];

        foreach ($landmarks as $needle) {
            $sourceLine = findLineContaining($tphp, $needle);
            $phase1Line = findLineContaining($phase1, $needle);
            $phase2Line = findLineContaining($phase2, $needle);

            expect($phase1Line)->toBe($sourceLine, "Phase 1 line drift for `{$needle}`")
                ->and($phase2Line)->toBe($sourceLine, "Phase 2 line drift for `{$needle}`")
            ;
        }
    });
});
