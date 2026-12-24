<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\TphpStructureChecker;
use TypePHP\Lang\Lang;

function compModTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function compModRemoveDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (! ($item instanceof SplFileInfo)) {
            continue;
        }
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('TDD: CompletionEnricher Docblock Aliases on Modified Classes & Methods', function () {
    afterEach(function () {
        Lang::reset();
    });

    test('resolves @phpstan-type / @psalm-type on abstract, final, readonly, attributed classes and modified methods', function () {
        $tmpDir = compModTempDir('tphp-comp-mod');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            mkdir($tmpDir . '/vendor/composer', 0777, true);
            mkdir($tmpDir . '/vendor/acme/types/src', 0777, true);

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['Demo\\' => 'src/']],
            ]));

            file_put_contents($tmpDir . '/vendor/composer/installed.json', (string) json_encode([
                'packages' => [
                    [
                        'name' => 'acme/types',
                        'install-path' => '../acme/types',
                        'autoload' => ['psr-4' => ['Acme\\Types\\' => 'src/']],
                    ],
                ],
            ]));

            file_put_contents($tmpDir . '/vendor/acme/types/src/AbstractTypes.php', <<<'PHP'
<?php

namespace Acme\Types;

/**
 * @phpstan-type AbstractId positive-int
 */
abstract class AbstractTypes
{
    /**
     * @phpstan-type MethodPayload array{ok: bool}
     */
    public static function build(): array
    {
        return ['ok' => true];
    }
}
PHP);

            file_put_contents($tmpDir . '/vendor/acme/types/src/FinalTypes.php', <<<'PHP'
<?php

namespace Acme\Types;

/**
 * @psalm-type FinalRow array{id: int}
 */
final class FinalTypes {}
PHP);

            file_put_contents($tmpDir . '/vendor/acme/types/src/AttributedTypes.php', <<<'PHP'
<?php

namespace Acme\Types;

/**
 * @phpstan-type ReadonlyCode non-empty-string
 */
#[\AllowDynamicProperties]
final readonly class AttributedTypes {}
PHP);

            file_put_contents($tmpDir . '/src/ProjectAbstractTypes.php', <<<'PHP'
<?php

namespace Demo;

/**
 * @phpstan-type LocalAbstractId positive-int
 */
abstract class ProjectAbstractTypes
{
    /**
     * @psalm-type LocalMethodRow array{name: string}
     */
    public static function make(): array
    {
        return ['name' => 'ada'];
    }
}
PHP);

            $file = $tmpDir . '/src/Consumer.tphp';

            foreach (
                [
                    ['Acme\\Types\\AbstractTypes', 'import type { Ab } from AbstractTypes;', 'AbstractId'],
                    ['Acme\\Types\\FinalTypes', 'import type { Fi } from FinalTypes;', 'FinalRow'],
                    ['Acme\\Types\\AttributedTypes', 'import type { Re } from AttributedTypes;', 'ReadonlyCode'],
                    ['Acme\\Types\\AbstractTypes', 'import type { Me } from AbstractTypes::build;', 'MethodPayload'],
                ] as [$importFqcn, $line, $expectedAlias]
            ) {
                $src = "<?php\n\nnamespace Demo;\n\nuse {$importFqcn};\n\nclass Consumer\n{\n    {$line}\n}\n";
                $res = CompletionEnricher::importTypeCompletions(
                    $src,
                    CompletionEnricher::utf16PositionToByteOffset($src, 8, 20),
                    $file,
                    $tmpDir,
                );

                expect($res['matched'])->toBeTrue()
                    ->and(array_column($res['items'], 'label'))->toBe([$expectedAlias])
                ;
            }

            $noFromSrc = "<?php\n\nnamespace Demo;\n\nclass Cart\n{\n    import type { Local\n}\n";
            $noFromRes = CompletionEnricher::importTypeCompletions(
                $noFromSrc,
                CompletionEnricher::utf16PositionToByteOffset($noFromSrc, 6, 23),
                $file,
                $tmpDir,
            );
            $noFromLabels = array_column($noFromRes['items'], 'label');
            expect($noFromLabels)->toContain('LocalAbstractId')
                ->and($noFromLabels)->toContain('LocalMethodRow')
            ;

            $usageSrc = "<?php\n\nnamespace Demo;\n\nuse Acme\\Types\\FinalTypes;\n\nclass Service\n{\n    public function show(Fi\n}\n";
            $autoItems = CompletionEnricher::unimportedAliasCompletions(
                $usageSrc,
                CompletionEnricher::utf16PositionToByteOffset($usageSrc, 8, 27),
                'Fi',
                [],
                $file,
                $tmpDir,
            );
            expect(array_column($autoItems, 'label'))->toContain('FinalRow');

            $checkSrc = <<<'TPHP'
<?php

namespace Demo;

use Acme\Types\AbstractTypes;
use Acme\Types\AttributedTypes;
use Acme\Types\FinalTypes;

class CheckerConsumer
{
    import type { AbstractId } from AbstractTypes;
    import type { FinalRow, MissingAlias } from FinalTypes;
    import type { ReadonlyCode } from AttributedTypes;
    import type { MethodPayload } from AbstractTypes::build;
}
TPHP;

            $diags = TphpStructureChecker::check($checkSrc, $file, $tmpDir);
            expect($diags)->toHaveCount(1)
                ->and($diags[0]['code'])->toBe('unknown_imported_type_alias')
                ->and($diags[0]['message'])->toContain("'MissingAlias'")
            ;
        } finally {
            compModRemoveDir($tmpDir);
        }
    });
});
