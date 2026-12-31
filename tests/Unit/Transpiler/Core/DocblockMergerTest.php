<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Transpiler\DocblockMerger;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Lang;

function mergeDocblockOnFunction(string $source, array $tags): string
{
    $stream = TokenStream::fromSource($source);
    while (! $stream->eof() && $stream->currentId() !== \T_FUNCTION) {
        $stream->advance();
    }

    $tok = $stream->current();
    expect($tok)->not()->toBeNull();
    /** @var PhpToken $tok */
    $existingDoc = $stream->findPrecedingDocblock($stream->index());

    $patches = new PatchSet();
    DocblockMerger::addDocblockPatch($patches, $tok->pos, $existingDoc, $tags);

    return $patches->apply($source);
}

describe('DocblockMerger', function () {
    test('inserts squished single-line docblock when none exists with zero line drift', function () {
        $src = "<?php\n\nfunction greet(string \$name): string\n{\n    return \$name;\n}\n";
        $out = mergeDocblockOnFunction($src, ['@param non-empty-string $name', '@return non-empty-string']);

        expect($out)->toBe("<?php\n\n/** @param non-empty-string \$name @return non-empty-string */ function greet(string \$name): string\n{\n    return \$name;\n}\n")
            ->and(substr_count($out, "\n"))->toBe(substr_count($src, "\n"))
        ;
    });

    test('merges into existing single-line tag docblock without shadowing', function () {
        $src = "<?php\n\n/** @typephp-ignore */\nfunction greet(string \$name): void {}\n";
        $out = mergeDocblockOnFunction($src, ['@param non-empty-string $name']);

        expect($out)->toBe("<?php\n\n/** @typephp-ignore @param non-empty-string \$name */\nfunction greet(string \$name): void {}\n")
            ->and(substr_count($out, "\n"))->toBe(substr_count($src, "\n"))
        ;
    });

    test('preserves single-line prose description as block comment before generated PHPDoc', function () {
        $src = "<?php\n\n/** Greets a user. */\nfunction greet(string \$name): void {}\n";
        $out = mergeDocblockOnFunction($src, ['@param non-empty-string $name']);

        expect($out)->toBe("<?php\n\n/* Greets a user. */ /** @param non-empty-string \$name */\nfunction greet(string \$name): void {}\n")
            ->and(substr_count($out, "\n"))->toBe(substr_count($src, "\n"))
        ;
    });

    test('merges into existing multi-line docblock closing line without adding newlines', function () {
        $src = "<?php\n\n/**\n * Greets a user.\n */\n#[MyAttr]\nfunction greet(string \$name): void {}\n";
        $out = mergeDocblockOnFunction($src, ['@param non-empty-string $name', '@return void']);

        expect($out)->toBe("<?php\n\n/**\n * Greets a user.\n * @param non-empty-string \$name @return void */\n#[MyAttr]\nfunction greet(string \$name): void {}\n")
            ->and(substr_count($out, "\n"))->toBe(substr_count($src, "\n"))
        ;
    });

    test('collapses multiline tag bodies without corrupting quoted string literals', function () {
        $tag = "@phpstan-type Row array{\n    id: positive-int,\n    label: 'keep   spaces',\n}";
        $collapsed = DocblockMerger::collapseTagNewlines($tag);

        expect($collapsed)->toBe("@phpstan-type Row array{ id: positive-int, label: 'keep   spaces', }");
    });

    test('preserves existing IDE descriptions and skips redundant tags for already-documented slots', function () {
        $src = "<?php\n\n/**\n * @param positive-int \$id User primary key\n * @return non-empty-string\n */\nfunction greet(int \$id): string { return 'hi'; }\n";
        $out = mergeDocblockOnFunction($src, ['@param positive-int $id', '@return non-empty-string', '@throws RuntimeException']);

        expect($out)->toBe("<?php\n\n/**\n * @param positive-int \$id User primary key\n * @return non-empty-string\n * @throws RuntimeException */\nfunction greet(int \$id): string { return 'hi'; }\n")
            ->and(substr_count($out, "\n"))->toBe(substr_count($src, "\n"))
        ;
    });

    test('preserves @typephp-ignore when embedded in single-line prose comment', function () {
        $src = "<?php\n\n/** Legacy helper @typephp-ignore */\nfunction greet(string \$name): void {}\n";
        $out = mergeDocblockOnFunction($src, ['@param non-empty-string $name']);

        expect($out)->toBe("<?php\n\n/* Legacy helper */ /** @typephp-ignore @param non-empty-string \$name */\nfunction greet(string \$name): void {}\n")
            ->and(substr_count($out, "\n"))->toBe(substr_count($src, "\n"))
        ;
    });

    test('handles email @ in prose and closing-line prose after earlier @tag without losing tags', function () {
        $emailDoc = "<?php\n\n/**\n * Contact dev@example.com\n * for help. */\nfunction greet(string \$name): void {}\n";
        $emailOut = mergeDocblockOnFunction($emailDoc, ['@param non-empty-string $name']);

        expect($emailOut)->toBe("<?php\n\n/*\n * Contact dev@example.com\n * for help. */ /** @param non-empty-string \$name */\nfunction greet(string \$name): void {}\n")
            ->and(substr_count($emailOut, "\n"))->toBe(substr_count($emailDoc, "\n"))
        ;

        $tagThenProse = "<?php\n\n/**\n * @typephp-ignore\n * trailing note */\nfunction greet(string \$name): void {}\n";
        $tagOut = mergeDocblockOnFunction($tagThenProse, ['@param non-empty-string $name']);

        expect($tagOut)->toBe("<?php\n\n/**\n * @typephp-ignore @param non-empty-string \$name\n * trailing note */\nfunction greet(string \$name): void {}\n")
            ->and(substr_count($tagOut, "\n"))->toBe(substr_count($tagThenProse, "\n"))
        ;
    });

    test('deduplicates @phpstan-import-type and @psalm-import-type by local alias name without dropping distinct aliases', function () {
        $src = <<<'PHP'
<?php

/**
 * @psalm-import-type UserRow from \App\UserRepository
 * @psalm-import-type Money from \App\MoneyTypes as Cents
 */
class OrderService {}
PHP;

        $stream = TokenStream::fromSource($src);
        while (! $stream->eof() && $stream->currentId() !== \T_CLASS) {
            $stream->advance();
        }
        $tok = $stream->current();
        expect($tok)->not()->toBeNull();
        /** @var PhpToken $tok */
        $existingDoc = $stream->findPrecedingDocblock($stream->index());

        $patches = new PatchSet();
        DocblockMerger::addDocblockPatch($patches, $tok->pos, $existingDoc, [
            '@phpstan-import-type UserRow from UserRepository',
            '@phpstan-import-type Money from MoneyTypes as Cents',
            '@phpstan-import-type Money from MoneyTypes as Price',
        ]);
        $out = $patches->apply($src);

        expect(substr_count($out, "\n"))->toBe(substr_count($src, "\n"))
            ->and($out)->not()->toContain('@phpstan-import-type UserRow from UserRepository')
            ->and($out)->not()->toContain('@phpstan-import-type Money from MoneyTypes as Cents')
            ->and($out)->toContain('@phpstan-import-type Money from MoneyTypes as Price')
        ;
    });

    test('deduplicates @phpstan-type, @psalm-type, and @type aliases consistently', function () {
        $src = <<<'PHP'
<?php

/**
 * @psalm-type UserId positive-int
 * @phpstan-type OrderId positive-int
 */
class Aliased {}
PHP;

        $stream = TokenStream::fromSource($src);
        while (! $stream->eof() && $stream->currentId() !== \T_CLASS) {
            $stream->advance();
        }
        $tok = $stream->current();
        expect($tok)->not()->toBeNull();
        /** @var PhpToken $tok */
        $existingDoc = $stream->findPrecedingDocblock($stream->index());

        $patches = new PatchSet();
        DocblockMerger::addDocblockPatch($patches, $tok->pos, $existingDoc, [
            '@phpstan-type UserId positive-int',
            '@phpstan-type OrderId int',
            '@phpstan-type FreshId positive-int',
        ]);
        $out = $patches->apply($src);

        expect(substr_count($out, "\n"))->toBe(substr_count($src, "\n"))
            ->and($out)->not()->toContain('@phpstan-type UserId')
            ->and($out)->not()->toContain('@phpstan-type OrderId int')
            ->and($out)->toContain('@phpstan-type FreshId positive-int')
        ;
    });

    test('shifts subsequent relocation offsets accurately when DocblockMerger collapses multi-line tags', function () {
        $tphp = <<<'TPHP'
<?php

class Box<
    T of array{
        id: positive-int,
        owner: Dog,
    } = DefaultRow
> {}
TPHP;

        $res = Lang::transpileWithMap($tphp, 'src/MultilineReloc.tphp', tolerant: true, lspMode: true);
        $map = $res->sourceMap;

        $srcDefault = (int) strpos($tphp, 'DefaultRow');
        $genDefault = (int) strpos($res->code, 'DefaultRow');

        expect($res->hasErrors())->toBeFalse()
            ->and($genDefault)->toBeGreaterThan(0)
            ->and($map->toGeneratedOffset($srcDefault))->toBe($genDefault)
            ->and($map->toGeneratedOffset($srcDefault + \strlen('DefaultRow')))->toBe($genDefault + \strlen('DefaultRow'))
            ->and($map->toSourceOffset($genDefault))->toBe($srcDefault)
            ->and($map->toSourceOffset($genDefault + \strlen('DefaultRow'), isRangeEnd: true))->toBe($srcDefault + \strlen('DefaultRow'))
        ;
    });

    test('remaps relocation offsets accurately when collapsing raw multi-line tags', function () {
        $rawTag = "@template T of array{\n    id: positive-int,\n} = DefaultRow";
        $tagDefaultStart = (int) strpos($rawTag, 'DefaultRow');
        $tagDefaultEnd = $tagDefaultStart + \strlen('DefaultRow');
        $tagIdStart = (int) strpos($rawTag, 'positive-int');
        $tagIdEnd = $tagIdStart + \strlen('positive-int');

        $src = "<?php\nclass Box {}\n";
        $classPos = (int) strpos($src, 'class Box');

        $patches = new PatchSet();
        DocblockMerger::addDocblockPatch($patches, $classPos, null, [
            new DocblockTag($rawTag, [
                ['srcStart' => 10, 'srcEnd' => 22, 'tagRelStart' => $tagIdStart, 'tagRelEnd' => $tagIdEnd],
                ['srcStart' => 30, 'srcEnd' => 40, 'tagRelStart' => $tagDefaultStart, 'tagRelEnd' => $tagDefaultEnd],
            ]),
        ]);

        $applied = $patches->applyWithSegments($src);
        $rels = $applied['relocations'];

        expect($rels)->toHaveCount(2)
            ->and(substr($applied['code'], $rels[0]['genStart'], $rels[0]['genEnd'] - $rels[0]['genStart']))->toBe('positive-int')
            ->and(substr($applied['code'], $rels[1]['genStart'], $rels[1]['genEnd'] - $rels[1]['genStart']))->toBe('DefaultRow')
        ;
    });
});
