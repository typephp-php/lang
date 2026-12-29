<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError as TypePHPTypeError;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Fixtures\Aliases\FileScopedConsumer;
use TypePHP\Lang\Tests\Fixtures\Aliases\UserService;
use TypePHP\Lang\Tests\Fixtures\Chain\AdminUser;
use TypePHP\Lang\Tests\Fixtures\Chain\ChainedRunner;
use TypePHP\Lang\Tests\Fixtures\Chain\Dog as ChainDog;
use TypePHP\Lang\Tests\Fixtures\Chain\User as ChainUser;
use TypePHP\Lang\Tests\Fixtures\FBounds\SuiteRunner;
use TypePHP\Lang\Tests\Fixtures\Fcc\FccRunner;
use TypePHP\Lang\Tests\Fixtures\Generics\Box;
use TypePHP\Lang\Tests\Fixtures\Generics\Cat;
use TypePHP\Lang\Tests\Fixtures\Generics\Dog;
use TypePHP\Lang\Tests\Fixtures\Generics\Runner;
use TypePHP\Lang\Tests\Fixtures\Php84\Account;
use TypePHP\Lang\Tests\Fixtures\Php84\IntCell;
use TypePHP\Lang\Tests\Fixtures\Php84\PositiveCell;
use TypePHP\Lang\Tests\Fixtures\Php85\PipeRunner;
use TypePHP\Lang\Tests\Fixtures\Typestate\Session;
use TypePHP\TypePHP;

use function TypePHP\Lang\Tests\Fixtures\Aliases\makeTaggedRecord;
use function TypePHP\Lang\Tests\Fixtures\Standalone\acceptPositive;
use function TypePHP\Lang\Tests\Fixtures\Standalone\doublePositive;

$fixturesDir = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../Fixtures'));

