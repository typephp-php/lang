<?php

declare(strict_types=1);

use TypeError;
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

$fixturesDir = str_replace('\\', '/', (string) realpath(__DIR__ . '/../Fixtures'));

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
        // Reified generic creation + TypePHP::getGenericType()
        $dogBox = Runner::makeDogBox();
        expect(TypePHP::getGenericType($dogBox))->toBe(Dog::class);

        // Covariance: Box<Dog> accepted as Box<Animal> + call-site map<non-empty-string>()
        expect(Runner::acceptAnimalBox($dogBox))->toBe('Rex');

        // Reified generic mismatch: Box<Cat> rejected where Box<Dog> is expected
        $catBox = new Box(new Cat('Mittens'));
        expect(TypePHP::getGenericType($catBox))->toBe(Cat::class);
        expect(static fn () => Runner::acceptDogBox($catBox))
            ->toThrow(TypePHPTypeError::class)
        ;

        // Shapes + out parameter + typed local
        $id = null;
        $res = Runner::parsePositive('42', $id);
        expect($res)->toBe(['id' => 42, 'raw' => '42'])
            ->and($id)->toBe(42)
        ;

        // Runtime TypeError line number points to exact .tphp line (line 26: `positive-int $parsed = (int) $raw;`)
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

        // Initially defaults to 'guest' -> rejected by requireAuth(Session<'auth'>)
        expect(static fn () => Session::requireAuth($session))
            ->toThrow(TypePHPTypeError::class)
        ;

        // After `login()` (`mutates <'auth'>`), runtime generic state transitions to `'auth'`
        $session->login();
        expect(TypePHP::getGenericType($session))->toBe("'auth'")
            ->and(Session::requireAuth($session))->toBe('authorized')
        ;

        // Cross-file `import type` (UserTypes.tphp was NOT loaded before UserService.tphp)
        expect(UserService::build(7, 'Ada'))->toBe(['id' => 7, 'name' => 'Ada']);
        expect(static fn () => UserService::build(0, 'Ada'))
            ->toThrow(TypePHPTypeError::class)
        ;
    });

    test('supports requiring standalone .tphp files (autoload.files) and Phase 1-only execution when TypePHP is disabled', function () use ($fixturesDir) {
        require_once $fixturesDir . '/Standalone/helpers.tphp';

        expect(doublePositive(5))->toBe(10);
        expect(static fn () => doublePositive(-1))->toThrow(TypePHPTypeError::class);

        // Disable TypePHP (Phase 2 off): .tphp must STILL transpile (Phase 1) and enforce native PHP types only
        TypePHP::setConfig([
            'enabled' => false,
            'include' => [$fixturesDir . '/**'],
            'cache' => false,
        ]);
        Lang::boot();

        require_once $fixturesDir . '/Standalone/disabled_helper.tphp';

        // Phase 2 refinement (`positive-int`) is skipped when disabled
        expect(acceptPositive(-5))->toBe(-5);
        // Native PHP `int` + `strict_types=1` from Phase 1 is STILL enforced by Zend Engine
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
});
