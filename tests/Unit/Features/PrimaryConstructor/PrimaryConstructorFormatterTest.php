<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Features\PrimaryConstructor\PrimaryConstructorFormatter;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

function assertPrimaryCtorFormatted(
    string $input,
    string $expected,
    ?FormatOptions $options = null,
    string $file = 'src/PrimaryCtorFmt.tphp',
): void {
    $formatted = Formatter::format($input, $file, options: $options);

    expect($formatted)->toBe($expected)
        ->and(Formatter::format($formatted, $file, options: $options))->toBe($formatted)
        ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, $file)))->not()->toBeNull()
    ;
}

describe('Formatter & LineWrapper: Primary Constructors', function () {
    test('formats single-line, multiline, generic, empty, and extends Parent(...) primary constructors per PER-CS 3.1', function () {
        $dirty = <<<'TPHP'
<?php

final readonly class Point(public positive-int $x,public positive-int $y){}

final readonly class SingleWithBody(public positive-int $id){
public function id():positive-int{return $this->id;}
}

final readonly class EmptyCtor(){}

final readonly class Box<covariant T of Animal=Dog>(
public T $item,
public list<T> $history=[],
public array{id:positive-int,label?:non-empty-string} $meta=['id'=>1],
)
{}

final class AdminUser<T>(
positive-int $id,
public T $role,
public positive-int|null $level=null,
)extends BaseUser<T>(id:$id,flags:$a|$b)implements Auditable<T>,\Countable
{
public function count():int{return 1;}
}

final class MultilineForward(public positive-int $id)extends BaseUser(
$id,
'default',
)
{
public function ok():bool{return true;}
}
TPHP;

        $expected = <<<'TPHP'
<?php

final readonly class Point(public positive-int $x, public positive-int $y) {}

final readonly class SingleWithBody(public positive-int $id)
{
    public function id(): positive-int
    {
        return $this->id;
    }
}

final readonly class EmptyCtor() {}

final readonly class Box<covariant T of Animal = Dog>(
    public T $item,
    public list<T> $history = [],
    public array{id: positive-int, label?: non-empty-string} $meta = ['id' => 1],
) {}

final class AdminUser<T>(
    positive-int $id,
    public T $role,
    public positive-int|null $level = null,
) extends BaseUser<T>(id: $id, flags: $a | $b) implements Auditable<T>, \Countable
{
    public function count(): int
    {
        return 1;
    }
}

final class MultilineForward(public positive-int $id) extends BaseUser(
    $id,
    'default',
) {
    public function ok(): bool
    {
        return true;
    }
}

TPHP;

        assertPrimaryCtorFormatted($dirty, $expected, file: 'src/PrimaryBasics.tphp');
    });

    test('formats PHP 8.4 hooks, asymmetric visibility, attributes, closure defaults, and anonymous class defaults inside primary constructors', function () {
        $dirty = <<<'TPHP'
<?php

class Account(
#[NotBlank]
public private(set) non-empty-string $email,
public positive-int $inline=1{get=>$this->inline;},
public positive-int $age=1{
set(int|string $v){
$this->age=max(1,(int)$v);
}
},
public Closure $cb=function(int $x):int{
return $x+1;
},
public object $anon=new class{
public int $n=1;
},
)
{
public function email():non-empty-string{return $this->email;}
}
TPHP;

        $expected = <<<'TPHP'
<?php

class Account(
    #[NotBlank]
    public private(set) non-empty-string $email,
    public positive-int $inline = 1 { get => $this->inline; },
    public positive-int $age = 1 {
        set(int|string $v) {
            $this->age = max(1, (int) $v);
        }
    },
    public Closure $cb = function (int $x): int {
        return $x + 1;
    },
    public object $anon = new class {
        public int $n = 1;
    },
) {
    public function email(): non-empty-string
    {
        return $this->email;
    }
}

TPHP;

        assertPrimaryCtorFormatted($dirty, $expected, file: 'src/PrimaryHooks.tphp');
    });

    test('LineWrapper wraps long single-line generic and non-generic primary constructors at max_line_length and pulls Allman braces to ) {', function () {
        $src = <<<'TPHP'
<?php

final readonly class User(public positive-int $id, public non-empty-string $name, public array<string, positive-int> $scores, public ?non-empty-string $phone = null)
{
    public function label(): non-empty-string
    {
        return $this->name;
    }
}

final readonly class GenericDto<covariant T of object>(public T $item, public array<string, list<T>> $buckets, public non-empty-string $label = 'default') {}
TPHP;

        $expected = <<<'TPHP'
<?php

final readonly class User(
    public positive-int $id,
    public non-empty-string $name,
    public array<string, positive-int> $scores,
    public ?non-empty-string $phone = null,
) {
    public function label(): non-empty-string
    {
        return $this->name;
    }
}

final readonly class GenericDto<covariant T of object>(
    public T $item,
    public array<string, list<T>> $buckets,
    public non-empty-string $label = 'default',
) {}

TPHP;

        assertPrimaryCtorFormatted($src, $expected, new FormatOptions(maxLineLength: 100), 'src/PrimaryWrap.tphp');

        $unwrapped = Formatter::format($src, 'src/PrimaryWrap.tphp', options: new FormatOptions(maxLineLength: false));
        expect($unwrapped)->toContain('final readonly class User(public positive-int $id, public non-empty-string $name, public array<string, positive-int> $scores, public ?non-empty-string $phone = null)')
            ->and($unwrapped)->toContain("final readonly class GenericDto<covariant T of object>(public T \$item, public array<string, list<T>> \$buckets, public non-empty-string \$label = 'default') {}")
        ;
    });

    test('sort_properties and sort_methods sort body members without reordering primary constructor parameters', function () {
        $dirty = <<<'TPHP'
<?php

class Order(
    private positive-int $internalId,
    public non-empty-string $code,
) {
    private int $privProp = 1;

    public int $pubProp = 2;

    private function helper(): void {}

    public function run(): void {}
}
TPHP;

        $options = new FormatOptions(
            sortMethods: ['public', 'protected', 'private'],
            sortProperties: ['public', 'protected', 'private'],
        );

        $formatted = Formatter::format($dirty, 'src/PrimarySort.tphp', options: $options);

        expect($formatted)->toContain("class Order(\n    private positive-int \$internalId,\n    public non-empty-string \$code,\n) {")
            ->and((int) strpos($formatted, 'public int $pubProp = 2;'))
            ->toBeLessThan((int) strpos($formatted, 'private int $privProp = 1;'))
            ->and((int) strpos($formatted, 'public function run(): void {}'))
            ->toBeLessThan((int) strpos($formatted, 'private function helper(): void {}'))
            ->and(Formatter::format($formatted, 'src/PrimarySort.tphp', options: $options))->toBe($formatted)
        ;
    });

    test('primary_constructor_brace defaults to auto (new line after extends/implements) and supports new_line and same_line overrides', function () {
        $controller = <<<'TPHP'
<?php

final class BlogController(
    private readonly PostRepository $postRepository,
    private readonly PostExporter $postExporter,
) extends AbstractController
{
    #[Route('/', name: 'blog_index', methods: ['GET'])]
    public function index(): Response
    {
        return new Response();
    }
}
TPHP;

        // Default ('auto'): keeps `{` on a new line after extends/implements
        assertPrimaryCtorFormatted($controller, $controller . "\n", file: 'src/BlogController.tphp');

        // Default ('auto') also moves same-line `extends AbstractController {` onto a new line
        $controllerSameLine = str_replace("extends AbstractController\n{", 'extends AbstractController {', $controller);
        assertPrimaryCtorFormatted($controllerSameLine, $controller . "\n", file: 'src/BlogControllerSame.tphp');

        // Override ('same_line'): preserves the old behavior (`extends AbstractController {`)
        assertPrimaryCtorFormatted(
            $controller,
            $controllerSameLine . "\n",
            new FormatOptions(primaryConstructorBrace: 'same_line'),
            'src/BlogControllerLegacy.tphp',
        );

        // Long single-line primary ctor + extends wrapped by LineWrapper under 'auto' keeps `{` on a new line
        $longExtends = <<<'TPHP'
<?php

final class LongBlogController(private readonly PostRepository $postRepository, private readonly PostExporter $postExporter) extends AbstractController
{
    public function index(): void {}
}
TPHP;
        $longExtendsExpected = <<<'TPHP'
<?php

final class LongBlogController(
    private readonly PostRepository $postRepository,
    private readonly PostExporter $postExporter,
) extends AbstractController
{
    public function index(): void {}
}

TPHP;
        assertPrimaryCtorFormatted(
            $longExtends,
            $longExtendsExpected,
            new FormatOptions(maxLineLength: 100),
            'src/LongBlogController.tphp',
        );

        // Override ('new_line'): puts `{` on a new line even without extends/implements, keeps empty `{}` inline
        $plain = <<<'TPHP'
<?php

final readonly class Account(
    public positive-int $id,
    public non-empty-string $name,
) {
    public function id(): positive-int
    {
        return $this->id;
    }
}

final readonly class EmptyPair(
    public positive-int $a,
    public positive-int $b,
) {}

final readonly class LongPlain(public positive-int $id, public non-empty-string $name, public array<string, positive-int> $scores) {
    public function ok(): bool
    {
        return true;
    }
}
TPHP;
        $plainNewLine = <<<'TPHP'
<?php

final readonly class Account(
    public positive-int $id,
    public non-empty-string $name,
)
{
    public function id(): positive-int
    {
        return $this->id;
    }
}

final readonly class EmptyPair(
    public positive-int $a,
    public positive-int $b,
) {}

final readonly class LongPlain(
    public positive-int $id,
    public non-empty-string $name,
    public array<string, positive-int> $scores,
)
{
    public function ok(): bool
    {
        return true;
    }
}

TPHP;
        assertPrimaryCtorFormatted(
            $plain,
            $plainNewLine,
            new FormatOptions(maxLineLength: 100, primaryConstructorBrace: 'new_line'),
            'src/PlainNewLine.tphp',
        );

        // Config normalization & cacheHash differentiation
        $defaults = FormatOptions::defaultConfigArray();
        expect(FormatOptions::normalizeConfigArray($defaults, ['primary_constructor_brace' => ' SAME_LINE '])['primary_constructor_brace'])
            ->toBe('same_line')
            ->and(FormatOptions::normalizeConfigArray($defaults, ['primary_constructor_brace' => 'new_line'])['primary_constructor_brace'])
            ->toBe('new_line')
            ->and(FormatOptions::normalizeConfigArray($defaults, ['primary_constructor_brace' => 'invalid'])['primary_constructor_brace'])
            ->toBe('auto')
            ->and((new FormatOptions(primaryConstructorBrace: 'auto'))->cacheHash())
            ->not()->toBe((new FormatOptions(primaryConstructorBrace: 'same_line'))->cacheHash())
            ->and((new FormatOptions(primaryConstructorBrace: 'auto'))->cacheHash())
            ->not()->toBe((new FormatOptions(primaryConstructorBrace: 'new_line'))->cacheHash())
        ;
    });

    test('preserves semicolon-terminated primary constructors with tight spacing before ; and blank line before following declarations', function () {
        $dirty = <<<'TPHP'
<?php

final readonly class Point(public positive-int $x ,public positive-int $y) ;
final class EmptyBox() ;
class Child(positive-int $id,public non-empty-string $name)extends Base($id)implements \JsonSerializable ;
final readonly class Braced(public positive-int $z){}
$after = new Point(1,2);
TPHP;

        $expected = <<<'TPHP'
<?php

final readonly class Point(public positive-int $x, public positive-int $y);

final class EmptyBox();

class Child(positive-int $id, public non-empty-string $name) extends Base($id) implements \JsonSerializable;

final readonly class Braced(public positive-int $z) {}

$after = new Point(1, 2);

TPHP;

        assertPrimaryCtorFormatted($dirty, $expected, file: 'src/PrimarySemi.tphp');

        $longSemi = <<<'TPHP'
<?php

final readonly class LongUserDto(public positive-int $id, public non-empty-string $name, public array<string, positive-int> $scores, public ?non-empty-string $phone = null);
TPHP;

        $longSemiExpected = <<<'TPHP'
<?php

final readonly class LongUserDto(
    public positive-int $id,
    public non-empty-string $name,
    public array<string, positive-int> $scores,
    public ?non-empty-string $phone = null,
);

TPHP;

        assertPrimaryCtorFormatted($longSemi, $longSemiExpected, new FormatOptions(maxLineLength: 100), 'src/PrimarySemiWrap.tphp');
    });

    test('primary_constructor_body supports preserve (default), semicolon, and braces with comment safety and exact target scoping', function () {
        // Config normalization, cacheHash(), and immutable copy forwarding
        $defaults = FormatOptions::defaultConfigArray();
        expect($defaults['primary_constructor_body'])->toBe('preserve')
            ->and(FormatOptions::normalizeConfigArray($defaults, ['primary_constructor_body' => ' SEMICOLON '])['primary_constructor_body'])
            ->toBe('semicolon')
            ->and(FormatOptions::normalizeConfigArray($defaults, ['primary_constructor_body' => 'braces'])['primary_constructor_body'])
            ->toBe('braces')
            ->and(FormatOptions::normalizeConfigArray($defaults, ['primary_constructor_body' => 'invalid'])['primary_constructor_body'])
            ->toBe('preserve')
        ;

        $preserveOpts = new FormatOptions(primaryConstructorBody: 'preserve', sortImports: 'alpha', sortMethods: ['public']);
        $semiOpts = new FormatOptions(primaryConstructorBody: 'semicolon');
        $bracesOpts = new FormatOptions(primaryConstructorBody: 'braces');

        expect($preserveOpts->cacheHash())->not()->toBe($semiOpts->cacheHash())
            ->and($preserveOpts->cacheHash())->not()->toBe($bracesOpts->cacheHash())
            ->and($semiOpts->cacheHash())->not()->toBe($bracesOpts->cacheHash())
            ->and($semiOpts->withIndentOverrides(tabSize: 2)->primaryConstructorBody)->toBe('semicolon')
            ->and($preserveOpts->withoutImportSorting()->primaryConstructorBody)->toBe('preserve')
            ->and($semiOpts->withIndentOverrides(tabSize: 2)->withoutRangeUnsafeTransforms()->primaryConstructorBody)->toBe('semicolon')
            ->and((new FormatOptions(primaryConstructorBody: 'braces', sortImports: 'alpha'))->withoutImportSorting()->primaryConstructorBody)->toBe('braces')
            ->and((new FormatOptions(primaryConstructorBody: 'braces', sortMethods: ['public']))->withoutRangeUnsafeTransforms()->primaryConstructorBody)->toBe('braces')
        ;

        // Default ('preserve') leaves both forms untouched
        $mixed = <<<'TPHP'
<?php

class Braced(public positive-int $x) {}

class Semi(public positive-int $y);

TPHP;
        assertPrimaryCtorFormatted($mixed, $mixed, file: 'src/PrimaryBodyPreserve.tphp');

        // 'semicolon': collapses empty {} on primary ctor classes, keeps comments & non-targets untouched
        $semiInput = <<<'TPHP'
<?php

final readonly class Point(public positive-int $x, public positive-int $y) {}
class Spaced(public positive-int $x) {   }
class Multiline(public positive-int $x)
{
}
class Box<T>(public T $v) {}
class Child(positive-int $id) extends Base($id) implements \JsonSerializable {}
class InlineComment(public positive-int $id) { /* keep */ }
class LineComment(public positive-int $id) {
    // keep
}
class HeaderComment(public positive-int $id) // keep
{}
class HeaderBlockComment(public positive-int $id) /* keep */ {}
class NonEmpty(public positive-int $id)
{
    public function id(): positive-int
    {
        return $this->id;
    }
}
class OuterWithAnon(public object $anon = new class(1) {}) {}
class PlainEmpty {}
$a = new class(1) {};
$b = new readonly class(1) {};
$c = new #[SomeAttr] class(1) {};
$cls = Foo::class;
$m = $obj->class();
TPHP;

        $semiExpected = <<<'TPHP'
<?php

final readonly class Point(public positive-int $x, public positive-int $y);

class Spaced(public positive-int $x);

class Multiline(public positive-int $x);

class Box<T>(public T $v);

class Child(positive-int $id) extends Base($id) implements \JsonSerializable;

class InlineComment(public positive-int $id)
{ /* keep */
}

class LineComment(public positive-int $id)
{
    // keep
}

class HeaderComment(public positive-int $id) // keep
;

class HeaderBlockComment(public positive-int $id) /* keep */;

class NonEmpty(public positive-int $id)
{
    public function id(): positive-int
    {
        return $this->id;
    }
}

class OuterWithAnon(public object $anon = new class(1) {});

class PlainEmpty {}

$a = new class(1) {};
$b = new readonly class(1) {};
$c = new #[SomeAttr] class(1) {};
$cls = Foo::class;
$m = $obj->class();

TPHP;

        assertPrimaryCtorFormatted(
            $semiInput,
            $semiExpected,
            new FormatOptions(primaryConstructorBody: 'semicolon', primaryConstructorBrace: 'new_line'),
            'src/PrimaryBodySemi.tphp',
        );

        // 'semicolon' composes with LineWrapper at max_line_length
        $longBraced = <<<'TPHP'
<?php

final readonly class LongUserDto(public positive-int $id, public non-empty-string $name, public array<string, positive-int> $scores, public ?non-empty-string $phone = null) {}
TPHP;
        $longBracedExpected = <<<'TPHP'
<?php

final readonly class LongUserDto(
    public positive-int $id,
    public non-empty-string $name,
    public array<string, positive-int> $scores,
    public ?non-empty-string $phone = null,
);

TPHP;
        assertPrimaryCtorFormatted(
            $longBraced,
            $longBracedExpected,
            new FormatOptions(maxLineLength: 100, primaryConstructorBody: 'semicolon'),
            'src/PrimaryBodySemiWrap.tphp',
        );

        // 'braces': converts ; -> {} and composes with primary_constructor_brace
        $bracesInput = <<<'TPHP'
<?php

final readonly class Point(public positive-int $x, public positive-int $y);
final class EmptyBox();
class Box<T>(public T $v);
class Child(positive-int $id) extends Base($id) implements \JsonSerializable;
class HeaderComment(public positive-int $id) // keep
;
class HeaderBlockComment(public positive-int $id) /* keep */;
TPHP;

        $bracesExpected = <<<'TPHP'
<?php

final readonly class Point(public positive-int $x, public positive-int $y) {}

final class EmptyBox() {}

class Box<T>(public T $v) {}

class Child(positive-int $id) extends Base($id) implements \JsonSerializable {}

class HeaderComment(public positive-int $id) // keep
{}

class HeaderBlockComment(public positive-int $id) /* keep */ {}

TPHP;

        assertPrimaryCtorFormatted(
            $bracesInput,
            $bracesExpected,
            new FormatOptions(primaryConstructorBody: 'braces', primaryConstructorBrace: 'new_line'),
            'src/PrimaryBodyBraces.tphp',
        );

        // Direct unit calls
        $unitBraced = "<?php\nclass A(public int \$x) {}\n";
        $unitSemi = "<?php\nclass A(public int \$x);\n";
        expect(PrimaryConstructorFormatter::normalizeBody($unitBraced, 'preserve'))->toBe($unitBraced)
            ->and(PrimaryConstructorFormatter::normalizeBody($unitBraced, 'semicolon'))->toBe($unitSemi)
            ->and(PrimaryConstructorFormatter::normalizeBody($unitSemi, 'braces'))->toBe($unitBraced)
        ;
    });
});