describe('TypePHP Runtime Integration (.tphp <-> .php)', function () use ($fixturesDir) {
    beforeEach(function () use ($fixturesDir) {
        TypePHP::setConfig([
            'include' => [$fixturesDir . '/**'],
            'cache' => false,
        ]);
        Lang::boot();
    });

    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('enforces reified generics, covariance, call-site binds, refinements, shapes, out params, and .php <-> .tphp interop', function () use ($fixturesDir) {
        $dogBox = Runner::makeDogBox();
        expect(TypePHP::getGenericType($dogBox))->toBe(Dog::class);

        expect(Runner::acceptAnimalBox($dogBox))->toBe('Rex');

        $catBox = new Box(new Cat('Mittens'));
        expect(TypePHP::getGenericType($catBox))->toBe(Cat::class);
        expect(static fn () => Runner::acceptDogBox($catBox))
            ->toThrow(TypePHPTypeError::class)
        ;

        $id = null;
        $res = Runner::parsePositive('42', $id);
        expect($res)->toBe(['id' => 42, 'raw' => '42'])
            ->and($id)->toBe(42)
        ;

        try {
            $badId = null;
            Runner::parsePositive('-5', $badId);
            expect(false)->toBeTrue('Expected TypePHPTypeError on negative parsed int');
        } catch (TypePHPTypeError $e) {
            expect(str_replace('\\', '/', $e->getFile()))->toBe($fixturesDir . '/Generics/Runner.tphp')
                ->and($e->getLine())->toBe(26)
            ;
        }
    });

    test('enforces typestate transitions (mutates) and cross-file import type between .tphp files', function () {
        $session = new Session();

        expect(static fn () => Session::requireAuth($session))
            ->toThrow(TypePHPTypeError::class)
        ;

        $session->login();
        expect(TypePHP::getGenericType($session))->toBe("'auth'")
            ->and(Session::requireAuth($session))->toBe('authorized')
        ;

        expect(UserService::build(7, 'Ada'))->toBe(['id' => 7, 'name' => 'Ada']);
        expect(static fn () => UserService::build(0, 'Ada'))
            ->toThrow(TypePHPTypeError::class)
        ;
    });

    test('supports requiring standalone .tphp files (autoload.files) and Phase 1-only execution when TypePHP is disabled', function () use ($fixturesDir) {
        require_once $fixturesDir . '/Standalone/helpers.tphp';

        expect(doublePositive(5))->toBe(10);
        expect(static fn () => doublePositive(-1))->toThrow(TypePHPTypeError::class);

        TypePHP::setConfig([
            'enabled' => false,
            'include' => [$fixturesDir . '/**'],
            'cache' => false,
        ]);
        Lang::boot();

        require_once $fixturesDir . '/Standalone/disabled_helper.tphp';

        expect(acceptPositive(-5))->toBe(-5);
        expect(static fn () => acceptPositive('not-an-int'))->toThrow(TypeError::class);
    });

    test('enforces nested >>/>>> generics, F-bounded polymorphism, mutually recursive generics, and late static binding with clone', function () use ($fixturesDir) {
        require_once $fixturesDir . '/FBounds/functions.tphp';

        SuiteRunner::runAssertions();

        expect(static fn () => SuiteRunner::failNestedStringInIntMatrix())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failTripleNegativeInt())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failTripleMiddleInt())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failPickMaxMismatched())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failSortedBoxWrongItem())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failSortedBoxCar())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failSortedBoxImposter())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failForeignEdge())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failWrongTargetNode())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failMismatchedGraphPair())->toThrow(TypePHPTypeError::class);
        expect(static fn () => SuiteRunner::failClonedOrderLinkInvoice())->toThrow(TypePHPTypeError::class);
    });

    test('enforces chained new Box<T>()->..., chained fn<T>()->..., and multi-file multi-level subclass overrides at runtime', function () use ($fixturesDir) {
        require_once $fixturesDir . '/Chain/functions.tphp';

        expect(ChainedRunner::validChainedNew())->toBeInstanceOf(ChainDog::class);
        expect(static fn () => ChainedRunner::failChainedNewWrongItem())->toThrow(TypePHPTypeError::class);
        expect(static fn () => ChainedRunner::failChainedEmptyBoxWrongItem())->toThrow(TypePHPTypeError::class);

        $admin = new AdminUser(10);
        $user = new ChainUser(5);
        expect($admin->compareTo($user))->toBe(2)
            ->and($admin->setLevel(3))->toBe(3)
        ;
        expect(static fn () => $admin->setLevel(-1))->toThrow(TypePHPTypeError::class);
    });

    test('enforces PHP 8.4 class property hooks, interface { get; set; } properties, and generic invariance at runtime', function () use ($fixturesDir) {
        if (\PHP_VERSION_ID < 80400) {
            expect(true)->toBeTrue();

            return;
        }

        expect(Lang::findFile(Account::class))->toBe($fixturesDir . '/Php84/Account.tphp');

        $account = new Account();
        $account->name = '  Ada  ';
        expect($account->name)->toBe('Ada');

        expect(static function () use ($account): void {
            $account->name = '';
        })->toThrow(TypePHPTypeError::class);

        $cell = new IntCell();
        $cell->value = 42;
        expect($cell->value)->toBe(42);
        expect(static function () use ($cell): void {
            $cell->value = 'wrong';
        })->toThrow(TypePHPTypeError::class);

        $posCell = new PositiveCell();
        $posCell->value = 7;
        expect($posCell->value)->toBe(7);
        expect(static function () use ($posCell): void {
            $posCell->value = -3;
        })->toThrow(TypePHPTypeError::class);
    });

    test('enforces generic first-class callables and one-shot receiver evaluation at runtime (plus PHP 8.5 pipe operator)', function () use ($fixturesDir) {
        require_once $fixturesDir . '/Fcc/functions.tphp';

        FccRunner::run();

        expect(static fn () => FccRunner::failDirectFccNegativeInt())->toThrow(TypePHPTypeError::class);
        expect(static fn () => FccRunner::failDirectFccWrongType())->toThrow(TypePHPTypeError::class);
        expect(static fn () => FccRunner::failStaticFccEmptyString())->toThrow(TypePHPTypeError::class);
        expect(static fn () => FccRunner::failComplexReceiverFccEmptyReturn())->toThrow(TypePHPTypeError::class);

        if (\PHP_VERSION_ID >= 80500) {
            require_once $fixturesDir . '/Php85/functions.tphp';

            expect(PipeRunner::runValid())->toBe(42);
            expect(static fn () => PipeRunner::failInvalidPipe())->toThrow(TypePHPTypeError::class);
        }
    });

    test('enforces file-scoped top-level type and import type at runtime via TypePHP Phase 2', function () use ($fixturesDir) {
        require_once $fixturesDir . '/Aliases/file_scoped_aliases.tphp';

        $record = makeTaggedRecord(7, 'vip');
        expect($record)->toBe(['id' => 7, 'tag' => 'vip'])
            ->and(FileScopedConsumer::accept($record))->toBe(7)
        ;

        expect(static fn () => makeTaggedRecord(0, 'vip'))
            ->toThrow(TypePHPTypeError::class)
        ;

        expect(static fn () => makeTaggedRecord(7, ''))
            ->toThrow(TypePHPTypeError::class)
        ;
    });

    test('enforces existing Box<Dog> typed local, parameter, and reference contracts on `$var = new Box<Cat>()` reassignments at runtime', function () use ($fixturesDir) {
        $tmpDir = sys_get_temp_dir() . '/tphp-reassign-rt-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $realDir = str_replace('\\', '/', (string) realpath($tmpDir));
        $script = $realDir . '/ReassignGuard.tphp';

        try {
            file_put_contents($script, <<<'TPHP'
<?php

namespace TypePHP\Lang\Tests\ReassignGuard;

use TypePHP\Lang\Tests\Fixtures\Generics\Box;
use TypePHP\Lang\Tests\Fixtures\Generics\Cat;
use TypePHP\Lang\Tests\Fixtures\Generics\Dog;

function checkTypedLocal(): void
{
    Box<Dog> $dogBox = new Box<Dog>(new Dog('Rex'));
    $dogBox = new Box<Cat>(new Cat('Whiskers'));
}

function acceptDogBox(Box<Dog> $box): Dog
{
    return $box->get();
}

function checkTypedParam(Box<Dog> $param): void
{
    $param = new Box<Cat>(new Cat('Luna'));
    acceptDogBox($param);
}

function checkTypedParamStaysUnbound(Box<Dog> $param): string
{
    $param = new Box<Cat>(new Cat('Luna'));
    $first = (string) \TypePHP\TypePHP::getGenericType($param);
    $param = new Box<Dog>(new Dog('Rex'));
    $second = (string) \TypePHP\TypePHP::getGenericType($param);

    return $first . '|' . $second;
}

function checkRefAlias(): void
{
    Box<Dog> $fresh = new Box<Dog>(new Dog('Bolt'));
    $ref =& $fresh;
    $ref = new Box<Cat>(new Cat('Mittens'));
}

function makeDogBox(): Box<Dog>
{
    return new Box<Dog>(new Dog('Rex'));
}
TPHP);

            TypePHP::setConfig([
                'include' => [$fixturesDir . '/**', $realDir . '/**'],
                'cache' => false,
            ]);
            Lang::boot();

            require_once $script;

            $expectedDogBox = Box::class . '<covariant ' . Dog::class . '>';
            $expectedCatBox = Box::class . '<' . Cat::class . '>';

            expect(static fn () => \TypePHP\Lang\Tests\ReassignGuard\checkTypedLocal())
                ->toThrow(TypePHPTypeError::class, "Variable \$dogBox expects {$expectedDogBox}, but {$expectedCatBox} was given")
            ;

            expect(\TypePHP\Lang\Tests\ReassignGuard\checkTypedParamStaysUnbound(\TypePHP\Lang\Tests\ReassignGuard\makeDogBox()))
                ->toBe(Cat::class . '|' . Dog::class)
            ;

            expect(static fn () => \TypePHP\Lang\Tests\ReassignGuard\checkTypedParam(\TypePHP\Lang\Tests\ReassignGuard\makeDogBox()))
                ->toThrow(TypePHPTypeError::class, "acceptDogBox(): Argument \$box expects {$expectedDogBox}, but {$expectedCatBox} was given")
            ;

            expect(static fn () => \TypePHP\Lang\Tests\ReassignGuard\checkRefAlias())
                ->toThrow(TypePHPTypeError::class, "Variable \$ref expects {$expectedDogBox}, but {$expectedCatBox} was given")
            ;
        } finally {
            @unlink($script);
            @rmdir($realDir);
        }
    });
});
