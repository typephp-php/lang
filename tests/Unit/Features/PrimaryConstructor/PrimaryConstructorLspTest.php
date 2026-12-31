<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Lsp\HoverEnricher;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\TphpStructureChecker;
use TypePHP\Lang\Internal\Lsp\UnusedTemplateChecker;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('LSP Parity for Primary Constructors (Linters, Hover & Completion)', function () {
    afterEach(function () {
        Lang::reset();
        GenericArityChecker::reset();
        HoverEnricher::reset();
    });

    test('UnusedTemplateChecker recognizes templates used in primary constructors and extends Parent(...) while flagging unused ones', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T>(public T $item) {}

class Forwarded<T>(int $x) extends Box<int>(new Box<T>($x)) {}

class EmptyMarker<T>() {}

class UnusedInPrimary<T>(public positive-int $id) {}

class PairPrimary<T, U>(public T $first) {}
TPHP;

        $warnings = UnusedTemplateChecker::check($tphp);

        expect($warnings)->toHaveCount(2)
            ->and($warnings[0]['code'])->toBe('unused_template_parameter')
            ->and($warnings[0]['message'])->toContain("'T'")
            ->and($warnings[0]['range']['start']['line'])->toBe(8)
            ->and($warnings[1]['code'])->toBe('unused_template_parameter')
            ->and($warnings[1]['message'])->toContain("'U'")
            ->and($warnings[1]['range']['start']['line'])->toBe(10)
        ;
    });

    test('GenericArityChecker validates primary constructor params, class-body aliases, extends Parent(...) expressions, and promoted receiver properties', function () {
        $tphp = <<<'TPHP'
<?php

class PlainUser
{
    public function ping(): void {}
}

class Box<T>(public T $item)
{
    public function insert(T $val): void {}
}

class Holder(
    public PlainUser $owner,
    public Box<int> $box,
) {}

class BadPrimary(
    public PlainUser<int> $badParam,
    public Pair<int, string, bool> $badAlias,
    public object $badDefault = new PlainUser<string>(),
) extends Base(
    new PlainUser<bool>(),
) {
    type Pair<A, B = A> = array{0: A, 1: B};
}

class ChildForward(
    Box<int> $box,
    public positive-int $id,
) extends Base($box->insert<int>(1)) {}

function useHolder(Holder $h): void
{
    $h->owner->ping<int>();
    $h->box->insert<int>(1);
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/PrimaryArity.tphp');

        $lines = explode("\n", $tphp);
        $lineOf = static function (string $needle) use ($lines): int {
            foreach ($lines as $idx => $text) {
                if (str_contains($text, $needle)) {
                    return $idx;
                }
            }

            throw new RuntimeException("Needle not found: {$needle}");
        };

        expect($warnings)->toHaveCount(7)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['range']['start']['line'])->toBe($lineOf('public PlainUser<int> $badParam'))
            ->and($warnings[1]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[1]['range']['start']['line'])->toBe($lineOf('public Pair<int, string, bool>'))
            ->and($warnings[2]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[2]['range']['start']['line'])->toBe($lineOf('new PlainUser<string>()'))
            ->and($warnings[3]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[3]['range']['start']['line'])->toBe($lineOf('new PlainUser<bool>()'))
            ->and($warnings[4]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[4]['message'])->toContain('Box::insert()')
            ->and($warnings[4]['range']['start']['line'])->toBe($lineOf('$box->insert<int>(1)'))
            ->and($warnings[5]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[5]['message'])->toContain('PlainUser::ping()')
            ->and($warnings[5]['range']['start']['line'])->toBe($lineOf('$h->owner->ping<int>()'))
            ->and($warnings[6]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[6]['message'])->toContain('Box::insert()')
            ->and($warnings[6]['range']['start']['line'])->toBe($lineOf('$h->box->insert<int>(1)'))
        ;
    });

    test('TphpStructureChecker checks shadowed templates inside primary constructor defaults and unknown imports on primary-constructor classes', function () {
        $tmpDir = TempWorkspace::create('tphp-primary-struct')->root;

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['PrimaryStruct\\' => 'src/']],
            ]));
            file_put_contents($tmpDir . '/src/UserTypes.tphp', "<?php\n\nnamespace PrimaryStruct;\n\nclass UserTypes\n{\n    type UserId = positive-int;\n}\n");

            $src = <<<'TPHP'
<?php

namespace PrimaryStruct;

