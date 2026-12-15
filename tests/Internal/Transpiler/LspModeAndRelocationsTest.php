<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Lang;

describe('LSP Mode: Expanded Multi-Line Docblocks & SourceMap Relocations (TDD)', function () {
    test('expands multi-tag declaration docblocks into standard multi-line PHPDocs in lspMode while keeping default mode 1-to-1', function () {
        $tphp = <<<'TPHP'
<?php

namespace App;

/** Manages typed boxes. */
class Box<covariant T of Animal = Dog> extends BaseBox<T>
{
    type ItemId = positive-int;

    /**
     * Maps the inner value.
     */
    public function map<R>((T) => R $fn): list<R>
    {
        Box<Dog> $b = emptyBox<Dog>();

        return [];
    }
}
TPHP;

        // Default mode (lspMode: false) stays 1-to-1 line-preserving
        $runtimeRes = Lang::transpileWithMap($tphp, 'src/Box.tphp');
        expect(substr_count($runtimeRes->code, "\n"))->toBe(substr_count($tphp, "\n"));

        // LSP mode expands multi-tag docblocks onto separate `* @tag` lines for PHPantom/LSP parsing
        $lspRes = Lang::transpileWithMap($tphp, 'src/Box.tphp', tolerant: true, lspMode: true);

        expect($lspRes->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($lspRes->code))->not()->toBeNull()
            ->and($lspRes->code)->toContain(
                "/**\n * Manages typed boxes.\n * @template-covariant T of Animal = Dog\n * @extends BaseBox<T>\n * @phpstan-type ItemId positive-int\n */\nclass Box extends BaseBox"
            )
            ->and($lspRes->code)->toContain(
                "    /**\n     * Maps the inner value.\n     * @template R\n     * @param \Closure(T): R \$fn\n     * @return list<R>\n     */\n    public function map(\\Closure \$fn): array"
            )
            ->and($lspRes->code)->toContain(
                "        /**\n         * @var Box<Dog> \$b\n         * @template-bind <Dog>\n         */\n        \$b = emptyBox();"
            )
        ;

        // SourceMap accurately maps untouched code AFTER expanded multi-line docblocks across shifted line numbers
        $srcReturnOffset = (int) strpos($tphp, 'return [];');
        $genReturnOffset = (int) strpos($lspRes->code, 'return [];');

        expect($lspRes->sourceMap->toGeneratedOffset($srcReturnOffset))->toBe($genReturnOffset)
            ->and($lspRes->sourceMap->toSourceOffset($genReturnOffset))->toBe($srcReturnOffset)
        ;

        // Verify LSP (line, column) translation crosses the expanded lines accurately
        $srcLines = explode("\n", $tphp);
        $genLines = explode("\n", $lspRes->code);
        $srcRetLine = (int) array_search('        return [];', $srcLines, true);
        $genRetLine = (int) array_search('        return [];', $genLines, true);

        expect($genRetLine)->toBeGreaterThan($srcRetLine)
            ->and($lspRes->sourceMap->toGeneratedPosition($srcRetLine, 8, utf16: true))
            ->toBe(['line' => $genRetLine, 'column' => 8])
            ->and($lspRes->sourceMap->toSourcePosition($genRetLine, 8, utf16: true))
            ->toBe(['line' => $srcRetLine, 'column' => 8])
        ;
    });

    test('maps cursors inside class templates, extends generics, properties, returns, type aliases, and import types into their hoisted PHPDocs', function () {
        $tphp = <<<'TPHP'
<?php

class Box<covariant T of Animal = Dog> extends BaseBox<T>
{
    type UserRow = array{id: positive-int, owner: Dog};
    import type RemoteCfg from VendorService;

    public list<Dog> $dogs = [];

    public function first(): Box<Dog>
    {
        return new Box<Dog>(new Dog());
    }
}
TPHP;

        $res = Lang::transpileWithMap($tphp, 'src/Reloc.tphp', tolerant: true, lspMode: true);
        $map = $res->sourceMap;

        expect($map->relocations())->not()->toBeEmpty();

        // 1. Upper bound `Animal` in `<covariant T of Animal = Dog>`
        $srcAnimal = (int) strpos($tphp, 'Animal');
        $genAnimal = (int) strpos($res->code, 'Animal');
        expect($map->toGeneratedOffset($srcAnimal))->toBe($genAnimal)
            ->and($map->toSourceOffset($genAnimal))->toBe($srcAnimal)
        ;

        // 2. Default type `Dog` in `= Dog>` (including cursor right at end of `Dog|` before `>`)
        $srcDefaultDog = (int) strpos($tphp, '= Dog') + 2;
        $genDefaultDog = (int) strpos($res->code, '= Dog') + 2;
        expect($map->toGeneratedOffset($srcDefaultDog))->toBe($genDefaultDog)
            ->and($map->toGeneratedOffset($srcDefaultDog + 3))->toBe($genDefaultDog + 3)
            ->and($map->toSourceOffset($genDefaultDog))->toBe($srcDefaultDog)
            ->and($map->toSourceOffset($genDefaultDog + 3))->toBe($srcDefaultDog + 3)
        ;

        // 3. `T` inside `extends BaseBox<T>`
        $srcExtendsT = (int) strpos($tphp, 'BaseBox<T>') + 8;
        $genExtendsT = (int) strpos($res->code, '@extends BaseBox<T>') + 17;
        expect($map->toGeneratedOffset($srcExtendsT))->toBe($genExtendsT)
            ->and($map->toSourceOffset($genExtendsT))->toBe($srcExtendsT)
        ;

        // 4. `Dog` inside hoisted `type UserRow = array{id: positive-int, owner: Dog};`
        $srcAliasDog = (int) strpos($tphp, 'owner: Dog') + 7;
        $genAliasDog = (int) strpos($res->code, 'owner: Dog') + 7;
        expect($map->toGeneratedOffset($srcAliasDog))->toBe($genAliasDog)
            ->and($map->toSourceOffset($genAliasDog))->toBe($srcAliasDog)
        ;

        // 5. `VendorService` inside hoisted `import type RemoteCfg from VendorService;`
        $srcImportVendor = (int) strpos($tphp, 'VendorService');
        $genImportVendor = (int) strpos($res->code, 'VendorService');
        expect($map->toGeneratedOffset($srcImportVendor))->toBe($genImportVendor)
            ->and($map->toSourceOffset($genImportVendor))->toBe($srcImportVendor)
        ;

        // 6. `Dog` inside `public list<Dog> $dogs = [];`
        $srcPropDog = (int) strpos($tphp, 'list<Dog>') + 5;
        $genPropDog = (int) strpos($res->code, '@var list<Dog>') + 10;
        expect($map->toGeneratedOffset($srcPropDog))->toBe($genPropDog)
            ->and($map->toSourceOffset($genPropDog))->toBe($srcPropDog)
        ;

        // 7. `Dog` inside `: Box<Dog>` return type
        $srcRetDog = (int) strpos($tphp, ': Box<Dog>') + 6;
        $genRetDog = (int) strpos($res->code, '@return Box<Dog>') + 12;
        expect($map->toGeneratedOffset($srcRetDog))->toBe($genRetDog)
            ->and($map->toSourceOffset($genRetDog))->toBe($srcRetDog)
        ;
    });

    test('maps generic arguments in new Box<Dog>(), emptyBox<Dog>(), and $box->map<string>() while keeping base class and parens in place', function () {
        $tphp = <<<'TPHP'
<?php

function demo(mixed $box): void
{
    $a = new Box<Dog>(new Dog());
    $b = emptyBox<Dog>();
    $c = $box->map<string>(fn (mixed $x): string => '');
}
TPHP;

        $res = Lang::transpileWithMap($tphp, 'src/ExprReloc.tphp', tolerant: true, lspMode: true);
        $map = $res->sourceMap;

        // `Box` in `new Box<Dog>` stays on `new Box(` in generated code, while `Dog` relocates into `@var Box<Dog>`
        $srcNewBox = (int) strpos($tphp, 'new Box<Dog>') + 4;
        $genNewBox = (int) strpos($res->code, 'new Box(') + 4;
        expect($map->toGeneratedOffset($srcNewBox))->toBe($genNewBox);

        $srcNewDog = (int) strpos($tphp, 'new Box<Dog>') + 8;
        $genNewDog = (int) strpos($res->code, '@var Box<Dog> $a') + 9;
        expect($map->toGeneratedOffset($srcNewDog))->toBe($genNewDog)
            ->and($map->toSourceOffset($genNewDog))->toBe($srcNewDog)
            // Simulated LSP TextEdit end right after `Dog` maps cleanly back to end of `Dog` in `new Box<Dog>`
            ->and($map->toSourceOffset($genNewDog + 3))->toBe($srcNewDog + 3)
        ;

        // `Dog` in `emptyBox<Dog>()` relocates into `@template-bind <Dog>`, while `(` stays on `emptyBox()`
        $srcCallDog = (int) strpos($tphp, 'emptyBox<Dog>()') + 9;
        $genCallDog = (int) strpos($res->code, '@template-bind <Dog>') + 16;
        $srcCallParen = (int) strpos($tphp, 'emptyBox<Dog>()') + 13;
        $genCallParen = (int) strpos($res->code, 'emptyBox()') + 8;

        expect($map->toGeneratedOffset($srcCallDog))->toBe($genCallDog)
            ->and($map->toSourceOffset($genCallDog))->toBe($srcCallDog)
            ->and($map->toGeneratedOffset($srcCallParen))->toBe($genCallParen)
        ;

        // `string` in `$box->map<string>(...)` relocates into `@template-bind <string>`
        $srcMapStr = (int) strpos($tphp, 'map<string>') + 4;
        $genMapStr = (int) strpos($res->code, '@template-bind <string>') + 16;

        expect($map->toGeneratedOffset($srcMapStr))->toBe($genMapStr)
            ->and($map->toSourceOffset($genMapStr))->toBe($srcMapStr)
        ;
    });
});
