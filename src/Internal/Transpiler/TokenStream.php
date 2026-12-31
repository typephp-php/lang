<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;

/**
 * Cursor over Zend's C lexer (\PhpToken::tokenize) with O(1) checkpoint/rollback,
 * T_SR (`>>`) splitting for nested generics, trivia/attribute skipping, and byte-offset tracking.
 *
 * @internal
 */
final class TokenStream
{
    /**
     * @var list<PhpToken>
     */
    private array $tokens;

    private int $count;

    private int $index = 0;

    /**
     * Byte offset consumed within a split multi-character token (`T_SR` `>>`,
     * `T_IS_GREATER_OR_EQUAL` `>=`, `T_SR_EQUAL` `>>=`, or `T_COALESCE` `??`).
     */
    private int $splitOffset = 0;

    /**
     * @param list<PhpToken> $tokens
     */
    private function __construct(
        private readonly string $source,
        private readonly string $sourceFile,
        array $tokens,
    ) {
        $this->tokens = $tokens;
        $this->count = \count($tokens);
    }

    public static function fromSource(string $source, string $sourceFile = ''): self
    {
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);

        return new self($source, $sourceFile, $tokens);
    }

    /**
     * Wraps an already-tokenized `PhpToken` list without re-running PHP's lexer.
     *
     * @param list<PhpToken> $tokens
     */
    public static function fromTokens(string $source, array $tokens, string $sourceFile = ''): self
    {
        return new self($source, $sourceFile, $tokens);
    }

    public function source(): string
    {
        return $this->source;
    }

    public function sourceFile(): string
    {
        return $this->sourceFile;
    }

    public function slice(int $startOffset, int $endOffset): string
    {
        return substr($this->source, $startOffset, max(0, $endOffset - $startOffset));
    }

    public function count(): int
    {
        return $this->count;
    }

    public function index(): int
    {
        return $this->index;
    }

    public function eof(): bool
    {
        return $this->index >= $this->count;
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function checkpoint(): array
    {
        return [$this->index, $this->splitOffset];
    }

    /**
     * @param array{0: int, 1: int} $checkpoint
     */
    public function rollback(array $checkpoint): void
    {
        [$this->index, $this->splitOffset] = $checkpoint;
    }

    /**
     * Repositions the cursor directly to a raw token index in O(1).
     */
    public function seek(int $index): void
    {
        $this->index = max(0, min($index, $this->count));
        $this->splitOffset = 0;
    }

    public function current(): ?PhpToken
    {
        if ($this->index >= $this->count) {
            return null;
        }

        $tok = $this->tokens[$this->index];
        if ($this->splitOffset > 0) {
            return self::virtualSplitToken($tok, $this->splitOffset);
        }

        return $tok;
    }

    public function currentText(): ?string
    {
        $tok = $this->current();

        return $tok !== null ? $tok->text : null;
    }

    public function currentId(): ?int
    {
        $tok = $this->current();

        return $tok !== null ? $tok->id : null;
    }

    public function currentOffset(): int
    {
        if ($this->index >= $this->count) {
            return \strlen($this->source);
        }

        return $this->tokens[$this->index]->pos + $this->splitOffset;
    }

    public function currentLine(): int
    {
        if ($this->index >= $this->count) {
            return $this->count > 0 ? $this->tokens[$this->count - 1]->line : 1;
        }

        return $this->tokens[$this->index]->line;
    }

    public function tokenAt(int $index): ?PhpToken
    {
        return $this->tokens[$index] ?? null;
    }

    /**
     * Peeks raw tokens relative to the current cursor without skipping whitespace or comments.
     */
    public function rawPeek(int $offset = 0): ?PhpToken
    {
        if ($offset === 0) {
            return $this->current();
        }

        if ($offset > 0 && $this->splitOffset === 1 && $this->index < $this->count && $this->tokens[$this->index]->id === \T_SR_EQUAL) {
            if ($offset === 1) {
                return self::virtualSplitToken($this->tokens[$this->index], 2);
            }
            $target = $this->index + $offset - 1;

            return ($target >= 0 && $target < $this->count) ? $this->tokens[$target] : null;
        }

        $target = $this->index + $offset;

        return ($target >= 0 && $target < $this->count) ? $this->tokens[$target] : null;
    }

    public function peekText(int $offset = 0): ?string
    {
        $tok = $this->rawPeek($offset);

        return $tok !== null ? $tok->text : null;
    }

    public function peekId(int $offset = 0): ?int
    {
        $tok = $this->rawPeek($offset);

        return $tok !== null ? $tok->id : null;
    }

    /**
     * Peeks the Nth significant (non-whitespace, non-comment) token ahead without moving the cursor.
     */
    public function peekSignificant(int $offset = 0): ?PhpToken
    {
        if ($this->index >= $this->count) {
            return null;
        }

        $seen = 0;
        if ($this->splitOffset > 0) {
            $curTok = $this->tokens[$this->index];
            $virtualCount = ($curTok->id === \T_SR_EQUAL && $this->splitOffset === 1) ? 2 : 1;
            if ($offset < $virtualCount) {
                return self::virtualSplitToken($curTok, $this->splitOffset + $offset);
            }
            $seen = $virtualCount;
            $i = $this->index + 1;
        } else {
            $i = $this->index;
        }

        for (; $i < $this->count; $i++) {
            $tok = $this->tokens[$i];
            if (self::isTrivia($tok)) {
                continue;
            }
            if ($seen === $offset) {
                return $tok;
            }
            $seen++;
        }

        return null;
    }

    /**
     * Consumes and returns the current token (advancing the cursor by 1).
     */
    public function advance(): ?PhpToken
    {
        if ($this->index >= $this->count) {
            return null;
        }

        $tok = $this->tokens[$this->index];
        if ($this->splitOffset > 0) {
            $virtual = self::virtualSplitToken($tok, $this->splitOffset);
            if ($tok->id === \T_SR_EQUAL && $this->splitOffset === 1) {
                $this->splitOffset = 2;
            } else {
                $this->splitOffset = 0;
                $this->index++;
            }

            return $virtual;
        }

        $this->index++;

        return $tok;
    }

    /**
     * Returns true if the current token is a closing angle bracket (`>`, split `>>`, `>=`, or `>>=`).
     */
    public function isClosingAngle(): bool
    {
        if ($this->index >= $this->count) {
            return false;
        }

        $tok = $this->tokens[$this->index];
        if ($this->splitOffset > 0) {
            return ($tok->id === \T_SR || $tok->id === \T_SR_EQUAL) && $this->splitOffset === 1;
        }

        return $tok->text === '>'
            || $tok->id === \T_SR
            || $tok->id === \T_IS_GREATER_OR_EQUAL
            || $tok->id === \T_SR_EQUAL;
    }

    /**
     * Consumes a single closing `>`, splitting `T_SR` (`>>`), `T_IS_GREATER_OR_EQUAL` (`>=`),
     * and `T_SR_EQUAL` (`>>=`) into virtual single-byte tokens with exact byte offsets.
     */
    public function consumeClosingAngle(): ?PhpToken
    {
        if ($this->index >= $this->count) {
            return null;
        }

        $tok = $this->tokens[$this->index];

        if ($this->splitOffset > 0) {
            if ($tok->id === \T_SR && $this->splitOffset === 1) {
                $this->splitOffset = 0;
                $this->index++;

                return new PhpToken(\ord('>'), '>', $tok->line, $tok->pos + 1);
            }

            if ($tok->id === \T_SR_EQUAL && $this->splitOffset === 1) {
                $this->splitOffset = 2;

                return new PhpToken(\ord('>'), '>', $tok->line, $tok->pos + 1);
            }

            return null;
        }

        if ($tok->id === \T_SR || $tok->id === \T_IS_GREATER_OR_EQUAL || $tok->id === \T_SR_EQUAL) {
            $this->splitOffset = 1;

            return new PhpToken(\ord('>'), '>', $tok->line, $tok->pos);
        }

        if ($tok->text === '>') {
            $this->index++;

            return $tok;
        }

        return null;
    }

    /**
     * Consumes a single `?`, splitting a `T_COALESCE` (`??`) token into two virtual `?` tokens
     * with exact byte offsets so compact conditional types like `($x is true??string:?int)` parse cleanly.
     */
    public function consumeQuestionMark(): ?PhpToken
    {
        if ($this->index >= $this->count) {
            return null;
        }

        $tok = $this->tokens[$this->index];

        if ($this->splitOffset > 0) {
            if ($tok->id !== \T_COALESCE) {
                return null;
            }
            $this->splitOffset = 0;
            $this->index++;

            return new PhpToken(\ord('?'), '?', $tok->line, $tok->pos + 1);
        }

        if ($tok->id === \T_COALESCE) {
            $this->splitOffset = 1;

            return new PhpToken(\ord('?'), '?', $tok->line, $tok->pos);
        }

        if ($tok->text === '?') {
            $this->index++;

            return $tok;
        }

        return null;
    }

    private static function virtualSplitToken(PhpToken $tok, int $splitOffset): PhpToken
    {
        if ($tok->id === \T_COALESCE) {
            return new PhpToken(\ord('?'), '?', $tok->line, $tok->pos + 1);
        }

        if ($tok->id === \T_IS_GREATER_OR_EQUAL) {
            return new PhpToken(\ord('='), '=', $tok->line, $tok->pos + 1);
        }

        if ($tok->id === \T_SR_EQUAL) {
            if ($splitOffset === 1) {
                return new PhpToken(\ord('>'), '>', $tok->line, $tok->pos + 1);
            }

            return new PhpToken(\ord('='), '=', $tok->line, $tok->pos + 2);
        }

        return new PhpToken(\ord('>'), '>', $tok->line, $tok->pos + 1);
    }

    /**
     * Advances past whitespace and comments (T_WHITESPACE, T_COMMENT, T_DOC_COMMENT).
     */
    public function skipTrivia(): void
    {
        if ($this->splitOffset > 0) {
            return;
        }

        while ($this->index < $this->count && self::isTrivia($this->tokens[$this->index])) {
            $this->index++;
        }
    }

    /**
     * Skips a balanced delimiter pair such as `(...)`, `[...]`, or `{...}`.
     * Accounts for PHP string interpolation tokens (`T_CURLY_OPEN`, `T_DOLLAR_OPEN_CURLY_BRACES`).
     */
    public function skipBalanced(string $open, string $close): bool
    {
        $tok = $this->current();
        if ($tok === null) {
            return false;
        }

        $isOpen = $open === '{' ? self::isOpenBrace($tok) : ($tok->text === $open);
        if (! $isOpen) {
            return false;
        }

        $depth = 0;
        while ($this->index < $this->count) {
            $curr = $this->advance();
            if ($curr === null) {
                return false;
            }

            if ($open === '{' ? self::isOpenBrace($curr) : ($curr->text === $open)) {
                $depth++;
            } elseif ($curr->text === $close) {
                $depth--;
                if ($depth === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Skips one or more PHP 8 `#[...]` attribute groups and surrounding trivia.
     */
    public function skipAttributeGroups(): void
    {
        while (true) {
            $this->skipTrivia();
            $tok = $this->current();
            if ($tok === null || $tok->id !== \T_ATTRIBUTE) {
                break;
            }

            $this->advance();
            $depth = 1;
            while ($this->index < $this->count && $depth > 0) {
                $curr = $this->advance();
                if ($curr === null) {
                    break;
                }
                if ($curr->text === '[' || $curr->id === \T_ATTRIBUTE) {
                    $depth++;
                } elseif ($curr->text === ']') {
                    $depth--;
                }
            }
        }
    }

    /**
     * Finds the docblock attached immediately before a declaration token index,
     * walking backward across whitespace, regular comments, and PHP 8 `#[...]` attributes.
     */
    public function findPrecedingDocblock(int $beforeIndex): ?PhpToken
    {
        $i = $beforeIndex - 1;

        while ($i >= 0) {
            $tok = $this->tokens[$i];

            if ($tok->id === \T_WHITESPACE || $tok->id === \T_COMMENT) {
                $i--;

                continue;
            }

            if ($tok->id === \T_DOC_COMMENT) {
                return $tok;
            }

            if ($tok->text === ']') {
                $depth = 1;
                $j = $i - 1;
                $foundAttribute = false;

                while ($j >= 0 && $depth > 0) {
                    $inner = $this->tokens[$j];
                    if ($inner->text === ']') {
                        $depth++;
                    } elseif ($inner->id === \T_ATTRIBUTE) {
                        $depth--;
                        if ($depth === 0) {
                            $foundAttribute = true;
                        }
                    } elseif ($inner->text === '[') {
                        $depth--;
                    }
                    $j--;
                }

                if ($foundAttribute) {
                    $i = $j;

                    continue;
                }

                return null;
            }

            return null;
        }

        return null;
    }

    public static function isTrivia(PhpToken $tok): bool
    {
        return $tok->id === \T_WHITESPACE
            || $tok->id === \T_COMMENT
            || $tok->id === \T_DOC_COMMENT;
    }

    public static function isOpenBrace(PhpToken $tok): bool
    {
        return $tok->id === \ord('{')
            || $tok->id === \T_CURLY_OPEN
            || $tok->id === \T_DOLLAR_OPEN_CURLY_BRACES;
    }

    public static function isCloseBrace(PhpToken $tok): bool
    {
        return $tok->id === \ord('}');
    }

    public static function isIdentifierLike(?PhpToken $tok): bool
    {
        if ($tok === null) {
            return false;
        }

        if ($tok->id === \T_STRING) {
            return true;
        }

        if ($tok->id < 256) {
            return false;
        }

        $text = $tok->text;
        $len = \strlen($text);
        if ($len === 0) {
            return false;
        }

        $first = \ord($text[0]);
        if (
            ! (($first >= 65 && $first <= 90)
                || ($first >= 97 && $first <= 122)
                || $first === 95
                || $first >= 128)
        ) {
            return false;
        }

        for ($i = 1; $i < $len; $i++) {
            $b = \ord($text[$i]);
            if (
                ! (($b >= 65 && $b <= 90)
                    || ($b >= 97 && $b <= 122)
                    || ($b >= 48 && $b <= 57)
                    || $b === 95
                    || $b >= 128)
            ) {
                return false;
            }
        }

        return true;
    }

    public static function isNameToken(?PhpToken $tok): bool
    {
        if ($tok === null) {
            return false;
        }

        return $tok->id === \T_STRING
            || $tok->id === \T_NAME_QUALIFIED
            || $tok->id === \T_NAME_FULLY_QUALIFIED
            || $tok->id === \T_NAME_RELATIVE;
    }
}