class Service<T>(
    public T $item,
    public \Closure $fn = fn<T>(T $x): T => $x,
) {
    import type { UserId, MissingAlias } from UserTypes;
}
TPHP;

            $diags = TphpStructureChecker::check($src, $tmpDir . '/src/Service.tphp', $tmpDir);

            expect($diags)->toHaveCount(2)
                ->and($diags[0]['code'])->toBe('shadowed_template_parameter')
                ->and($diags[0]['range']['start']['line'])->toBe(6)
                ->and($diags[1]['code'])->toBe('unknown_imported_type_alias')
                ->and($diags[1]['message'])->toContain("'MissingAlias'")
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('HoverEnricher renders rich .tphp constructor signatures and promoted properties for primary-constructor classes', function () {
        $tphp = <<<'TPHP'
<?php

namespace Demo;

/**
 * Strongly-typed user DTO.
 *
 * @param positive-int $id Unique user ID
 */
final readonly class User<covariant T of object>(
    public positive-int $id,
    public non-empty-string $name,
    public T $meta,
    public ?non-empty-string $phone = null,
) extends BaseUser($id) implements Auditable<User<T>> {}
TPHP;

        $ctorHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nfinal readonly class User {\n    public function __construct(public int \$id, public string \$name, public mixed \$meta, public ?string \$phone = null);\n}\n```",
        ], $tphp, 'src/User.tphp');

        expect($ctorHover['value'])->toContain('final readonly class User<covariant T of object> extends BaseUser implements Auditable<User<T>> {')
            ->and($ctorHover['value'])->toContain('public function __construct(public positive-int $id, public non-empty-string $name, public T $meta, public ?non-empty-string $phone = null);')
            ->and($ctorHover['value'])->toContain('Strongly-typed user DTO.')
        ;

        $idPropHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nclass User {\n    public int \$id;\n}\n```",
        ], $tphp, 'src/User.tphp');

        expect($idPropHover['value'])->toContain('public positive-int $id;')
            ->and($idPropHover['value'])->toContain('Unique user ID')
        ;

        $metaPropHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nclass User {\n    public mixed \$meta;\n}\n```",
        ], $tphp, 'src/User.tphp');

        expect($metaPropHover['value'])->toContain('final readonly class User<covariant T of object> {')
            ->and($metaPropHover['value'])->toContain('public T $meta;')
        ;
    });

    test('CompletionEnricher detects type positions, unclosed generics, templates, and forward class-body aliases inside primary constructors', function () {
        $posSrc = "<?php\nclass User(\n    public positive-int \$id,\n    public pos\n";
        $prepPos = CompletionEnricher::prepareForCompletion($posSrc, 3, 14);
        expect($prepPos['inTypePosition'])->toBeTrue();

        $genericSrc = "<?php\nclass User(\n    public positive-int \$id,\n    public Box<Do\n";
        $prepGen = CompletionEnricher::prepareForCompletion($genericSrc, 3, 17);
        expect($prepGen['inTypePosition'])->toBeTrue()
            ->and($prepGen['insertedLength'])->toBe(1)
            ->and($prepGen['source'])->toContain('public Box<Do>')
        ;

        $extendsGenSrc = "<?php\nclass Child(public int \$id) extends Base<Do\n";
        $prepExtGen = CompletionEnricher::prepareForCompletion($extendsGenSrc, 1, 43);
        expect($prepExtGen['inTypePosition'])->toBeTrue()
            ->and($prepExtGen['insertedLength'])->toBe(1)
            ->and($prepExtGen['source'])->toContain('extends Base<Do>')
        ;

        $extendsArgsSrc = "<?php\nclass Child(public int \$id) extends Base(\$i\n";
        expect(CompletionEnricher::prepareForCompletion($extendsArgsSrc, 1, 43)['inTypePosition'])->toBeFalse();

        $anonClassSrc = "<?php\n\$o = new class(\$a\n";
        expect(CompletionEnricher::prepareForCompletion($anonClassSrc, 1, 17)['inTypePosition'])->toBeFalse();

        $aliasAndTplSrc = <<<'TPHP'
<?php

class Account<TState>(
    public positive-int $id,
    public 
) {
    type Email = non-empty-string;
}
TPHP;

        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($aliasAndTplSrc, 4, 11);
        $localLabels = array_column(CompletionEnricher::localTypeSymbolCompletions($aliasAndTplSrc, $cursorOffset), 'label');

        expect($localLabels)->toContain('TState')
            ->and($localLabels)->toContain('Email')
        ;
    });

    test('supports semicolon-terminated primary constructors in UnusedTemplateChecker, GenericArityChecker, and HoverEnricher without bleeding into following classes', function () {
        $templateSrc = <<<'TPHP'
<?php

class Box<T>(public T $v);

class EmptyMarker<T>();

class Bad<T>(public int $v);
TPHP;

        $tplWarnings = UnusedTemplateChecker::check($templateSrc);
        expect($tplWarnings)->toHaveCount(1)
            ->and($tplWarnings[0]['code'])->toBe('unused_template_parameter')
            ->and($tplWarnings[0]['message'])->toContain("'T'")
            ->and($tplWarnings[0]['range']['start']['line'])->toBe(6)
        ;

        $aritySrc = <<<'TPHP'
<?php

class Box<T>(public T $v);

class Holder(public Box<int, string> $bad);

function make(): void
{
    new Box<int, string>(1);
}
TPHP;

        $arityWarnings = GenericArityChecker::check($aritySrc, 'src/SemiArity.tphp');
        expect($arityWarnings)->toHaveCount(2)
            ->and($arityWarnings[0]['code'])->toBe('invalid_type_argument_count')
            ->and($arityWarnings[0]['range']['start']['line'])->toBe(4)
            ->and($arityWarnings[1]['code'])->toBe('invalid_type_argument_count')
            ->and($arityWarnings[1]['range']['start']['line'])->toBe(8)
        ;

        $hoverSrc = <<<'TPHP'
<?php

namespace Demo;

final readonly class First(public positive-int $id, public non-empty-string $label);

class Second
{
    public int $leaked = 1;
}
TPHP;

        $ctorHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nfinal readonly class First {\n    public function __construct(public int \$id, public string \$label);\n}\n```",
        ], $hoverSrc, 'src/SemiHover.tphp');

        expect($ctorHover['value'])->toContain('public function __construct(public positive-int $id, public non-empty-string $label);')
            ->and($ctorHover['value'])->not()->toContain('leaked')
        ;

        $propHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace Demo;\nclass First {\n    public int \$id;\n}\n```",
        ], $hoverSrc, 'src/SemiHover.tphp');

        expect($propHover['value'])->toContain('public positive-int $id;')
            ->and($propHover['value'])->not()->toContain('leaked')
        ;
    });
});
