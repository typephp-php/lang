<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

describe('TphpSyntax (Shared Grammar Constants & Stream Predicates)', function () {
    test('isModifierToken recognizes standard modifiers and PHP 8.4 asymmetric visibility', function () {
        $stream = TokenStream::fromSource('<?php public protected private static final abstract readonly var class $x');
        $stream->advance();

        $results = [];
        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->advance();
            if ($tok !== null) {
                $results[$tok->text] = TphpSyntax::isModifierToken($tok);
            }
        }

        expect($results)->toBe([
            'public' => true,
            'protected' => true,
            'private' => true,
            'static' => true,
            'final' => true,
            'abstract' => true,
            'readonly' => true,
            'var' => true,
            'class' => false,
            '$x' => false,
        ]);

        if (\PHP_VERSION_ID >= 80400) {
            $asym = TokenStream::fromSource('<?php class C { public private(set) int $x = 1; }');
            $foundPrivateSet = false;
            while (! $asym->eof()) {
                $t = $asym->advance();
                if ($t !== null && \defined('T_PRIVATE_SET') && $t->id === \constant('T_PRIVATE_SET')) {
                    $foundPrivateSet = TphpSyntax::isModifierToken($t);
                }
            }
            expect($foundPrivateSet)->toBeTrue();
        }
    });

    test('isGenericOpenToken matches < and <> while rejecting other operators', function () {
        $stream = TokenStream::fromSource('<?php < <> <= != >');
        $stream->advance();

        $matched = [];
        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->advance();
            if ($tok !== null) {
                $matched[$tok->text] = TphpSyntax::isGenericOpenToken($tok);
            }
        }

        expect($matched)->toBe([
            '<' => true,
            '<>' => true,
            '<=' => false,
            '!=' => false,
            '>' => false,
        ])->and(TphpSyntax::isGenericOpenToken(null))->toBeFalse();
    });

    test('startsHyphenatedType distinguishes glued hyphenated types from spaced subtraction', function () {
        $glued = TokenStream::fromSource('<?php positive-int');
        $glued->advance();
        $glued->skipTrivia();

        $keywordGlued = TokenStream::fromSource('<?php class-string');
        $keywordGlued->advance();
        $keywordGlued->skipTrivia();

        $spaced = TokenStream::fromSource('<?php FOO - BAR');
        $spaced->advance();
        $spaced->skipTrivia();

        $numeric = TokenStream::fromSource('<?php foo-1');
        $numeric->advance();
        $numeric->skipTrivia();

        expect(TphpSyntax::startsHyphenatedType($glued))->toBeTrue()
            ->and(TphpSyntax::startsHyphenatedType($keywordGlued))->toBeTrue()
            ->and(TphpSyntax::startsHyphenatedType($spaced))->toBeFalse()
            ->and(TphpSyntax::startsHyphenatedType($numeric))->toBeFalse()
        ;
    });

    test('isTypeAliasDeclarationStart and isImportTypeStart detect valid declarations only', function () {
        $check = static function (string $code, callable $predicate): bool {
            $s = TokenStream::fromSource('<?php ' . $code);
            $s->advance();
            $s->skipTrivia();

            return $predicate($s);
        };

        expect($check('type UserId = positive-int;', TphpSyntax::isTypeAliasDeclarationStart(...)))->toBeTrue()
            ->and($check('type Pair<T, U = T> = array{0: T, 1: U};', TphpSyntax::isTypeAliasDeclarationStart(...)))->toBeTrue()
            ->and($check('type Bad<> = int;', TphpSyntax::isTypeAliasDeclarationStart(...)))->toBeTrue()
            ->and($check('type();', TphpSyntax::isTypeAliasDeclarationStart(...)))->toBeFalse()
            ->and($check('type $x = 1;', TphpSyntax::isTypeAliasDeclarationStart(...)))->toBeFalse()
            ->and($check('type Foo;', TphpSyntax::isTypeAliasDeclarationStart(...)))->toBeFalse()
        ;

        expect($check('import type UserId from UserTypes;', TphpSyntax::isImportTypeStart(...)))->toBeTrue()
            ->and($check('import type { A, B as C } from Source;', TphpSyntax::isImportTypeStart(...)))->toBeTrue()
            ->and($check('import Foo;', TphpSyntax::isImportTypeStart(...)))->toBeFalse()
            ->and($check('import type;', TphpSyntax::isImportTypeStart(...)))->toBeFalse()
        ;
    });

    test('isAnonymousClassAfterNew detects plain, readonly, and attributed anonymous classes without moving stream', function () {
        $cases = [
            ['new class {}', true],
            ['new readonly class {}', true],
            ['new #[AttrA] #[AttrB(1)] readonly class extends Box<int> {}', true],
            ['new Box<int>(1)', false],
            ['new $dynamic()', false],
            ['class Named {}', false],
        ];

        foreach ($cases as [$code, $expected]) {
            $stream = TokenStream::fromSource('<?php ' . $code);
            $stream->advance();
            $stream->skipTrivia();
            $beforeIndex = $stream->index();

            expect(TphpSyntax::isAnonymousClassAfterNew($stream))->toBe($expected, "Case: {$code}")
                ->and($stream->index())->toBe($beforeIndex)
            ;
        }
    });

    test('previousSignificantIndex, previousSignificantToken, skipAngles, and shortName work accurately', function () {
        $stream = TokenStream::fromSource("<?php\nFoo /* c */ /** doc */ ::bar<List<Map<string, int>>>();");

        while (! $stream->eof() && $stream->currentId() !== \T_DOUBLE_COLON) {
            $stream->advance();
        }
        $colonIdx = $stream->index();

        expect(TphpSyntax::previousSignificantToken($stream, $colonIdx)?->text)->toBe('Foo')
            ->and(TphpSyntax::previousSignificantIndex($stream, 0))->toBeNull()
        ;

        while (! $stream->eof() && $stream->currentText() !== '<') {
            $stream->advance();
        }

        TphpSyntax::skipAngles($stream);
        expect($stream->currentText())->toBe('(');

        TphpSyntax::skipAngles($stream);
        expect($stream->currentText())->toBe('(');

        expect(TphpSyntax::shortName('App\\Models\\User'))->toBe('User')
            ->and(TphpSyntax::shortName('\\User'))->toBe('User')
            ->and(TphpSyntax::shortName('User'))->toBe('User')
        ;
    });

    test('consumeFileUseImports parses single, multi, aliased, group, function, and const imports while ignoring closure use()', function () {
        $code = <<<'PHP'
<?php
use \App\Models\User;
use App\Models\Order as CustomerOrder, App\Models\Product;
use App\Services\{AuthService, Billing\Invoice as BillInvoice, function formatMoney as fmt, const TAX_RATE};
use function App\Helpers\slugify;
use function App\Helpers\{trimAll, normalize as norm};
use const App\Config\VERSION;
$fn = function () use ($x) { return $x; };
PHP;

        $stream = TokenStream::fromSource($code);
        /** @var array<string, string> $classImports */
        $classImports = [];
        /** @var array<string, string> $functionImports */
        $functionImports = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            if ($stream->currentId() === \T_USE) {
                TphpSyntax::consumeFileUseImports($stream, $classImports, $functionImports);

                continue;
            }
            $stream->advance();
        }

        expect($classImports)->toBe([
            'User' => 'App\Models\User',
            'CustomerOrder' => 'App\Models\Order',
            'Product' => 'App\Models\Product',
            'AuthService' => 'App\Services\AuthService',
            'BillInvoice' => 'App\Services\Billing\Invoice',
        ])->and($functionImports)->toBe([
            'fmt' => 'App\Services\formatMoney',
            'slugify' => 'App\Helpers\slugify',
            'trimall' => 'App\Helpers\trimAll',
            'norm' => 'App\Helpers\normalize',
        ]);
    });

    test('extractNormalizedDocTags normalizes phpstan/psalm prefixes and ignores prose-only docblocks', function () {
        $doc = <<<'DOC'
/**
 * Summary line.
 * @phpstan-template T of Animal
 * @psalm-template-covariant U = Dog
 * @param list<T> $items @return U
 */
DOC;

        expect(TphpSyntax::extractNormalizedDocTags($doc))->toBe([
            ['tag' => '@template', 'body' => 'T of Animal'],
            ['tag' => '@template-covariant', 'body' => 'U = Dog'],
            ['tag' => '@param', 'body' => 'list<T> $items'],
            ['tag' => '@return', 'body' => 'U'],
        ])->and(TphpSyntax::extractNormalizedDocTags('/** Just prose. */'))->toBe([]);
    });

    test('isClassLikeDeclaration, skipAsymmetricVisibilityParens, canStartTypedLocal, advanceToClassBodyOpenBrace, extractLineIndent, and consumeSameLineTrailingCommentEnd work consistently', function () {
        $declCases = [
            ['class Foo {}', 'class', true],
            ['new class($a) {}', 'class', true],
            ['enum Status: string {}', 'enum', true],
            ['Foo::class;', 'class', false],
            ['$obj->class();', 'class', false],
            ['$obj?->class();', 'class', false],
            ['function class(): void {}', 'class', false],
            ['const class = 1;', 'class', false],
            ['class-string $s = Foo::class;', 'class', false],
            ['make(class: $v);', 'class', false],
        ];

        foreach ($declCases as [$code, $needle, $expected]) {
            $s = TokenStream::fromSource('<?php ' . $code);
            while (! $s->eof() && $s->currentText() !== $needle) {
                $s->advance();
            }
            expect(TphpSyntax::isClassLikeDeclaration($s))->toBe($expected, "Case: {$code}");
        }

        $asym = TokenStream::fromSource('<?php public private ( set ) int $x;');
        while (! $asym->eof() && $asym->currentText() !== '(') {
            $asym->advance();
        }
        expect(TphpSyntax::skipAsymmetricVisibilityParens($asym))->toBeTrue()
            ->and($asym->currentText())->toBe('int')
        ;

        $notAsym = TokenStream::fromSource('<?php (int) $x;');
        $notAsym->advance();
        $notAsym->skipTrivia();
        expect(TphpSyntax::skipAsymmetricVisibilityParens($notAsym))->toBeFalse();

        $typedLocalCheck = static function (string $code): bool {
            $s = TokenStream::fromSource('<?php ' . $code);
            $s->advance();
            $s->skipTrivia();

            return TphpSyntax::canStartTypedLocal($s);
        };

        expect($typedLocalCheck('positive-int $x = 1;'))->toBeTrue()
            ->and($typedLocalCheck('class-string $c = Foo::class;'))->toBeTrue()
            ->and($typedLocalCheck('Closure(int): void $fn = fn () => null;'))->toBeTrue()
            ->and($typedLocalCheck('$x = 1;'))->toBeFalse()
            ->and($typedLocalCheck('return 1;'))->toBeFalse()
            ->and($typedLocalCheck('foo($x);'))->toBeFalse()
        ;

        $header = TokenStream::fromSource('<?php new class($a, $b) extends Box<array{id: int}> implements Countable { public int $v = 1; }');
        while (! $header->eof() && $header->currentId() !== \T_CLASS) {
            $header->advance();
        }
        $header->advance();
        expect(TphpSyntax::advanceToClassBodyOpenBrace($header))->toBeTrue()
            ->and($header->peekSignificant(1)?->id)->toBe(\T_PUBLIC)
        ;

        $src = "<?php\n    \$x = 1; // keep note\n    \$y = 2;\n";
        $yPos = (int) strpos($src, '$y');
        expect(TphpSyntax::extractLineIndent($src, $yPos))->toBe('    ');

        $trailStream = TokenStream::fromSource($src);
        while (! $trailStream->eof() && $trailStream->currentText() !== ';') {
            $trailStream->advance();
        }
        $semiEnd = $trailStream->currentOffset() + 1;
        $trailStream->advance();
        $endWithComment = TphpSyntax::consumeSameLineTrailingCommentEnd($trailStream, $semiEnd);
        expect(substr($src, (int) strpos($src, '$x'), $endWithComment - (int) strpos($src, '$x')))
            ->toBe('$x = 1; // keep note')
        ;
    });

    test('CompletionEnricher resolves exported aliases past ::class references and generic shape extends headers', function () {
        $src = <<<'TPHP'
<?php

namespace SyntaxReg;

class Holder extends BaseBox<array{id: int}>
{
    type HolderId = positive-int;
}

$cls = Holder::class;

function helper(): void
{
    type HelperTag = non-empty-string;
}
TPHP;

        $classExport = \TypePHP\Lang\Internal\Lsp\CompletionEnricher::inspectExportedAliases(
            'class',
            'Holder',
            null,
            'SyntaxReg',
            [],
            [],
            $src,
            'src/SyntaxReg.tphp',
            null,
            [],
        );

        $fnExport = \TypePHP\Lang\Internal\Lsp\CompletionEnricher::inspectExportedAliases(
            'function',
            'helper',
            null,
            'SyntaxReg',
            [],
            [],
            $src,
            'src/SyntaxReg.tphp',
            null,
            [],
        );

        expect($classExport)->toBe(['found' => true, 'aliases' => ['HolderId']])
            ->and($fnExport)->toBe(['found' => true, 'aliases' => ['HelperTag']])
        ;
    });
});
