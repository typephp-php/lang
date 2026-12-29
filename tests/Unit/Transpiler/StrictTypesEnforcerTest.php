<?php

declare(strict_types=1);

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\StrictTypesEnforcer;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

function enforceStrictTypes(string $source, string $file = 'test.tphp'): string
{
    $stream = TokenStream::fromSource($source, $file);
    $patches = new PatchSet();
    StrictTypesEnforcer::process($stream, $patches);

    return $patches->apply($source);
}

describe('StrictTypesEnforcer', function () {
    test('injects declare(strict_types=1) on line 1 with zero line drift (LF and CRLF)', function () {
        $lf = "<?php\n\nnamespace App;\n\nclass Box {}\n";
        $lfOut = enforceStrictTypes($lf);

        expect($lfOut)->toBe("<?php declare(strict_types=1);\n\nnamespace App;\n\nclass Box {}\n")
            ->and(substr_count($lfOut, "\n"))->toBe(substr_count($lf, "\n"))
        ;

        $crlf = "<?php\r\n\r\nclass Box {}\r\n";
        $crlfOut = enforceStrictTypes($crlf);

        expect($crlfOut)->toBe("<?php declare(strict_types=1);\r\n\r\nclass Box {}\r\n")
            ->and(substr_count($crlfOut, "\n"))->toBe(substr_count($crlf, "\n"))
        ;

        $inline = "<?php namespace App; class Box {}\n";
        expect(enforceStrictTypes($inline))->toBe("<?php declare(strict_types=1); namespace App; class Box {}\n");
    });

    test('preserves CLI shebangs and injects declare(strict_types=1) on the opening <?php line', function () {
        $cli = "#!/usr/bin/env php\n<?php\n\necho 1;\n";
        $out = enforceStrictTypes($cli);

        expect($out)->toBe("#!/usr/bin/env php\n<?php declare(strict_types=1);\n\necho 1;\n");
    });

    test('does not duplicate declare(strict_types=1) when already present', function () {
        $src = "<?php\n\ndeclare(strict_types=1);\n\nclass Box {}\n";
        expect(enforceStrictTypes($src))->toBe($src);

        $multi = "<?php\n\ndeclare(ticks=1, strict_types=1);\n";
        expect(enforceStrictTypes($multi))->toBe($multi);
    });

    test('skips injection on mixed HTML templates or short echo tags', function () {
        $html = "<div>Hello</div>\n<?php echo 'world'; ?>\n";
        expect(enforceStrictTypes($html))->toBe($html);

        $shortEcho = "<?= \$title ?>\n";
        expect(enforceStrictTypes($shortEcho))->toBe($shortEcho);
    });

    test('throws TranspileError (extends ParseError) when declare(strict_types=0) is present', function () {
        $src = "<?php\n\ndeclare(strict_types=0);\n";
        expect(static fn () => enforceStrictTypes($src, 'src/Legacy.tphp'))
            ->toThrow(TranspileError::class, 'declare(strict_types=0) is not allowed')
        ;

        $spaced = "<?php\n\ndeclare( ticks = 1 , STRICT_TYPES = 0 );\n";
        expect(static fn () => enforceStrictTypes($spaced, 'src/Legacy.tphp'))
            ->toThrow(ParseError::class, 'declare(strict_types=0) is not allowed')
        ;

        $sneakySecond = "<?php\ndeclare(strict_types=1);\ndeclare(strict_types=0);\n";

        try {
            enforceStrictTypes($sneakySecond, 'src/Sneaky.tphp');
            expect(false)->toBeTrue('Expected TranspileError');
        } catch (TranspileError $e) {
            expect($e->getFile())->toBe('src/Sneaky.tphp')
                ->and($e->getLine())->toBe(3)
            ;
        }
    });

    test('preserves uppercase <?PHP and short <? open tags without losing trailing newline', function () {
        $upper = "<?PHP\n\nclass Box {}\n";
        expect(enforceStrictTypes($upper))->toBe("<?php declare(strict_types=1);\n\nclass Box {}\n");

        if (filter_var(\ini_get('short_open_tag'), \FILTER_VALIDATE_BOOLEAN)) {
            $short = "<?\n\nclass Box {}\n";
            expect(enforceStrictTypes($short))->toBe("<?php declare(strict_types=1);\n\nclass Box {}\n");
        }
    });

    test('strips leading UTF-8 BOM on pure PHP and shebang .tphp files while leaving BOM-prefixed HTML templates untouched', function () {
        $bom = "\xEF\xBB\xBF";

        $bomPhp = $bom . "<?php\n\nfunction add(int \$a): int\n{\n    return \$a;\n}\n";
        $bomOut = enforceStrictTypes($bomPhp, 'src/Bom.tphp');

        expect($bomOut)->toBe("<?php declare(strict_types=1);\n\nfunction add(int \$a): int\n{\n    return \$a;\n}\n")
            ->and(substr_count($bomOut, "\n"))->toBe(substr_count($bomPhp, "\n"))
        ;

        $bomExplicit = $bom . "<?php\n\ndeclare(strict_types=1);\n\necho 1;\n";
        expect(enforceStrictTypes($bomExplicit))->toBe("<?php\n\ndeclare(strict_types=1);\n\necho 1;\n");

        $bomCli = $bom . "#!/usr/bin/env php\n<?php\n\necho 1;\n";
        expect(enforceStrictTypes($bomCli))->toBe("#!/usr/bin/env php\n<?php declare(strict_types=1);\n\necho 1;\n");

        $bomHtml = $bom . "<div>Hello</div>\n<?php echo 'world'; ?>\n";
        expect(enforceStrictTypes($bomHtml))->toBe($bomHtml);

        $bomShortEcho = $bom . "<?= \$title ?>\n";
        expect(enforceStrictTypes($bomShortEcho))->toBe($bomShortEcho);
    });

    test('throws TranspileError when declare(strict_types=...) uses invalid non-0/1 values', function () {
        $invalidTwo = "<?php\n\ndeclare(strict_types=2);\n";
        $invalidString = "<?php\n\ndeclare(strict_types='1');\n";

        expect(static fn () => enforceStrictTypes($invalidTwo, 'src/BadStrict.tphp'))
            ->toThrow(TranspileError::class, 'Invalid declare(strict_types=...)')
        ;

        expect(static fn () => enforceStrictTypes($invalidString, 'src/BadStrict.tphp'))
            ->toThrow(TranspileError::class, 'Invalid declare(strict_types=...)')
        ;

        try {
            enforceStrictTypes($invalidTwo, 'src/BadStrict.tphp');
            expect(false)->toBeTrue('Expected TranspileError');
        } catch (TranspileError $e) {
            expect($e->getFile())->toBe('src/BadStrict.tphp')
                ->and($e->getLine())->toBe(3)
            ;
        }
    });
});
