<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;
use TypePHP\TypePHP;

describe('Transpiler & Runtime: Primary Constructor init {} Blocks', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        HierarchySymbolScanner::reset();
        Lang::boot();
    });

    test('1. transpiles init {} on readonly, abstract, empty, zero-param, Allman-braced, and docblocked primary-constructor classes with exact 1:1 line numbers', function () {
        $ns = 'PrimaryInitBasic_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

final readonly class Email(
    non-empty-string \$raw,
) {
    public non-empty-string \$value;

    /**
     * Normalizes and validates the email address.
     */
    init {
        \$normalized = strtolower(trim(\$raw));
        if (! str_contains(\$normalized, '@')) {
            throw new \\InvalidArgumentException('Invalid email');
        }
        \$this->value = \$normalized;
    }

    public function domain(): string
    {
        return explode('@', \$this->value)[1];
    }
}

final readonly class AllmanInit(
    public positive-int \$min,
    public positive-int \$max,
) {
    init
    {
        if (\$this->min === \$this->max) {
            return;
        }
        if (\$this->min > \$this->max) {
            throw new \\InvalidArgumentException('min > max');
        }
    }
}

final class EmptyInit(public positive-int \$n)
{
    init {}
}

final class ZeroParamInit()
{
    public string \$tag;

    init {
        \$this->tag = 'booted';
    }
}

abstract class AbstractEntity(public positive-int \$id)
{
    public string \$key;

    init {
        \$this->key = 'entity:' . \$this->id;
    }
}

final class ConcreteEntity extends AbstractEntity {}

final class AliasInsideInit(public positive-int \$id)
{
    public string \$tag;

    init {
        type LocalTag = non-empty-string;
        LocalTag \$label = 'id-' . \$this->id;
        \$this->tag = \$label;
    }
}

final class ContextSafe
{
    public const string init = 'const-ok';

    public int \$init = 1;

    public function init(): string
    {
        return self::init . ':' . \$this->init;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/InitBasic.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('public function __construct( string $raw, ) {')
            ->and($php)->toContain('Normalizes and validates the email address.')
            ->and($php)->toContain('@param non-empty-string $raw')
            ->and($php)->toContain('public function __construct() {')
            ->and($php)->toContain('@phpstan-type LocalTag non-empty-string')
            ->and($php)->toContain('/** @var LocalTag $label */ $label = \'id-\' . $this->id;')
            ->and($php)->toContain('public function init(): string')
        ;

        $origLines = explode("\n", $tphp);
        $genLines = explode("\n", $php);
        expect(array_search('        $normalized = strtolower(trim($raw));', $genLines, true))
            ->toBe(array_search('        $normalized = strtolower(trim($raw));', $origLines, true))
            ->and(array_search('        if ($this->min === $this->max) {', $genLines, true))
            ->toBe(array_search('        if ($this->min === $this->max) {', $origLines, true))
            ->and(array_search('        return explode(\'@\', $this->value)[1];', $genLines, true))
            ->toBe(array_search('        return explode(\'@\', $this->value)[1];', $origLines, true))
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);

        $email = new ($ns . '\\Email')('  ADA@Example.COM  ');
        $rangeEq = new ($ns . '\\AllmanInit')(5, 5);
        $empty = new ($ns . '\\EmptyInit')(3);
        $zero = new ($ns . '\\ZeroParamInit')();
        $entity = new ($ns . '\\ConcreteEntity')(42);
        $aliased = new ($ns . '\\AliasInsideInit')(9);
        $safe = new ($ns . '\\ContextSafe')();

        expect($email->value)->toBe('ada@example.com')
            ->and($email->domain())->toBe('example.com')
            ->and($rangeEq->min)->toBe(5)
            ->and($empty->n)->toBe(3)
            ->and($zero->tag)->toBe('booted')
            ->and($entity->key)->toBe('entity:42')
            ->and($aliased->tag)->toBe('id-9')
            ->and($safe->init())->toBe('const-ok:1')
        ;

        expect(static fn () => new ($ns . '\\Email')('invalid'))
            ->toThrow(InvalidArgumentException::class, 'Invalid email')
        ;
        expect(static fn () => new ($ns . '\\AllmanInit')(10, 2))
            ->toThrow(InvalidArgumentException::class, 'min > max')
        ;
    });

    test('2. combines extends Parent(...) + init {} (running parent::__construct first) and allows manual parent::__construct() when extends Parent has no parens', function () {
        $ns = 'PrimaryInitExt_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

class BaseUser(
    public positive-int \$id,
    public non-empty-string \$email,
) {
    /** @var list<string> */
    public array \$log = [];

    init {
        \$this->log[] = 'base:' . \$this->id;
    }
}

final class AdminUser(
    positive-int \$id,
    non-empty-string \$rawEmail,
    non-empty-string \$initOnlyTag,
    public non-empty-string \$role,
) extends BaseUser(\$id, strtolower(trim(\$rawEmail))) {
    public string \$summary;

    init {
        \$this->log[] = 'admin:' . \$initOnlyTag;
        \$this->summary = \$this->email . ':' . \$this->role;
    }
}

final class ManualParentUser(
    positive-int \$id,
    non-empty-string \$rawEmail,
) extends BaseUser {
    init {
        \$clean = strtolower(trim(\$rawEmail));
        parent::__construct(\$id, \$clean);
        \$this->log[] = 'manual';
    }
}

final class NestedAnonWithParentCall(
    positive-int \$id,
    non-empty-string \$email,
) extends BaseUser(\$id, \$email) {
    public object \$helper;

    init {
        \$this->helper = new class(\$id, \$email) extends BaseUser {
            public function __construct(int \$i, string \$e)
            {
                parent::__construct(\$i, \$e);
            }
        };
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/InitExt.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('parent::__construct($id, strtolower(trim($rawEmail)));')
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);

        $admin = new ($ns . '\\AdminUser')(7, '  Admin@Test.IO ', 'audit', 'super');
        $manual = new ($ns . '\\ManualParentUser')(8, '  Bob@Test.IO ');
        $nested = new ($ns . '\\NestedAnonWithParentCall')(9, 'n@test.io');

        expect($admin->log)->toBe(['base:7', 'admin:audit'])
            ->and($admin->summary)->toBe('admin@test.io:super')
            ->and($manual->log)->toBe(['base:8', 'manual'])
            ->and($manual->email)->toBe('bob@test.io')
            ->and($nested->helper->id)->toBe(9)
        ;
    });

    test('3. captures primary constructor params inside multi-line fn () {} in init {}, preserves $this scope for FCCs, and protects typed param reassignments', function () {
        $ns = 'PrimaryInitCapture_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

class Box<T>(public T \$item) {}
class Dog {}
class Cat {}

final class Worker(
    non-empty-string \$prefix,
    public positive-int \$seed,
    Box<Dog> \$box,
) {
    public string \$unrelatedProp = 'must-not-be-captured';
    public \\Closure \$formatter;
    public \\Closure \$fcc;

    init {
        \$suffix = '!';
        \$this->formatter = fn (string \$msg): string {
            return \$prefix . ':' . \$msg . \$suffix . ':' . \$seed;
        };
        \$this->fcc = \$this->wrap<string>(...);
        \$initial = \$box->item;
        \$box = new Box<Cat>(new Cat());
    }

    private function wrap<R>(R \$v): R
    {
        return \$v;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/InitCapture.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('function (string $msg) use ($prefix, $suffix, $seed): string {')
            ->and($php)->not()->toContain('$unrelatedProp)')
            ->and($php)->toContain('(fn (mixed ...$__tphpArgs): mixed => $this-> /** @template-bind <string> */ wrap(...$__tphpArgs))')
            ->and($php)->not()->toContain('static fn (mixed ...$__tphpArgs)')
            ->and($php)->toContain('$box = /** @var Box<Cat> */ new Box(new Cat());')
            ->and($php)->not()->toContain('/** @var Box<Cat> $box */')
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);

        $boxCls = $ns . '\\Box';
        $dogCls = $ns . '\\Dog';
        $worker = new ($ns . '\\Worker')('hi', 4, new $boxCls(new $dogCls()));

        expect(($worker->formatter)('ada'))->toBe('hi:ada!:4')
            ->and(($worker->fcc)('ok'))->toBe('ok')
        ;
    });

    test('4. enforces all forbidden init {} rules with pinpoint TranspileErrors', function () {
        $cases = [
            ["<?php\nclass NoPrimary {\n    init {}\n}\n", 'init_without_primary_constructor', 'primary constructor'],
            ["<?php\ninterface BadIface {\n    init {}\n}\n", 'init_without_primary_constructor', 'primary constructor'],
            ["<?php\ntrait BadTrait {\n    init {}\n}\n", 'init_without_primary_constructor', 'primary constructor'],
            ["<?php\nenum BadEnum: string {\n    case A = 'a';\n    init {}\n}\n", 'init_without_primary_constructor', 'primary constructor'],
            ["<?php\n\$o = new class {\n    init {}\n};\n", 'init_not_allowed_in_anonymous_class', 'named classes'],
            ["<?php\n\$o = new class(1) {\n    init {}\n};\n", 'init_not_allowed_in_anonymous_class', 'named classes'],
            ["<?php\nclass DupInit(public int \$id) {\n    init {}\n    init {}\n}\n", 'duplicate_init_block', 'at most one'],
            ["<?php\nclass BothCtor(public int \$id) {\n    public function __construct() {}\n    init {}\n}\n", 'duplicate_constructor', '__construct()'],
            ["<?php\nclass ModPublic(public int \$id) {\n    public init {}\n}\n", 'invalid_init_block', 'cannot have modifiers'],
            ["<?php\nclass ModStatic(public int \$id) {\n    static init {}\n}\n", 'invalid_init_block', 'cannot have modifiers'],
            ["<?php\nclass WithParens(public int \$id) {\n    init() {}\n}\n", 'invalid_init_block', 'without parentheses'],
            ["<?php\ninit {}\n", 'invalid_init_block', 'named class with a primary constructor'],
            ["<?php\nfunction main() {\n    init {}\n}\n", 'invalid_init_block', 'named class with a primary constructor'],
            ["<?php\n\$f = function () {\n    init {}\n};\n", 'invalid_init_block', 'named class with a primary constructor'],
            ["<?php\nclass MethodInit {\n    public function run(): void {\n        init {}\n    }\n}\n", 'invalid_init_block', 'named class with a primary constructor'],
            ["<?php\nclass DupParent(int \$id) extends Base(\$id) {\n    init {\n        parent::__construct(\$id);\n    }\n}\n", 'duplicate_parent_constructor_call', 'already forwards'],
            ["<?php\nclass UnusedInInit(int \$unused) {\n    init {\n        \$x = 1;\n    }\n}\n", 'unused_primary_constructor_param', 'not promoted'],
            ["<?php\nclass WriteOnlyInInit(int \$unused) {\n    init {\n        \$unused = 5;\n    }\n}\n", 'unused_primary_constructor_param', 'not promoted'],
            ["<?php\nclass UnusedBoth(int \$id, int \$unused) extends Base(\$id) {\n    init {\n        \$x = 1;\n    }\n}\n", 'unused_primary_constructor_param', 'not promoted'],
        ];

        foreach ($cases as [$code, $expectedCode, $expectedMsg]) {
            try {
                Transpiler::transpile($code, 'src/ForbiddenInit.tphp');
                expect(false)->toBeTrue("Expected TranspileError ({$expectedCode}) for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe($expectedCode, "Wrong code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->getMessage())->toContain($expectedMsg)
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }

        // Dynamic access inside init {} (compact / func_get_args) keeps unpromoted params allowed
        $dynamicValid = <<<'TPHP'
<?php

class DynamicCompact(int $id)
{
    public array $data;

    init {
        $this->data = compact('id');
    }
}

class DynamicFuncArgs(int $id)
{
    public array $args;

    init {
        $this->args = func_get_args();
    }
}
TPHP;

        expect(StreamWrapper::getParser()->parse(Transpiler::transpile($dynamicValid, 'src/DynInit.tphp')))
            ->not()->toBeNull()
        ;
    });

    test('5. supports lspMode expanded docblocks, exact SourceMap relocations, and tolerant multi-error diagnostics for init {}', function () {
        $tphp = <<<'TPHP'
<?php

final readonly class User(
    positive-int $id,
    non-empty-string $rawName,
) extends BaseUser($id) {
    public non-empty-string $name;

    init {
        $this->name = trim($rawName);
    }
}
TPHP;

        $res = Lang::transpileWithMap($tphp, 'src/UserInit.tphp', tolerant: true, lspMode: true);
        expect($res->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($res->code))->not()->toBeNull()
            ->and($res->code)->toContain("    /**\n     * @param positive-int \$id\n     * @param non-empty-string \$rawName\n     */\n    public function __construct(")
            ->and($res->code)->toContain('parent::__construct($id);')
        ;

        $srcRawParam = (int) strpos($tphp, '$rawName');
        $genRawParam = (int) strpos($res->code, '    string $rawName') + 11;
        $srcBodyAssign = (int) strpos($tphp, '$this->name = trim($rawName);');
        $genBodyAssign = (int) strpos($res->code, '$this->name = trim($rawName);');

        expect($res->sourceMap->toGeneratedOffset($srcRawParam))->toBe($genRawParam)
            ->and($res->sourceMap->toSourceOffset($genRawParam))->toBe($srcRawParam)
            ->and($res->sourceMap->toGeneratedOffset($srcBodyAssign))->toBe($genBodyAssign)
            ->and($res->sourceMap->toSourceOffset($genBodyAssign))->toBe($srcBodyAssign)
        ;

        $dupInit = <<<'TPHP'
<?php

class DupInit(public int $id) {
    init {
        $x = 1;
    }

    init {
        $y = 2;
    }
}
TPHP;

        $dupRes = Lang::transpileWithMap($dupInit, 'src/DupInit.tphp', tolerant: true, lspMode: true);
        $dupDiags = DiagnosticFilter::fromTranspileErrors($dupRes->diagnostics, $dupInit);
        expect($dupDiags)->toHaveCount(1)
            ->and($dupDiags[0]['code'])->toBe('duplicate_init_block')
            ->and($dupDiags[0]['range'])->toBe([
                'start' => ['line' => 7, 'character' => 4],
                'end' => ['line' => 7, 'character' => 8],
            ])
        ;

        $dupParent = <<<'TPHP'
<?php

class DupParent(int $id) extends Base($id) {
    init {
        parent::__construct($id);
    }
}
TPHP;

        $parentRes = Lang::transpileWithMap($dupParent, 'src/DupParent.tphp', tolerant: true, lspMode: true);
        $parentDiags = DiagnosticFilter::fromTranspileErrors($parentRes->diagnostics, $dupParent);
        expect($parentDiags)->toHaveCount(1)
            ->and($parentDiags[0]['code'])->toBe('duplicate_parent_constructor_call')
            ->and($parentDiags[0]['range'])->toBe([
                'start' => ['line' => 4, 'character' => 8],
                'end' => ['line' => 4, 'character' => 27],
            ])
        ;
    });

    test('6. enforces Phase 2 TypePHP runtime contracts on primary constructor params and typed locals inside init {} with exact .tphp line numbers', function () {
        $tmpDir = TempWorkspace::create('tphp-primary-init-rt')->root;
        $ns = 'PrimaryInitRt_' . bin2hex(random_bytes(3));
        $file = $tmpDir . '/Order.tphp';

        try {
            $source = <<<TPHP
<?php

namespace {$ns};

final readonly class Email(
    non-empty-string \$raw,
) {
    public non-empty-string \$value;

    init {
        \$normalized = strtolower(trim(\$raw));
        if (! str_contains(\$normalized, '@')) {
            throw new \\InvalidArgumentException('Invalid email');
        }
        \$this->value = \$normalized;
    }
}

class BaseEntity(
    public positive-int \$id,
    public non-empty-string \$label,
) {}

final class Order(
    positive-int \$id,
    non-empty-string \$rawLabel,
    public positive-int \$min,
    public positive-int \$max,
) extends BaseEntity(\$id, trim(\$rawLabel)) {
    public positive-int \$span;

    init {
        positive-int \$diff = \$this->max - \$this->min;
        \$this->span = \$diff;
    }
}
TPHP;
            file_put_contents($file, $source);

            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $file;

            $emailCls = $ns . '\\Email';
            $orderCls = $ns . '\\Order';

            $email = new $emailCls('  ADA@Example.com  ');
            expect($email->value)->toBe('ada@example.com');

            expect(static fn () => new $emailCls(''))
                ->toThrow(TypePHPTypeError::class, 'non-empty-string')
            ;
            expect(static fn () => new $emailCls('   '))
                ->toThrow(InvalidArgumentException::class, 'Invalid email')
            ;

            $order = new $orderCls(1, '  VIP  ', 5, 12);
            expect($order->id)->toBe(1)
                ->and($order->label)->toBe('VIP')
                ->and($order->span)->toBe(7)
            ;

            expect(static fn () => new $orderCls(-1, 'VIP', 5, 12))
                ->toThrow(TypePHPTypeError::class, 'positive-int')
            ;

            $expectedDiffLine = (int) array_search('        positive-int $diff = $this->max - $this->min;', explode("\n", $source), true) + 1;

            try {
                new $orderCls(1, 'VIP', 10, 10);
                expect(false)->toBeTrue('Expected TypePHPTypeError on non-positive $diff inside init {}');
            } catch (TypePHPTypeError $e) {
                expect(str_replace('\\', '/', $e->getFile()))->toBe($file)
                    ->and($e->getLine())->toBe($expectedDiffLine)
                ;
            }
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });
});
