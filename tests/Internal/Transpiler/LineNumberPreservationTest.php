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
        $tphp = <<<'TPHP'
<?php

namespace App\Pipeline;

#[Entity]
class OrderPipeline<
    covariant TState of 'draft'|'paid' = 'draft'
> extends BasePipeline<
    TState
> implements Countable {
    use AuditTrait<TState>;

    type OrderId = positive-int;
    type Payload = array{
        id: OrderId,
        tags: list<non-empty-string>,
    };

    public array{
        count: non-negative-int,
        active: bool,
    } $stats;

    public function __construct(
        public positive-int $limit,
        public callable(int): void $hook,
    ) {}

    public function pay(OrderId $id, Payload $data, out positive-int &$receipt): $this mutates <'paid'>
    {
        positive-int $fee = 5;
        $box = new Box<OrderId>($id);
        Box<OrderId> $copy = emptyBox<OrderId>();
        $mapped = $box->map<non-empty-string>(fn (int $n): string => (string) $n);
        $receipt = $id + $fee;

        return $this;
    }
}
TPHP;

        // Phase 1: .tphp -> pure PHP + squished PHPDocs
        $phase1 = Transpiler::transpile($tphp, 'src/OrderPipeline.tphp');

        // Verify Phase 1 produces syntactically valid PHP
        $phase1Ast = StreamWrapper::getParser()->parse($phase1);
        expect($phase1Ast)->not()->toBeNull()
            ->and(substr_count($phase1, "\n"))->toBe(substr_count($tphp, "\n"))
        ;

        // Phase 2: pure PHP + PHPDocs -> TypePHP runtime-instrumented PHP
        $phase2 = StreamWrapper::transformSource($phase1, '');
        $phase2Ast = StreamWrapper::getParser()->parse($phase2);
        expect($phase2Ast)->not()->toBeNull()
            ->and(substr_count($phase2, "\n"))->toBe(substr_count($tphp, "\n"))
        ;

        // Verify every landmark stays on the EXACT same 1-based line across source, Phase 1, and Phase 2
        $landmarks = [
            'namespace App\Pipeline;',
            'class OrderPipeline',
            'use AuditTrait',
            '$stats;',
            'public function __construct(',
            '$limit,',
            '$hook,',
            'public function pay(',
            '$fee = 5;',
            'new Box(',
            'emptyBox(',
            'map(',
            '$receipt = $id + $fee;',
            'return $this;',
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
