<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('TDD Priority 2: ClosureCaptureScanner, HierarchySymbolScanner & Const Transpilation', function () {
    afterEach(function () {
        Lang::reset();
        HierarchySymbolScanner::reset();
    });

    test('1. ClosureCaptureScanner captures variables passed to ->fn()/->function()/::fn()/named args, ${var} in arrow bodies, alt control syntax, and keyed foreach destructuring', function () {
        $ns = 'P2Capture_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

class KeywordTarget
{
    public static function fn(string \$v): string
    {
        return 'static:' . \$v;
    }

    public function function(string \$v): string
    {
        return 'inst:' . \$v;
    }
}

function acceptNamed(string \$fn, string \$function): string
{
    return \$fn . ':' . \$function;
}

function captureKeywordCalls(KeywordTarget \$obj, string \$a, string \$b, string \$c): array
{
    \$callMember = fn (): array {
        return [
            KeywordTarget::fn(\$a),
            \$obj->function(\$b),
            \$obj?->function(\$c),
            acceptNamed(fn: \$a, function: \$b),
        ];
    };

    return \$callMember();
}

function captureAltControl(string \$val, string \$loopVal): array
{
    \$altIf = fn (bool \$cond): string {
        if (\$cond):
            \$val = 'inner';
        endif;

        return \$val;
    };

    \$altElseIf = fn (int \$mode): string {
        if (\$mode === 1):
            \$val = 'one';
        elseif (\$mode === 2):
            \$val = 'two';
        endif;

        return \$val;
    };

    \$altWhile = fn (bool \$run): string {
        while (\$run):
            \$loopVal = 'changed';
            \$run = false;
        endwhile;

        return \$loopVal;
    };

    return [\$altIf, \$altElseIf, \$altWhile];
}

function captureForeachKeyedDestructure(string \$key, string \$nestedKey, string \$listKey, string \$outerK): array
{
    \$fn = fn (array \$rows): array {
        \$out = [];
        foreach (\$rows as \$outerK => [\$key => \$val]) {
            \$out[] = \$outerK . ':' . \$val;
        }

        return \$out;
    };

    \$nested = fn (array \$rows): array {
        \$out = [];
        foreach (\$rows as [['inner' => [\$nestedKey => \$val]]]) {
            \$out[] = \$val;
        }

        return \$out;
    };

    \$withList = fn (array \$rows): array {
        \$out = [];
        foreach (\$rows as list(\$listKey => \$val)) {
            \$out[] = \$val;
        }

        return \$out;
    };

    return [\$fn, \$nested, \$withList];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/CaptureP2.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('$callMember = function () use ($a, $obj, $b, $c): array {')
            ->and($php)->toContain('$altIf = function (bool $cond) use ($val): string {')
            ->and($php)->toContain('$altElseIf = function (int $mode) use ($val): string {')
            ->and($php)->toContain('$altWhile = function (bool $run) use ($loopVal): string {')
            ->and($php)->toContain('$fn = function (array $rows) use ($key): array {')
            ->and($php)->not()->toContain('use ($outerK')
            ->and($php)->toContain('$nested = function (array $rows) use ($nestedKey): array {')
            ->and($php)->toContain('$withList = function (array $rows) use ($listKey): array {')
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);

        $targetCls = $ns . '\\KeywordTarget';
        $kwRes = ($ns . '\\captureKeywordCalls')(new $targetCls(), 'x', 'y', 'z');
        [$altIf, $altElseIf, $altWhile] = ($ns . '\\captureAltControl')('outer', 'initial');
        [$foreachFn, $foreachNested, $foreachList] = ($ns . '\\captureForeachKeyedDestructure')('id', 'code', 'name', 'unused');

        expect($kwRes)->toBe(['static:x', 'inst:y', 'inst:z', 'x:y'])
            ->and($altIf(false))->toBe('outer')
            ->and($altIf(true))->toBe('inner')
            ->and($altElseIf(0))->toBe('outer')
            ->and($altElseIf(2))->toBe('two')
            ->and($altWhile(false))->toBe('initial')
            ->and($altWhile(true))->toBe('changed')
            ->and($foreachFn(['k' => ['id' => '42']]))->toBe(['k:42'])
            ->and($foreachNested([[['inner' => ['code' => 'ABC']]]]))->toBe(['ABC'])
            ->and($foreachList([['name' => 'Ada']]))->toBe(['Ada'])
        ;

        // Legacy ${var} interpolation inside arrow bodies (transpile + AST check without triggering PHP 8.2+ runtime deprecation)
        $legacyInterp = <<<'TPHP'
<?php

function captureArrowLegacyInterp(string $name): array
{
    $log = [];
    $voidArrow = fn (): void => array_push($log, "${name}");
    $nestedArrow = fn (): \Closure {
        return fn (): string => "hi ${name}";
    };

    return [$voidArrow, $nestedArrow];
}

class LegacyInterpPrimary(string $name) extends Base(fn (): string => "hi ${name}") {}
TPHP;

        $interpPhp = Transpiler::transpile($legacyInterp, 'src/ArrowInterp.tphp');

        expect(substr_count($interpPhp, "\n"))->toBe(substr_count($legacyInterp, "\n"))
            ->and(StreamWrapper::getParser()->parse($interpPhp))->not()->toBeNull()
            ->and($interpPhp)->toContain('$voidArrow = function () use ($log, $name): void { array_push($log, "${name}"); };')
            ->and($interpPhp)->toContain('$nestedArrow = function () use ($name): \Closure {')
        ;
    });

    test('2. HierarchySymbolScanner erases overrides of promoted __construct properties and aliased mixed parent members across same-file forward and cross-file hierarchies', function () {
        $sameFile = <<<'TPHP'
<?php

class ForwardChildCtor extends ForwardBaseCtor<int>
{
    public int $value = 1;
    public positive-int $legacy = 2;
    public int $readOnly {
        get => 42;
    }
}

class ForwardBaseCtor<T>
{
    public function __construct(
        public T $value,
        public $legacy = null,
        public T $readOnly {
            get => $this->readOnly;
        },
    ) {}
}

class ForwardChildAliased extends ForwardBaseAliased
{
    public int $item = 1;
    public array $pair = ['a' => 1, 'b' => 2];

    public function handle(int $x, array $p, int $id): void {}
}

class ForwardBaseAliased
{
    import type Item from OtherSource;
    type Pair<T> = array{a: T, b: T};
    type UserId = positive-int;

    public Item $item;
    public Pair<int> $pair;

    public function make(): static => $this;

    public function handle(Item $x, Pair<int> $p, UserId $id): void {}
}
TPHP;

        $samePhp = Transpiler::transpile($sameFile, 'src/ForwardHierarchyP2.tphp');

        expect(substr_count($samePhp, "\n"))->toBe(substr_count($sameFile, "\n"))
            ->and(StreamWrapper::getParser()->parse($samePhp))->not()->toBeNull()
            ->and($samePhp)->toContain('/** @var int */ public mixed $value = 1;')
            ->and($samePhp)->toContain('/** @var positive-int */ public $legacy = 2;')
            ->and($samePhp)->toContain("    public int \$readOnly {\n        get => 42;")
            ->and($samePhp)->toContain('/** @var int */ public mixed $item = 1;')
            ->and($samePhp)->toContain('/** @var array */ public mixed $pair = [\'a\' => 1, \'b\' => 2];')
            ->and($samePhp)->toContain('/** @param int $x @param array $p */ public function handle(mixed $x, mixed $p, int $id): void {}')
        ;

        $tmpDir = TempWorkspace::create('tphp-hier-p2')->root;
        $ns = 'TphpHierP2_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($tmpDir . '/CrossBase.tphp', <<<TPHP
<?php

namespace {$ns};

class CrossBase<T>
{
    import type Item from OtherSource;
    type Pair<U> = array{a: U, b: U};
    type UserId = positive-int;

    public Item \$item;
    public Pair<int> \$pair;

    public function __construct(
        public T \$value,
        public \$legacy = null,
    ) {}

    public function selfRef(): static => \$this;

    public function handle(Item \$x, Pair<int> \$p, UserId \$id): void {}
}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir);
            HierarchySymbolScanner::reset();

            $childSource = <<<TPHP
<?php

namespace {$ns};

class CrossChild extends CrossBase<int>
{
    public int \$value = 1;
    public positive-int \$legacy = 2;
    public int \$item = 3;
    public array \$pair = ['a' => 1, 'b' => 2];

    public function handle(int \$x, array \$p, int \$id): void {}
}
TPHP;

            $childPhp = Transpiler::transpile($childSource, $tmpDir . '/CrossChild.tphp');

            expect(substr_count($childPhp, "\n"))->toBe(substr_count($childSource, "\n"))
                ->and(StreamWrapper::getParser()->parse($childPhp))->not()->toBeNull()
                ->and($childPhp)->toContain('/** @var int */ public mixed $value = 1;')
                ->and($childPhp)->toContain('/** @var positive-int */ public $legacy = 2;')
                ->and($childPhp)->toContain('/** @var int */ public mixed $item = 3;')
                ->and($childPhp)->toContain('/** @var array */ public mixed $pair = [\'a\' => 1, \'b\' => 2];')
                ->and($childPhp)->toContain('/** @param int $x @param array $p */ public function handle(mixed $x, mixed $p, int $id): void {}')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('3. Transpiler::processConst() transpiles generic new/FCC/closure initializers and lowers callable typed class constants to mixed', function () {
        $ns = 'P2Const_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

const Box<int> TOP_BOX = new Box<int>(1);
const TOP_LIST = [new Box<string>('a'), id<positive-int>(...)];
const TOP_CLOSURE = static fn (positive-int \$x): positive-int => \$x;

class Defaults
{
    type Handler = callable(int): void;
    type MaybeHandler = ?callable;

    public const Box<int> EMPTY = new Box<int>(0);
    public const array BOXES = [new Box<int>(1), new Box<string>('b')];
    public const \\Closure MAPPER = static fn (non-empty-string \$s): non-empty-string => \$s;
    public const \\Closure IDENTITY = id<positive-int>(...);
    public const callable|null CB = null;
    public const pure-callable|null PURE_CB = null;
    public const callable(int): void SIG_CB = 'strlen';
    public const Handler ALIAS_CB = 'strlen';
    public const MaybeHandler NULLABLE_ALIAS_CB = null;
    public const ?((int) => string) ARROW_CB = null;
    public const int A = 1, B = 2;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/ConstP2.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('/** @var Box<int> */ const TOP_BOX = /** @var Box<int> */ new Box(1);')
            ->and($php)->toContain("const TOP_LIST = [/** @var Box<string> */ new Box('a'), (static fn (mixed ...\$__tphpArgs): mixed => /** @template-bind <positive-int> */ id(...\$__tphpArgs))];")
            ->and($php)->toContain('const TOP_CLOSURE = /** @param positive-int $x @return positive-int */ static fn (int $x): int => $x;')
            ->and($php)->toContain('/** @var Box<int> */ public const Box EMPTY = /** @var Box<int> */ new Box(0);')
            ->and($php)->toContain("public const array BOXES = [/** @var Box<int> */ new Box(1), /** @var Box<string> */ new Box('b')];")
            ->and($php)->toContain('public const \Closure MAPPER = /** @param non-empty-string $s @return non-empty-string */ static fn (string $s): string => $s;')
            ->and($php)->toContain('public const \Closure IDENTITY = (static fn (mixed ...$__tphpArgs): mixed => /** @template-bind <positive-int> */ id(...$__tphpArgs));')
            ->and($php)->toContain('/** @var callable|null */ public const mixed CB = null;')
            ->and($php)->toContain('/** @var pure-callable|null */ public const mixed PURE_CB = null;')
            ->and($php)->toContain("/** @var callable(int): void */ public const mixed SIG_CB = 'strlen';")
            ->and($php)->toContain("/** @var Handler */ public const mixed ALIAS_CB = 'strlen';")
            ->and($php)->toContain('/** @var MaybeHandler */ public const mixed NULLABLE_ALIAS_CB = null;')
            ->and($php)->toContain('/** @var ?(\Closure(int): string) */ public const ?\Closure ARROW_CB = null;')
        ;

        $runtimeConstClass = <<<TPHP
<?php

namespace {$ns};

class CallableConstsRuntime
{
    type Handler = callable(int): void;
    type MaybeHandler = ?callable;

    public const callable|null CB = null;
    public const pure-callable|null PURE_CB = null;
    public const callable(int): void SIG_CB = 'strlen';
    public const Handler ALIAS_CB = 'strlen';
    public const MaybeHandler NULLABLE_ALIAS_CB = null;
    public const ?((int) => string) ARROW_CB = null;
}
TPHP;

        $runtimePhp = Transpiler::transpile($runtimeConstClass, 'src/CallableConstsRt.tphp');
        eval(preg_replace('/^<\?php\b/', '', $runtimePhp) ?? $runtimePhp);

        $cls = $ns . '\\CallableConstsRuntime';
        expect($cls::CB)->toBeNull()
            ->and($cls::PURE_CB)->toBeNull()
            ->and($cls::SIG_CB)->toBe('strlen')
            ->and($cls::ALIAS_CB)->toBe('strlen')
            ->and($cls::NULLABLE_ALIAS_CB)->toBeNull()
            ->and($cls::ARROW_CB)->toBeNull()
        ;
    });
});
