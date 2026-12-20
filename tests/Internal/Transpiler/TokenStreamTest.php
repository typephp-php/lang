<?php

declare(strict_types=1);

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

describe('TokenStream', function () {
    test('splits T_SR (>>) into two virtual > tokens with exact byte offsets and supports rollback', function () {
        $source = '<?php Box<List<int>>';
        $stream = TokenStream::fromSource($source, 'box.tphp');

        while (! $stream->eof() && ! $stream->isClosingAngle()) {
            $stream->advance();
        }

        expect($stream->isClosingAngle())->toBeTrue();
        $beforeBoth = $stream->checkpoint();

        $first = $stream->consumeClosingAngle();
        expect($first)->not()->toBeNull()
            ->and($first?->text)->toBe('>')
            ->and($first?->pos)->toBe(18)
            ->and($stream->currentOffset())->toBe(19)
            ->and($stream->isClosingAngle())->toBeTrue()
        ;

        $between = $stream->checkpoint();
        $second = $stream->consumeClosingAngle();

        expect($second)->not()->toBeNull()
            ->and($second?->text)->toBe('>')
            ->and($second?->pos)->toBe(19)
            ->and($stream->eof())->toBeTrue()
        ;

        $stream->rollback($between);
        expect($stream->eof())->toBeFalse()
            ->and($stream->current()?->text)->toBe('>')
            ->and($stream->current()?->pos)->toBe(19)
        ;

        $stream->rollback($beforeBoth);
        expect($stream->current()?->id)->toBe(\T_SR)
            ->and($stream->current()?->pos)->toBe(18)
        ;
    });

    test('handles triple nested generics (>>>) cleanly', function () {
        $stream = TokenStream::fromSource('<?php A<B<C<int>>>');

        while (! $stream->eof() && ! $stream->isClosingAngle()) {
            $stream->advance();
        }

        $angles = [];
        while ($stream->isClosingAngle()) {
            $tok = $stream->consumeClosingAngle();
            if ($tok !== null) {
                $angles[] = [$tok->text, $tok->pos];
            }
        }

        expect($angles)->toBe([
            ['>', 15],
            ['>', 16],
            ['>', 17],
        ])->and($stream->eof())->toBeTrue();
    });

    test('distinguishes rawPeek adjacency from peekSignificant trivia skipping', function () {
        $stream = TokenStream::fromSource('<?php foo<int>() + bar < int');

        $stream->advance();
        expect($stream->current()?->text)->toBe('foo');
        $stream->advance();
        expect($stream->rawPeek()?->text)->toBe('<');

        while (! $stream->eof() && $stream->current()?->text !== 'bar') {
            $stream->advance();
        }
        $stream->advance();

        expect($stream->rawPeek()?->id)->toBe(\T_WHITESPACE)
            ->and($stream->peekSignificant()?->text)->toBe('<')
        ;
    });

    test('skips balanced braces correctly even with string interpolation T_CURLY_OPEN', function () {
        $source = '<?php { $s = "hello {$user->name}"; $x = 1; } $after = true;';
        $stream = TokenStream::fromSource($source);

        $stream->advance();
        expect($stream->skipBalanced('{', '}'))->toBeTrue();

        $stream->skipTrivia();
        expect($stream->current()?->text)->toBe('$after');
    });

    test('finds preceding docblock across PHP 8 attributes and skips regular comments', function () {
        $source = <<<'PHP'
<?php

/** @typephp-ignore */
#[AttrA(['nested' => [1, 2]])]
// inline note
#[AttrB]
class Box {}
PHP;

        $stream = TokenStream::fromSource($source);

        while (! $stream->eof() && $stream->current()?->id !== \T_CLASS) {
            $stream->advance();
        }

        $doc = $stream->findPrecedingDocblock($stream->index());
        expect($doc)->not()->toBeNull()
            ->and($doc?->text)->toBe('/** @typephp-ignore */')
        ;
    });

    test('recognizes PHP keyword tokens as identifier-like for types and shape keys', function () {
        $stream = TokenStream::fromSource('<?php list array class default callable positive-int');
        $stream->advance();

        $words = [];
        while (! $stream->eof()) {
            $tok = $stream->advance();
            if ($tok !== null && TokenStream::isIdentifierLike($tok)) {
                $words[] = $tok->text;
            }
        }

        expect($words)->toBe(['list', 'array', 'class', 'default', 'callable', 'positive', 'int']);
    });

    test('TranspileError formats file and line accurately', function () {
        $e = new TranspileError('Unclosed generic parameter list', 'src/Box.tphp', 12);

        expect($e->getMessage())->toBe('Unclosed generic parameter list')
            ->and($e->sourceFile)->toBe('src/Box.tphp')
            ->and($e->sourceLine)->toBe(12)
            ->and($e->getFile())->toBe('src/Box.tphp')
            ->and($e->getLine())->toBe(12)
        ;
    });

    test('fromTokens wraps pre-tokenized tokens and seek repositions cleanly while resetting split T_SR state', function () {
        $source = '<?php Box<List<int>> $x;';
        /** @var list<PhpToken> $raw */
        $raw = PhpToken::tokenize($source);
        $stream = TokenStream::fromTokens($source, $raw, 'seek.tphp');

        while (! $stream->eof() && ! $stream->isClosingAngle()) {
            $stream->advance();
        }
        expect($stream->consumeClosingAngle()?->text)->toBe('>');

        $stream->seek(1);
        expect($stream->current()?->text)->toBe('Box')
            ->and($stream->index())->toBe(1)
        ;

        $stream->seek(-10);
        expect($stream->index())->toBe(0);

        $stream->seek(999999);
        expect($stream->eof())->toBeTrue();
    });
});
