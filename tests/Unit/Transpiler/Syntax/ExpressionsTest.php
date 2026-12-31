<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

describe('Transpiler: Expressions, Typed Locals & Call-Site Generics', function () {
    test('transpiles typed locals, statement-level new, inline new, and bare new without parens', function () {
        $tphp = <<<'TPHP'
<?php

function run(): void
{
    positive-int $x = 1;
    Box<int> $b = new Box(1);
    $c = new Box<int>(1);
    $d = new Box<int>(1)->unwrap();
    foo(new Box<int>(1));
    new Box<int>;
    $nested = new Box<int>(new Inner<non-empty-string>('ok'));
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Exprs.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var positive-int $x */ $x = 1;')
            ->and($php)->toContain('/** @var Box<int> $b */ $b = new Box(1);')
            ->and($php)->toContain('/** @var Box<int> $c */ $c = new Box(1);')
            ->and($php)->toContain('$d = (/** @var Box<int> */ new Box(1))->unwrap();')
            ->and($php)->toContain('foo(/** @var Box<int> */ new Box(1));')
            ->and($php)->toContain('/** @var Box<int> */ new Box;')
            ->and($php)->toContain('/** @var Box<int> $nested */ $nested = new Box(/** @var Inner<non-empty-string> */ new Inner(\'ok\'));')
        ;
    });

    test('transpiles direct, wildcard, method, nullsafe, static, closure, chained, and combined call-site generics', function () {
        $tphp = <<<'TPHP'
<?php

function run(mixed $dogs, Closure $closure): void
{
    emptyBox<Dog>();
    makePair<int, *>(1, 999);
    $dogs->map<string>($fn);
    $dogs?->map<string>($fn);
    SplFixedArray::fromArray<Dog>($xs);
    $closure<string>('a');
    Box<Dog> $b = emptyBox<Dog>();
    $chained = $dogs->map<string>($fn)->filter<non-empty-string>($pred);
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Calls.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @template-bind <Dog> */ emptyBox();')
            ->and($php)->toContain('/** @template-bind <int, *> */ makePair(1, 999);')
            ->and($php)->toContain('$dogs-> /** @template-bind <string> */ map($fn);')
            ->and($php)->toContain('$dogs?-> /** @template-bind <string> */ map($fn);')
            ->and($php)->toContain('SplFixedArray:: /** @template-bind <Dog> */ fromArray($xs);')
            ->and($php)->toContain('/** @template-bind <string> */ $closure(\'a\');')
            ->and($php)->toContain('/** @var Box<Dog> $b @template-bind <Dog> */ $b = emptyBox();')
            ->and($php)->toContain('$chained = $dogs-> /** @template-bind <string> */ map($fn)-> /** @template-bind <non-empty-string> */ filter($pred);')
        ;
    });

    test('supports typed locals in switch/case, arrow bodies with templates, new static<T>, and parameter default new', function () {
        $tphp = <<<'TPHP'
<?php

class Factory<T>
{
    public function __construct(
        public Box<int> $box = new Box<int>(1),
    ) {}

    public static function create<U>(U $value): static
    {
        $make = <V>(V $v): Box<V> => new Box<V>($v);

        switch ($value) {
            case 1:
                positive-int $n = 1;
                break;
            default:
                non-empty-string $s = 'x';
        }

        return new static<U>($value);
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Factory.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('public Box $box = /** @var Box<int> */ new Box(1),')
            ->and($php)->toContain('/** @template V @param V $v @return Box<V> */ fn (mixed $v): Box => /** @var Box<V> */ new Box($v);')
            ->and($php)->toContain('/** @var positive-int $n */ $n = 1;')
            ->and($php)->toContain('/** @var non-empty-string $s */ $s = \'x\';')
            ->and($php)->toContain('return /** @var static<U> */ new static($value);')
        ;
    });

    test('leaves spaced and compact PHP comparisons and statement keywords completely untouched', function () {
        $tphp = <<<'TPHP'
<?php

function compare(int $a, int $b, int $c): bool
{
    static $counter = 0;
    $spaced = $a < B && C > ($b);
    $compact = $a<B && $c>D;
    $legacyNeq = $a<>($b);
    $constNeq = FOO<>($b);
    $ternary = $a > 0 ? $b = 1 : $c = 2;

    return $spaced || $compact || $legacyNeq;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Compare.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('static $counter = 0;')
            ->and($php)->toContain('$spaced = $a < B && C > ($b);')
            ->and($php)->toContain('$compact = $a<B && $c>D;')
            ->and($php)->toContain('$legacyNeq = $a<>($b);')
            ->and($php)->toContain('$constNeq = FOO<>($b);')
            ->and($php)->toContain('$ternary = $a > 0 ? $b = 1 : $c = 2;')
            ->and($php)->not()->toContain('@template-bind')
            ->and($php)->not()->toContain('@var')
        ;
    });

    test('rejects forbidden turbofish ::<...> and empty <> on new and call-site generics', function () {
        expect(static fn () => Transpiler::transpile("<?php\nfoo::<int>(1);", 'src/Turbo.tphp'))
            ->toThrow(TranspileError::class, 'Turbofish syntax')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nCls::make::<int>(1);", 'src/Turbo.tphp'))
            ->toThrow(TranspileError::class, 'Turbofish syntax')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nnew Box<>();", 'src/EmptyNew.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nemptyBox<>();", 'src/EmptyCall.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\$obj->map<>();", 'src/EmptyMethod.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nCls::fromArray<>(1, 2);", 'src/EmptyStatic.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfoo<>('hello');", 'src/EmptySingleArgCall.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\$obj->map<>(\$fn);", 'src/EmptySingleArgMethod.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nCls::create<>('hi');", 'src/EmptySingleArgStatic.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\$fn<>(bar: 'hi');", 'src/EmptyNamedArg.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\$fn<>(...);", 'src/EmptyFcc.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nnew Box<>('hello');", 'src/EmptySingleArgNew.tphp'))
            ->toThrow(TranspileError::class, 'cannot be empty')
        ;
    });

    test('transpiles uninitialized typed local variable declarations to no-op @var statements', function () {
        $tphp = <<<'TPHP'
<?php

int $number;
$number = 42;
positive-int $a, $b;
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Uninit.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var int $number */ null;')
            ->and($php)->toContain('$number = 42;')
            ->and($php)->toContain('/** @var positive-int $a @var positive-int $b */ null;')
        ;
    });

    test('rejects unknown hyphenated types in typed locals and call sites while leaving constant subtraction untouched', function () {
        expect(static fn () => Transpiler::transpile("<?php\nfunction foo(class-strin<stdClass> \$className) {}\n", 'index.tphp'))
            ->toThrow(TranspileError::class, "did you mean 'class-string'?")
        ;

        expect(static fn () => Transpiler::transpile("<?php\npositive-innt \$x = 1;\n", 'index.tphp'))
            ->toThrow(TranspileError::class, "did you mean 'positive-int'?")
        ;

        expect(static fn () => Transpiler::transpile("<?php\nclass-strin \$name;\n", 'index.tphp'))
            ->toThrow(TranspileError::class, "did you mean 'class-string'?")
        ;

        expect(static fn () => Transpiler::transpile("<?php\nemptyBox<positive-innt>();\n", 'index.tphp'))
            ->toThrow(TranspileError::class, "did you mean 'positive-int'?")
        ;

        $subtraction = "<?php\nFOO-BAR;\n\$cmp = \$a<b-c && \$d>(\$e);\n";
        $php = Transpiler::transpile($subtraction, 'math.tphp');

        expect($php)->toContain('FOO-BAR;')
            ->and($php)->toContain('$cmp = $a<b-c && $d>($e);')
        ;
    });

    test('transpiles class-string/interface-string/static-closure typed locals while leaving return-FOO untouched', function () {
        $validKeywordLocals = "<?php\nclass-string \$cls = Foo::class;\ninterface-string \$iface = Countable::class;\nstatic-closure \$cb = static fn () => 1;\nfunction neg(): int { return-FOO; }\n";
        $validOut = Transpiler::transpile($validKeywordLocals, 'kw_locals.tphp');

        expect($validOut)->toContain('/** @var class-string $cls */ $cls = Foo::class;')
            ->and($validOut)->toContain('/** @var interface-string $iface */ $iface = Countable::class;')
            ->and($validOut)->toContain('/** @var static-closure $cb */ $cb = static fn () => 1;')
            ->and($validOut)->toContain('return-FOO;')
        ;
    });

    test('parenthesizes dereferenced generic new and direct calls so Phase 2 attaches contracts to the inner node', function () {
        $tphp = <<<'TPHP'
<?php

function run(Closure $make): void
{
    $a = new Box<Dog>(new Dog('Rex'))->get();
    $b = new Box<int>->unwrap();
    $c = (new Box<int>(1))->unwrap();
    emptyBox<Dog>()->add(new Car());
    $make<Dog>()->add(new Car());
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Chained.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('$a = (/** @var Box<Dog> */ new Box(new Dog(\'Rex\')))->get();')
            ->and($php)->toContain('$b = (/** @var Box<int> */ new Box)->unwrap();')
            ->and($php)->toContain('$c = (/** @var Box<int> */ new Box(1))->unwrap();')
            ->and($php)->toContain('(/** @template-bind <Dog> */ emptyBox())->add(new Car());')
            ->and($php)->toContain('(/** @template-bind <Dog> */ $make())->add(new Car());')
        ;
    });

    test('transpiles generic first-class callables and PHP 8.5 pipe pipelines with 1-to-1 lines', function () {
        $tphp = <<<'TPHP'
<?php

function run(Box $box, Closure $fn): void
{
    $f = id<positive-int>(...);
    Closure $typed = id<positive-int>(...);
    $c = $fn<non-empty-string>(...);
    $m = $box->map<string>(...);
    $s = Collection::from<User>(...);
    $complex = makeBox<int>()->map<string>(...);
    $newChain = new Box<int>(1)->map<string>(...);
    $kwMethod = $obj->list()->map<string>(...);
    $piped = '42'
        |> trim(...)
        |> parse<positive-int>(...)
        |> $box->wrap<positive-int>(...);
    $pipedNew = new Box<Dog>(new Dog()) |> consume(...);
    $pipedCall = emptyBox<Dog>() |> consume(...);
}

function retExpr(mixed $a): Closure
{
    return ($a)->map<string>(...);
}

class Mapper
{
    public function make(): Closure
    {
        return $this->map<string>(...);
    }

    public static function makeStatic(): Closure
    {
        return self::from<string>(...);
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/PipesAndFcc.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('$f = (static fn (mixed ...$__tphpArgs): mixed => /** @template-bind <positive-int> */ id(...$__tphpArgs));')
            ->and($php)->toContain('/** @var Closure $typed */ $typed = (static fn (mixed ...$__tphpArgs): mixed => /** @template-bind <positive-int> */ id(...$__tphpArgs));')
            ->and($php)->toContain('$c = (static fn (mixed ...$__tphpArgs): mixed => /** @template-bind <non-empty-string> */ $fn(...$__tphpArgs));')
            ->and($php)->toContain('$m = (static fn (mixed ...$__tphpArgs): mixed => $box-> /** @template-bind <string> */ map(...$__tphpArgs));')
            ->and($php)->toContain('$s = (static fn (mixed ...$__tphpArgs): mixed => Collection:: /** @template-bind <User> */ from(...$__tphpArgs));')
            ->and($php)->toContain('$complex = (static fn (mixed $__tphpRecv): \Closure => static fn (mixed ...$__tphpArgs): mixed => $__tphpRecv-> /** @template-bind <string> */ map(...$__tphpArgs))((/** @template-bind <int> */ makeBox()));')
            ->and($php)->toContain('$newChain = (static fn (mixed $__tphpRecv): \Closure => static fn (mixed ...$__tphpArgs): mixed => $__tphpRecv-> /** @template-bind <string> */ map(...$__tphpArgs))((/** @var Box<int> */ new Box(1)));')
            ->and($php)->toContain('$kwMethod = (static fn (mixed $__tphpRecv): \Closure => static fn (mixed ...$__tphpArgs): mixed => $__tphpRecv-> /** @template-bind <string> */ map(...$__tphpArgs))($obj->list());')
            ->and($php)->toContain('|> (static fn (mixed ...$__tphpArgs): mixed => /** @template-bind <positive-int> */ parse(...$__tphpArgs))')
            ->and($php)->toContain('|> (static fn (mixed ...$__tphpArgs): mixed => $box-> /** @template-bind <positive-int> */ wrap(...$__tphpArgs));')
            ->and($php)->toContain('$pipedNew = (/** @var Box<Dog> */ new Box(new Dog())) |> consume(...);')
            ->and($php)->toContain('$pipedCall = (/** @template-bind <Dog> */ emptyBox()) |> consume(...);')
            ->and($php)->toContain('return (static fn (mixed $__tphpRecv): \Closure => static fn (mixed ...$__tphpArgs): mixed => $__tphpRecv-> /** @template-bind <string> */ map(...$__tphpArgs))(($a));')
            ->and($php)->toContain('return (fn (mixed ...$__tphpArgs): mixed => $this-> /** @template-bind <string> */ map(...$__tphpArgs));')
            ->and($php)->toContain('return (static fn (mixed ...$__tphpArgs): mixed => self:: /** @template-bind <string> */ from(...$__tphpArgs));')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\$x = \$box?->map<string>(...);\n", 'bad.tphp'))
            ->toThrow(TranspileError::class, 'Nullsafe operator `?->` cannot be used with first-class callable syntax')
        ;
    });

    test('parenthesizes immediately invoked generic new expressions', function () {
        $tphp = <<<'TPHP'
<?php

function run(): void
{
    $a = new Invokable<int>(1)(42);
    $b = new Invokable<int>()();
    $c = (new Invokable<int>(1))(42);
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/InvokeNew.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('$a = (/** @var Invokable<int> */ new Invokable(1))(42);')
            ->and($php)->toContain('$b = (/** @var Invokable<int> */ new Invokable())();')
            ->and($php)->toContain('$c = (/** @var Invokable<int> */ new Invokable(1))(42);')
        ;
    });

    test('rejects unclosed generic call sites with unambiguous type keywords while preserving compact PHP comparisons', function () {
        expect(static fn () => Transpiler::transpile("<?php\nfoo<string([1, 2, 3, 4, 5]);\n", 'src/UnclosedCall.tphp'))
            ->toThrow(TranspileError::class, 'Expected `,` or `>` in generic argument list')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\$obj->map<string(\$fn);\n", 'src/UnclosedMethod.tphp'))
            ->toThrow(TranspileError::class, 'Expected `,` or `>` in generic argument list')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nCls::make<positive-int(\$x);\n", 'src/UnclosedStatic.tphp'))
            ->toThrow(TranspileError::class, 'Expected `,` or `>` in generic argument list')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfoo<int, string([1, 2]);\n", 'src/UnclosedMulti.tphp'))
            ->toThrow(TranspileError::class, 'Expected `,` or `>` in generic argument list')
        ;

        $comparisons = "<?php\n\$x = \$a<B && \$c>D;\n\$y = \$a<getItems([1, 2]);\nbar(\$a<int, \$b);\n\$z = \$a < string([1]);\n";
        expect(Transpiler::transpile($comparisons, 'src/Cmp.tphp'))->toContain('$x = $a<B && $c>D;')
            ->and(Transpiler::transpile($comparisons, 'src/Cmp.tphp'))->toContain('$y = $a<getItems([1, 2]);')
            ->and(Transpiler::transpile($comparisons, 'src/Cmp.tphp'))->toContain('bar($a<int, $b);')
            ->and(Transpiler::transpile($comparisons, 'src/Cmp.tphp'))->toContain('$z = $a < string([1]);')
        ;
    });

    test('rejects empty <> and < > on typed local declarations and reports them as tolerant/LSP diagnostics', function () {
        foreach (
            [
                "<?php\nBox<> \$box = new Box<int>();\n",
                "<?php\nBox< > \$box = new Box<int>();\n",
                "<?php\nBox<> \$box;\n",
                "<?php\nlist<Box<>> \$items = [];\n",
                "<?php\n?Box<> \$maybe = null;\n",
                "<?php\nClosure<>(): void \$cb = fn () => null;\n",
            ] as $badLocal
        ) {
            expect(static fn () => Transpiler::transpile($badLocal, 'src/EmptyLocal.tphp'))
                ->toThrow(TranspileError::class, 'cannot be empty')
            ;

            $res = TypePHP\Lang\Lang::transpileWithMap($badLocal, 'src/EmptyLocal.tphp', tolerant: true, lspMode: true);
            expect($res->hasErrors())->toBeTrue()
                ->and($res->diagnostics[0]->getLine())->toBe(2)
                ->and($res->diagnostics[0]->getMessage())->toContain('cannot be empty')
            ;
        }
    });

    test('rejects generic type arguments on instanceof with a clear TranspileError while leaving plain instanceof and spaced comparisons untouched', function () {
        foreach (
            [
                "<?php\n\$ok = \$box instanceof Box<Dog>;\n",
                "<?php\nif (\$box instanceof \\App\\Box<int, string>) {}\n",
                "<?php\n\$ok = \$box instanceof self<T>;\n",
                "<?php\n\$ok = \$box instanceof static<int>;\n",
                "<?php\n\$ok = \$box instanceof Box<>;\n",
            ] as $bad
        ) {
            expect(static fn () => Transpiler::transpile($bad, 'src/Instanceof.tphp'))
                ->toThrow(TranspileError::class, 'not supported on `instanceof`')
            ;

            $res = TypePHP\Lang\Lang::transpileWithMap($bad, 'src/Instanceof.tphp', tolerant: true, lspMode: true);
            expect($res->hasErrors())->toBeTrue()
                ->and($res->diagnostics[0]->getLine())->toBe(2)
                ->and($res->diagnostics[0]->getMessage())->toContain('not supported on `instanceof`')
            ;
        }

        $valid = "<?php\n\$a = \$box instanceof Box;\n\$b = \$box instanceof \$cls;\n\$c = \$box instanceof Box < \$limit;\n";
        $php = Transpiler::transpile($valid, 'src/InstanceofValid.tphp');

        expect($php)->toContain('$a = $box instanceof Box;')
            ->and($php)->toContain('$b = $box instanceof $cls;')
            ->and($php)->toContain('$c = $box instanceof Box < $limit;')
        ;
    });

    test('does not clobber explicit typed variable or parameter contracts on `$var = new Box<Other>()` reassignments while preserving untyped inference', function () {
        $tphp = <<<'TPHP'
<?php

function firstUntyped(): void
{
    $inferred = new Box<int>(1);
    $inferred = new Box<string>('ok');
}

function explicitLocalAndRef(): void
{
    Box<Dog> $dogBox = new Box<Dog>(new Dog('Rex'));
    $dogBox = new Box<Cat>(new Cat('Whiskers'));

    Box<Dog> $uninit;
    $uninit = new Box<Cat>(new Cat('Luna'));

    $ref =& $dogBox;
    $ref = new Box<Cat>(new Cat('Mittens'));

    Box<Cat> $explicitRedecl = new Box<Cat>(new Cat('Shadow'));
}

function explicitParam(Box<Dog> $param): void
{
    $param = new Box<Cat>(new Cat('Nori'));
}

function closureScopes(): void
{
    Box<Dog> $outer = new Box<Dog>(new Dog('Bolt'));

    $byVal = function () use ($outer): void {
        $outer = new Box<Cat>(new Cat('Copy'));
    };

    $byRef = function () use (&$outer): void {
        $outer = new Box<Cat>(new Cat('Ref'));
    };
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/TypedVarReassign.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('/** @var Box<int> $inferred */ $inferred = new Box(1);')
            ->and($php)->toContain('/** @var Box<string> $inferred */ $inferred = new Box(\'ok\');')
            ->and($php)->toContain('$dogBox = /** @var Box<Cat> */ new Box(new Cat(\'Whiskers\'));')
            ->and($php)->toContain('$uninit = /** @var Box<Cat> */ new Box(new Cat(\'Luna\'));')
            ->and($php)->toContain('$ref = /** @var Box<Cat> */ new Box(new Cat(\'Mittens\'));')
            ->and($php)->toContain('$param = /** @var Box<Cat> */ new Box(new Cat(\'Nori\'));')
            ->and($php)->toContain('/** @var Box<Cat> $explicitRedecl */ $explicitRedecl = /** @var Box<Cat> */ new Box(new Cat(\'Shadow\'));')
            ->and($php)->toContain('/** @var Box<Cat> $outer */ $outer = new Box(new Cat(\'Copy\'));')
            ->and($php)->toContain('$outer = /** @var Box<Cat> */ new Box(new Cat(\'Ref\'));')
        ;
    });

    test('transpiles generic FCCs and call-site expressions in function and method parameter defaults using static fn', function () {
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

    test('recognizes typed locals immediately after switch case labels containing parenthesized or unparenthesized ternaries', function () {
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
});
