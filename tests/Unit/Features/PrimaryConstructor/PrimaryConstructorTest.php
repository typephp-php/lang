<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Autoload\ClassMapScanner;
use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;
use TypePHP\TypePHP;

describe('Transpiler & HierarchySymbolScanner: Primary Constructors', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        HierarchySymbolScanner::reset();
        Lang::boot();
    });

    test('transpiles DTO, generic, attributed, empty, and abstract primary constructors in-place with exact 1:1 line numbers', function () {
        $ns = 'PrimaryDto_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

/**
 * Application user DTO.
 */
#[UserDto]
final readonly class User(
    public positive-int \$id,
    public non-empty-string \$name,
    public non-empty-string \$email,
    public ?non-empty-string \$phone = null,
) {
    public function label(): non-empty-string
    {
        return \$this->name;
    }
}

final readonly class Box<covariant T of object>(
    public T \$item,
    public list<T> \$history = [],
) {}

abstract class Entity(public positive-int \$id) {}

final class EmptyCtor() {}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/User.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('final readonly class User { /** @param positive-int $id @param non-empty-string $name @param non-empty-string $email @param ?non-empty-string $phone */ public function __construct(')
            ->and($php)->toContain("    public int \$id,\n    public string \$name,\n    public string \$email,\n    public ?string \$phone = null,\n) {}")
            ->and($php)->toContain('/** @template-covariant T of object */ final readonly class Box { /** @param T $item @param list<T> $history */ public function __construct(')
            ->and($php)->toContain('abstract class Entity { /** @param positive-int $id */ public function __construct(public int $id) {} }')
            ->and($php)->toContain('final class EmptyCtor { public function __construct() {} }')
            ->and(ClassMapScanner::extractDeclaredSymbols($tphp))->toBe([
                $ns . '\\User',
                $ns . '\\Box',
                $ns . '\\Entity',
                $ns . '\\EmptyCtor',
            ])
        ;

        $origLines = explode("\n", $tphp);
        $genLines = explode("\n", $php);
        expect(array_search('    public positive-int $id,', $origLines, true))
            ->toBe(array_search('    public int $id,', $genLines, true))
            ->and(array_search('        return $this->name;', $origLines, true))
            ->toBe(array_search('        return $this->name;', $genLines, true))
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);

        $userCls = $ns . '\\User';
        $user = new $userCls(id: 7, name: 'Ada', email: 'ada@example.com');
        expect($user->id)->toBe(7)
            ->and($user->label())->toBe('Ada')
            ->and($user->phone)->toBeNull()
        ;

        $emptyCls = $ns . '\\EmptyCtor';
        expect(new $emptyCls())->toBeInstanceOf($emptyCls);
    });

    test('transpiles extends Parent(...) forwarding, generic parents, named/spread args, comments, closures, and heredocs with exact 1:1 line count', function () {
        $ns = 'PrimaryExt_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

class BaseUser(
    public positive-int \$id,
    public non-empty-string \$name,
) {}

final class AdminUser(
    positive-int \$id, // forwarded id
    non-empty-string \$name, # forwarded name
    public non-empty-string \$role,
) extends BaseUser(
    id: \$id, // named forward
    name: \$name,
) implements \\Countable {
    public function count(): int
    {
        return 1;
    }
}

final class UserNotFoundException(
    public positive-int \$userId,
) extends \\RuntimeException("User #{\$userId} not found.") {}

final class MaintenanceException() extends \\RuntimeException('Service unavailable', 503) {}

class GenericBase<T>(
    public T \$wrapped,
    public ?\\Closure \$cb = null,
) {}

class GenericChild<T>(
    T \$raw,
    public non-empty-string \$tag,
) extends GenericBase<T>(
    \$raw,
    fn (): array {
        return [\$raw, \$tag];
    },
) {}

class VariadicBase
{
    public array \$items = [];

    public function __construct(string ...\$items)
    {
        \$this->items = \$items;
    }
}

class VariadicChild(
    public non-empty-string \$label,
    string ...\$tags,
) extends VariadicBase(...\$tags) {}

class NoParentArgsChild(
    public positive-int \$level,
) extends \\stdClass {}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Inheritance.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('parent::__construct( id: $id, /* named forward */ name: $name, );')
            ->and($php)->toContain('extends \\RuntimeException { /** @param positive-int $userId */ public function __construct( public int $userId, ) { parent::__construct("User #{$userId} not found."); } }')
            ->and($php)->toContain('final class MaintenanceException extends \\RuntimeException { public function __construct() { parent::__construct(\'Service unavailable\', 503); } }')
            ->and($php)->toContain('function () use ($raw, $tag): array')
            ->and($php)->toContain('parent::__construct(...$tags);')
            ->and($php)->toContain('extends \\stdClass { /** @param positive-int $level */ public function __construct( public int $level, ) {} }')
            ->and($php)->not()->toContain('extends \\stdClass { public function __construct( public int $level, ) { parent::__construct')
        ;

        $origLines = explode("\n", $tphp);
        $genLines = explode("\n", $php);
        expect(array_search('        return 1;', $origLines, true))
            ->toBe(array_search('        return 1;', $genLines, true))
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);

        $admin = new ($ns . '\\AdminUser')(10, 'Grace', 'superadmin');
        $notFound = new ($ns . '\\UserNotFoundException')(42);
        $maint = new ($ns . '\\MaintenanceException')();
        $genChild = new ($ns . '\\GenericChild')('payload', 'v1');
        $varChild = new ($ns . '\\VariadicChild')('lbl', 'a', 'b');

        expect($admin->id)->toBe(10)
            ->and($admin->name)->toBe('Grace')
            ->and($admin->role)->toBe('superadmin')
            ->and($admin->count())->toBe(1)
            ->and($notFound->userId)->toBe(42)
            ->and($notFound->getMessage())->toBe('User #42 not found.')
            ->and($maint->getCode())->toBe(503)
            ->and(($genChild->cb)())->toBe(['payload', 'v1'])
            ->and($varChild->label)->toBe('lbl')
            ->and($varChild->items)->toBe(['a', 'b'])
        ;
    });

    test('preserves line counts even with heredoc and multi-line string defaults inside relocated primary constructors', function () {
        $tphp = <<<'TPHP'
<?php

class HeredocChild(
    public string $sql = <<<'SQL'
SELECT *
FROM users
SQL,
    public string $note = "line 1
line 2",
) extends \stdClass {
    public function ok(): bool
    {
        return true;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/HeredocPrimary.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain("SELECT *\nFROM users\nSQL")
            ->and($php)->toContain("\"line 1\nline 2\"")
        ;
    });

    test('resolves class-body type aliases, file-level aliases, callable lowering, and PHP 8.4 hooks/asymmetric visibility in primary constructors', function () {
        $tphp = <<<'TPHP'
<?php

type FileId = positive-int;

class Account(
    public FileId $id,
    public Email $email,
    public callable(int): void $onChange,
    public private(set) non-empty-string $slug = 'init',
    public positive-int $age = 1 {
        set(int|string $v) {
            positive-int $clean = max(1, (int) $v);
            $this->age = $clean;
        }
    },
) {
    type Email = non-empty-string;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Account.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('@phpstan-type Email non-empty-string')
            ->and($php)->toContain('@phpstan-type FileId positive-int')
            ->and($php)->toContain('public int $id,')
            ->and($php)->toContain('public string $email,')
            ->and($php)->toContain('public mixed $onChange,')
            ->and($php)->toContain('public private(set) string $slug = \'init\',')
            ->and($php)->toContain('/** @param int|string $v */ set(int|string $v)')
            ->and($php)->toContain('/** @var positive-int $clean */ $clean = max(1, (int) $v);')
        ;
    });

    test('HierarchySymbolScanner indexes primary constructor promoted properties and parent links across same-file forward declarations and cross-file hierarchies', function () {
        $sameFile = <<<'TPHP'
<?php

class ForwardChild(
    public positive-int $value,
    public positive-int $untypedVal,
) extends ForwardBase<int>($value, $untypedVal) {}

class ForwardBase<T>(
    public T $value,
    public $untypedVal,
) {}

class RegularChild extends ForwardBase<int>
{
    public int $value = 1;
    public positive-int $untypedVal = 2;
}

class ReadOnlyHookBase<T>(
    public T $ro {
        get => $this->ro;
    },
) {}

class ReadOnlyHookChild extends ReadOnlyHookBase<int>
{
    public int $ro {
        get => 42;
    }
}
TPHP;

        $php = Transpiler::transpile($sameFile, 'src/HierarchyPrimary.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($sameFile, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('/** @param positive-int $value @param positive-int $untypedVal */ public function __construct( public mixed $value, public $untypedVal, )')
            ->and($php)->toContain('/** @var int */ public mixed $value = 1;')
            ->and($php)->toContain('/** @var positive-int */ public $untypedVal = 2;')
            ->and($php)->toContain("class ReadOnlyHookChild extends ReadOnlyHookBase\n{\n    public int \$ro {")
        ;

        $relSrc = <<<'TPHP'
<?php

namespace RelTest;

class HookedChild(
    public int $age = 1 {
        get => $this->age;
    },
) extends HookedParent($age) implements HookedContract {}
TPHP;

        expect(HierarchySymbolScanner::extractFileRelations($relSrc))->toBe([
            'declared' => ['RelTest\\HookedChild'],
            'parents' => ['RelTest\\HookedParent', 'RelTest\\HookedContract'],
        ]);

        $tmpDir = TempWorkspace::create('tphp-primary-cross')->root;
        $ns = 'CrossPrimary_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($tmpDir . '/ParentDto.tphp', <<<TPHP
<?php

namespace {$ns};

class ParentDto<T>(
    public T \$item,
    public \$legacy,
) {}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir);
            HierarchySymbolScanner::reset();

            $childSrc = <<<TPHP
<?php

namespace {$ns};

class ChildDto(
    public int \$item,
    public positive-int \$legacy,
) extends ParentDto<int>(\$item, \$legacy) {}
TPHP;

            $childPhp = Transpiler::transpile($childSrc, $tmpDir . '/ChildDto.tphp');

            expect($childPhp)->toContain('public mixed $item,')
                ->and($childPhp)->toContain('public $legacy,')
                ->and($childPhp)->not()->toContain('public int $legacy')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('enforces all forbidden primary constructor rules with pinpoint TranspileErrors and allows nested anonymous class __construct()', function () {
        $cases = [
            ["<?php\ninterface Bad(public int \$x) {}\n", 'invalid_primary_constructor', 'only supported on classes'],
            ["<?php\ntrait Bad(public int \$x) {}\n", 'invalid_primary_constructor', 'only supported on classes'],
            ["<?php\nenum Bad(public string \$x) {}\n", 'invalid_primary_constructor', 'only supported on classes'],
            ["<?php\nenum Bad: string (public string \$x) {}\n", 'invalid_primary_constructor', 'only supported on classes'],
            ["<?php\nclass Bad(public int \$id) { public function __construct() {} }\n", 'duplicate_constructor', 'cannot declare `__construct()` alongside a primary constructor'],
            ["<?php\nclass Bad(public int \$id) { public function __CONSTRUCT() {} }\n", 'duplicate_constructor', 'cannot declare `__construct()` alongside a primary constructor'],
            ["<?php\ninterface Bad(public int \$x);\n", 'invalid_primary_constructor', 'only supported on classes'],
            ["<?php\nclass Bad(int \$id);\n", 'unpromoted_primary_constructor_param', 'must declare a visibility modifier'],
            ["<?php\nclass Bad(public int \$id)\n", 'missing_class_body', 'Expected `{` or `;` to open or terminate body'],
            ["<?php\nclass Bad(int \$id) {}\n", 'unpromoted_primary_constructor_param', 'must declare a visibility modifier'],
            ["<?php\nclass Bad(readonly int \$id) {}\n", 'unpromoted_primary_constructor_param', 'must also declare a visibility modifier'],
            ["<?php\nclass Bad(readonly int \$id) extends Base(\$id) {}\n", 'unpromoted_primary_constructor_param', 'must also declare a visibility modifier'],
            ["<?php\nclass Bad(out positive-int &\$id) {}\n", 'invalid_primary_constructor_param', 'cannot use `out`'],
            ["<?php\nclass Bad(public string ...\$tags) {}\n", 'invalid_primary_constructor_param', 'cannot be variadic'],
            ["<?php\nclass Bad(public static int \$id) {}\n", 'invalid_primary_constructor_param', 'Modifier `static` is not allowed'],
            ["<?php\nclass Bad(abstract public int \$id) {}\n", 'invalid_primary_constructor_param', 'Modifier `abstract` is not allowed'],
            ["<?php\nclass Bad(var int \$id) {}\n", 'invalid_primary_constructor_param', 'Modifier `var` is not allowed'],
            ["<?php\nclass Bad(public int \$id)<T> {}\n", 'invalid_primary_constructor_order', 'must be declared before primary constructor'],
            ["<?php\nclass Bad private (public int \$id) {}\n", 'invalid_primary_constructor_visibility', 'Primary constructors are always public'],
            ["<?php\nclass Bad extends Base(1) {}\n", 'invalid_parent_constructor_args', 'only allowed on classes with a primary constructor'],
            ["<?php\nclass Bad(public int \$id) implements Countable(\$id) {}\n", 'invalid_implements_constructor_args', 'cannot receive constructor arguments in `implements`'],
            ["<?php\nclass Bad extends Base implements Countable(1) {}\n", 'invalid_implements_constructor_args', 'cannot receive constructor arguments in `implements`'],
        ];

        foreach ($cases as [$code, $expectedCode, $expectedMsg]) {
            try {
                Transpiler::transpile($code, 'src/Forbidden.tphp');
                expect(false)->toBeTrue("Expected TranspileError ({$expectedCode}) for: {$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe($expectedCode, "Wrong code for: {$code}")
                    ->and($e->getMessage())->toContain($expectedMsg)
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }

        // Nested anonymous class __construct() inside a primary-constructor class method is valid
        $nestedAnonValid = <<<'TPHP'
<?php

class Outer(public positive-int $id)
{
    public function makeAnon(): object
    {
        return new class(1) {
            public function __construct(public int $n) {}
        };
    }
}
TPHP;

        $nestedPhp = Transpiler::transpile($nestedAnonValid, 'src/NestedAnon.tphp');
        expect(StreamWrapper::getParser()->parse($nestedPhp))->not()->toBeNull()
            ->and(substr_count($nestedPhp, 'public function __construct('))->toBe(2)
        ;
    });

    test('supports lspMode expanded docblocks, exact SourceMap relocations (both Case A and Case B), and tolerant error recovery', function () {
        $caseA = <<<'TPHP'
<?php

final readonly class User(
    public positive-int $id,
    public non-empty-string $name,
) {}
TPHP;

        $resA = Lang::transpileWithMap($caseA, 'src/User.tphp', tolerant: true, lspMode: true);
        expect($resA->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($resA->code))->not()->toBeNull()
            ->and($resA->code)->toContain("    /**\n     * @param positive-int \$id\n     * @param non-empty-string \$name\n     */\n    public function __construct(")
        ;

        $srcIdPos = (int) strpos($caseA, '$id');
        $genIdPos = (int) strpos($resA->code, 'public int $id') + 11;
        expect($resA->sourceMap->toGeneratedOffset($srcIdPos))->toBe($genIdPos)
            ->and($resA->sourceMap->toSourceOffset($genIdPos))->toBe($srcIdPos)
        ;

        $caseB = <<<'TPHP'
<?php

final readonly class AdminUser(
    positive-int $id,
    public non-empty-string $role,
) extends User($id) implements Auditable {
    public function ok(): bool
    {
        return true;
    }
}
TPHP;

        $resB = Lang::transpileWithMap($caseB, 'src/AdminUser.tphp', tolerant: true, lspMode: true);
        expect($resB->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($resB->code))->not()->toBeNull()
            ->and($resB->code)->toContain('@param positive-int $id')
            ->and($resB->code)->toContain('parent::__construct($id);')
        ;

        $srcRole = (int) strpos($caseB, '$role');
        $genRole = (int) strpos($resB->code, 'public string $role') + 14;
        $srcForwardId = (int) strpos($caseB, 'User($id)') + 5;
        $genForwardId = (int) strpos($resB->code, 'parent::__construct($id)') + 20;

        expect($resB->sourceMap->toGeneratedOffset($srcRole))->toBe($genRole)
            ->and($resB->sourceMap->toSourceOffset($genRole))->toBe($srcRole)
            ->and($resB->sourceMap->toGeneratedOffset($srcForwardId))->toBe($genForwardId)
            ->and($resB->sourceMap->toSourceOffset($genForwardId))->toBe($srcForwardId)
        ;

        $dupTolerant = "<?php\n\nclass Dup(public int \$id) {\n    public function __construct() {}\n}\n";
        $dupRes = Lang::transpileWithMap($dupTolerant, 'src/Dup.tphp', tolerant: true, lspMode: true);
        $diags = DiagnosticFilter::fromTranspileErrors($dupRes->diagnostics, $dupTolerant);

        expect($diags)->toHaveCount(1)
            ->and($diags[0]['code'])->toBe('duplicate_constructor')
            ->and($diags[0]['range'])->toBe([
                'start' => ['line' => 3, 'character' => 20],
                'end' => ['line' => 3, 'character' => 31],
            ])
        ;
    });

    test('enforces Phase 2 TypePHP runtime checks on primary constructor parameters with exact .tphp line numbers', function () {
        $tmpDir = TempWorkspace::create('tphp-primary-rt')->root;
        $ns = 'PrimaryRt_' . bin2hex(random_bytes(3));
        $file = $tmpDir . '/User.tphp';

        try {
            file_put_contents($file, <<<TPHP
<?php

namespace {$ns};

class User(
    public positive-int \$id,
    public non-empty-string \$name,
) {}

final class Admin(
    positive-int \$id,
    non-empty-string \$name,
    public non-empty-string \$role,
) extends User(\$id, \$name) {}
TPHP);

            TypePHP::setConfig([
                'include' => [$tmpDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $file;

            $userCls = $ns . '\\User';
            $adminCls = $ns . '\\Admin';

            $ok = new $userCls(1, 'Ada');
            expect($ok->id)->toBe(1)
                ->and($ok->name)->toBe('Ada')
            ;

            expect(static fn () => new $userCls(-5, 'Ada'))
                ->toThrow(TypePHPTypeError::class, 'positive-int')
            ;

            expect(static fn () => new $adminCls(1, 'Ada', ''))
                ->toThrow(TypePHPTypeError::class, 'non-empty-string')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('rejects unpromoted primary constructor parameters not referenced in extends Parent(...) while allowing valid captures and dynamic access', function () {
        $forbidden = [
            "<?php\nclass Child(int \$id, int \$unused) extends Base(\$id) {}\n",
            "<?php\nclass Child(int \$unused) extends Base() {}\n",
            "<?php\nclass Child(int \$id) extends Base(Foo::\$id) {}\n",
            "<?php\nclass Child(int \$id) extends Base('\$id') {}\n",
            "<?php\nclass Child(int \$id) extends Base(fn (int \$id): int => \$id) {}\n",
            "<?php\nclass Child(int \$id) extends Base(function (): int { return \$id; }) {}\n",
            "<?php\nclass Child(int \$id) extends Base(new class { public function f(int \$x): int { return \$id; } }) {}\n",
            "<?php\nclass Child(int \$id) extends Base(\$id = 5) {}\n",
            "<?php\nclass Child(int \$id) extends Base(fn () => func_get_args()) {}\n",
            "<?php\nclass Child(int \$id) extends Base(function () { return compact('id'); }) {}\n",
            "<?php\nclass Child(int \$id) extends Base(\$obj->compact('id')) {}\n",
        ];

        foreach ($forbidden as $code) {
            try {
                Transpiler::transpile($code, 'src/UnusedPrimary.tphp');
                expect(false)->toBeTrue("Expected unused_primary_constructor_param for: {$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('unused_primary_constructor_param', "Wrong code for: {$code}")
                    ->and($e->getMessage())->toContain('is not promoted and is not forwarded to')
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }

        // Tolerant LSP mode reports ALL unused unpromoted params with exact UTF-16 ranges
        $multiUnused = "<?php\n\nclass Admin(int \$a, public int \$keep, int \$b) extends Base() {}\n";
        $res = Lang::transpileWithMap($multiUnused, 'src/MultiUnused.tphp', tolerant: true, lspMode: true);
        $diags = DiagnosticFilter::fromTranspileErrors($res->diagnostics, $multiUnused);

        expect($diags)->toHaveCount(2)
            ->and($diags[0]['code'])->toBe('unused_primary_constructor_param')
            ->and($diags[0]['message'])->toContain("'\$a'")
            ->and($diags[0]['range'])->toBe([
                'start' => ['line' => 2, 'character' => 16],
                'end' => ['line' => 2, 'character' => 18],
            ])
            ->and($diags[1]['code'])->toBe('unused_primary_constructor_param')
            ->and($diags[1]['message'])->toContain("'\$b'")
            ->and($diags[1]['range'])->toBe([
                'start' => ['line' => 2, 'character' => 42],
                'end' => ['line' => 2, 'character' => 44],
            ])
        ;

        // Valid references, nested captures, interpolation, anon class ctor args, and dynamic calls stay allowed
        $valid = <<<'TPHP'
<?php

class ByNamedArg(int $id, string $name) extends Base(id: $id, name: $name) {}
class ByInterpolation(int $id) extends \RuntimeException("Missing #{$id}") {}
class ByLegacyInterpolation(int $id) extends \RuntimeException("Missing ${id}") {}
class ByShortArrow(int $id) extends Base(fn (): int => $id) {}
class ByMultiFn(int $id) extends Base(fn (): int { return $id; }) {}
class ByLongClosureUse(int $id) extends Base(function () use ($id): int { return $id; }) {}
class ByAnonCtor(int $id) extends Base(new class($id) { public function __construct(public int $v) {} }) {}
class ByDynamicCompact(int $id) extends Base(compact('id')) {}
class ByDynamicFuncArgs(int $id) extends Base(func_get_args()) {}
class ByDynamicAfterArrow(int $id) extends Base(fn () => 1, func_get_args()) {}
class ByDynamicVarVar(int $id, string $name) extends Base($$name) {}
TPHP;

        $php = Transpiler::transpile($valid, 'src/ValidPrimaryForward.tphp');
        expect(substr_count($php, "\n"))->toBe(substr_count($valid, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('supports semicolon-terminated primary constructor classes in normal and lsp modes with exact 1:1 line preservation and hierarchy invariance', function () {
        $src = <<<'TPHP'
<?php

class Point(public int $x, public int $y);

readonly class ReadonlyPoint(public positive-int $x, public positive-int $y);

final class EmptyBox();

class Child(int $id, public non-empty-string $name) extends Base($id) implements \JsonSerializable;

class MultilineSemi(
    public positive-int $id,
    public non-empty-string $name,
) // trailing comment
;

class MultilineChildSemi(
    int $id,
    public non-empty-string $name,
) extends Base(
    $id,
);
TPHP;

        $php = Transpiler::transpile($src, 'src/SemiPrimary.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($src, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('class Point { public function __construct(public int $x, public int $y) {} }')
            ->and($php)->toContain('readonly class ReadonlyPoint { /** @param positive-int $x @param positive-int $y */ public function __construct(public int $x, public int $y) {} }')
            ->and($php)->toContain('final class EmptyBox { public function __construct() {} }')
            ->and($php)->toContain('class Child extends Base implements \JsonSerializable { /** @param non-empty-string $name */ public function __construct(int $id, public string $name) { parent::__construct($id); } }')
            ->and($php)->toContain('// trailing comment')
        ;

        // Plain empty class without primary constructor is untouched (remains invalid PHP)
        $plainEmpty = "<?php declare(strict_types=1);\nclass EmptyClass;\n";
        expect(Transpiler::transpile($plainEmpty, 'src/EmptyClass.tphp'))->toBe($plainEmpty);

        // lspMode: Case A emits PSR-12 braces and exact bidirectional SourceMap relocations
        $caseA = <<<'TPHP'
<?php

final readonly class UserSemi(
    public positive-int $id,
    public non-empty-string $name,
);
TPHP;

        $resA = Lang::transpileWithMap($caseA, 'src/UserSemi.tphp', tolerant: true, lspMode: true);
        expect($resA->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($resA->code))->not()->toBeNull()
            ->and($resA->code)->toContain("    /**\n     * @param positive-int \$id\n     * @param non-empty-string \$name\n     */\n    public function __construct(")
            ->and($resA->code)->toEndWith(") {}\n}")
        ;

        $srcAId = (int) strpos($caseA, '$id');
        $genAId = (int) strpos($resA->code, 'public int $id') + 11;
        expect($resA->sourceMap->toGeneratedOffset($srcAId))->toBe($genAId)
            ->and($resA->sourceMap->toSourceOffset($genAId))->toBe($srcAId)
        ;

        $caseB = <<<'TPHP'
<?php

class AdminSemi(
    positive-int $id,
    public non-empty-string $name,
) extends Base($id);
TPHP;

        $resB = Lang::transpileWithMap($caseB, 'src/AdminSemi.tphp', tolerant: true, lspMode: true);
        expect($resB->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($resB->code))->not()->toBeNull()
            ->and($resB->code)->toContain("extends Base\n{\n    /**\n     * @param positive-int \$id\n     * @param non-empty-string \$name\n     */\n    public function __construct(")
            ->and($resB->code)->toContain('{ parent::__construct($id); }')
            ->and($resB->code)->toEndWith("\n}")
        ;

        $srcBId = (int) strpos($caseB, '$id');
        $ctorBPos = (int) strpos($resB->code, 'public function __construct(');
        $genBId = (int) strpos($resB->code, 'int $id', $ctorBPos) + 4;
        $srcBForward = (int) strrpos($caseB, '$id');
        $genBForward = (int) strpos($resB->code, 'parent::__construct($id)') + 20;
        expect($resB->sourceMap->toGeneratedOffset($srcBId))->toBe($genBId)
            ->and($resB->sourceMap->toSourceOffset($genBId))->toBe($srcBId)
            ->and($resB->sourceMap->toGeneratedOffset($srcBForward))->toBe($genBForward)
            ->and($resB->sourceMap->toSourceOffset($genBForward))->toBe($srcBForward)
        ;

        $ns = 'SemiHier_' . bin2hex(random_bytes(3));
        $hierSrc = <<<TPHP
<?php

namespace {$ns};

class BaseSemi(public mixed \$x, public \$legacy);

class NextClass {}
TPHP;

        $meta = HierarchySymbolScanner::extractClassesFromStream(TokenStream::fromSource($hierSrc, 'src/SemiHier.tphp'));
        $baseKey = strtolower($ns . '\\BaseSemi');
        $nextKey = strtolower($ns . '\\NextClass');

        expect($meta)->toHaveKey($baseKey)
            ->and($meta)->toHaveKey($nextKey)
            ->and($meta[$baseKey]['invariantProps'])->toBe(['x' => 'mixed', 'legacy' => 'untyped'])
            ->and($meta[$nextKey]['invariantProps'])->toBe([])
        ;
    });
});
