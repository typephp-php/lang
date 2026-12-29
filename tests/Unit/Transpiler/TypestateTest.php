<?php

declare(strict_types=1);

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

describe('Transpiler: Typestates (mutates)', function () {
    test('transpiles mutates shorthand, fluent $this, method template accumulation, conditionals, and abstract interfaces', function () {
        $tphp = <<<'TPHP'
<?php

interface AuthContract
{
    public function logout() mutates <'guest'>;
}

class Session<TState of 'guest'|'auth'> implements AuthContract
{
    public function login(): void mutates <'auth'> {}

    public function prepare(): $this mutates <'auth'>
    {
        return $this;
    }

    public function push<TNew>(TNew $item): void mutates <TState|TNew> {}

    public function finish(bool $ok): void mutates ($ok is true ? self<'auth'> : self<'guest'>) {}

    public function mutates(): bool
    {
        return true;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Session.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @phpstan-self-out self<\'guest\'> */ public function logout();')
            ->and($php)->toContain('/** @phpstan-self-out self<\'auth\'> */ public function login(): void {}')
            ->and($php)->toContain('/** @return $this @phpstan-self-out self<\'auth\'> */ public function prepare(): static')
            ->and($php)->toContain('/** @template TNew @param TNew $item @phpstan-self-out self<TState|TNew> */ public function push(mixed $item): void {}')
            ->and($php)->toContain('/** @phpstan-self-out ($ok is true ? self<\'auth\'> : self<\'guest\'>) */ public function finish(bool $ok): void {}')
            ->and($php)->toContain('public function mutates(): bool')
        ;
    });

    test('rejects mutates on static methods, standalone functions, and closures', function () {
        expect(static fn () => Transpiler::transpile("<?php\nclass S { public static function boot(): void mutates <'ready'> {} }"))
            ->toThrow(TranspileError::class, 'non-static instance methods')
        ;

        expect(static fn () => Transpiler::transpile("<?php\nfunction bad(): void mutates <'ready'> {}"))
            ->toThrow(TranspileError::class, 'non-static instance methods')
        ;

        expect(static fn () => Transpiler::transpile("<?php\n\$c = function (): void mutates <'ready'> {};"))
            ->toThrow(TranspileError::class, 'non-static instance methods')
        ;
    });
});
