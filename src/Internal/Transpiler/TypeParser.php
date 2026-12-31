<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;

/**
 * Recursive-descent parser for .tphp type expressions (generics, refinements, shapes,
 * arrow/PHPStan callables, literals, unions, intersections, DNF, and conditionals).
 *
 * @internal
 */
final class TypeParser
{
    private const array GENERIC_ABORT_TOKENS = [
        \T_RETURN => true,
        \T_THROW => true,
        \T_IF => true,
        \T_ELSE => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_DO => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_SWITCH => true,
        \T_TRY => true,
        \T_CATCH => true,
        \T_FINALLY => true,
        \T_ECHO => true,
        \T_BREAK => true,
        \T_CONTINUE => true,
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_FUNCTION => true,
        \T_CLOSE_TAG => true,
    ];

    private const array COLLECTION_SHAPE_BASES = [
        'array' => 'array',
        'list' => 'array',
        'non-empty-array' => 'array',
        'non-empty-list' => 'array',
        'object' => 'object',
    ];

    private const array NON_SHAPE_BUILTINS = [
        'int' => true,
        'integer' => true,
        'float' => true,
        'double' => true,
        'string' => true,
        'bool' => true,
        'boolean' => true,
        'true' => true,
        'false' => true,
        'null' => true,
        'void' => true,
        'never' => true,
        'never-return' => true,
        'never-returns' => true,
        'no-return' => true,
        'mixed' => true,
        'self' => true,
        'static' => true,
        'parent' => true,
        'callable' => true,
        'pure-callable' => true,
        'iterable' => true,
        'scalar' => true,
        'number' => true,
        'numeric' => true,
        'array-key' => true,
        'resource' => true,
        'open-resource' => true,
        'closed-resource' => true,
        'static-closure' => true,
        'static-pure-closure' => true,
    ];

    private const array VALID_STANDALONE_KEYWORD_TOKENS = [
        \T_ARRAY => true,
        \T_LIST => true,
        \T_CALLABLE => true,
        \T_STATIC => true,
    ];

    private const array RETURN_ONLY_TYPES = [
        'void' => true,
        'never' => true,
        'never-return' => true,
        'never-returns' => true,
        'no-return' => true,
    ];

    /**
     * Returns true when `$type` (ignoring outer parentheses) is a standalone return-only
     * type (`void`, `never`, `never-return`, `never-returns`, or `no-return`).
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    public static function isReturnOnlyType(
        string $type,
        array $templates = [],
        array $aliasNativeTypes = [],
    ): bool {
        $unwrapped = TphpSyntax::unwrapOuterParens(trim($type));
        if ($unwrapped === '' || isset($templates[$unwrapped]) || isset($aliasNativeTypes[$unwrapped])) {
            return false;
        }

        return isset(self::RETURN_ONLY_TYPES[strtolower($unwrapped)]);
    }

    /**
     * Parses a complete .tphp type expression starting at the current stream position.
     *
     * @param array<string, true> $templates Active template parameter names
     * @param array<string, string> $aliasNativeTypes Active alias -> native PHP type map
     *
     * @throws TranspileError On malformed structural type syntax (unclosed `<`, `{`, `(`, `[`) or unknown hyphenated type keywords
     */
    public static function parse(
        TokenStream $stream,
        array $templates = [],
        array $aliasNativeTypes = [],
        bool $isProperty = false,
        bool $isReturn = false,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $allowBodylessReturn = true,
    ): ?TypeExpression {
        $stream->skipTrivia();
        if ($stream->eof()) {
            return null;
        }

        $startOffset = $stream->currentOffset();
        $startLine = $stream->currentLine();

        $parsed = self::parseUnion(
            $stream,
            $templates,
            $aliasNativeTypes,
            $isProperty,
            $isReturn,
            $deferUnknownError,
            $deferredError,
            $isReturn,
            $allowBodylessReturn,
        );
        if ($parsed === null) {
            return null;
        }

        return new TypeExpression(
            phpDocType: $parsed['phpDoc'],
            nativePhpType: $parsed['native'],
            isRich: $parsed['isRich'] || $parsed['native'] !== $parsed['phpDoc'],
            startOffset: $startOffset,
            endOffset: $parsed['endOffset'],
            startLine: $startLine,
            endLine: $parsed['endLine'],
        );
    }

