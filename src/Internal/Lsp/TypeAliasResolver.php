<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use TypePHP\Lang\Internal\Autoload\ClassMapScanner;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Internal\Features\ImportType\ImportTypeSyntax;
use TypePHP\Lang\Internal\Features\TypeAlias\TypeAliasSyntax;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Util\Utf16;

/**
 * Resolves Go to Definition (Ctrl+Click) and rich Markdown hover previews for `.tphp`
 * `type` and `import type` aliases (as well as `.php` `@phpstan-type` / `@psalm-type` origins),
 * following re-exports and class inheritance with cycle protection (100% regex-free).
 *
 * @phpstan-type AliasDefinitionMatch array{
 *     targetPath: string,
 *     targetLine: int,
 *     targetCol: int,
 *     targetEndCol: int,
 *     originStartOffset: int,
 *     originEndOffset: int
 * }
 * @phpstan-type AliasHoverMatch array{
 *     markdown: string,
 *     originStartOffset: int,
 *     originEndOffset: int
 * }
 * @phpstan-type AliasBinding array{
 *     kind: 'type'|'import',
 *     localName: string,
 *     importedName: string,
 *     defText: string,
 *     docText: ?string,
 *     scopeLabel: string,
 *     declPath: string,
 *     declStartOffset: int,
 *     declEndOffset: int,
 *     declSource: string,
 *     sourceKind: 'class'|'method'|'function'|null,
 *     rawTarget: ?string,
 *     memberName: ?string,
 *     namespace: string,
 *     classImports: array<string, string>,
 *     functionImports: array<string, string>
 * }
 * @phpstan-type SourceLookup array{path: string, source: string}
 * @phpstan-type OriginResult array{
 *     foundOrigin: bool,
 *     targetPath: string,
 *     targetLine: int,
 *     targetCol: int,
 *     targetEndCol: int,
 *     defText: string,
 *     docText: ?string,
 *     originLabel: string,
 *     importedAs: ?string,
 *     importedFrom: ?string
 * }
 * @phpstan-type ScopeFrame array{
 *     id: int,
 *     kind: 'file'|'classlike'|'callable'|'block',
 *     scopeLabel: string,
 *     aliases: array<string, AliasBinding>,
 *     namespace: string,
 *     classImports: array<string, string>,
 *     functionImports: array<string, string>
 * }
 * @phpstan-type FromTargetHit array{
 *     kind: 'from_target',
 *     startOffset: int,
 *     endOffset: int,
 *     sourceKind: 'class'|'method'|'function',
 *     rawTarget: string,
 *     memberName: ?string,
 *     targetMemberOnly: bool,
 *     namespace: string,
 *     classImports: array<string, string>,
 *     functionImports: array<string, string>
 * }
 * @phpstan-type AliasHit array{
 *     kind: 'alias',
 *     startOffset: int,
 *     endOffset: int,
 *     binding: AliasBinding
 * }
 *
 * @internal
 */
final class TypeAliasResolver
{
    private const int MAX_CHAIN_DEPTH = 8;

    private const array DISALLOWED_USAGE_PREV_TOKENS = [
        \T_OBJECT_OPERATOR => true,
        \T_NULLSAFE_OBJECT_OPERATOR => true,
        \T_DOUBLE_COLON => true,
        \T_NS_SEPARATOR => true,
        \T_NEW => true,
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_FUNCTION => true,
        \T_CONST => true,
        \T_NAMESPACE => true,
        \T_USE => true,
        \T_EXTENDS => true,
        \T_IMPLEMENTS => true,
        \T_INSTANCEOF => true,
        \T_GOTO => true,
        \T_AS => true,
        \T_INSTEADOF => true,
        \T_CASE => true,
    ];

    /**
     * @var array<string, array<string, true>>
     */
    private static array $declaredSymbolsCache = [];

    public static function reset(): void
    {
        self::$declaredSymbolsCache = [];
    }

    /**
     * @param array<string, string> $openBuffers Normalized path => unsaved source text
     *
     * @return AliasDefinitionMatch|null
     */
    public static function resolveDefinition(
        string $source,
        int $line,
        int $utf16Column,
        string $filePath = '',
        ?string $projectRoot = null,
        array $openBuffers = [],
    ): ?array {
        if ($source === '' || (stripos($source, 'type') === false && stripos($source, 'import') === false)) {
            return null;
        }

        $cursorOffset = Utf16::positionToOffset($source, $line, $utf16Column);
        $hit = self::inspectAtCursor($source, $cursorOffset, $filePath);
        if ($hit === null) {
            return null;
        }

        if ($hit['kind'] === 'from_target') {
            return self::resolveFromTargetDefinition($hit, $source, $filePath, $projectRoot, $openBuffers);
        }

        $origin = self::resolveAliasOrigin($hit['binding'], $source, $filePath, $projectRoot, $openBuffers);

        return [
            'targetPath' => $origin['targetPath'],
            'targetLine' => $origin['targetLine'],
            'targetCol' => $origin['targetCol'],
            'targetEndCol' => $origin['targetEndCol'],
            'originStartOffset' => $hit['startOffset'],
            'originEndOffset' => $hit['endOffset'],
        ];
    }

    /**
     * @param array<string, string> $openBuffers Normalized path => unsaved source text
     *
     * @return AliasHoverMatch|null
     */
    public static function resolveHover(
        string $source,
        int $line,
        int $utf16Column,
        string $filePath = '',
        ?string $projectRoot = null,
        array $openBuffers = [],
        bool $allowFromTargetFallback = false,
    ): ?array {
        if ($source === '' || (stripos($source, 'type') === false && stripos($source, 'import') === false)) {
            return null;
        }

        $cursorOffset = Utf16::positionToOffset($source, $line, $utf16Column);
        $hit = self::inspectAtCursor($source, $cursorOffset, $filePath);
        if ($hit === null) {
            return null;
        }

        if ($hit['kind'] === 'from_target') {
            if (! $allowFromTargetFallback) {
                return null;
            }

            $label = self::formatFromTargetHover($hit);

            return [
                'markdown' => $label,
                'originStartOffset' => $hit['startOffset'],
                'originEndOffset' => $hit['endOffset'],
            ];
        }

        $origin = self::resolveAliasOrigin($hit['binding'], $source, $filePath, $projectRoot, $openBuffers);
        $markdown = self::formatAliasHoverMarkdown($hit['binding'], $origin);

        return [
            'markdown' => $markdown,
            'originStartOffset' => $hit['startOffset'],
            'originEndOffset' => $hit['endOffset'],
        ];
    }

