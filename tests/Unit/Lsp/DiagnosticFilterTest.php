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

    test('DiagnosticFilter keeps tphp structural errors and PHP syntax errors while dropping upstream type-inference diagnostics', function () {
        $tphp = "<?php\n\nfunction demo(positive-int \$x): int\n{\n    return \$x\n}\n";
        $res = Lang::transpileWithMap($tphp, 'src/Demo.tphp', tolerant: true, lspMode: true);

        $genReturnLine = (int) array_search('    return $x', explode("\n", $res->code), true);

        $upstream = [
            [
                'range' => [
                    'start' => ['line' => $genReturnLine, 'character' => 13],
                    'end' => ['line' => $genReturnLine, 'character' => 14],
                ],
                'severity' => 1,
                'code' => 'syntax_error',
                'message' => 'Expected `;`',
            ],
            [
                'range' => [
                    'start' => ['line' => $genReturnLine, 'character' => 11],
                    'end' => ['line' => $genReturnLine, 'character' => 13],
                ],
                'severity' => 1,
                'code' => 'argument_type_mismatch',
                'message' => 'Expected Dog, got mixed',
            ],
            [
                'range' => [
                    'start' => ['line' => 0, 'character' => 0],
                    'end' => ['line' => 0, 'character' => 5],
                ],
                'severity' => 2,
                'code' => 'unused_import',
                'message' => 'Unused import',
            ],
            [
                'range' => [
                    'start' => ['line' => $genReturnLine, 'character' => 11],
                    'end' => ['line' => $genReturnLine, 'character' => 16],
                ],
                'severity' => 2,
                'code' => 'undefined_variable',
                'message' => 'Undefined variable $missingVar',
            ],
        ];

        $merged = DiagnosticFilter::merge($res->diagnostics, $tphp, $res->sourceMap, $upstream);

        expect($merged)->toHaveCount(2)
            ->and($merged[0]['source'])->toBe('tphp-php-syntax')
            ->and($merged[0]['message'])->toBe('Expected `;`')
            ->and($merged[0]['range']['start']['line'])->toBe(4)
            ->and($merged[1]['severity'])->toBe(2)
            ->and($merged[1]['source'])->toBe('tphp-php')
            ->and($merged[1]['code'])->toBe('undefined_variable')
        ;
    });

    test('DiagnosticFilter surfaces argument_count_mismatch & unknown_named_argument as red errors, undefined symbols as yellow warnings, and suppresses TypePHP keywords & type mismatches', function () {
        $tphp = "<?php\n\nnamespace App;\n\nfunction run(unsigned-int \$n): void\n{\n    new Box<int>();\n    echo \$missing;\n}\n";
        $res = Lang::transpileWithMap($tphp, 'src/Arity.tphp', tolerant: true, lspMode: true);

        $genNewLine = (int) array_search('    /** @var Box<int> */ new Box();', explode("\n", $res->code), true);
        $genEchoLine = (int) array_search('    echo $missing;', explode("\n", $res->code), true);

        $upstream = [
            [
                'range' => ['start' => ['line' => $genNewLine, 'character' => 32], 'end' => ['line' => $genNewLine, 'character' => 34]],
                'severity' => 1,
                'code' => 'argument_count_mismatch',
                'message' => 'Expected 1 argument, got 0',
            ],
            [
                'range' => ['start' => ['line' => $genNewLine, 'character' => 32], 'end' => ['line' => $genNewLine, 'character' => 34]],
                'severity' => 1,
                'code' => 'unknown_named_argument',
                'message' => 'Unknown named parameter $wrong',
            ],
            [
                'range' => ['start' => ['line' => $genEchoLine, 'character' => 9], 'end' => ['line' => $genEchoLine, 'character' => 17]],
                'severity' => 1,
                'code' => 'unknown_variable',
                'message' => 'Undefined variable $missing',
            ],
            [
                'range' => ['start' => ['line' => 4, 'character' => 0], 'end' => ['line' => 4, 'character' => 12]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class unsigned-int not found',
            ],
            [
                'range' => ['start' => ['line' => $genEchoLine, 'character' => 9], 'end' => ['line' => $genEchoLine, 'character' => 17]],
                'severity' => 1,
                'code' => 'argument_type_mismatch',
                'message' => 'Expected int, got mixed',
            ],
            [
                'range' => ['start' => ['line' => 4, 'character' => 0], 'end' => ['line' => 4, 'character' => 5]],
                'severity' => 4,
                'code' => 'unused_property',
                'message' => 'Property is written but never read',
            ],
        ];

        $merged = DiagnosticFilter::merge($res->diagnostics, $tphp, $res->sourceMap, $upstream);

        expect($merged)->toHaveCount(3)
            ->and($merged[0]['code'])->toBe('argument_count_mismatch')
            ->and($merged[0]['severity'])->toBe(1)
            ->and($merged[0]['range']['start']['line'])->toBe(6)
            ->and($merged[1]['code'])->toBe('unknown_named_argument')
            ->and($merged[1]['severity'])->toBe(1)
            ->and($merged[2]['code'])->toBe('unknown_variable')
            ->and($merged[2]['severity'])->toBe(2)
            ->and($merged[2]['range']['start']['line'])->toBe(7)
        ;
    });

    test('DiagnosticFilter suppresses upstream unknown_class false positives for in-scope type aliases while keeping out-of-scope, missing, and new-instantiated warnings', function () {
        $tphp = <<<'TPHP'
<?php

namespace App;

interface ClosedTypes
{
    type SecretAlias = int;
}

type StringOrInt = int|string;

function foo(StringOrInt $bar, SecretAlias $outOfScope, MissingClass $missing): void
{
    new StringOrInt();
}

function withBodyAlias(LocalRow $row): LocalRow
{
    type LocalRow = array{id: positive-int};

    return $row;
}
TPHP;

        $res = Lang::transpileWithMap($tphp, 'src/AliasDiag.tphp', tolerant: true, lspMode: true);
        $genLines = explode("\n", $res->code);

        $findPos = static function (string $needle) use ($genLines): array {
            foreach ($genLines as $lineIdx => $text) {
                $col = strpos($text, $needle);
                if ($col !== false) {
                    return ['line' => $lineIdx, 'character' => $col];
                }
            }

            throw new RuntimeException("Missing needle: {$needle}");
        };

        $fooParamAlias = $findPos('@param StringOrInt $bar');
        $fooParamAlias['character'] += 7;

        $fooOutOfScope = $findPos('SecretAlias $outOfScope');
        $fooMissing = $findPos('MissingClass $missing');
        $newAlias = $findPos('new StringOrInt()');
        $newAlias['character'] += 4;

        $bodyAlias = $findPos('@param LocalRow $row');
        $bodyAlias['character'] += 7;

        $upstream = [
            [
                'range' => ['start' => $fooParamAlias, 'end' => ['line' => $fooParamAlias['line'], 'character' => $fooParamAlias['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\StringOrInt not found',
            ],
            [
                'range' => ['start' => $fooOutOfScope, 'end' => ['line' => $fooOutOfScope['line'], 'character' => $fooOutOfScope['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\SecretAlias not found',
            ],
            [
                'range' => ['start' => $fooMissing, 'end' => ['line' => $fooMissing['line'], 'character' => $fooMissing['character'] + 12]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\MissingClass not found',
            ],
            [
                'range' => ['start' => $newAlias, 'end' => ['line' => $newAlias['line'], 'character' => $newAlias['character'] + 11]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class App\\StringOrInt not found',
            ],
            [
                'range' => ['start' => $bodyAlias, 'end' => ['line' => $bodyAlias['line'], 'character' => $bodyAlias['character'] + 8]],
                'severity' => 2,
                'code' => 'unknown_class',
                'message' => 'Class LocalRow not found',
            ],
        ];

        $merged = DiagnosticFilter::merge($res->diagnostics, $tphp, $res->sourceMap, $upstream);

        expect($merged)->toHaveCount(3)
            ->and($merged[0]['message'])->toContain('SecretAlias')
            ->and($merged[1]['message'])->toContain('MissingClass')
            ->and($merged[2]['message'])->toContain('StringOrInt')
            ->and($merged[2]['range']['start']['line'])->toBe(13)
        ;
    });
});
