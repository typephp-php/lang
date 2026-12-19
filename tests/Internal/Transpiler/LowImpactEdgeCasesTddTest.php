<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Transpiler\DocblockMerger;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

describe('Transpiler Low-Impact Edge Cases (TDD)', function () {
    test('11. transpiles generic FCCs and call-site expressions in function and method parameter defaults using static fn', function () {
        $tphp = <<<'TPHP'
<?php

function run(
    Closure $id = id<positive-int>(...),
    Closure $factory = Box::create<string>(...),
): void {}

class Service
{
    public function execute(
        Closure $cb = id<positive-int>(...),
        Closure $make = Box::create<string>(...),
    ): void {}
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/ParamDefaultFcc.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('Closure $id = (static fn (mixed ...$__tphpArgs): mixed => /** @template-bind <positive-int> */ id(...$__tphpArgs)),')
            ->and($php)->toContain('Closure $factory = (static fn (mixed ...$__tphpArgs): mixed => Box:: /** @template-bind <string> */ create(...$__tphpArgs)),')
            ->and($php)->toContain('Closure $cb = (static fn (mixed ...$__tphpArgs): mixed => /** @template-bind <positive-int> */ id(...$__tphpArgs)),')
            ->and($php)->toContain('Closure $make = (static fn (mixed ...$__tphpArgs): mixed => Box:: /** @template-bind <string> */ create(...$__tphpArgs)),')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('12. recognizes typed locals immediately after switch case labels containing parenthesized or unparenthesized ternaries', function () {
        $tphp = <<<'TPHP'
<?php

function route(int $code, bool $flag): void
{
    switch ($code) {
        case ($flag ? 1 : 2):
            positive-int $first = 10;
            break;
        case $flag ? 3 : 4:
            non-empty-string $second = 'ok';
            break;
        case $flag ? ($code > 0 ? 5 : 6) : 7:
            positive-int $third = 20;
            break;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/SwitchTernaryCase.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var positive-int $first */ $first = 10;')
            ->and($php)->toContain('/** @var non-empty-string $second */ $second = \'ok\';')
            ->and($php)->toContain('/** @var positive-int $third */ $third = 20;')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('13. shifts subsequent relocation offsets accurately when DocblockMerger collapses multi-line tags', function () {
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

    test('13b. DocblockMerger remaps relocation offsets accurately when collapsing raw multi-line tags', function () {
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