    /**
     * Parses a comma-separated `<Type1, Type2, ...>` generic argument list (used by `new Box<int>` and `fn<T>()`).
     * Expects the stream to be positioned on the opening `<`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDocArgs: list<string>, endOffset: int, endLine: int}
     *
     * @throws TranspileError
     */
    public static function parseGenericArgumentList(
        TokenStream $stream,
        array $templates = [],
        array $aliasNativeTypes = [],
        bool $allowVariance = true,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
    ): array {
        $openTok = $stream->current();
        if ($openTok !== null && $openTok->id === \T_IS_NOT_EQUAL && $openTok->text === '<>') {
            if (! $deferUnknownError) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $openTok->line);
            }
            $deferredError ??= new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $openTok->line);
            $stream->advance();

            return [
                'phpDocArgs' => [],
                'endOffset' => $openTok->pos + 2,
                'endLine' => $openTok->line,
            ];
        }
        if ($openTok === null || $openTok->text !== '<') {
            throw new TranspileError('Expected `<` to start generic argument list', $stream->sourceFile(), $stream->currentLine());
        }

        $openLine = $openTok->line;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->isClosingAngle()) {
            if (! $deferUnknownError) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $openLine);
            }
            $deferredError ??= new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $openLine);
            $closeTok = $stream->consumeClosingAngle();

            return [
                'phpDocArgs' => [],
                'endOffset' => $closeTok !== null ? $closeTok->pos + 1 : $stream->currentOffset(),
                'endLine' => $closeTok !== null ? $closeTok->line : $openLine,
            ];
        }

        /** @var list<string> $args */
        $args = [];

        while (true) {
            $stream->skipTrivia();
            if ($stream->eof()) {
                throw new TranspileError('Unclosed generic argument list `<...>`', $stream->sourceFile(), $openLine);
            }

            $abortTok = $stream->current();
            if (
                $abortTok !== null
                && (
                    $abortTok->text === ';'
                    || TokenStream::isCloseBrace($abortTok)
                    || (
                        isset(self::GENERIC_ABORT_TOKENS[$abortTok->id])
                        && ! self::looksLikeGenericTypePrefix($stream)
                    )
                )
            ) {
                throw new TranspileError('Unclosed generic argument list `<...>`', $stream->sourceFile(), $openLine);
            }

            $prefix = '';
            $tok = $stream->current();
            if ($tok !== null && ($tok->text === '+' || $tok->text === '-')) {
                $nextSig = $stream->peekSignificant(1);
                if (
                    $nextSig !== null
                    && TokenStream::isNameToken($nextSig)
                    && ! \in_array(strtolower($nextSig->text), ['true', 'false', 'null'], true)
                ) {
                    $varianceKeyword = $tok->text === '+' ? 'covariant' : 'contravariant';
                    $message = $allowVariance
                        ? "Invalid variance syntax `{$tok->text}` in `<...>`; use `{$varianceKeyword}`"
                        : "Invalid variance syntax `{$tok->text}` in `<...>`; variance modifiers are not allowed here";
                    $err = new TranspileError(
                        $message,
                        $stream->sourceFile(),
                        $tok->line,
                        'invalid_template_variance',
                        $tok->pos,
                        $tok->pos + 1,
                    );
                    if (! $deferUnknownError) {
                        throw $err;
                    }
                    $deferredError ??= $err;
                    $stream->advance();
                    $stream->skipTrivia();
                    $tok = $stream->current();
                }
            }

            if ($allowVariance && $tok !== null && \in_array(strtolower($tok->text), ['covariant', 'contravariant'], true)) {
                $nextSig = $stream->peekSignificant(1);
                if ($nextSig !== null && $nextSig->text !== ',' && ! $stream->isClosingAngle()) {
                    $prefix = strtolower($tok->text) . ' ';
                    $stream->advance();
                    $stream->skipTrivia();
                }
            }

            $keyDeclPrefix = '';
            $currTok = $stream->current();
            $nextSig = $stream->peekSignificant(1);
            if (
                $prefix === ''
                && $currTok !== null
                && $currTok->id === \T_STRING
                && $nextSig !== null
                && strtolower($nextSig->text) === 'of'
            ) {
                $keyDeclName = $currTok->text;
                $stream->advance();
                $stream->skipTrivia();
                $stream->advance();
                $stream->skipTrivia();
                $keyDeclPrefix = $keyDeclName . ' of ';
            }

            $arg = self::parseUnion($stream, $templates, $aliasNativeTypes, false, false, $deferUnknownError, $deferredError);
            if ($arg === null) {
                throw new TranspileError('Expected type argument inside `<...>`', $stream->sourceFile(), $stream->currentLine());
            }

            $args[] = $prefix . $keyDeclPrefix . $arg['phpDoc'];

            $stream->skipTrivia();
            if ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();

                if ($stream->isClosingAngle()) {
                    break;
                }

                continue;
            }

            if ($stream->isClosingAngle()) {
                break;
            }

            if ($stream->eof()) {
                throw new TranspileError('Unclosed generic argument list `<...>`', $stream->sourceFile(), $openLine);
            }

            throw new TranspileError('Expected `,` or `>` in generic argument list', $stream->sourceFile(), $stream->currentLine());
        }

        $closeTok = $stream->consumeClosingAngle();
        if ($closeTok === null) {
            throw new TranspileError('Unclosed generic argument list `<...>`', $stream->sourceFile(), $openLine);
        }

        return [
            'phpDocArgs' => $args,
            'endOffset' => $closeTok->pos + 1,
            'endLine' => $closeTok->line,
        ];
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}|null
     */
    private static function parseUnion(
        TokenStream $stream,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $isReturn,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): ?array {
        $firstStart = $stream->currentOffset();
        $firstLine = $stream->currentLine();
        $first = self::parseIntersection($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
        if ($first === null) {
            return null;
        }

        $phpDocs = [$first['phpDoc']];
        $natives = [$first['native']];
        $memberSpans = [['phpDoc' => $first['phpDoc'], 'start' => $firstStart, 'end' => $first['endOffset'], 'line' => $firstLine]];
        $isRich = $first['isRich'];
        $endOffset = $first['endOffset'];
        $endLine = $first['endLine'];

        while (true) {
            $cp = $stream->checkpoint();
            $stream->skipTrivia();
            if ($stream->currentText() !== '|') {
                $stream->rollback($cp);

                break;
            }

            $stream->advance();
            $stream->skipTrivia();
            $nextStart = $stream->currentOffset();
            $nextLine = $stream->currentLine();
            $next = self::parseIntersection($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
            if ($next === null) {
                throw new TranspileError('Expected type after `|`', $stream->sourceFile(), $stream->currentLine());
            }

            $phpDocs[] = $next['phpDoc'];
            $natives[] = $next['native'];
            $memberSpans[] = ['phpDoc' => $next['phpDoc'], 'start' => $nextStart, 'end' => $next['endOffset'], 'line' => $nextLine];
            $isRich = $isRich || $next['isRich'];
            $endOffset = $next['endOffset'];
            $endLine = $next['endLine'];
        }

        if (\count($phpDocs) === 1) {
            return $first;
        }

        foreach ($memberSpans as $span) {
            if (self::isReturnOnlyType($span['phpDoc'], $templates, $aliasNativeTypes)) {
                $name = TphpSyntax::unwrapOuterParens(trim($span['phpDoc']));
                $err = new TranspileError(
                    "Type '{$name}' can only be used as a standalone return type and cannot appear in a union",
                    $stream->sourceFile(),
                    $span['line'],
                    'invalid_return_only_type',
                    $span['start'],
                    $span['end'],
                );
                if (! $deferUnknownError) {
                    throw $err;
                }
                $deferredError ??= $err;

                break;
            }
        }

        $loweredUnion = NativeTypeLowerer::lowerUnion($natives, preferQuestionMark: false);

        return [
            'phpDoc' => implode('|', $phpDocs),
            'native' => $loweredUnion,
            'isRich' => $isRich || $loweredUnion !== implode('|', $phpDocs),
            'endOffset' => $endOffset,
            'endLine' => $endLine,
        ];
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}|null
     */
    private static function parseIntersection(
        TokenStream $stream,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $isReturn,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): ?array {
        $firstStart = $stream->currentOffset();
        $firstLine = $stream->currentLine();
        $first = self::parsePrimary($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
        if ($first === null) {
            return null;
        }

        $phpDocs = [$first['phpDoc']];
        $natives = [$first['native']];
        $memberSpans = [['phpDoc' => $first['phpDoc'], 'start' => $firstStart, 'end' => $first['endOffset'], 'line' => $firstLine]];
        $isRich = $first['isRich'];
        $endOffset = $first['endOffset'];
        $endLine = $first['endLine'];

        while (true) {
            $cp = $stream->checkpoint();
            $stream->skipTrivia();
            if ($stream->currentText() !== '&') {
                $stream->rollback($cp);

                break;
            }

            $afterAmp = $stream->peekSignificant(1);
            if ($afterAmp !== null && ($afterAmp->id === \T_VARIABLE || $afterAmp->id === \T_ELLIPSIS)) {
                $stream->rollback($cp);

                break;
            }

            $stream->advance();
            $stream->skipTrivia();
            $nextStart = $stream->currentOffset();
            $nextLine = $stream->currentLine();
            $next = self::parsePrimary($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
            if ($next === null) {
                throw new TranspileError('Expected type after `&`', $stream->sourceFile(), $stream->currentLine());
            }

            $phpDocs[] = $next['phpDoc'];
            $natives[] = $next['native'];
            $memberSpans[] = ['phpDoc' => $next['phpDoc'], 'start' => $nextStart, 'end' => $next['endOffset'], 'line' => $nextLine];
            $isRich = $isRich || $next['isRich'];
            $endOffset = $next['endOffset'];
            $endLine = $next['endLine'];
        }

        if (\count($phpDocs) === 1) {
            return $first;
        }

        foreach ($memberSpans as $span) {
            if (self::isReturnOnlyType($span['phpDoc'], $templates, $aliasNativeTypes)) {
                $name = TphpSyntax::unwrapOuterParens(trim($span['phpDoc']));
                $err = new TranspileError(
                    "Type '{$name}' can only be used as a standalone return type and cannot appear in an intersection",
                    $stream->sourceFile(),
                    $span['line'],
                    'invalid_return_only_type',
                    $span['start'],
                    $span['end'],
                );
                if (! $deferUnknownError) {
                    throw $err;
                }
                $deferredError ??= $err;

                break;
            }
        }

        $lowered = NativeTypeLowerer::lowerIntersection($natives);

        return [
            'phpDoc' => implode('&', $phpDocs),
            'native' => $lowered,
            'isRich' => $isRich || $lowered !== implode('&', $phpDocs),
            'endOffset' => $endOffset,
            'endLine' => $endLine,
        ];
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}|null
     */
    private static function parsePrimary(
        TokenStream $stream,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $isReturn,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): ?array {
        $tok = $stream->current();
        if ($tok === null) {
            return null;
        }

        if ($tok->text === '?') {
            $stream->advance();
            $stream->skipTrivia();
            $inner = self::parsePrimary($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
            if ($inner === null) {
                throw new TranspileError('Expected type after `?`', $stream->sourceFile(), $tok->line);
            }

            if (self::isReturnOnlyType($inner['phpDoc'], $templates, $aliasNativeTypes)) {
                $name = TphpSyntax::unwrapOuterParens(trim($inner['phpDoc']));
                $err = new TranspileError(
                    "Type '{$name}' cannot be nullable (`?{$name}` is invalid)",
                    $stream->sourceFile(),
                    $tok->line,
                    'invalid_return_only_type',
                    $tok->pos,
                    $inner['endOffset'],
                );
                if (! $deferUnknownError) {
                    throw $err;
                }
                $deferredError ??= $err;
            }

            $lowered = NativeTypeLowerer::lowerUnion([$inner['native'], 'null'], preferQuestionMark: true);

            return [
                'phpDoc' => '?' . $inner['phpDoc'],
                'native' => $lowered,
                'isRich' => $inner['isRich'] || $lowered !== ('?' . $inner['phpDoc']),
                'endOffset' => $inner['endOffset'],
                'endLine' => $inner['endLine'],
            ];
        }

        if ($tok->text === '(') {
            $base = self::parseParenthesizedOrArrowCallable($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);

            return self::parsePostfixSuffixes($stream, $base, $templates, $aliasNativeTypes, $deferUnknownError, $deferredError);
        }

        if (TphpSyntax::isCastToken($tok->id)) {
            $base = self::parseCastTokenType($stream, $tok, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);

            return self::parsePostfixSuffixes($stream, $base, $templates, $aliasNativeTypes, $deferUnknownError, $deferredError);
        }

        if ($tok->text === '*') {
            $stream->advance();

            return [
                'phpDoc' => '*',
                'native' => 'mixed',
                'isRich' => true,
                'endOffset' => $tok->pos + 1,
                'endLine' => $tok->line,
            ];
        }

        if ($tok->id === \T_CONSTANT_ENCAPSED_STRING) {
            $stream->advance();

            return [
                'phpDoc' => $tok->text,
                'native' => 'string',
                'isRich' => true,
                'endOffset' => $tok->pos + \strlen($tok->text),
                'endLine' => $tok->line,
            ];
        }

        if ($tok->id === \T_LNUMBER || $tok->id === \T_DNUMBER) {
            $stream->advance();

            return [
                'phpDoc' => $tok->text,
                'native' => $tok->id === \T_DNUMBER ? 'float' : 'int',
                'isRich' => true,
                'endOffset' => $tok->pos + \strlen($tok->text),
                'endLine' => $tok->line,
            ];
        }

        if ($tok->text === '-') {
            $numTok = $stream->rawPeek(1);
            if ($numTok !== null && ($numTok->id === \T_LNUMBER || $numTok->id === \T_DNUMBER)) {
                $stream->advance();
                $stream->advance();

                return [
                    'phpDoc' => '-' . $numTok->text,
                    'native' => $numTok->id === \T_DNUMBER ? 'float' : 'int',
                    'isRich' => true,
                    'endOffset' => $numTok->pos + \strlen($numTok->text),
                    'endLine' => $numTok->line,
                ];
            }

            return null;
        }

        if ($tok->id === \T_VARIABLE && $tok->text === '$this') {
            $stream->advance();
            [$native, $isRich] = NativeTypeLowerer::lowerIdentifier('$this', $templates, $aliasNativeTypes, $isProperty, $isReturn);

            return [
                'phpDoc' => '$this',
                'native' => $native,
                'isRich' => $isRich,
                'endOffset' => $tok->pos + \strlen($tok->text),
                'endLine' => $tok->line,
            ];
        }

        if (TokenStream::isNameToken($tok) || TokenStream::isIdentifierLike($tok)) {
            $base = self::parseNamedType($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);

            return self::parsePostfixSuffixes($stream, $base, $templates, $aliasNativeTypes, $deferUnknownError, $deferredError);
        }

        return null;
    }

    /**
     * Handles PHP lexer cast tokens (`T_INT_CAST`, `T_STRING_CAST`, etc.) in arrow callables
     * like `(int) => (string) => bool` or parenthesized scalar types like `(int)[]`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}
     */
    private static function parseCastTokenType(
        TokenStream $stream,
        PhpToken $castTok,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $isReturn,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): array {
        $innerName = trim(substr($castTok->text, 1, -1));
        $stream->advance();

        $cp = $stream->checkpoint();
        $stream->skipTrivia();
        if (
            $stream->currentId() === \T_DOUBLE_ARROW
            && ! ($isBareReturn && self::isReturnOnlyType($innerName, $templates, $aliasNativeTypes))
        ) {
            if ($isBareReturn) {
                $stream->advance();
                $stream->skipTrivia();
                $specErr = null;

                try {
                    $returnType = self::parseUnion(
                        $stream,
                        $templates,
                        $aliasNativeTypes,
                        false,
                        true,
                        true,
                        $specErr,
                        true,
                        $allowBodylessReturn,
                    );
                } catch (TranspileError) {
                    $returnType = null;
                }

                if ($returnType !== null && self::isValidAfterBareReturnCallable($stream, $allowBodylessReturn)) {
                    if ($specErr !== null) {
                        if (! $deferUnknownError) {
                            throw $specErr;
                        }
                        $deferredError ??= $specErr;
                    }

                    return [
                        'phpDoc' => '\Closure(' . $innerName . '): ' . self::formatArrowReturnPhpDoc($returnType['phpDoc']),
                        'native' => '\Closure',
                        'isRich' => true,
                        'endOffset' => $returnType['endOffset'],
                        'endLine' => $returnType['endLine'],
                    ];
                }
            } else {
                $stream->advance();
                $stream->skipTrivia();

                if (self::isReturnOnlyType($innerName, $templates, $aliasNativeTypes)) {
                    $err = new TranspileError(
                        "Type '{$innerName}' can only be used as a return type and cannot be used as a callable parameter type",
                        $stream->sourceFile(),
                        $castTok->line,
                        'invalid_return_only_type',
                        $castTok->pos,
                        $castTok->pos + \strlen($castTok->text),
                    );
                    if (! $deferUnknownError) {
                        throw $err;
                    }
                    $deferredError ??= $err;
                }

                $returnType = self::parseUnion(
                    $stream,
                    $templates,
                    $aliasNativeTypes,
                    false,
                    true,
                    $deferUnknownError,
                    $deferredError,
                    false,
                    $allowBodylessReturn,
                );
                if ($returnType === null) {
                    throw new TranspileError('Expected return type after `=>`', $stream->sourceFile(), $stream->currentLine());
                }

                return [
                    'phpDoc' => '\Closure(' . $innerName . '): ' . self::formatArrowReturnPhpDoc($returnType['phpDoc']),
                    'native' => '\Closure',
                    'isRich' => true,
                    'endOffset' => $returnType['endOffset'],
                    'endLine' => $returnType['endLine'],
                ];
            }
        }

        $stream->rollback($cp);
        [$native, $isRich] = NativeTypeLowerer::lowerIdentifier($innerName, $templates, $aliasNativeTypes, $isProperty, $isReturn);

        return [
            'phpDoc' => '(' . $innerName . ')',
            'native' => $native,
            'isRich' => $isRich,
            'endOffset' => $castTok->pos + \strlen($castTok->text),
            'endLine' => $castTok->line,
        ];
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}
     */
    private static function parseNamedType(
        TokenStream $stream,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $isReturn,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): array {
        /** @var PhpToken $first */
        $first = $stream->advance();
        $name = $first->text;
        $endOffset = $first->pos + \strlen($first->text);
        $endLine = $first->line;

        if (TokenStream::isIdentifierLike($first)) {
            while (
                $stream->peekText() === '-'
                && TokenStream::isIdentifierLike($stream->rawPeek(1))
            ) {
                $stream->advance();
                /** @var PhpToken $part */
                $part = $stream->advance();
                $name .= '-' . $part->text;
                $endOffset = $part->pos + \strlen($part->text);
                $endLine = $part->line;
            }
        }

        if (
            ! TokenStream::isNameToken($first)
            && ! str_contains($name, '-')
            && ! isset(self::VALID_STANDALONE_KEYWORD_TOKENS[$first->id])
            && ! ($first->id === \T_NEW && $stream->rawPeek()?->text === '<')
        ) {
            throw new TranspileError(
                "Invalid type keyword '{$name}'",
                $stream->sourceFile(),
                $first->line,
            );
        }

        if (
            str_contains($name, '-')
            && ! isset($templates[$name])
            && ! isset($aliasNativeTypes[$name])
            && ! NativeTypeLowerer::isKnownHyphenatedType($name)
        ) {
            $err = self::createUnknownHyphenatedTypeError($name, $stream->sourceFile(), $first->line);
            if (! $deferUnknownError) {
                throw $err;
            }
            $deferredError ??= $err;
        }

        if ($stream->peekId() === \T_DOUBLE_COLON) {
            $stream->advance();
            $constName = '';
            $constTok = $stream->rawPeek();
            if ($constTok !== null && (TokenStream::isIdentifierLike($constTok) || $constTok->text === '*')) {
                $stream->advance();
                $constName = $constTok->text;
                $endOffset = $constTok->pos + \strlen($constTok->text);
                $endLine = $constTok->line;

                if ($stream->peekText() === '*') {
                    /** @var PhpToken $star */
                    $star = $stream->advance();
                    $constName .= '*';
                    $endOffset = $star->pos + 1;
                    $endLine = $star->line;
                }
            }

            if ($constName === '') {
                throw new TranspileError("Expected constant name after `{$name}::`", $stream->sourceFile(), $endLine);
            }

            $native = strtolower($constName) === 'class' ? 'string' : 'mixed';

            return [
                'phpDoc' => $name . '::' . $constName,
                'native' => $native,
                'isRich' => true,
                'endOffset' => $endOffset,
                'endLine' => $endLine,
            ];
        }

        if ($stream->peekText() === '*' && ! str_contains($name, '-')) {
            /** @var PhpToken $star */
            $star = $stream->advance();

            return [
                'phpDoc' => $name . '*',
                'native' => 'mixed',
                'isRich' => true,
                'endOffset' => $star->pos + 1,
                'endLine' => $star->line,
            ];
        }

        $lowerName = strtolower($name);
        $rawNext = $stream->rawPeek();

        if (
            isset(TphpSyntax::CALLABLE_KEYWORDS[$lowerName])
            && $rawNext !== null
            && (
                $rawNext->text === '('
                || TphpSyntax::isCastToken($rawNext->id)
                || $rawNext->text === '<'
                || ($rawNext->id === \T_IS_NOT_EQUAL && $rawNext->text === '<>')
            )
        ) {
            if ($rawNext->text === '<' || ($rawNext->id === \T_IS_NOT_EQUAL && $rawNext->text === '<>')) {
                $genCallable = self::tryParseGenericCallableSignature($stream, $name, $templates, $aliasNativeTypes, $isProperty, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
                if ($genCallable !== null) {
                    return $genCallable;
                }
            } else {
                return self::parseNamedCallableSignature($stream, $name, $templates, $aliasNativeTypes, $isProperty, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
            }
        }

        if ($rawNext !== null && $rawNext->text === '{' && self::canStartShape($name)) {
            if (! $isBareReturn) {
                return self::parseShapeType($stream, $name, $templates, $aliasNativeTypes, $deferUnknownError, $deferredError);
            }

            $returnShape = self::tryParseReturnShape($stream, $name, $templates, $aliasNativeTypes, $deferUnknownError, $deferredError);
            if ($returnShape !== null) {
                return $returnShape;
            }
        }

        if ($rawNext !== null && $rawNext->id === \T_IS_NOT_EQUAL && $rawNext->text === '<>') {
            if (! $deferUnknownError) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $rawNext->line);
            }
            $deferredError ??= new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $rawNext->line);
            $stream->advance();
            [$native] = NativeTypeLowerer::lowerIdentifier($name, $templates, $aliasNativeTypes, $isProperty, $isReturn);

            return [
                'phpDoc' => $name . '<>',
                'native' => $native,
                'isRich' => true,
                'endOffset' => $rawNext->pos + 2,
                'endLine' => $rawNext->line,
            ];
        }

        if ($rawNext !== null && $rawNext->text === '<') {
            $genList = self::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, true, $deferUnknownError, $deferredError);
            [$native] = NativeTypeLowerer::lowerIdentifier($name, $templates, $aliasNativeTypes, $isProperty, $isReturn);

            return [
                'phpDoc' => $name . '<' . implode(', ', $genList['phpDocArgs']) . '>',
                'native' => $native,
                'isRich' => true,
                'endOffset' => $genList['endOffset'],
                'endLine' => $genList['endLine'],
            ];
        }

        [$native, $isRich] = NativeTypeLowerer::lowerIdentifier($name, $templates, $aliasNativeTypes, $isProperty, $isReturn);

        return [
            'phpDoc' => $name,
            'native' => $native,
            'isRich' => $isRich,
            'endOffset' => $endOffset,
            'endLine' => $endLine,
        ];
    }

    /**
     * Parses `(...)` — either an arrow callable `(T) => R`, a conditional
     * `($flag is true ? A : B)`, or a grouped DNF/union type `(Countable & ArrayAccess)`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}
     */
    private static function parseParenthesizedOrArrowCallable(
        TokenStream $stream,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $isReturn,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): array {
        $openCp = $stream->checkpoint();
        $openLine = $stream->currentLine();

        if ($stream->skipBalanced('(', ')')) {
            $stream->skipTrivia();
            $isArrowCallable = $stream->currentId() === \T_DOUBLE_ARROW;
        } else {
            throw new TranspileError('Unclosed `(` in type expression', $stream->sourceFile(), $openLine);
        }

        $stream->rollback($openCp);

        if (
            $isArrowCallable
            && (
                self::looksLikeConditionalTypeInParens($stream)
                || ($isBareReturn && self::isSingleReturnOnlyTypeInParens($stream, $templates, $aliasNativeTypes))
            )
        ) {
            $isArrowCallable = false;
        }

        if ($isArrowCallable) {
            if ($isBareReturn) {
                $specErr = null;

                try {
                    $arrow = self::parseArrowCallableType(
                        $stream,
                        $templates,
                        $aliasNativeTypes,
                        true,
                        $specErr,
                        true,
                        $allowBodylessReturn,
                    );
                } catch (TranspileError) {
                    $arrow = null;
                }

                if ($arrow !== null && self::isValidAfterBareReturnCallable($stream, $allowBodylessReturn)) {
                    if ($specErr !== null) {
                        if (! $deferUnknownError) {
                            throw $specErr;
                        }
                        $deferredError ??= $specErr;
                    }

                    return $arrow;
                }

                $stream->rollback($openCp);
            } else {
                return self::parseArrowCallableType(
                    $stream,
                    $templates,
                    $aliasNativeTypes,
                    $deferUnknownError,
                    $deferredError,
                    false,
                    $allowBodylessReturn,
                );
            }
        }

        $stream->advance();
        $stream->skipTrivia();

        $curr = $stream->current();
        if ($curr !== null && $curr->id === \T_VARIABLE && $curr->text !== '$this') {
            $paramName = $curr->text;
            $stream->advance();
            $stream->skipTrivia();

            return self::parseConditionalRest($stream, $paramName, $openLine, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError);
        }

        $inner = self::parseUnion($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, false);
        if ($inner === null) {
            throw new TranspileError('Empty `()` in type expression', $stream->sourceFile(), $openLine);
        }

        $stream->skipTrivia();

        $currText = $stream->currentText();
        if ($currText !== null && strtolower($currText) === 'is') {
            return self::parseConditionalRest($stream, $inner['phpDoc'], $openLine, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError);
        }

        if ($stream->currentText() !== ')') {
            throw new TranspileError('Unclosed `(` in type expression', $stream->sourceFile(), $openLine);
        }

        /** @var PhpToken $closeTok */
        $closeTok = $stream->advance();

        return [
            'phpDoc' => '(' . $inner['phpDoc'] . ')',
            'native' => $inner['native'],
            'isRich' => $inner['isRich'],
            'endOffset' => $closeTok->pos + 1,
            'endLine' => $closeTok->line,
        ];
    }

    private static function looksLikeConditionalTypeInParens(TokenStream $stream): bool
    {
        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $paren = 0;
            $bracket = 0;
            $brace = 0;
            $angle = 0;
            $sawSubject = false;

            while (! $stream->eof()) {
                $stream->skipTrivia();
                $tok = $stream->current();
                if ($tok === null) {
                    return false;
                }

                if ($paren === 0 && $bracket === 0 && $brace === 0 && $angle === 0) {
                    if ($tok->text === ')' || $tok->text === ',') {
                        return false;
                    }
                    if ($sawSubject && $tok->id === \T_STRING && strtolower($tok->text) === 'is') {
                        $next = $stream->peekSignificant(1);
                        if ($next !== null && $next->text !== ')' && $next->text !== ',') {
                            return true;
                        }
                    }
                    $sawSubject = true;
                }

                if ($tok->text === '(') {
                    $paren++;
                } elseif ($tok->text === ')' && $paren > 0) {
                    $paren--;
                } elseif ($tok->text === '[') {
                    $bracket++;
                } elseif ($tok->text === ']' && $bracket > 0) {
                    $bracket--;
                } elseif (TokenStream::isOpenBrace($tok)) {
                    $brace++;
                } elseif (TokenStream::isCloseBrace($tok) && $brace > 0) {
                    $brace--;
                } elseif ($tok->text === '<') {
                    $angle++;
                } elseif ($stream->isClosingAngle() && $angle > 0) {
                    $stream->consumeClosingAngle();
                    $angle--;

                    continue;
                }

                $stream->advance();
            }

            return false;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}
     */
    private static function parseConditionalRest(
        TokenStream $stream,
        string $subjectPhpDoc,
        int $openLine,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $isReturn,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
    ): array {
        $isWord = $stream->currentText();
        if ($isWord === null || strtolower($isWord) !== 'is') {
            throw new TranspileError('Expected `is` in conditional type expression', $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance();
        $stream->skipTrivia();

        $negated = false;
        $notWord = $stream->currentText();
        if ($notWord !== null && strtolower($notWord) === 'not') {
            $negated = true;
            $stream->advance();
            $stream->skipTrivia();
        }

        $target = self::parseUnion($stream, $templates, $aliasNativeTypes, false, false, $deferUnknownError, $deferredError);
        if ($target === null) {
            throw new TranspileError('Expected target type after `is` in conditional type', $stream->sourceFile(), $stream->currentLine());
        }

        $stream->skipTrivia();
        if ($stream->consumeQuestionMark() === null) {
            throw new TranspileError('Expected `?` in conditional type', $stream->sourceFile(), $stream->currentLine());
        }
        $stream->skipTrivia();

        $ifType = self::parseUnion($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, false);
        if ($ifType === null) {
            throw new TranspileError('Expected truthy branch type after `?` in conditional type', $stream->sourceFile(), $stream->currentLine());
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== ':') {
            throw new TranspileError('Expected `:` in conditional type', $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance();
        $stream->skipTrivia();

        $elseType = self::parseUnion($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn, $deferUnknownError, $deferredError, false);
        if ($elseType === null) {
            throw new TranspileError('Expected falsy branch type after `:` in conditional type', $stream->sourceFile(), $stream->currentLine());
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== ')') {
            throw new TranspileError('Unclosed `(` in conditional type', $stream->sourceFile(), $openLine);
        }

        /** @var PhpToken $closeTok */
        $closeTok = $stream->advance();

        $op = $negated ? 'is not' : 'is';

        return [
            'phpDoc' => "({$subjectPhpDoc} {$op} {$target['phpDoc']} ? {$ifType['phpDoc']} : {$elseType['phpDoc']})",
            'native' => NativeTypeLowerer::lowerUnion([$ifType['native'], $elseType['native']]),
            'isRich' => true,
            'endOffset' => $closeTok->pos + 1,
            'endLine' => $closeTok->line,
        ];
    }

    /**
     * Returns true when `$stream` starts at `(` and its balanced contents consist solely
     * of a single return-only type (`void`, `never`, `never-return`, `never-returns`, `no-return`),
     * e.g. `(void)`, `( void )`, or `(never-return)`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function isSingleReturnOnlyTypeInParens(
        TokenStream $stream,
        array $templates,
        array $aliasNativeTypes,
    ): bool {
        if ($stream->currentText() !== '(') {
            return false;
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $inner = '';
            $depth = 1;

            while (! $stream->eof()) {
                $tok = $stream->current();
                if ($tok === null) {
                    return false;
                }

                if ($tok->text === '(') {
                    $depth++;
                    $inner .= $tok->text;
                } elseif ($tok->text === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                    $inner .= $tok->text;
                } elseif (! TokenStream::isTrivia($tok)) {
                    $inner .= $tok->text;
                }

                $stream->advance();
            }

            if ($depth !== 0) {
                return false;
            }

            return self::isReturnOnlyType($inner, $templates, $aliasNativeTypes);
        } finally {
            $stream->rollback($cp);
        }
    }

    private static function isValidAfterBareReturnCallable(TokenStream $stream, bool $allowBodylessReturn): bool
    {
        $cp = $stream->checkpoint();

        try {
            $stream->skipTrivia();
            $next = $stream->current();
            if ($next === null) {
                return true;
            }

            if ($next->text === '{' || $next->id === \T_DOUBLE_ARROW) {
                return true;
            }

            if ($allowBodylessReturn && $next->text === ';') {
                return true;
            }

            return TokenStream::isIdentifierLike($next) && strtolower($next->text) === 'mutates';
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Parses TypeScript-style arrow callable `(int, string) => bool` into `Closure(int, string): bool` (`\Closure`).
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}
     */
    private static function parseArrowCallableType(
        TokenStream $stream,
        array $templates,
        array $aliasNativeTypes,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): array {
        $params = self::parseCallableParameterList($stream, $templates, $aliasNativeTypes, $deferUnknownError, $deferredError);
        $stream->skipTrivia();

        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            throw new TranspileError('Expected `=>` after callable parameter list', $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance();
        $stream->skipTrivia();

        $returnType = self::parseUnion($stream, $templates, $aliasNativeTypes, false, true, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
        if ($returnType === null) {
            throw new TranspileError('Expected return type after `=>`', $stream->sourceFile(), $stream->currentLine());
        }

        return [
            'phpDoc' => '\Closure(' . implode(', ', $params['params']) . '): ' . self::formatArrowReturnPhpDoc($returnType['phpDoc']),
            'native' => '\Closure',
            'isRich' => true,
            'endOffset' => $returnType['endOffset'],
            'endLine' => $returnType['endLine'],
        ];
    }

    /**
     * Parses PHPStan-style `Closure(int): string` or `callable(int): void`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}
     */
    private static function parseNamedCallableSignature(
        TokenStream $stream,
        string $baseName,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): array {
        $params = self::parseCallableParameterList($stream, $templates, $aliasNativeTypes, $deferUnknownError, $deferredError);
        $endOffset = $params['endOffset'];
        $endLine = $params['endLine'];
        $returnDoc = '';

        $cp = $stream->checkpoint();
        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();
            $returnType = self::parseIntersection($stream, $templates, $aliasNativeTypes, false, true, $deferUnknownError, $deferredError, $isBareReturn, $allowBodylessReturn);
            if ($returnType === null) {
                throw new TranspileError("Expected return type after `:` in {$baseName}(...):", $stream->sourceFile(), $stream->currentLine());
            }
            $returnDoc = ': ' . self::formatArrowReturnPhpDoc($returnType['phpDoc']);
            $endOffset = $returnType['endOffset'];
            $endLine = $returnType['endLine'];
        } else {
            $stream->rollback($cp);
        }

        $lower = strtolower($baseName);
        $native = str_contains($lower, 'closure') ? '\Closure' : ($isProperty ? 'mixed' : 'callable');

        return [
            'phpDoc' => $baseName . '(' . implode(', ', $params['params']) . ')' . $returnDoc,
            'native' => $native,
            'isRich' => true,
            'endOffset' => $endOffset,
            'endLine' => $endLine,
        ];
    }

    /**
     * Parses generic callable types such as `Closure<T of Animal>(T): T` or `callable<T>(T): list<T>`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}|null
     */
    private static function tryParseGenericCallableSignature(
        TokenStream $stream,
        string $baseName,
        array $templates,
        array $aliasNativeTypes,
        bool $isProperty,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
        bool $isBareReturn = false,
        bool $allowBodylessReturn = true,
    ): ?array {
        $cp = $stream->checkpoint();
        $tempErr = $deferredError;
        $openTok = $stream->current();

        if ($openTok !== null && $openTok->id === \T_IS_NOT_EQUAL && $openTok->text === '<>') {
            if (! $deferUnknownError) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $openTok->line);
            }
            $deferredError ??= new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $openTok->line);
            $stream->advance();
            $stream->skipTrivia();
            $next = $stream->current();
            if ($next === null || ($next->text !== '(' && ! TphpSyntax::isCastToken($next->id))) {
                $stream->rollback($cp);

                return null;
            }

            return self::parseNamedCallableSignature(
                $stream,
                $baseName . '<>',
                $templates,
                $aliasNativeTypes,
                $isProperty,
                $deferUnknownError,
                $deferredError,
                $isBareReturn,
                $allowBodylessReturn,
            );
        }
        if ($openTok === null || $openTok->text !== '<') {
            return null;
        }

        $openLine = $openTok->line;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->isClosingAngle()) {
            if (! $deferUnknownError) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $openLine);
            }
            $deferredError ??= new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $openLine);
            $stream->consumeClosingAngle();
            $stream->skipTrivia();
            $next = $stream->current();
            if ($next === null || ($next->text !== '(' && ! TphpSyntax::isCastToken($next->id))) {
                $stream->rollback($cp);

                return null;
            }

            return self::parseNamedCallableSignature(
                $stream,
                $baseName . '<>',
                $templates,
                $aliasNativeTypes,
                $isProperty,
                $deferUnknownError,
                $deferredError,
                $isBareReturn,
                $allowBodylessReturn,
            );
        }

        $callableTemplates = $templates;
        /** @var list<string> $tplParts */
        $tplParts = [];

        while (true) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null || ! TokenStream::isIdentifierLike($tok)) {
                $stream->rollback($cp);

                return null;
            }

            $tName = $tok->text;
            $callableTemplates[$tName] = true;
            $part = $tName;
            $stream->advance();
            $stream->skipTrivia();

            $currText = $stream->currentText();
            if ($currText !== null && strtolower($currText) === 'of') {
                $stream->advance();
                $stream->skipTrivia();
                $bound = self::parseUnion($stream, $callableTemplates, $aliasNativeTypes, false, false, $deferUnknownError, $tempErr);
                if ($bound === null) {
                    $stream->rollback($cp);

                    return null;
                }
                $part .= ' of ' . $bound['phpDoc'];
                $stream->skipTrivia();
            }

            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();
                $default = self::parseUnion($stream, $callableTemplates, $aliasNativeTypes, false, false, $deferUnknownError, $tempErr);
                if ($default === null) {
                    $stream->rollback($cp);

                    return null;
                }
                $part .= ' = ' . $default['phpDoc'];
                $stream->skipTrivia();
            }

            $tplParts[] = $part;

            if ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->isClosingAngle()) {
                    break;
                }

                continue;
            }

            if ($stream->isClosingAngle()) {
                break;
            }

            $stream->rollback($cp);

            return null;
        }

        if ($stream->consumeClosingAngle() === null) {
            $stream->rollback($cp);

            return null;
        }

        $stream->skipTrivia();
        $next = $stream->current();
        if ($next === null || ($next->text !== '(' && ! TphpSyntax::isCastToken($next->id))) {
            $stream->rollback($cp);

            return null;
        }

        $deferredError = $tempErr;

        return self::parseNamedCallableSignature(
            $stream,
            $baseName . '<' . implode(', ', $tplParts) . '>',
            $callableTemplates,
            $aliasNativeTypes,
            $isProperty,
            $deferUnknownError,
            $deferredError,
            $isBareReturn,
            $allowBodylessReturn,
        );
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{params: list<string>, endOffset: int, endLine: int}
     */
    private static function parseCallableParameterList(
        TokenStream $stream,
        array $templates,
        array $aliasNativeTypes,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
    ): array {
        $openId = $stream->currentId();
        if ($openId !== null && TphpSyntax::isCastToken($openId)) {
            /** @var PhpToken $castTok */
            $castTok = $stream->advance();
            $innerParam = trim(substr($castTok->text, 1, -1));

            if (self::isReturnOnlyType($innerParam, $templates, $aliasNativeTypes)) {
                $err = new TranspileError(
                    "Type '{$innerParam}' can only be used as a return type and cannot be used as a callable parameter type",
                    $stream->sourceFile(),
                    $castTok->line,
                    'invalid_return_only_type',
                    $castTok->pos,
                    $castTok->pos + \strlen($castTok->text),
                );
                if (! $deferUnknownError) {
                    throw $err;
                }
                $deferredError ??= $err;
            }

            return [
                'params' => [$innerParam],
                'endOffset' => $castTok->pos + \strlen($castTok->text),
                'endLine' => $castTok->line,
            ];
        }

        $openLine = $stream->currentLine();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<string> $params */
        $params = [];

        if ($stream->currentText() !== ')') {
            while (true) {
                $stream->skipTrivia();
                if ($stream->eof()) {
                    throw new TranspileError('Unclosed `(` in callable type', $stream->sourceFile(), $openLine);
                }

                $pStart = $stream->currentOffset();
                $pLine = $stream->currentLine();
                $pType = self::parseUnion($stream, $templates, $aliasNativeTypes, false, false, $deferUnknownError, $deferredError);
                if ($pType === null) {
                    throw new TranspileError('Expected parameter type in callable signature', $stream->sourceFile(), $stream->currentLine());
                }

                if (self::isReturnOnlyType($pType['phpDoc'], $templates, $aliasNativeTypes)) {
                    $name = TphpSyntax::unwrapOuterParens(trim($pType['phpDoc']));
                    $err = new TranspileError(
                        "Type '{$name}' can only be used as a return type and cannot be used as a callable parameter type",
                        $stream->sourceFile(),
                        $pLine,
                        'invalid_return_only_type',
                        $pStart,
                        $pType['endOffset'],
                    );
                    if (! $deferUnknownError) {
                        throw $err;
                    }
                    $deferredError ??= $err;
                }

                $paramDoc = $pType['phpDoc'];
                $stream->skipTrivia();

                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $paramDoc .= ' &';
                    $stream->skipTrivia();
                }

                if ($stream->currentId() === \T_ELLIPSIS) {
                    $stream->advance();
                    $paramDoc .= (str_ends_with($paramDoc, '&') ? '...' : ' ...');
                    $stream->skipTrivia();
                }

                if ($stream->currentId() === \T_VARIABLE) {
                    /** @var PhpToken $varTok */
                    $varTok = $stream->advance();
                    $paramDoc .= (str_ends_with($paramDoc, '&') || str_ends_with($paramDoc, '...') ? '' : ' ') . $varTok->text;
                    $stream->skipTrivia();
                }

                if ($stream->currentText() === '=') {
                    $stream->advance();
                    $paramDoc .= '=';
                    $stream->skipTrivia();
                }

                $params[] = $paramDoc;

                if ($stream->currentText() === ',') {
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === ')') {
                        break;
                    }

                    continue;
                }

                break;
            }
        }

        if ($stream->currentText() !== ')') {
            throw new TranspileError('Unclosed `(` in callable type', $stream->sourceFile(), $openLine);
        }

        /** @var PhpToken $closeTok */
        $closeTok = $stream->advance();

        return [
            'params' => $params,
            'endOffset' => $closeTok->pos + 1,
            'endLine' => $closeTok->line,
        ];
    }

    private static function canStartShape(string $name): bool
    {
        $lower = strtolower($name);
        if (isset(self::COLLECTION_SHAPE_BASES[$lower])) {
            return true;
        }
        if (str_contains($lower, '-') || isset(self::NON_SHAPE_BUILTINS[$lower])) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}|null
     */
    private static function tryParseReturnShape(
        TokenStream $stream,
        string $baseName,
        array $templates,
        array $aliasNativeTypes,
        bool $deferUnknownError,
        ?TranspileError &$deferredError,
    ): ?array {
        $cp = $stream->checkpoint();

        $stream->advance();
        $stream->skipTrivia();
        $isEmptyBody = $stream->currentText() === '}';
        $stream->rollback($cp);

        if ($isEmptyBody) {
            $stream->advance();
            $stream->skipTrivia();
            $stream->advance();
            $stream->skipTrivia();
            $after = $stream->current();

            $isShapeContinuation = $after !== null && (
                $after->text === '{'
                || $after->id === \T_DOUBLE_ARROW
                || $after->text === '|'
                || $after->text === '&'
                || $after->text === ')'
                || $after->text === ','
                || $after->id === \T_VARIABLE
                || (TokenStream::isIdentifierLike($after) && strtolower($after->text) === 'mutates')
            );

            $stream->rollback($cp);

            if (! $isShapeContinuation) {
                return null;
            }
        }

        $savedErr = $deferredError;

        try {
            $shape = self::parseShapeType($stream, $baseName, $templates, $aliasNativeTypes, $deferUnknownError, $deferredError);
        } catch (TranspileError) {
            $deferredError = $savedErr;
            $stream->rollback($cp);

            return null;
        }

        $afterCp = $stream->checkpoint();
        $stream->skipTrivia();
        $afterShape = $stream->current();
        $stream->rollback($afterCp);

        $validAfterReturnShape = $afterShape !== null && (
            $afterShape->text === '{'
            || $afterShape->text === ';'
            || $afterShape->text === '|'
            || $afterShape->text === '&'
            || $afterShape->text === '['
            || $afterShape->text === ')'
            || $afterShape->text === ','
            || $afterShape->text === ':'
            || $afterShape->text === '>'
            || $afterShape->id === \T_SR
            || $afterShape->id === \T_IS_GREATER_OR_EQUAL
            || $afterShape->id === \T_SR_EQUAL
            || $afterShape->id === \T_DOUBLE_ARROW
            || $afterShape->id === \T_VARIABLE
            || (TokenStream::isIdentifierLike($afterShape) && strtolower($afterShape->text) === 'mutates')
        );

        if (! $validAfterReturnShape) {
            $deferredError = $savedErr;
            $stream->rollback($cp);

            return null;
        }

        return $shape;
    }

    /**
     * Parses `array{...}`, `list{...}`, `object{...}`, or `stdClass{...}` shapes.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}
     */
    private static function parseShapeType(
        TokenStream $stream,
        string $baseName,
        array $templates,
        array $aliasNativeTypes,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
    ): array {
        $openLine = $stream->currentLine();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<string> $items */
        $items = [];

        if ($stream->currentText() !== '}') {
            while (true) {
                $stream->skipTrivia();
                if ($stream->eof()) {
                    throw new TranspileError("Unclosed `{$baseName}{...}` shape", $stream->sourceFile(), $openLine);
                }

                if ($stream->currentId() === \T_ELLIPSIS) {
                    $stream->advance();
                    $restDoc = '...';
                    $stream->skipTrivia();
                    if ($stream->currentText() === '<') {
                        $restGen = self::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, false, $deferUnknownError, $deferredError);
                        $restDoc .= '<' . implode(', ', $restGen['phpDocArgs']) . '>';
                    } elseif ($stream->currentText() !== '}' && $stream->currentText() !== ',') {
                        $restType = self::parseUnion($stream, $templates, $aliasNativeTypes, false, false, $deferUnknownError, $deferredError);
                        if ($restType === null) {
                            throw new TranspileError("Expected rest type after `...` in `{$baseName}{...}` shape", $stream->sourceFile(), $stream->currentLine());
                        }
                        $restDoc .= self::normalizeShapeRestPhpDoc($restType['phpDoc']);
                    }
                    $items[] = $restDoc;
                } else {
                    $keyed = self::tryParseShapeKey($stream);
                    if ($keyed !== null) {
                        $stream->skipTrivia();
                        $valType = self::parseUnion($stream, $templates, $aliasNativeTypes, false, false, $deferUnknownError, $deferredError);
                        if ($valType === null) {
                            throw new TranspileError("Expected value type for shape key `{$keyed}`", $stream->sourceFile(), $stream->currentLine());
                        }
                        $items[] = $keyed . ' ' . $valType['phpDoc'];
                    } else {
                        $tupleVal = self::parseUnion($stream, $templates, $aliasNativeTypes, false, false, $deferUnknownError, $deferredError);
                        if ($tupleVal === null) {
                            throw new TranspileError("Expected item inside `{$baseName}{...}` shape", $stream->sourceFile(), $stream->currentLine());
                        }
                        $items[] = $tupleVal['phpDoc'];
                    }
                }

                $stream->skipTrivia();
                if ($stream->currentText() === ',') {
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '}') {
                        break;
                    }

                    continue;
                }

                break;
            }
        }

        if ($stream->currentText() !== '}') {
            throw new TranspileError("Unclosed `{$baseName}{...}` shape", $stream->sourceFile(), $openLine);
        }

        /** @var PhpToken $closeTok */
        $closeTok = $stream->advance();

        $lower = strtolower($baseName);
        $native = self::COLLECTION_SHAPE_BASES[$lower] ?? $baseName;

        return [
            'phpDoc' => $baseName . '{' . implode(', ', $items) . '}',
            'native' => $native,
            'isRich' => true,
            'endOffset' => $closeTok->pos + 1,
            'endLine' => $closeTok->line,
        ];
    }

    /**
     * Attempts to parse a shape key (`ident:`, `ident?:`, `'str':`, `0:`, `Class::CONST:`).
     * Rolls back cleanly if the item is an unkeyed tuple type instead.
     */
    private static function tryParseShapeKey(TokenStream $stream): ?string
    {
        $cp = $stream->checkpoint();
        $tok = $stream->current();
        if ($tok === null) {
            return null;
        }

        $keyText = null;
        if ($tok->id === \T_CONSTANT_ENCAPSED_STRING || $tok->id === \T_LNUMBER) {
            $stream->advance();
            $keyText = $tok->text;
        } elseif ($tok->text === '-' && $stream->rawPeek(1)?->id === \T_LNUMBER) {
            $stream->advance();
            /** @var PhpToken $numTok */
            $numTok = $stream->advance();
            $keyText = '-' . $numTok->text;
        } elseif (TokenStream::isNameToken($tok) || TokenStream::isIdentifierLike($tok)) {
            $stream->advance();
            $keyText = $tok->text;

            while (
                $stream->peekText() === '-'
                && ($stream->rawPeek(1)?->id === \T_LNUMBER || TokenStream::isIdentifierLike($stream->rawPeek(1)))
            ) {
                $stream->advance();
                /** @var PhpToken $part */
                $part = $stream->advance();
                $keyText .= '-' . $part->text;
            }

            if ($stream->peekId() === \T_DOUBLE_COLON && TokenStream::isIdentifierLike($stream->rawPeek(1))) {
                $stream->advance();
                /** @var PhpToken $constTok */
                $constTok = $stream->advance();
                $keyText .= '::' . $constTok->text;
            }
        }

        if ($keyText === null) {
            $stream->rollback($cp);

            return null;
        }

        $stream->skipTrivia();
        $optional = '';
        if ($stream->currentText() === '?') {
            $stream->advance();
            $optional = '?';
            $stream->skipTrivia();
        }

        if ($stream->currentText() === ':') {
            $stream->advance();

            return $keyText . $optional . ':';
        }

        $stream->rollback($cp);

        return null;
    }

    /**
     * Parses postfix `[]` (array shorthand) and `[OffsetType]` (offset access) suffixes.
     *
     * @param array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int} $base
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{phpDoc: string, native: string, isRich: bool, endOffset: int, endLine: int}
     */
    private static function parsePostfixSuffixes(
        TokenStream $stream,
        array $base,
        array $templates,
        array $aliasNativeTypes,
        bool $deferUnknownError = false,
        ?TranspileError &$deferredError = null,
    ): array {
        while ($stream->peekText() === '[') {
            $openLine = $stream->currentLine();
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentText() === ']') {
                /** @var PhpToken $closeTok */
                $closeTok = $stream->advance();
                $base = [
                    'phpDoc' => $base['phpDoc'] . '[]',
                    'native' => 'array',
                    'isRich' => true,
                    'endOffset' => $closeTok->pos + 1,
                    'endLine' => $closeTok->line,
                ];

                continue;
            }

            $offsetType = self::parseUnion($stream, $templates, $aliasNativeTypes, false, false, $deferUnknownError, $deferredError);
            if ($offsetType === null) {
                throw new TranspileError('Expected offset type or `]` after `[`', $stream->sourceFile(), $openLine);
            }

            $stream->skipTrivia();
            $closeTok = $stream->current();
            if ($closeTok === null || $closeTok->text !== ']') {
                throw new TranspileError('Unclosed `[` in offset access type', $stream->sourceFile(), $openLine);
            }
            $stream->advance();

            $base = [
                'phpDoc' => $base['phpDoc'] . '[' . $offsetType['phpDoc'] . ']',
                'native' => 'mixed',
                'isRich' => true,
                'endOffset' => $closeTok->pos + 1,
                'endLine' => $closeTok->line,
            ];
        }

        $rawNext = $stream->rawPeek();
        if ($rawNext !== null && $rawNext->id === \T_CLOSE_TAG) {
            $afterClose = $stream->rawPeek(1);
            $followedByCallParen = $afterClose !== null
                && $afterClose->id === \T_INLINE_HTML
                && str_starts_with(ltrim($afterClose->text, " \t"), '(');

            if (! $deferUnknownError || $followedByCallParen) {
                throw new TranspileError(
                    "Use `?{$base['phpDoc']}` instead of postfix `{$base['phpDoc']}?` for nullable types (`?>` closes the PHP tag)",
                    $stream->sourceFile(),
                    $rawNext->line,
                    'postfix_nullable_type',
                    $rawNext->pos,
                    $rawNext->pos + 1,
                );
            }
        }

        if ($rawNext !== null && $rawNext->text === '?') {
            $afterQ = $stream->peekSignificant(1);
            $isGenericArgFollow = $afterQ !== null && (
                $afterQ->text === ','
                || $afterQ->text === '>'
                || $afterQ->id === \T_SR
                || $afterQ->id === \T_IS_GREATER_OR_EQUAL
                || $afterQ->id === \T_SR_EQUAL
            );
            $isDefinitiveFollow = $isGenericArgFollow || (
                $afterQ !== null && (
                    ($afterQ->id === \T_VARIABLE && $afterQ->text !== '$this')
                    || $afterQ->text === '&'
                    || $afterQ->text === '|'
                    || $afterQ->id === \T_ELLIPSIS
                    || $afterQ->text === ')'
                    || $afterQ->text === '}'
                    || $afterQ->text === '{'
                    || $afterQ->text === ';'
                    || $afterQ->text === '='
                )
            );

            if (! $deferUnknownError && $isDefinitiveFollow) {
                throw new TranspileError(
                    "Use `?{$base['phpDoc']}` instead of postfix `{$base['phpDoc']}?` for nullable types",
                    $stream->sourceFile(),
                    $rawNext->line,
                    'postfix_nullable_type',
                    $rawNext->pos,
                    $rawNext->pos + 1,
                );
            }

            if ($deferUnknownError && $isGenericArgFollow) {
                $deferredError ??= new TranspileError(
                    "Use `?{$base['phpDoc']}` instead of postfix `{$base['phpDoc']}?` for nullable types",
                    $stream->sourceFile(),
                    $rawNext->line,
                    'postfix_nullable_type',
                    $rawNext->pos,
                    $rawNext->pos + 1,
                );
                $stream->advance();
                $base = [
                    'phpDoc' => $base['phpDoc'] . '?',
                    'native' => $base['native'],
                    'isRich' => true,
                    'endOffset' => $rawNext->pos + 1,
                    'endLine' => $rawNext->line,
                ];
            }
        }

        return $base;
    }

    private static function normalizeShapeRestPhpDoc(string $phpDoc): string
    {
        if (str_ends_with($phpDoc, '[]')) {
            return '<' . substr($phpDoc, 0, -2) . '>';
        }

        $anglePos = strpos($phpDoc, '<');
        if ($anglePos !== false && str_ends_with($phpDoc, '>')) {
            $base = strtolower(substr($phpDoc, 0, $anglePos));
            if (\in_array($base, ['array', 'list', 'non-empty-array', 'non-empty-list'], true)) {
                return substr($phpDoc, $anglePos);
            }
        }

        return '<' . $phpDoc . '>';
    }

    private static function createUnknownHyphenatedTypeError(string $name, string $file, int $line): TranspileError
    {
        $suggestion = NativeTypeLowerer::suggestTypeKeyword($name);
        $message = $suggestion !== null
            ? "Unknown type '{$name}'; did you mean '{$suggestion}'?"
            : "Unknown type '{$name}'";

        return new TranspileError($message, $file, $line);
    }

    private static function looksLikeGenericTypePrefix(TokenStream $stream): bool
    {
        $next = $stream->peekSignificant(1);
        if ($next === null) {
            return false;
        }

        return $next->text === '>'
            || $next->id === \T_SR
            || $next->id === \T_IS_GREATER_OR_EQUAL
            || $next->id === \T_SR_EQUAL
            || $next->text === ','
            || $next->text === '|'
            || $next->text === '&'
            || $next->text === '<'
            || $next->text === '[';
    }

    private static function formatArrowReturnPhpDoc(string $returnPhpDoc): string
    {
        return TphpSyntax::shouldWrapCallableReturnType($returnPhpDoc)
            ? ('(' . $returnPhpDoc . ')')
            : $returnPhpDoc;
    }
}