    /**
     * @return AliasHit|FromTargetHit|null
     */
    private static function inspectAtCursor(string $source, int $cursorOffset, string $filePath): ?array
    {
        $stream = TokenStream::fromSource($source, $filePath);

        /** @var array<int, ScopeFrame> $allFrames */
        $allFrames = [
            0 => [
                'id' => 0,
                'kind' => 'file',
                'scopeLabel' => 'file',
                'aliases' => [],
                'namespace' => '',
                'classImports' => [],
                'functionImports' => [],
            ],
        ];
        $nextFrameId = 1;
        /** @var list<int> $stack */
        $stack = [0];

        $namespace = '';
        /** @var array<string, string> $classImports */
        $classImports = [];
        /** @var array<string, string> $functionImports */
        $functionImports = [];

        /** @var AliasHit|FromTargetHit|null $directHit */
        $directHit = null;
        /** @var array{name: string, startOffset: int, endOffset: int, frameIds: list<int>}|null $usageCandidate */
        $usageCandidate = null;
        $pendingHeaderName = null;
        $pendingHeaderStart = 0;
        $pendingHeaderEnd = 0;
        $pendingCallableName = null;
        $pendingCallableStart = 0;
        $pendingCallableEnd = 0;
        $pendingClassLike = false;
        $pendingClassLabel = '';
        $pendingCallable = false;
        $pendingCallableLabel = '';
        $pendingBracedNamespace = false;
        $pendingAnonClass = false;

        $inHeader = false;
        $headerParenDepth = 0;

        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if (TokenStream::isTrivia($tok)) {
                $stream->advance();

                continue;
            }

            $tokIdx = $stream->index();
            $tokStart = $tok->pos;
            $tokEnd = $tokStart + \strlen($tok->text);
            $topId = $stack[\count($stack) - 1];
            $topKind = $allFrames[$topId]['kind'];

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_NAMESPACE && $topKind === 'file') {
                $nsCp = $stream->checkpoint();
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;
                    $classImports = [];
                    $functionImports = [];
                    $topFrame = $allFrames[$topId];
                    $topFrame['namespace'] = $namespace;
                    $topFrame['classImports'] = [];
                    $topFrame['functionImports'] = [];
                    $allFrames[$topId] = $topFrame;

                    $stream->skipTrivia();
                    if ($stream->currentText() === '{') {
                        $pendingBracedNamespace = true;
                    }

                    continue;
                }
                $stream->rollback($nsCp);
            }

            if ($tok->id === \T_USE && $topKind === 'file') {
                TphpSyntax::consumeFileUseImports($stream, $classImports, $functionImports);
                $topFrame = $allFrames[$topId];
                $topFrame['classImports'] = $classImports;
                $topFrame['functionImports'] = $functionImports;
                $allFrames[$topId] = $topFrame;

                continue;
            }

            if ($tok->id === \T_NEW && ! $inHeader && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                $pendingAnonClass = true;
                $pendingClassLike = true;
                $pendingClassLabel = 'anonymous class';
                $pendingHeaderName = null;
                $inHeader = true;
                $headerParenDepth = 0;
                $stream->advance();
                $stream->skipAttributeGroups();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_READONLY) {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                if ($stream->currentId() === \T_CLASS) {
                    $stream->advance();
                }

                continue;
            }

            if (! $inHeader && TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
                    $pendingClassLike = true;
                    $pendingAnonClass = false;
                    $pendingClassLabel = $namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text;
                    $pendingHeaderName = null;
                    $inHeader = true;
                    $headerParenDepth = 0;
                    $stream->advance();

                    continue;
                }

                continue;
            }

            if ($tok->id === \T_FUNCTION || $tok->id === \T_FN) {
                $isFn = $tok->id === \T_FN;
                $nextSig = $stream->peekSignificant(1);
                $callableLabel = $isFn ? 'arrow closure' : 'closure';
                if (! $isFn && $nextSig !== null) {
                    if ($nextSig->text === '&') {
                        $afterAmp = $stream->peekSignificant(2);
                        if ($afterAmp !== null && TokenStream::isIdentifierLike($afterAmp)) {
                            $callableLabel = $afterAmp->text . '()';
                        }
                    } elseif (TokenStream::isIdentifierLike($nextSig)) {
                        $callableLabel = $nextSig->text . '()';
                    }
                }
                if (! $isFn && ! $inHeader) {
                    $pendingCallable = true;
                    $pendingCallableLabel = $callableLabel;
                    $pendingCallableName = null;
                }
                $stream->advance();

                continue;
            }

            if (
                $tok->id === \T_STRING
                && ($topKind === 'file' || $topKind === 'classlike' || $topKind === 'callable')
                && ! $inHeader
                && strtolower($tok->text) === 'type'
                && TypeAliasSyntax::matches($stream)
            ) {
                $parsed = self::consumeTypeAliasStatement(
                    $stream,
                    $source,
                    $filePath,
                    $allFrames[$topId]['scopeLabel'],
                    $namespace,
                    $classImports,
                    $functionImports,
                    $cursorOffset,
                    $directHit,
                    $usageCandidate,
                    $stack,
                );
                if ($parsed !== null) {
                    $topFrame = $allFrames[$topId];
                    $topFrame['aliases'][$parsed['localName']] = $parsed;
                    $allFrames[$topId] = $topFrame;
                }

                continue;
            }

            if (
                $tok->id === \T_STRING
                && ($topKind === 'file' || $topKind === 'classlike' || $topKind === 'callable')
                && ! $inHeader
                && strtolower($tok->text) === 'import'
                && ImportTypeSyntax::matches($stream)
            ) {
                $bindings = self::consumeImportTypeStatement(
                    $stream,
                    $source,
                    $filePath,
                    $allFrames[$topId]['scopeLabel'],
                    $namespace,
                    $classImports,
                    $functionImports,
                    $cursorOffset,
                    $directHit,
                );
                foreach ($bindings as $binding) {
                    $topFrame = $allFrames[$topId];
                    $topFrame['aliases'][$binding['localName']] = $binding;
                    $allFrames[$topId] = $topFrame;
                }

                continue;
            }

            if ($inHeader) {
                if ($tok->text === '(') {
                    $headerParenDepth++;
                } elseif ($tok->text === ')' && $headerParenDepth > 0) {
                    $headerParenDepth--;
                } elseif ($tok->text === ';' && $headerParenDepth === 0) {
                    if ($pendingHeaderName !== null) {
                        $usageCandidate = [
                            'name' => $pendingHeaderName,
                            'startOffset' => $pendingHeaderStart,
                            'endOffset' => $pendingHeaderEnd,
                            'frameIds' => $stack,
                        ];
                    }
                    $pendingClassLike = false;
                    $pendingAnonClass = false;
                    $pendingHeaderName = null;
                    $inHeader = false;
                }
            }

            if (TokenStream::isOpenBrace($tok)) {
                if ($inHeader && $headerParenDepth > 0) {
                    $frameId = $nextFrameId++;
                    $allFrames[$frameId] = [
                        'id' => $frameId,
                        'kind' => 'block',
                        'scopeLabel' => $allFrames[$topId]['scopeLabel'],
                        'aliases' => [],
                        'namespace' => $namespace,
                        'classImports' => $classImports,
                        'functionImports' => $functionImports,
                    ];
                    $stack[] = $frameId;
                } elseif ($pendingBracedNamespace) {
                    $frameId = $nextFrameId++;
                    $allFrames[$frameId] = [
                        'id' => $frameId,
                        'kind' => 'file',
                        'scopeLabel' => $namespace !== '' ? $namespace : 'file',
                        'aliases' => [],
                        'namespace' => $namespace,
                        'classImports' => $classImports,
                        'functionImports' => $functionImports,
                    ];
                    $stack[] = $frameId;
                    $pendingBracedNamespace = false;
                } elseif ($pendingClassLike) {
                    $frameId = $nextFrameId++;
                    $allFrames[$frameId] = [
                        'id' => $frameId,
                        'kind' => 'classlike',
                        'scopeLabel' => $pendingClassLabel,
                        'aliases' => [],
                        'namespace' => $namespace,
                        'classImports' => $classImports,
                        'functionImports' => $functionImports,
                    ];
                    if ($pendingHeaderName !== null) {
                        $usageCandidate = [
                            'name' => $pendingHeaderName,
                            'startOffset' => $pendingHeaderStart,
                            'endOffset' => $pendingHeaderEnd,
                            'frameIds' => $pendingAnonClass ? [0, $frameId] : [...$stack, $frameId],
                        ];
                        $pendingHeaderName = null;
                    }
                    $stack[] = $frameId;
                    $pendingClassLike = false;
                    $pendingAnonClass = false;
                    $inHeader = false;
                } elseif ($pendingCallable) {
                    $frameId = $nextFrameId++;
                    $allFrames[$frameId] = [
                        'id' => $frameId,
                        'kind' => 'callable',
                        'scopeLabel' => $pendingCallableLabel,
                        'aliases' => [],
                        'namespace' => $namespace,
                        'classImports' => $classImports,
                        'functionImports' => $functionImports,
                    ];
                    if ($pendingCallableName !== null) {
                        $usageCandidate = [
                            'name' => $pendingCallableName,
                            'startOffset' => $pendingCallableStart,
                            'endOffset' => $pendingCallableEnd,
                            'frameIds' => [...$stack, $frameId],
                        ];
                        $pendingCallableName = null;
                    }
                    $stack[] = $frameId;
                    $pendingCallable = false;
                } else {
                    $frameId = $nextFrameId++;
                    $allFrames[$frameId] = [
                        'id' => $frameId,
                        'kind' => 'block',
                        'scopeLabel' => $allFrames[$topId]['scopeLabel'],
                        'aliases' => [],
                        'namespace' => $namespace,
                        'classImports' => $classImports,
                        'functionImports' => $functionImports,
                    ];
                    $stack[] = $frameId;
                }

                $stream->advance();

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                if (\count($stack) > 1) {
                    $poppedId = array_pop($stack);
                    if ($allFrames[$poppedId]['kind'] === 'file') {
                        $namespace = '';
                        $classImports = [];
                        $functionImports = [];
                    }
                }
                $stream->advance();

                continue;
            }

            if (($tok->text === ';' || $tok->id === \T_DOUBLE_ARROW) && $pendingCallable) {
                if ($pendingCallableName !== null) {
                    $usageCandidate = [
                        'name' => $pendingCallableName,
                        'startOffset' => $pendingCallableStart,
                        'endOffset' => $pendingCallableEnd,
                        'frameIds' => $stack,
                    ];
                    $pendingCallableName = null;
                }
                $pendingCallable = false;
            }

            if (
                $directHit === null
                && $tok->id === \T_STRING
                && $cursorOffset >= $tokStart
                && $cursorOffset <= $tokEnd
                && self::isPossibleAliasUsageToken($stream, $tokIdx)
            ) {
                if ($inHeader) {
                    $pendingHeaderName = $tok->text;
                    $pendingHeaderStart = $tokStart;
                    $pendingHeaderEnd = $tokEnd;
                } elseif ($pendingCallable) {
                    $pendingCallableName = $tok->text;
                    $pendingCallableStart = $tokStart;
                    $pendingCallableEnd = $tokEnd;
                } else {
                    $usageCandidate = [
                        'name' => $tok->text,
                        'startOffset' => $tokStart,
                        'endOffset' => $tokEnd,
                        'frameIds' => $stack,
                    ];
                }
            }

            $stream->advance();
        }

        if ($directHit !== null) {
            return $directHit;
        }

        if ($usageCandidate !== null) {
            $name = $usageCandidate['name'];
            $frameIds = $usageCandidate['frameIds'];
            for ($i = \count($frameIds) - 1; $i >= 0; $i--) {
                $fid = $frameIds[$i];
                if (isset($allFrames[$fid]['aliases'][$name])) {
                    return [
                        'kind' => 'alias',
                        'startOffset' => $usageCandidate['startOffset'],
                        'endOffset' => $usageCandidate['endOffset'],
                        'binding' => $allFrames[$fid]['aliases'][$name],
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     * @param list<int> $stack
     * @param AliasHit|FromTargetHit|null $directHit
     *
     * @param-out AliasHit|FromTargetHit|null $directHit
     *
     * @param array{name: string, startOffset: int, endOffset: int, frameIds: list<int>}|null $usageCandidate
     *
     * @param-out array{name: string, startOffset: int, endOffset: int, frameIds: list<int>}|null $usageCandidate
     *
     * @return AliasBinding|null
     */
    private static function consumeTypeAliasStatement(
        TokenStream $stream,
        string $source,
        string $filePath,
        string $scopeLabel,
        string $namespace,
        array $classImports,
        array $functionImports,
        int $cursorOffset,
        ?array &$directHit,
        ?array &$usageCandidate,
        array $stack,
    ): ?array {
        $kwIdx = $stream->index();
        $docTok = TphpSyntax::findDeclarationDocblock($stream, $kwIdx);
        $kwTok = $stream->advance();
        if ($kwTok === null) {
            return null;
        }

        $stream->skipTrivia();
        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return null;
        }
        $aliasName = $nameTok->text;
        $nameStart = $nameTok->pos;
        $nameEnd = $nameStart + \strlen($aliasName);
        $stream->advance();

        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $semiEnd = null;
        $seenEq = false;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }
            if (TokenStream::isTrivia($t)) {
                $stream->advance();

                continue;
            }

            if ($t->text === '(') {
                $paren++;
            } elseif ($t->text === ')' && $paren > 0) {
                $paren--;
            } elseif ($t->text === '[') {
                $bracket++;
            } elseif ($t->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif (TokenStream::isOpenBrace($t)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($t)) {
                if ($brace === 0) {
                    break;
                }
                $brace--;
            } elseif ($t->text === '=' && $paren === 0 && $bracket === 0 && $brace === 0) {
                $seenEq = true;
            } elseif ($t->text === ';' && $paren === 0 && $bracket === 0 && $brace === 0) {
                $semiEnd = $t->pos + 1;
                $stream->advance();

                break;
            } elseif (
                $seenEq
                && $directHit === null
                && $t->id === \T_STRING
                && $cursorOffset >= $t->pos
                && $cursorOffset <= $t->pos + \strlen($t->text)
                && self::isPossibleAliasUsageToken($stream, $stream->index())
            ) {
                $usageCandidate = [
                    'name' => $t->text,
                    'startOffset' => $t->pos,
                    'endOffset' => $t->pos + \strlen($t->text),
                    'frameIds' => $stack,
                ];
            }

            $stream->advance();
        }

        if ($semiEnd === null) {
            return null;
        }

        $defText = self::normalizeSnippetIndent(substr($source, $kwTok->pos, $semiEnd - $kwTok->pos));
        $binding = [
            'kind' => 'type',
            'localName' => $aliasName,
            'importedName' => $aliasName,
            'defText' => $defText,
            'docText' => $docTok?->text,
            'scopeLabel' => $scopeLabel,
            'declPath' => $filePath,
            'declStartOffset' => $nameStart,
            'declEndOffset' => $nameEnd,
            'declSource' => $source,
            'sourceKind' => null,
            'rawTarget' => null,
            'memberName' => null,
            'namespace' => $namespace,
            'classImports' => $classImports,
            'functionImports' => $functionImports,
        ];

        if ($cursorOffset >= $nameStart && $cursorOffset <= $nameEnd) {
            $directHit = [
                'kind' => 'alias',
                'startOffset' => $nameStart,
                'endOffset' => $nameEnd,
                'binding' => $binding,
            ];
        }

        return $binding;
    }

    /**
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     * @param AliasHit|FromTargetHit|null $directHit
     *
     * @param-out AliasHit|FromTargetHit|null $directHit
     *
     * @return list<AliasBinding>
     */
    private static function consumeImportTypeStatement(
        TokenStream $stream,
        string $source,
        string $filePath,
        string $scopeLabel,
        string $namespace,
        array $classImports,
        array $functionImports,
        int $cursorOffset,
        ?array &$directHit,
    ): array {
        $kwIdx = $stream->index();
        $docTok = TphpSyntax::findDeclarationDocblock($stream, $kwIdx);
        $importTok = $stream->advance();
        if ($importTok === null) {
            return [];
        }
        $stmtStart = $importTok->pos;

        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<array{imported: string, importedStart: int, importedEnd: int, as: ?string, asStart: ?int, asEnd: ?int}> $entries */
        $entries = [];

        if ($stream->currentText() === '{') {
            $stream->advance();
            while (! $stream->eof()) {
                $stream->skipTrivia();
                if ($stream->currentText() === '}') {
                    $stream->advance();

                    break;
                }
                $aTok = $stream->current();
                if ($aTok === null || ! TokenStream::isIdentifierLike($aTok)) {
                    break;
                }
                $imported = $aTok->text;
                $importedStart = $aTok->pos;
                $importedEnd = $importedStart + \strlen($imported);
                $stream->advance();
                $stream->skipTrivia();

                $asName = null;
                $asStart = null;
                $asEnd = null;
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $asTok = $stream->current();
                    if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                        $asName = $asTok->text;
                        $asStart = $asTok->pos;
                        $asEnd = $asStart + \strlen($asName);
                        $stream->advance();
                        $stream->skipTrivia();
                    }
                }

                $entries[] = [
                    'imported' => $imported,
                    'importedStart' => $importedStart,
                    'importedEnd' => $importedEnd,
                    'as' => $asName,
                    'asStart' => $asStart,
                    'asEnd' => $asEnd,
                ];

                if ($stream->currentText() === ',') {
                    $stream->advance();

                    continue;
                }
                if ($stream->currentText() === '}') {
                    $stream->advance();
                }

                break;
            }
        } else {
            $aTok = $stream->current();
            if ($aTok !== null && TokenStream::isIdentifierLike($aTok)) {
                $imported = $aTok->text;
                $importedStart = $aTok->pos;
                $importedEnd = $importedStart + \strlen($imported);
                $stream->advance();
                $stream->skipTrivia();

                $asName = null;
                $asStart = null;
                $asEnd = null;
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $asTok = $stream->current();
                    if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                        $asName = $asTok->text;
                        $asStart = $asTok->pos;
                        $asEnd = $asStart + \strlen($asName);
                        $stream->advance();
                    }
                }

                $entries[] = [
                    'imported' => $imported,
                    'importedStart' => $importedStart,
                    'importedEnd' => $importedEnd,
                    'as' => $asName,
                    'asStart' => $asStart,
                    'asEnd' => $asEnd,
                ];
            }
        }

        /** @var 'class'|'method'|'function'|null $sourceKind */
        $sourceKind = null;
        $rawTarget = null;
        $memberName = null;
        $targetStart = 0;
        $targetEnd = 0;
        $memberStart = 0;
        $memberEnd = 0;

        $stream->skipTrivia();
        $fromTok = $stream->current();
        if ($fromTok !== null && strtolower($fromTok->text) === 'from') {
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentId() === \T_FUNCTION) {
                $stream->advance();
                $stream->skipTrivia();
                $fnTok = $stream->current();
                if ($fnTok !== null && (TokenStream::isNameToken($fnTok) || TokenStream::isIdentifierLike($fnTok))) {
                    $sourceKind = 'function';
                    $rawTarget = $fnTok->text;
                    $targetStart = $fnTok->pos;
                    $targetEnd = $targetStart + \strlen($rawTarget);
                    $stream->advance();
                }
            } else {
                $targetTok = $stream->current();
                if ($targetTok !== null && (TokenStream::isNameToken($targetTok) || TokenStream::isIdentifierLike($targetTok))) {
                    $sourceKind = 'class';
                    $rawTarget = $targetTok->text;
                    $targetStart = $targetTok->pos;
                    $targetEnd = $targetStart + \strlen($rawTarget);
                    $stream->advance();

                    if ($stream->rawPeek()?->id === \T_DOUBLE_COLON) {
                        $stream->advance();
                        $mTok = $stream->current();
                        if ($mTok !== null && TokenStream::isIdentifierLike($mTok)) {
                            $sourceKind = 'method';
                            $memberName = $mTok->text;
                            $memberStart = $mTok->pos;
                            $memberEnd = $memberStart + \strlen($memberName);
                            $stream->advance();
                        }
                    }
                }
            }
        }

        $stmtEnd = $stream->currentOffset();
        while (! $stream->eof() && $stream->currentText() !== ';') {
            $stream->advance();
        }
        if ($stream->currentText() === ';') {
            $stmtEnd = $stream->currentOffset() + 1;
            $stream->advance();
        }

        $stmtText = self::normalizeSnippetIndent(substr($source, $stmtStart, max(0, $stmtEnd - $stmtStart)));

        if ($sourceKind !== null && $rawTarget !== null) {
            if ($memberEnd > $memberStart && $cursorOffset >= $memberStart && $cursorOffset <= $memberEnd) {
                $directHit = [
                    'kind' => 'from_target',
                    'startOffset' => $memberStart,
                    'endOffset' => $memberEnd,
                    'sourceKind' => 'method',
                    'rawTarget' => $rawTarget,
                    'memberName' => $memberName,
                    'targetMemberOnly' => true,
                    'namespace' => $namespace,
                    'classImports' => $classImports,
                    'functionImports' => $functionImports,
                ];
            } elseif ($targetEnd > $targetStart && $cursorOffset >= $targetStart && $cursorOffset <= $targetEnd) {
                $directHit = [
                    'kind' => 'from_target',
                    'startOffset' => $targetStart,
                    'endOffset' => $targetEnd,
                    'sourceKind' => $sourceKind === 'function' ? 'function' : 'class',
                    'rawTarget' => $rawTarget,
                    'memberName' => null,
                    'targetMemberOnly' => false,
                    'namespace' => $namespace,
                    'classImports' => $classImports,
                    'functionImports' => $functionImports,
                ];
            }
        }

        /** @var list<AliasBinding> $bindings */
        $bindings = [];
        foreach ($entries as $entry) {
            $localName = $entry['as'] ?? $entry['imported'];
            $localStart = $entry['asStart'] ?? $entry['importedStart'];
            $localEnd = $entry['asEnd'] ?? $entry['importedEnd'];

            $binding = [
                'kind' => 'import',
                'localName' => $localName,
                'importedName' => $entry['imported'],
                'defText' => $stmtText,
                'docText' => $docTok?->text,
                'scopeLabel' => $scopeLabel,
                'declPath' => $filePath,
                'declStartOffset' => $localStart,
                'declEndOffset' => $localEnd,
                'declSource' => $source,
                'sourceKind' => $sourceKind,
                'rawTarget' => $rawTarget,
                'memberName' => $memberName,
                'namespace' => $namespace,
                'classImports' => $classImports,
                'functionImports' => $functionImports,
            ];
            $bindings[] = $binding;

            if ($directHit === null) {
                if ($cursorOffset >= $entry['importedStart'] && $cursorOffset <= $entry['importedEnd']) {
                    $directHit = [
                        'kind' => 'alias',
                        'startOffset' => $entry['importedStart'],
                        'endOffset' => $entry['importedEnd'],
                        'binding' => $binding,
                    ];
                } elseif (
                    $entry['asStart'] !== null
                    && $entry['asEnd'] !== null
                    && $cursorOffset >= $entry['asStart']
                    && $cursorOffset <= $entry['asEnd']
                ) {
                    $directHit = [
                        'kind' => 'alias',
                        'startOffset' => $entry['asStart'],
                        'endOffset' => $entry['asEnd'],
                        'binding' => $binding,
                    ];
                }
            }
        }

        return $bindings;
    }

    /**
     * @param AliasBinding $binding
     * @param array<string, string> $openBuffers
     *
     * @return OriginResult
     */
    private static function resolveAliasOrigin(
        array $binding,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): array {
        $declStartPos = Utf16::offsetToPosition($binding['declSource'], $binding['declStartOffset']);
        $declEndPos = Utf16::offsetToPosition($binding['declSource'], $binding['declEndOffset']);

        if ($binding['kind'] === 'type' || $binding['sourceKind'] === null || $binding['rawTarget'] === null) {
            return [
                'foundOrigin' => $binding['kind'] === 'type',
                'targetPath' => $binding['declPath'],
                'targetLine' => $declStartPos['line'],
                'targetCol' => $declStartPos['column'],
                'targetEndCol' => $declEndPos['column'],
                'defText' => $binding['defText'],
                'docText' => $binding['docText'],
                'originLabel' => $binding['scopeLabel'],
                'importedAs' => null,
                'importedFrom' => null,
            ];
        }

        $importedAs = $binding['localName'] !== $binding['importedName'] ? $binding['localName'] : null;
        $sourceKind = $binding['sourceKind'];
        $rawTarget = $binding['rawTarget'];
        $memberName = $binding['memberName'];
        $namespace = $binding['namespace'];
        $classImports = $binding['classImports'];
        $functionImports = $binding['functionImports'];
        $wantedName = $binding['importedName'];

        $initialFrom = self::resolveSourceLabel($sourceKind, $rawTarget, $memberName, $namespace, $classImports, $functionImports);

        /** @var array<string, true> $visited */
        $visited = [];
        $depth = 0;

        while ($depth < self::MAX_CHAIN_DEPTH) {
            $depth++;
            $visitKey = strtolower($sourceKind . ':' . $rawTarget . ':' . ($memberName ?? '') . ':' . $wantedName . ':' . $namespace);
            if (isset($visited[$visitKey])) {
                break;
            }
            $visited[$visitKey] = true;

            $found = self::lookupAliasInTarget(
                $sourceKind,
                $rawTarget,
                $memberName,
                $wantedName,
                $namespace,
                $classImports,
                $functionImports,
                $currentSource,
                $currentFilePath,
                $projectRoot,
                $openBuffers,
            );

            if ($found === null) {
                break;
            }

            if ($found['kind'] === 'definition') {
                return [
                    'foundOrigin' => true,
                    'targetPath' => $found['targetPath'],
                    'targetLine' => $found['targetLine'],
                    'targetCol' => $found['targetCol'],
                    'targetEndCol' => $found['targetEndCol'],
                    'defText' => $found['defText'],
                    'docText' => $found['docText'],
                    'originLabel' => $found['originLabel'],
                    'importedAs' => $importedAs,
                    'importedFrom' => $initialFrom,
                ];
            }

            $sourceKind = $found['sourceKind'];
            $rawTarget = $found['rawTarget'];
            $memberName = $found['memberName'];
            $wantedName = $found['importedName'];
            $namespace = $found['namespace'];
            $classImports = $found['classImports'];
            $functionImports = $found['functionImports'];
        }

        return [
            'foundOrigin' => false,
            'targetPath' => $binding['declPath'],
            'targetLine' => $declStartPos['line'],
            'targetCol' => $declStartPos['column'],
            'targetEndCol' => $declEndPos['column'],
            'defText' => $binding['defText'],
            'docText' => $binding['docText'],
            'originLabel' => $binding['scopeLabel'],
            'importedAs' => $importedAs,
            'importedFrom' => $initialFrom,
        ];
    }

    /**
     * @param 'class'|'method'|'function' $sourceKind
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     * @param array<string, string> $openBuffers
     *
     * @return (array{kind: 'definition', targetPath: string, targetLine: int, targetCol: int, targetEndCol: int, defText: string, docText: ?string, originLabel: string}|array{kind: 'reexport', sourceKind: 'class'|'method'|'function', rawTarget: string, memberName: ?string, importedName: string, namespace: string, classImports: array<string, string>, functionImports: array<string, string>}|null)
     */
    private static function lookupAliasInTarget(
        string $sourceKind,
        string $rawTarget,
        ?string $memberName,
        string $wantedName,
        string $namespace,
        array $classImports,
        array $functionImports,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        if ($sourceKind === 'function') {
            foreach (self::functionFqcnCandidates($rawTarget, $namespace, $functionImports) as $fnFqcn) {
                $loaded = self::loadSourceForFunction($fnFqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
                if ($loaded === null) {
                    continue;
                }
                $hit = self::findAliasInFunctionSource($loaded['source'], $loaded['path'], $fnFqcn, $wantedName);
                if ($hit !== null) {
                    return $hit;
                }
            }

            return null;
        }

        $rootFqcn = HierarchySymbolScanner::resolveName($rawTarget, $namespace, $classImports);
        /** @var list<string> $queue */
        $queue = [$rootFqcn];
        /** @var array<string, true> $seenClasses */
        $seenClasses = [];
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $fqcn = ltrim($queue[$qIdx++], '\\');
            $lowerFqcn = strtolower($fqcn);
            if ($lowerFqcn === '' || isset($seenClasses[$lowerFqcn])) {
                continue;
            }
            $seenClasses[$lowerFqcn] = true;

            $loaded = self::loadSourceForClass($fqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($loaded === null) {
                continue;
            }

            if ($sourceKind === 'method' && $memberName !== null) {
                $methodHit = self::findAliasInMethodSource($loaded['source'], $loaded['path'], $fqcn, $memberName, $wantedName);
                if ($methodHit !== null) {
                    return $methodHit;
                }

                break;
            }

            $classRes = self::findAliasInClassSource($loaded['source'], $loaded['path'], $fqcn, $wantedName);
            if ($classRes['hit'] !== null) {
                return $classRes['hit'];
            }

            foreach ($classRes['parents'] as $parent) {
                $queue[] = $parent;
            }
        }

        return null;
    }

    /**
     * @return array{hit: (array{kind: 'definition', targetPath: string, targetLine: int, targetCol: int, targetEndCol: int, defText: string, docText: ?string, originLabel: string}|array{kind: 'reexport', sourceKind: 'class'|'method'|'function', rawTarget: string, memberName: ?string, importedName: string, namespace: string, classImports: array<string, string>, functionImports: array<string, string>}|null), parents: list<string>}
     */
    private static function findAliasInClassSource(
        string $source,
        string $path,
        string $targetFqcn,
        string $wantedName,
    ): array {
        $stream = TokenStream::fromSource($source, $path);
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $namespace = '';
        /** @var array<string, string> $classImports */
        $classImports = [];
        /** @var array<string, string> $functionImports */
        $functionImports = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;
                    $classImports = [];
                    $functionImports = [];

                    continue;
                }
            }

            if ($tok->id === \T_USE) {
                TphpSyntax::consumeFileUseImports($stream, $classImports, $functionImports);

                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $docTok = TphpSyntax::findDeclarationDocblock($stream, $stream->index());
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    continue;
                }
                $fullFqcn = $namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text;
                $isMatch = strtolower($fullFqcn) === $targetLower;
                $stream->advance();

                /** @var list<string> $parents */
                $parents = [];
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $c = $stream->current();
                    if ($c === null || TokenStream::isOpenBrace($c) || $c->text === ';') {
                        break;
                    }
                    if ($isMatch && ($c->id === \T_EXTENDS || $c->id === \T_IMPLEMENTS)) {
                        $stream->advance();
                        while (! $stream->eof()) {
                            $stream->skipTrivia();
                            $pTok = $stream->current();
                            if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                                break;
                            }
                            $parents[] = HierarchySymbolScanner::resolveName($pTok->text, $namespace, $classImports);
                            $stream->advance();
                            if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                                TphpSyntax::skipAngles($stream);
                            }
                            $stream->skipTrivia();
                            if ($stream->currentText() === '(') {
                                $stream->skipBalanced('(', ')');
                                $stream->skipTrivia();
                            }
                            if ($stream->currentText() === ',') {
                                $stream->advance();

                                continue;
                            }

                            break;
                        }

                        continue;
                    }
                    $stream->advance();
                }

                if ($isMatch) {
                    if ($docTok !== null) {
                        $docHit = self::findAliasInDocComment($docTok, $source, $path, $fullFqcn, $wantedName, $namespace, $classImports, $functionImports);
                        if ($docHit !== null) {
                            return ['hit' => $docHit, 'parents' => $parents];
                        }
                    }

                    if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                        $bodyHit = self::scanDirectScopeForAlias($stream, $source, $path, $fullFqcn, $wantedName, $namespace, $classImports, $functionImports, $parents);
                        if ($bodyHit !== null) {
                            return ['hit' => $bodyHit, 'parents' => $parents];
                        }
                    }

                    return ['hit' => null, 'parents' => $parents];
                }

                if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                    $stream->skipBalanced('{', '}');
                }

                continue;
            }

            $stream->advance();
        }

        return ['hit' => null, 'parents' => []];
    }

    /**
     * @return (array{kind: 'definition', targetPath: string, targetLine: int, targetCol: int, targetEndCol: int, defText: string, docText: ?string, originLabel: string}|array{kind: 'reexport', sourceKind: 'class'|'method'|'function', rawTarget: string, memberName: ?string, importedName: string, namespace: string, classImports: array<string, string>, functionImports: array<string, string>}|null)
     */
    private static function findAliasInMethodSource(
        string $source,
        string $path,
        string $targetFqcn,
        string $methodName,
        string $wantedName,
    ): ?array {
        $stream = TokenStream::fromSource($source, $path);
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $methodLower = strtolower($methodName);
        $namespace = '';
        /** @var array<string, string> $classImports */
        $classImports = [];
        /** @var array<string, string> $functionImports */
        $functionImports = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;
                    $classImports = [];
                    $functionImports = [];

                    continue;
                }
            }

            if ($tok->id === \T_USE) {
                TphpSyntax::consumeFileUseImports($stream, $classImports, $functionImports);

                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    continue;
                }
                $fullFqcn = $namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text;
                if (strtolower($fullFqcn) !== $targetLower) {
                    if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                        $stream->skipBalanced('{', '}');
                    }

                    continue;
                }

                if (! TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                    return null;
                }
                $stream->advance();

                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $mTok = $stream->current();
                    if ($mTok === null || TokenStream::isCloseBrace($mTok)) {
                        return null;
                    }
                    if ($mTok->id === \T_FUNCTION) {
                        $docTok = TphpSyntax::findDeclarationDocblock($stream, $stream->index());
                        $stream->advance();
                        $stream->skipTrivia();
                        if ($stream->currentText() === '&') {
                            $stream->advance();
                            $stream->skipTrivia();
                        }
                        $mnTok = $stream->current();
                        if ($mnTok !== null && TokenStream::isIdentifierLike($mnTok) && strtolower($mnTok->text) === $methodLower) {
                            $label = $fullFqcn . '::' . $mnTok->text . '()';
                            if ($docTok !== null) {
                                $docHit = self::findAliasInDocComment($docTok, $source, $path, $label, $wantedName, $namespace, $classImports, $functionImports);
                                if ($docHit !== null) {
                                    return $docHit;
                                }
                            }
                            while (! $stream->eof()) {
                                $stream->skipTrivia();
                                $c = $stream->current();
                                if ($c === null || $c->text === ';') {
                                    return null;
                                }
                                if (TokenStream::isOpenBrace($c)) {
                                    /** @var list<string> $unusedParents */
                                    $unusedParents = [];

                                    return self::scanDirectScopeForAlias($stream, $source, $path, $label, $wantedName, $namespace, $classImports, $functionImports, $unusedParents);
                                }
                                if ($c->text === '(') {
                                    $stream->skipBalanced('(', ')');

                                    continue;
                                }
                                $stream->advance();
                            }

                            return null;
                        }
                    } elseif (TokenStream::isOpenBrace($mTok)) {
                        $stream->skipBalanced('{', '}');

                        continue;
                    }
                    $stream->advance();
                }

                return null;
            }

            $stream->advance();
        }

        return null;
    }

    /**
     * @return (array{kind: 'definition', targetPath: string, targetLine: int, targetCol: int, targetEndCol: int, defText: string, docText: ?string, originLabel: string}|array{kind: 'reexport', sourceKind: 'class'|'method'|'function', rawTarget: string, memberName: ?string, importedName: string, namespace: string, classImports: array<string, string>, functionImports: array<string, string>}|null)
     */
    private static function findAliasInFunctionSource(
        string $source,
        string $path,
        string $targetFqcn,
        string $wantedName,
    ): ?array {
        $stream = TokenStream::fromSource($source, $path);
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $namespace = '';
        /** @var array<string, string> $classImports */
        $classImports = [];
        /** @var array<string, string> $functionImports */
        $functionImports = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;
                    $classImports = [];
                    $functionImports = [];

                    continue;
                }
            }

            if ($tok->id === \T_USE) {
                TphpSyntax::consumeFileUseImports($stream, $classImports, $functionImports);

                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $stream->advance();
                if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                    $stream->skipBalanced('{', '}');
                }

                continue;
            }

            if ($tok->id === \T_FUNCTION) {
                $docTok = TphpSyntax::findDeclarationDocblock($stream, $stream->index());
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                $fnTok = $stream->current();
                if ($fnTok !== null && TokenStream::isIdentifierLike($fnTok)) {
                    $fullFqcn = $namespace !== '' ? ($namespace . '\\' . $fnTok->text) : $fnTok->text;
                    if (strtolower($fullFqcn) === $targetLower) {
                        $label = $fullFqcn . '()';
                        if ($docTok !== null) {
                            $docHit = self::findAliasInDocComment($docTok, $source, $path, $label, $wantedName, $namespace, $classImports, $functionImports);
                            if ($docHit !== null) {
                                return $docHit;
                            }
                        }
                        while (! $stream->eof()) {
                            $stream->skipTrivia();
                            $c = $stream->current();
                            if ($c === null || $c->text === ';') {
                                return null;
                            }
                            if (TokenStream::isOpenBrace($c)) {
                                /** @var list<string> $unusedParents */
                                $unusedParents = [];

                                return self::scanDirectScopeForAlias($stream, $source, $path, $label, $wantedName, $namespace, $classImports, $functionImports, $unusedParents);
                            }
                            if ($c->text === '(') {
                                $stream->skipBalanced('(', ')');

                                continue;
                            }
                            $stream->advance();
                        }

                        return null;
                    }
                }
            }

            $stream->advance();
        }

        return null;
    }

    /**
     * Scans a brace-delimited scope at depth 1 for `type $wantedName`, `import type ...`,
     * and trait `use Trait;` declarations (appended into `$parents` for classlike BFS).
     *
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     * @param list<string> $parents
     *
     * @return (array{kind: 'definition', targetPath: string, targetLine: int, targetCol: int, targetEndCol: int, defText: string, docText: ?string, originLabel: string}|array{kind: 'reexport', sourceKind: 'class'|'method'|'function', rawTarget: string, memberName: ?string, importedName: string, namespace: string, classImports: array<string, string>, functionImports: array<string, string>}|null)
     */
    private static function scanDirectScopeForAlias(
        TokenStream $stream,
        string $source,
        string $path,
        string $scopeLabel,
        string $wantedName,
        string $namespace,
        array $classImports,
        array $functionImports,
        array &$parents,
    ): ?array {
        $stream->advance();

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null || TokenStream::isCloseBrace($tok)) {
                return null;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_USE) {
                $stream->advance();
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $tTok = $stream->current();
                    if ($tTok === null || ! TokenStream::isNameToken($tTok)) {
                        break;
                    }
                    $parents[] = HierarchySymbolScanner::resolveName($tTok->text, $namespace, $classImports);
                    $stream->advance();
                    if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                        TphpSyntax::skipAngles($stream);
                    }
                    $stream->skipTrivia();
                    if ($stream->currentText() === ',') {
                        $stream->advance();

                        continue;
                    }
                    if ($stream->currentText() === '{') {
                        $stream->skipBalanced('{', '}');
                    } elseif ($stream->currentText() === ';') {
                        $stream->advance();
                    }

                    break;
                }

                continue;
            }

            if ($tok->id === \T_STRING && strtolower($tok->text) === 'type' && TypeAliasSyntax::matches($stream)) {
                $dummyDirect = null;
                $dummyUsage = null;
                $binding = self::consumeTypeAliasStatement(
                    $stream,
                    $source,
                    $path,
                    $scopeLabel,
                    $namespace,
                    $classImports,
                    $functionImports,
                    -1,
                    $dummyDirect,
                    $dummyUsage,
                    [],
                );
                if ($binding !== null && $binding['localName'] === $wantedName) {
                    $startPos = Utf16::offsetToPosition($source, $binding['declStartOffset']);
                    $endPos = Utf16::offsetToPosition($source, $binding['declEndOffset']);

                    return [
                        'kind' => 'definition',
                        'targetPath' => $path,
                        'targetLine' => $startPos['line'],
                        'targetCol' => $startPos['column'],
                        'targetEndCol' => $endPos['column'],
                        'defText' => $binding['defText'],
                        'docText' => $binding['docText'],
                        'originLabel' => $scopeLabel,
                    ];
                }

                continue;
            }

            if ($tok->id === \T_STRING && strtolower($tok->text) === 'import' && ImportTypeSyntax::matches($stream)) {
                $dummyDirect = null;
                $bindings = self::consumeImportTypeStatement(
                    $stream,
                    $source,
                    $path,
                    $scopeLabel,
                    $namespace,
                    $classImports,
                    $functionImports,
                    -1,
                    $dummyDirect,
                );
                foreach ($bindings as $binding) {
                    if ($binding['localName'] === $wantedName && $binding['sourceKind'] !== null && $binding['rawTarget'] !== null) {
                        return [
                            'kind' => 'reexport',
                            'sourceKind' => $binding['sourceKind'],
                            'rawTarget' => $binding['rawTarget'],
                            'memberName' => $binding['memberName'],
                            'importedName' => $binding['importedName'],
                            'namespace' => $namespace,
                            'classImports' => $classImports,
                            'functionImports' => $functionImports,
                        ];
                    }
                }

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $stream->skipBalanced('{', '}');

                continue;
            }

            $stream->advance();
        }

        return null;
    }

    /**
     * Locates `@phpstan-type`, `@psalm-type`, `@phpstan-import-type`, or `@psalm-import-type`
     * inside a PHPDoc block without regexes.
     *
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     *
     * @return (array{kind: 'definition', targetPath: string, targetLine: int, targetCol: int, targetEndCol: int, defText: string, docText: ?string, originLabel: string}|array{kind: 'reexport', sourceKind: 'class'|'method'|'function', rawTarget: string, memberName: ?string, importedName: string, namespace: string, classImports: array<string, string>, functionImports: array<string, string>}|null)
     */
    private static function findAliasInDocComment(
        PhpToken $docTok,
        string $source,
        string $path,
        string $originLabel,
        string $wantedName,
        string $namespace,
        array $classImports,
        array $functionImports,
    ): ?array {
        $text = $docTok->text;
        $baseOffset = $docTok->pos;
        $rawLines = explode("\n", $text);
        $lineCount = \count($rawLines);
        $offset = $baseOffset;

        for ($i = 0; $i < $lineCount; $i++) {
            $rawLine = $rawLines[$i];
            $lineLen = \strlen($rawLine);
            $nextOffset = $offset + $lineLen + 1;

            $clean = rtrim($rawLine, "\r");
            $trimStart = strspn($clean, " \t");
            if (substr($clean, $trimStart, 3) === '/**') {
                $trimStart += 3;
                $trimStart += strspn($clean, " \t", $trimStart);
            } elseif (isset($clean[$trimStart]) && $clean[$trimStart] === '*') {
                if (substr($clean, $trimStart, 2) !== '*/') {
                    $trimStart++;
                    $trimStart += strspn($clean, " \t", $trimStart);
                }
            }

            $body = substr($clean, $trimStart);
            $bodyStartOffset = $offset + $trimStart;

            $typePrefix = null;
            foreach (['@phpstan-type ', '@psalm-type '] as $cand) {
                if (strncasecmp($body, $cand, \strlen($cand)) === 0) {
                    $typePrefix = $cand;

                    break;
                }
            }

            if ($typePrefix !== null) {
                $afterPrefix = \strlen($typePrefix);
                $afterPrefix += strspn($body, " \t", $afterPrefix);
                $nameLen = strcspn($body, " \t=<*", $afterPrefix);
                $name = substr($body, $afterPrefix, $nameLen);

                if ($name === $wantedName) {
                    $nameAbsStart = $bodyStartOffset + $afterPrefix;
                    $nameAbsEnd = $nameAbsStart + $nameLen;
                    $defLines = [rtrim(self::stripDocLineClose($body))];

                    for ($j = $i + 1; $j < $lineCount; $j++) {
                        $contRaw = rtrim($rawLines[$j], "\r");
                        $contTrim = strspn($contRaw, " \t");
                        if (substr($contRaw, $contTrim, 2) === '*/') {
                            break;
                        }
                        if (isset($contRaw[$contTrim]) && $contRaw[$contTrim] === '*') {
                            $contTrim++;
                            if (isset($contRaw[$contTrim]) && ($contRaw[$contTrim] === ' ' || $contRaw[$contTrim] === "\t")) {
                                $contTrim++;
                            }
                        }
                        $contBody = substr($contRaw, $contTrim);
                        if (str_starts_with(ltrim($contBody), '@')) {
                            break;
                        }
                        $defLines[] = rtrim(self::stripDocLineClose($contBody));
                    }

                    $startPos = Utf16::offsetToPosition($source, $nameAbsStart);
                    $endPos = Utf16::offsetToPosition($source, $nameAbsEnd);

                    return [
                        'kind' => 'definition',
                        'targetPath' => $path,
                        'targetLine' => $startPos['line'],
                        'targetCol' => $startPos['column'],
                        'targetEndCol' => $endPos['column'],
                        'defText' => trim(implode("\n", $defLines)),
                        'docText' => null,
                        'originLabel' => $originLabel,
                    ];
                }
            }

            $importPrefix = null;
            foreach (['@phpstan-import-type ', '@psalm-import-type '] as $cand) {
                if (strncasecmp($body, $cand, \strlen($cand)) === 0) {
                    $importPrefix = $cand;

                    break;
                }
            }

            if ($importPrefix !== null) {
                $rest = self::stripDocLineClose(substr($body, \strlen($importPrefix)));
                $parts = array_values(array_filter(explode(' ', trim(str_replace("\t", ' ', $rest))), static fn (string $p): bool => $p !== ''));
                if (\count($parts) >= 3 && strtolower($parts[1]) === 'from') {
                    $origName = $parts[0];
                    $idx = 2;
                    $srcKind = 'class';
                    if (strtolower($parts[$idx]) === 'function' && isset($parts[$idx + 1])) {
                        $srcKind = 'function';
                        $idx++;
                    }
                    $srcRaw = $parts[$idx];
                    $srcMember = null;
                    if ($srcKind === 'class' && str_contains($srcRaw, '::')) {
                        [$srcRaw, $srcMember] = explode('::', $srcRaw, 2);
                        $srcKind = 'method';
                    }
                    $localName = $origName;
                    if (isset($parts[$idx + 1], $parts[$idx + 2]) && strtolower($parts[$idx + 1]) === 'as') {
                        $localName = $parts[$idx + 2];
                    }
                    if ($localName === $wantedName) {
                        return [
                            'kind' => 'reexport',
                            'sourceKind' => $srcKind,
                            'rawTarget' => $srcRaw,
                            'memberName' => $srcMember,
                            'importedName' => $origName,
                            'namespace' => $namespace,
                            'classImports' => $classImports,
                            'functionImports' => $functionImports,
                        ];
                    }
                }
            }

            $offset = $nextOffset;
        }

        return null;
    }

    private static function stripDocLineClose(string $line): string
    {
        $closePos = strpos($line, '*/');
        if ($closePos !== false) {
            return rtrim(substr($line, 0, $closePos));
        }

        return $line;
    }

    /**
     * @param FromTargetHit $hit
     * @param array<string, string> $openBuffers
     *
     * @return AliasDefinitionMatch|null
     */
    private static function resolveFromTargetDefinition(
        array $hit,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        if ($hit['sourceKind'] === 'function') {
            foreach (self::functionFqcnCandidates($hit['rawTarget'], $hit['namespace'], $hit['functionImports']) as $fnFqcn) {
                $loaded = self::loadSourceForFunction($fnFqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
                if ($loaded === null) {
                    continue;
                }
                $decl = self::locateFunctionDeclSpan($loaded['source'], $fnFqcn);
                if ($decl !== null) {
                    return [
                        'targetPath' => $loaded['path'],
                        'targetLine' => $decl['line'],
                        'targetCol' => $decl['col'],
                        'targetEndCol' => $decl['endCol'],
                        'originStartOffset' => $hit['startOffset'],
                        'originEndOffset' => $hit['endOffset'],
                    ];
                }
            }

            return null;
        }

        $fqcn = HierarchySymbolScanner::resolveName($hit['rawTarget'], $hit['namespace'], $hit['classImports']);
        $loaded = self::loadSourceForClass($fqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
        if ($loaded === null) {
            return null;
        }

        if ($hit['sourceKind'] === 'method' && $hit['memberName'] !== null && $hit['targetMemberOnly']) {
            $decl = self::locateMethodDeclSpan($loaded['source'], $fqcn, $hit['memberName']);
        } else {
            $decl = self::locateClassDeclSpan($loaded['source'], $fqcn);
        }

        if ($decl === null) {
            return null;
        }

        return [
            'targetPath' => $loaded['path'],
            'targetLine' => $decl['line'],
            'targetCol' => $decl['col'],
            'targetEndCol' => $decl['endCol'],
            'originStartOffset' => $hit['startOffset'],
            'originEndOffset' => $hit['endOffset'],
        ];
    }

    /**
     * @return array{line: int, col: int, endCol: int}|null
     */
    private static function locateClassDeclSpan(string $source, string $targetFqcn): ?array
    {
        $stream = TokenStream::fromSource($source);
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $namespace = '';

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }
            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;

                    continue;
                }
            }
            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
                    $fqcn = strtolower($namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text);
                    if ($fqcn === $targetLower) {
                        $startPos = Utf16::offsetToPosition($source, $nameTok->pos);
                        $endPos = Utf16::offsetToPosition($source, $nameTok->pos + \strlen($nameTok->text));

                        return ['line' => $startPos['line'], 'col' => $startPos['column'], 'endCol' => $endPos['column']];
                    }
                }
            }
            $stream->advance();
        }

        return null;
    }

    /**
     * @return array{line: int, col: int, endCol: int}|null
     */
    private static function locateMethodDeclSpan(string $source, string $targetFqcn, string $methodName): ?array
    {
        $stream = TokenStream::fromSource($source);
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $methodLower = strtolower($methodName);
        $namespace = '';

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }
            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;

                    continue;
                }
            }
            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    continue;
                }
                $fqcn = strtolower($namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text);
                if (! TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                    continue;
                }
                if ($fqcn !== $targetLower) {
                    $stream->skipBalanced('{', '}');

                    continue;
                }
                $stream->advance();
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $mTok = $stream->current();
                    if ($mTok === null || TokenStream::isCloseBrace($mTok)) {
                        return null;
                    }
                    if ($mTok->id === \T_FUNCTION) {
                        $stream->advance();
                        $stream->skipTrivia();
                        if ($stream->currentText() === '&') {
                            $stream->advance();
                            $stream->skipTrivia();
                        }
                        $mnTok = $stream->current();
                        if ($mnTok !== null && TokenStream::isIdentifierLike($mnTok) && strtolower($mnTok->text) === $methodLower) {
                            $startPos = Utf16::offsetToPosition($source, $mnTok->pos);
                            $endPos = Utf16::offsetToPosition($source, $mnTok->pos + \strlen($mnTok->text));

                            return ['line' => $startPos['line'], 'col' => $startPos['column'], 'endCol' => $endPos['column']];
                        }
                    } elseif (TokenStream::isOpenBrace($mTok)) {
                        $stream->skipBalanced('{', '}');

                        continue;
                    }
                    $stream->advance();
                }

                return null;
            }
            $stream->advance();
        }

        return null;
    }

    /**
     * @return array{line: int, col: int, endCol: int}|null
     */
    private static function locateFunctionDeclSpan(string $source, string $targetFqcn): ?array
    {
        $stream = TokenStream::fromSource($source);
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $namespace = '';

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }
            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;

                    continue;
                }
            }
            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $stream->advance();
                if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                    $stream->skipBalanced('{', '}');
                }

                continue;
            }
            if ($tok->id === \T_FUNCTION) {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                $fnTok = $stream->current();
                if ($fnTok !== null && TokenStream::isIdentifierLike($fnTok)) {
                    $fqcn = strtolower($namespace !== '' ? ($namespace . '\\' . $fnTok->text) : $fnTok->text);
                    if ($fqcn === $targetLower) {
                        $startPos = Utf16::offsetToPosition($source, $fnTok->pos);
                        $endPos = Utf16::offsetToPosition($source, $fnTok->pos + \strlen($fnTok->text));

                        return ['line' => $startPos['line'], 'col' => $startPos['column'], 'endCol' => $endPos['column']];
                    }
                }
            }
            $stream->advance();
        }

        return null;
    }

    /**
     * @param array<string, string> $openBuffers
     *
     * @return SourceLookup|null
     */
    private static function loadSourceForClass(
        string $fqcn,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        $clean = ltrim($fqcn, '\\');
        if ($clean === '') {
            return null;
        }

        if (self::sourceDeclaresClass($currentSource, $clean)) {
            return ['path' => $currentFilePath, 'source' => $currentSource];
        }

        foreach ($openBuffers as $bufPath => $bufSource) {
            if (self::sourceDeclaresClass($bufSource, $clean)) {
                return ['path' => $bufPath, 'source' => $bufSource];
            }
        }

        $candidate = ComposerProjectIndex::locateClassFile($clean, $projectRoot)
            ?? TphpAutoloader::findFile($clean);
        if ($candidate !== null && is_file($candidate)) {
            $norm = UriMapper::normalizePath($candidate);
            if ($currentFilePath !== '' && $norm === UriMapper::normalizePath($currentFilePath)) {
                return ['path' => $currentFilePath, 'source' => $currentSource];
            }
            if (isset($openBuffers[$norm])) {
                return ['path' => $norm, 'source' => $openBuffers[$norm]];
            }
            $raw = @file_get_contents($norm);
            if ($raw !== false) {
                return ['path' => $norm, 'source' => $raw];
            }
        }

        if (class_exists($clean, false) || interface_exists($clean, false) || trait_exists($clean, false)) {
            /** @var class-string $clean */
            $ref = new ReflectionClass($clean);
            if (! $ref->isInternal()) {
                $refFile = $ref->getFileName();
                if (\is_string($refFile) && $refFile !== '' && is_file($refFile)) {
                    $norm = UriMapper::normalizePath($refFile);
                    $raw = $openBuffers[$norm] ?? @file_get_contents($norm);
                    if (\is_string($raw)) {
                        return ['path' => $norm, 'source' => $raw];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $openBuffers
     *
     * @return SourceLookup|null
     */
    private static function loadSourceForFunction(
        string $fqcn,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?array {
        $clean = ltrim($fqcn, '\\');
        if ($clean === '') {
            return null;
        }

        if (self::locateFunctionDeclSpan($currentSource, $clean) !== null) {
            return ['path' => $currentFilePath, 'source' => $currentSource];
        }

        foreach ($openBuffers as $bufPath => $bufSource) {
            if (self::locateFunctionDeclSpan($bufSource, $clean) !== null) {
                return ['path' => $bufPath, 'source' => $bufSource];
            }
        }

        if (\function_exists($clean)) {
            $rf = new ReflectionFunction($clean);
            if (! $rf->isInternal()) {
                $fnFile = $rf->getFileName();
                if (\is_string($fnFile) && $fnFile !== '' && is_file($fnFile)) {
                    $norm = UriMapper::normalizePath($fnFile);
                    $raw = $openBuffers[$norm] ?? @file_get_contents($norm);
                    if (\is_string($raw)) {
                        return ['path' => $norm, 'source' => $raw];
                    }
                }
            }
        }

        if ($projectRoot !== null) {
            foreach (ComposerProjectIndex::listProjectSourceFiles($projectRoot) as $projFile) {
                $norm = UriMapper::normalizePath($projFile);
                $raw = $openBuffers[$norm] ?? @file_get_contents($norm);
                if (! \is_string($raw) || stripos($raw, 'function') === false) {
                    continue;
                }
                if (self::locateFunctionDeclSpan($raw, $clean) !== null) {
                    return ['path' => $norm, 'source' => $raw];
                }
            }
        }

        return null;
    }

    private static function sourceDeclaresClass(string $source, string $fqcn): bool
    {
        $hash = sha1($source);
        if (! isset(self::$declaredSymbolsCache[$hash])) {
            /** @var array<string, true> $map */
            $map = [];
            foreach (ClassMapScanner::extractDeclaredSymbols($source) as $declared) {
                $map[strtolower($declared)] = true;
            }
            if (\count(self::$declaredSymbolsCache) > 128) {
                self::$declaredSymbolsCache = [];
            }
            self::$declaredSymbolsCache[$hash] = $map;
        }

        return isset(self::$declaredSymbolsCache[$hash][strtolower($fqcn)]);
    }

    /**
     * @param array<string, string> $functionImports
     *
     * @return list<string>
     */
    private static function functionFqcnCandidates(string $rawTarget, string $namespace, array $functionImports): array
    {
        if (str_starts_with($rawTarget, '\\')) {
            return [ltrim($rawTarget, '\\')];
        }

        $lowerRaw = strtolower($rawTarget);
        if (isset($functionImports[$lowerRaw])) {
            return [$functionImports[$lowerRaw]];
        }

        /** @var list<string> $candidates */
        $candidates = [];
        if ($namespace !== '') {
            $candidates[] = $namespace . '\\' . $rawTarget;
        }
        $candidates[] = $rawTarget;

        return $candidates;
    }

    /**
     * @param AliasBinding $binding
     * @param OriginResult $origin
     */
    private static function formatAliasHoverMarkdown(array $binding, array $origin): string
    {
        $sections = ["```php\n" . $origin['defText'] . "\n```"];

        if ($origin['docText'] !== null) {
            $parsedDoc = HoverEnricher::parseDocblock($origin['docText']);
            if ($parsedDoc['prose'] !== '') {
                $sections[] = $parsedDoc['prose'];
            }
        }

        if ($binding['kind'] === 'import') {
            if ($origin['foundOrigin']) {
                $fromLabel = $origin['originLabel'];
                $sections[] = $origin['importedAs'] !== null
                    ? ("Imported as `{$origin['importedAs']}` from `{$fromLabel}`")
                    : ("Imported from `{$fromLabel}`");
            } else {
                $fromLabel = $origin['importedFrom'] ?? ($binding['rawTarget'] ?? '');
                $sections[] = "Imported from `{$fromLabel}` *(source could not be located)*";
            }
        } else {
            $sections[] = "Defined in `{$origin['originLabel']}`";
        }

        return implode("\n\n", $sections);
    }

    /**
     * @param FromTargetHit $hit
     */
    private static function formatFromTargetHover(array $hit): string
    {
        $label = self::resolveSourceLabel(
            $hit['sourceKind'],
            $hit['rawTarget'],
            $hit['memberName'],
            $hit['namespace'],
            $hit['classImports'],
            $hit['functionImports'],
        );

        $prefix = match ($hit['sourceKind']) {
            'function' => 'function ',
            'method' => 'method ',
            default => '',
        };

        return "```php\n{$prefix}{$label}\n```";
    }

    /**
     * @param 'class'|'method'|'function' $sourceKind
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     */
    private static function resolveSourceLabel(
        string $sourceKind,
        string $rawTarget,
        ?string $memberName,
        string $namespace,
        array $classImports,
        array $functionImports,
    ): string {
        if ($sourceKind === 'function') {
            $candidates = self::functionFqcnCandidates($rawTarget, $namespace, $functionImports);

            return $candidates[0] . '()';
        }

        $fqcn = HierarchySymbolScanner::resolveName($rawTarget, $namespace, $classImports);

        return ($sourceKind === 'method' && $memberName !== null)
            ? ($fqcn . '::' . $memberName . '()')
            : $fqcn;
    }

    private static function isPossibleAliasUsageToken(TokenStream $stream, int $tokIdx): bool
    {
        $prev = TphpSyntax::previousSignificantToken($stream, $tokIdx);
        if ($prev !== null && isset(self::DISALLOWED_USAGE_PREV_TOKENS[$prev->id])) {
            return false;
        }

        $next = self::nextSignificantToken($stream, $tokIdx);
        if ($next !== null) {
            if ($next->text === '(' || $next->id === \T_DOUBLE_COLON || $next->id === \T_NS_SEPARATOR) {
                return false;
            }
            if ($next->text === ':' && $prev?->text !== '?' && $prev?->text !== '|') {
                return false;
            }
        }

        return true;
    }

    private static function nextSignificantToken(TokenStream $stream, int $afterIndex): ?PhpToken
    {
        $count = $stream->count();
        for ($i = $afterIndex + 1; $i < $count; $i++) {
            $tok = $stream->tokenAt($i);
            if ($tok !== null && ! TokenStream::isTrivia($tok)) {
                return $tok;
            }
        }

        return null;
    }

    private static function normalizeSnippetIndent(string $snippet): string
    {
        $norm = str_replace("\r\n", "\n", trim($snippet));
        $lines = explode("\n", $norm);
        if (\count($lines) <= 1) {
            return $norm;
        }

        $minIndent = null;
        for ($i = 1, $count = \count($lines); $i < $count; $i++) {
            if (trim($lines[$i]) === '') {
                continue;
            }
            $lead = strspn($lines[$i], " \t");
            if ($minIndent === null || $lead < $minIndent) {
                $minIndent = $lead;
            }
        }

        if ($minIndent === null || $minIndent === 0) {
            return $norm;
        }

        for ($i = 1, $count = \count($lines); $i < $count; $i++) {
            $lines[$i] = trim($lines[$i]) === '' ? '' : substr($lines[$i], $minIndent);
        }

        return implode("\n", $lines);
    }
}
