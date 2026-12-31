<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use TypePHP\Lang\Internal\Autoload\ClassMapScanner;
use TypePHP\Lang\Internal\Language\FeatureRegistry;
use TypePHP\Lang\Internal\Transpiler\ClosureCaptureScanner;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Util\Utf16;

/**
 * Provides `.tphp`-specific completion ergonomics using manual lexing and `\PhpToken::tokenize()` (zero regexes):
 * - Virtual closing of single- and multi-line unclosed `<...` generic arguments at the cursor.
 * - Full token-aware type-position detection (parameters, returns, unions/intersections, shapes, properties, aliases, generics).
 * - Synthetic PHP parameter type-hint probes inside the active namespace/use scope.
 * - Brace-scoped template (`<T>`) and `type` / `import type` alias completions (including forward-declared class aliases & statement-start typed locals).
 * - Cross-file `import type { ... } from Source;` alias completion.
 *
 * @internal
 */
final class CompletionEnricher
{
    /**
     * @var array<string, array{mtime: int, aliases: list<array{alias: string, sourceKind: 'class'|'method'|'function', sourceFqcn: string, memberName: ?string}>}>
     */
    private static array $exportedAliasesCache = [];

    public static function reset(): void
    {
        self::$exportedAliasesCache = [];
    }

    private const array TYPE_KEYWORDS = [
        'positive-int',
        'negative-int',
        'non-negative-int',
        'non-positive-int',
        'non-zero-int',
        'unsigned-int',
        'int-mask',
        'int-mask-of',
        'non-empty-string',
        'numeric-string',
        'lowercase-string',
        'non-empty-lowercase-string',
        'uppercase-string',
        'non-empty-uppercase-string',
        'literal-string',
        'truthy-string',
        'non-falsy-string',
        'class-string',
        'interface-string',
        'trait-string',
        'enum-string',
        'callable-string',
        'positive-float',
        'negative-float',
        'non-negative-float',
        'non-positive-float',
        'non-zero-float',
        'finite-float',
        'list',
        'non-empty-list',
        'non-empty-array',
        'array-key',
        'scalar',
        'number',
        'numeric',
        'class-string-map',
        'key-of',
        'value-of',
        'pure-callable',
        'pure-closure',
        'static-closure',
        'static-pure-closure',
        'open-resource',
        'closed-resource',
        'covariant',
        'contravariant',
        'of',
        'out',
        'mutates',
    ];

    private const array TEMPLATE_OWNER_TOKENS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_FUNCTION => true,
        \T_FN => true,
    ];

    private const array LOOKAHEAD_ABORT_KEYWORDS = [
        \T_FUNCTION => true,
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_RETURN => true,
        \T_THROW => true,
        \T_IF => true,
        \T_ELSE => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_SWITCH => true,
        \T_TRY => true,
        \T_CLOSE_TAG => true,
    ];

    /**
     * Inspects the cursor position in `$source` (0-based line, 0-based UTF-16 column).
     * Supports parameter lists, unions/intersections, shapes, properties, aliases,
     * single/multi-line unclosed `<...` generics, and statement-start typed locals.
     *
     * @return array{
     *     source: string,
     *     cursorOffset: int,
     *     insertedLength: int,
     *     inTypePosition: bool,
     *     includeLocalSymbols: bool,
     *     unclosedOpenLine: int
     * }
     */
    public static function prepareForCompletion(string $source, int $line, int $utf16Column): array
    {
        $cursorOffset = self::utf16PositionToByteOffset($source, $line, $utf16Column);
        $before = substr($source, 0, $cursorOffset);

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($before);
        if (self::isCursorInsideCommentOrString($tokens, $cursorOffset)) {
            return [
                'source' => $source,
                'cursorOffset' => $cursorOffset,
                'insertedLength' => 0,
                'inTypePosition' => false,
                'includeLocalSymbols' => false,
                'unclosedOpenLine' => -1,
            ];
        }

        $typePrefix = self::extractTypePrefix($source, $cursorOffset);
        $prefixStart = $cursorOffset - \strlen($typePrefix);

        $ctx = self::analyzeTypeContextBefore($tokens, $prefixStart);

        if ($ctx['openGeneric'] !== null) {
            $openGeneric = $ctx['openGeneric'];
            $isDeclNameSlot = $openGeneric['isDecl'] && ! $openGeneric['expectBound'];
            $hasClosingAhead = self::hasClosingAngleAhead(substr($source, $cursorOffset));

            if (! $isDeclNameSlot && ! $hasClosingAhead) {
                $needsPlaceholder = $typePrefix === '' && $openGeneric['needsPlaceholder'];
                $insertion = $needsPlaceholder ? 'mixed>' : '>';
                $virtualSource = substr($source, 0, $cursorOffset) . $insertion . substr($source, $cursorOffset);

                return [
                    'source' => $virtualSource,
                    'cursorOffset' => $cursorOffset,
                    'insertedLength' => \strlen($insertion),
                    'inTypePosition' => true,
                    'includeLocalSymbols' => true,
                    'unclosedOpenLine' => $openGeneric['line'],
                ];
            }

            return [
                'source' => $source,
                'cursorOffset' => $cursorOffset,
                'insertedLength' => 0,
                'inTypePosition' => ! $isDeclNameSlot,
                'includeLocalSymbols' => ! $isDeclNameSlot,
                'unclosedOpenLine' => $openGeneric['line'],
            ];
        }

        return [
            'source' => $source,
            'cursorOffset' => $cursorOffset,
            'insertedLength' => 0,
            'inTypePosition' => $ctx['inTypePosition'],
            'includeLocalSymbols' => $ctx['inTypePosition'] || $ctx['allowTypedLocal'],
            'unclosedOpenLine' => -1,
        ];
    }

    /**
     * Replaces a single 0-based line with an empty comment so an unfinished mid-typing line
     * never breaks the PHP AST above a synthetic type probe.
     */
    public static function neutralizeLine(string $source, int $line): string
    {
        return self::neutralizeLines($source, $line, $line);
    }

    /**
     * Replaces lines `[$startLine..$endLine]` (0-based inclusive) with empty comments.
     */
    public static function neutralizeLines(string $source, int $startLine, int $endLine): string
    {
        $lines = explode("\n", $source);
        $from = max(0, $startLine);
        $to = min(\count($lines) - 1, max($from, $endLine));

        for ($i = $from; $i <= $to; $i++) {
            $hasCr = str_ends_with($lines[$i], "\r");
            $lines[$i] = '//' . ($hasCr ? "\r" : '');
        }

        return implode("\n", $lines);
    }

    /**
     * Suggests `.tphp`-specific language keywords (`type`, `import type`, `from`, `as`,
     * `covariant`, `contravariant`, `of`, `mutates`) only in syntactically valid positions.
     *
     * @return list<array<string, mixed>>
     */
    public static function contextualKeywordCompletions(string $source, int $cursorOffset, string $prefix = ''): array
    {
        $clamped = max(0, min($cursorOffset, \strlen($source)));
        $before = substr($source, 0, $clamped);

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($before);
        if (self::isCursorInsideCommentOrString($tokens, $clamped)) {
            return [];
        }

        $prefixStart = $clamped - \strlen($prefix);
        /** @var list<PhpToken> $sigTokens */
        $sigTokens = [];
        foreach ($tokens as $tok) {
            if ($tok->pos >= $prefixStart) {
                break;
            }
            if (! TokenStream::isTrivia($tok)) {
                $sigTokens[] = $tok;
            }
        }

        /** @var list<'file'|'classlike'|'hook'|'block'|'import_brace'> $blockStack */
        $blockStack = ['file'];
        /** @var list<array{canHaveInit: bool, hasInit: bool}> $classlikeInitStack */
        $classlikeInitStack = [];
        /** @var list<array{kind: 'class_tpl'|'fn_tpl', hasParamName: bool, hasVariance: bool, hasBound: bool}> $angleStack */
        $angleStack = [];

        $parenDepth = 0;
        $bracketDepth = 0;
        $pendingClassLike = false;
        $pendingNew = false;
        $pendingNamedClass = false;
        $pendingClassHasPrimaryCtor = false;
        $pendingClassInExtendsOrImplements = false;
        $pendingInitBlock = false;
        $pendingClassTemplateOwner = false;
        $pendingFnTemplateOwner = false;
        $pendingPropertyHook = false;
        $currentDeclIsStatic = false;
        $pendingMethodHeader = false;
        $methodParamParenDepth = null;
        $afterMethodSignature = false;

        /** @var 'start'|'after_import'|'import_type_names'|'import_type_after_brace'|'other' $stmtState */
        $stmtState = 'start';
        $lastImportTokenWasIdent = false;
        $sigCount = \count($sigTokens);

        for ($i = 0; $i < $sigCount; $i++) {
            $tok = $sigTokens[$i];
            $prev = $i > 0 ? $sigTokens[$i - 1] : null;
            $topBlock = $blockStack[\count($blockStack) - 1];

            if ($tok->id === \T_ATTRIBUTE) {
                $attrDepth = 1;
                $i++;
                while ($i < $sigCount && $attrDepth > 0) {
                    if ($sigTokens[$i]->text === '[' || $sigTokens[$i]->id === \T_ATTRIBUTE) {
                        $attrDepth++;
                    } elseif ($sigTokens[$i]->text === ']') {
                        $attrDepth--;
                    }
                    $i++;
                }
                $i--;

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                $angleStack = [];
                $pendingClassLike = false;
                $pendingNew = false;
                $pendingNamedClass = false;
                $pendingClassHasPrimaryCtor = false;
                $pendingClassInExtendsOrImplements = false;
                $pendingInitBlock = false;
                $pendingClassTemplateOwner = false;
                $pendingFnTemplateOwner = false;
                $pendingPropertyHook = false;
                $currentDeclIsStatic = false;
                $pendingMethodHeader = false;
                $methodParamParenDepth = null;
                $afterMethodSignature = false;
                $stmtState = 'start';
                $lastImportTokenWasIdent = false;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                if ($stmtState === 'import_type_names') {
                    $blockStack[] = 'import_brace';
                    $lastImportTokenWasIdent = false;
                } elseif ($pendingInitBlock) {
                    $blockStack[] = 'block';
                    if ($classlikeInitStack !== []) {
                        $topInitIdx = \count($classlikeInitStack) - 1;
                        $classlikeInitStack[$topInitIdx]['hasInit'] = true;
                    }
                    $pendingInitBlock = false;
                    $stmtState = 'start';
                } elseif ($pendingPropertyHook) {
                    $blockStack[] = 'hook';
                    $pendingPropertyHook = false;
                    $stmtState = 'start';
                } elseif ($pendingClassLike) {
                    $blockStack[] = 'classlike';
                    $classlikeInitStack[] = [
                        'canHaveInit' => $pendingNamedClass && $pendingClassHasPrimaryCtor,
                        'hasInit' => false,
                    ];
                    $pendingClassLike = false;
                    $pendingNamedClass = false;
                    $pendingClassHasPrimaryCtor = false;
                    $pendingClassInExtendsOrImplements = false;
                    $stmtState = 'start';
                } else {
                    $blockStack[] = 'block';
                    $stmtState = 'start';
                }

                $pendingClassTemplateOwner = false;
                $pendingFnTemplateOwner = false;
                $currentDeclIsStatic = false;
                $pendingMethodHeader = false;
                $methodParamParenDepth = null;
                $afterMethodSignature = false;

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                $popped = \count($blockStack) > 1 ? array_pop($blockStack) : null;
                if ($popped === 'classlike' && $classlikeInitStack !== []) {
                    array_pop($classlikeInitStack);
                }
                $pendingInitBlock = false;
                $pendingPropertyHook = false;
                $currentDeclIsStatic = false;
                $pendingMethodHeader = false;
                $methodParamParenDepth = null;
                $afterMethodSignature = false;

                if ($popped === 'import_brace') {
                    $stmtState = 'import_type_after_brace';
                } else {
                    $stmtState = 'start';
                }

                continue;
            }

            if ($tok->text === '(') {
                if ($pendingNamedClass && ! $pendingClassInExtendsOrImplements && $parenDepth === 0) {
                    $pendingClassHasPrimaryCtor = true;
                }
                $parenDepth++;
                if ($pendingMethodHeader && $methodParamParenDepth === null) {
                    $methodParamParenDepth = $parenDepth;
                }
                $pendingClassTemplateOwner = false;
                $pendingFnTemplateOwner = false;
                $stmtState = 'other';

                continue;
            }

            if ($tok->text === ')') {
                if ($methodParamParenDepth !== null && $parenDepth === $methodParamParenDepth) {
                    $methodParamParenDepth = null;
                    $pendingMethodHeader = false;
                    $afterMethodSignature = ! $currentDeclIsStatic;
                }
                if ($parenDepth > 0) {
                    $parenDepth--;
                }
                $stmtState = 'other';

                continue;
            }

            if ($tok->text === '[') {
                $bracketDepth++;
                $stmtState = 'other';

                continue;
            }

            if ($tok->text === ']') {
                if ($bracketDepth > 0) {
                    $bracketDepth--;
                }
                $stmtState = 'other';

                continue;
            }

            if ($tok->text === '<' && $parenDepth === 0 && $bracketDepth === 0) {
                if ($pendingClassTemplateOwner) {
                    $angleStack[] = [
                        'kind' => 'class_tpl',
                        'hasParamName' => false,
                        'hasVariance' => false,
                        'hasBound' => false,
                    ];
                    $pendingClassTemplateOwner = false;
                    $stmtState = 'other';

                    continue;
                }
                if ($pendingFnTemplateOwner) {
                    $angleStack[] = [
                        'kind' => 'fn_tpl',
                        'hasParamName' => false,
                        'hasVariance' => false,
                        'hasBound' => false,
                    ];
                    $pendingFnTemplateOwner = false;
                    $stmtState = 'other';

                    continue;
                }
                if ($angleStack !== []) {
                    $angleStack[] = [
                        'kind' => 'fn_tpl',
                        'hasParamName' => true,
                        'hasVariance' => false,
                        'hasBound' => true,
                    ];

                    continue;
                }
            }

            if (($tok->text === '>' || $tok->id === \T_SR) && $angleStack !== [] && $parenDepth === 0 && $bracketDepth === 0) {
                $pops = $tok->id === \T_SR ? 2 : 1;
                for ($p = 0; $p < $pops && $angleStack !== []; $p++) {
                    array_pop($angleStack);
                }

                continue;
            }

            if ($angleStack !== [] && $parenDepth === 0 && $bracketDepth === 0) {
                $topIdx = \count($angleStack) - 1;
                $topAngle = $angleStack[$topIdx];
                $lower = strtolower($tok->text);
                if ($tok->text === ',') {
                    $topAngle['hasParamName'] = false;
                    $topAngle['hasVariance'] = false;
                    $topAngle['hasBound'] = false;
                } elseif ($lower === 'covariant' || $lower === 'contravariant') {
                    $topAngle['hasVariance'] = true;
                } elseif ($lower === 'of' || $tok->text === '=') {
                    $topAngle['hasBound'] = true;
                } elseif (! $topAngle['hasParamName'] && ! $topAngle['hasBound'] && TokenStream::isIdentifierLike($tok)) {
                    $topAngle['hasParamName'] = true;
                }
                $angleStack[$topIdx] = $topAngle;

                continue;
            }

            if ($tok->id === \T_STATIC && $prev?->id !== \T_DOUBLE_COLON) {
                $currentDeclIsStatic = true;
                $stmtState = 'other';

                continue;
            }

            if ($tok->id === \T_NEW) {
                $pendingNew = true;
                $stmtState = 'other';

                continue;
            }

            if ($tok->id === \T_EXTENDS || $tok->id === \T_IMPLEMENTS) {
                if ($pendingNamedClass) {
                    $pendingClassInExtendsOrImplements = true;
                }
                $pendingNew = false;
                $stmtState = 'other';

                continue;
            }

            if (isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id]) && $prev?->id !== \T_DOUBLE_COLON) {
                $pendingClassLike = true;
                $pendingNamedClass = $tok->id === \T_CLASS && ! $pendingNew;
                $pendingClassHasPrimaryCtor = false;
                $pendingClassInExtendsOrImplements = false;
                $pendingNew = false;
                $pendingClassTemplateOwner = $tok->id !== \T_ENUM;
                $pendingMethodHeader = false;
                $afterMethodSignature = false;
                $stmtState = 'other';

                continue;
            }

            if ($tok->id !== \T_READONLY) {
                $pendingNew = false;
            }

            if ($tok->id === \T_FUNCTION || $tok->id === \T_FN) {
                $pendingFnTemplateOwner = true;
                $pendingClassLike = false;
                $pendingMethodHeader = ($tok->id === \T_FUNCTION && $topBlock === 'classlike');
                $afterMethodSignature = false;
                $stmtState = 'other';

                continue;
            }

            if ($tok->id === \T_VARIABLE && $topBlock === 'classlike' && $parenDepth === 0) {
                $pendingPropertyHook = true;
                $stmtState = 'other';

                continue;
            }

            $lowerTok = strtolower($tok->text);

            if ($afterMethodSignature && $lowerTok === 'mutates') {
                $afterMethodSignature = false;
                $stmtState = 'other';

                continue;
            }

            if ($stmtState === 'start' && $parenDepth === 0 && $bracketDepth === 0) {
                foreach (FeatureRegistry::completionHandlers() as $completionHandler) {
                    if ($completionHandler->classifyBlockStart($topBlock, $tok, $lowerTok) === 'init') {
                        $pendingInitBlock = true;
                        $stmtState = 'other';

                        continue 2;
                    }
                }
            }

            if ($stmtState === 'start' && $tok->id === \T_STRING && $lowerTok === 'import') {
                $stmtState = 'after_import';
                $lastImportTokenWasIdent = false;

                continue;
            }

            if ($stmtState === 'after_import' && $tok->id === \T_STRING && $lowerTok === 'type') {
                $stmtState = 'import_type_names';
                $lastImportTokenWasIdent = false;

                continue;
            }

            if ($stmtState === 'import_type_names') {
                if ($lowerTok === 'from') {
                    $stmtState = 'other';
                    $lastImportTokenWasIdent = false;
                } elseif ($tok->text === ',' || $tok->id === \T_AS) {
                    $lastImportTokenWasIdent = false;
                } elseif (TokenStream::isIdentifierLike($tok)) {
                    $lastImportTokenWasIdent = true;
                }

                continue;
            }

            if ($stmtState === 'import_type_after_brace' && $lowerTok === 'from') {
                $stmtState = 'other';

                continue;
            }

            if ($stmtState === 'start' && $tok->id === \T_STRING && $lowerTok === 'type') {
                $pendingFnTemplateOwner = true;
                $stmtState = 'other';

                continue;
            }

            if (! $pendingClassTemplateOwner && ! $pendingFnTemplateOwner && ! $afterMethodSignature) {
                $stmtState = 'other';
            }
        }

        /** @var list<array{0: string, 1: string}> $candidates */
        $candidates = [];
        $lastSig = $sigCount > 0 ? $sigTokens[$sigCount - 1] : null;
        $isMemberAccess = $lastSig !== null && (
            $lastSig->id === \T_OBJECT_OPERATOR
            || $lastSig->id === \T_NULLSAFE_OBJECT_OPERATOR
            || $lastSig->id === \T_DOUBLE_COLON
        );
        $isInsideHook = \in_array('hook', $blockStack, true);
        $isInsideImportBrace = $blockStack[\count($blockStack) - 1] === 'import_brace';

        if ($angleStack !== [] && $parenDepth === 0 && $bracketDepth === 0) {
            $top = $angleStack[\count($angleStack) - 1];
            if (! $top['hasParamName'] && ! $top['hasBound']) {
                if ($top['kind'] === 'class_tpl' && ! $top['hasVariance']) {
                    $candidates[] = ['covariant', 'TypePHP covariant template variance'];
                    $candidates[] = ['contravariant', 'TypePHP contravariant template variance'];
                }
            } elseif ($top['hasParamName'] && ! $top['hasBound']) {
                $candidates[] = ['of', 'TypePHP generic upper bound'];
            }
        } elseif ($parenDepth === 0 && $bracketDepth === 0 && ! $isMemberAccess) {
            if ($stmtState === 'after_import') {
                $candidates[] = ['type', 'TypePHP type alias import'];
            } elseif ($stmtState === 'import_type_names' && $lastImportTokenWasIdent) {
                $candidates[] = ['as', 'TypePHP import type alias rename'];
                if (! $isInsideImportBrace) {
                    $candidates[] = ['from', 'TypePHP import type source'];
                }
            } elseif ($stmtState === 'import_type_after_brace') {
                $candidates[] = ['from', 'TypePHP import type source'];
            } elseif ($afterMethodSignature) {
                $candidates[] = ['mutates', 'TypePHP typestate transition (@self-out)'];
            } elseif ($stmtState === 'start' && ! $isInsideHook) {
                $candidates[] = ['type', 'TypePHP type alias declaration'];
                $candidates[] = ['import type', 'TypePHP type alias import'];
                $topBlockKind = $blockStack[\count($blockStack) - 1];
                $topClassInit = $classlikeInitStack !== [] ? $classlikeInitStack[\count($classlikeInitStack) - 1] : null;
                foreach (FeatureRegistry::completionHandlers() as $completionHandler) {
                    $completionHandler->collectKeywords(
                        $topBlockKind,
                        $topClassInit !== null && $topClassInit['canHaveInit'],
                        $topClassInit !== null && $topClassInit['hasInit'],
                        $candidates,
                    );
                }
            }
        }

        $lowerPrefix = strtolower($prefix);
        /** @var list<array<string, mixed>> $items */
        $items = [];
        foreach ($candidates as [$label, $detail]) {
            if ($lowerPrefix !== '' && ! str_starts_with($label, $lowerPrefix)) {
                continue;
            }
            $items[] = [
                'label' => $label,
                'kind' => 14,
                'detail' => $detail,
                'insertText' => $label,
            ];
        }

        return $items;
    }

    /**
     * Appends a synthetic PHP parameter type-hint probe inside the active namespace/use scope
     * so the upstream PHP LSP reliably completes all classes, interfaces, enums, and auto-imports
     * for any `.tphp` generic/type position.
     *
     * @return array{code: string, line: int, prefixStartCol: int, prefixEndCol: int}
     */
    public static function buildTypeProbe(string $transpiledPhp, string $prefix): array
    {
        $probeHeader = 'function __tphp_type_probe(';
        $probeLineText = $probeHeader . $prefix . ' $__tphp): void {}';

        if (self::hasBracedNamespace($transpiledPhp)) {
            $lastBrace = strrpos($transpiledPhp, '}');
            if ($lastBrace !== false) {
                $before = rtrim(substr($transpiledPhp, 0, $lastBrace), "\r\n");
                $after = substr($transpiledPhp, $lastBrace);
                $probeCode = $before . "\n" . $probeLineText . "\n" . $after;
                $probeLine = substr_count($before, "\n") + 1;

                return [
                    'code' => $probeCode,
                    'line' => $probeLine,
                    'prefixStartCol' => \strlen($probeHeader),
                    'prefixEndCol' => \strlen($probeHeader) + \strlen($prefix),
                ];
            }
        }

        $trimmed = rtrim($transpiledPhp, "\r\n");
        $probeCode = $trimmed . "\n" . $probeLineText . "\n";
        $probeLine = substr_count($trimmed, "\n") + 1;

        return [
            'code' => $probeCode,
            'line' => $probeLine,
            'prefixStartCol' => \strlen($probeHeader),
            'prefixEndCol' => \strlen($probeHeader) + \strlen($prefix),
        ];
    }

    /**
     * Collects in-scope `.tphp` template parameters (`<T>`, `<R>`) and scoped `type` / `import type`
     * aliases visible at `$cursorOffset` without leaking across closed `{ ... }` scopes and while
     * resolving forward-declared class aliases in enclosing class bodies.
     *
     * @return list<array<string, mixed>>
     */
    public static function localTypeSymbolCompletions(string $source, int $cursorOffset, string $prefix = ''): array
    {
        $clampedOffset = max(0, min($cursorOffset, \strlen($source)));
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        $count = \count($tokens);

        /**
         * @var list<array{
         *     kind: 'file'|'namespace'|'classlike'|'block'|'shape'|'import',
         *     templates: array<string, true>,
         *     aliases: array<string, true>,
         *     depth: int
         * }> $scopeStack
         */
        $scopeStack = [[
            'kind' => 'file',
            'templates' => [],
            'aliases' => [],
            'depth' => 0,
        ]];

        /** @var array<string, true> $pendingOwnerTemplates */
        $pendingOwnerTemplates = [];
        $pendingClassLike = false;
        $pendingShape = false;
        $pendingImport = false;
        $pendingCallableHeader = false;
        $pendingNamespace = false;
        $atStatementStart = true;
        $cursorTokenIdx = $count;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok->pos >= $clampedOffset) {
                $cursorTokenIdx = $i;

                break;
            }

            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            if (
                ($tok->id === \T_PUBLIC || $tok->id === \T_PROTECTED || $tok->id === \T_PRIVATE)
                && self::topScope($scopeStack)['kind'] === 'shape'
            ) {
                while (\count($scopeStack) > 1 && self::topScope($scopeStack)['kind'] === 'shape') {
                    array_pop($scopeStack);
                }
                $atStatementStart = true;
            }

            if ($tok->id === \T_NAMESPACE && \count($scopeStack) === 1) {
                $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($next !== null && $tokens[$next]->text === '{') {
                    $pendingNamespace = true;
                } elseif ($next !== null && ($tokens[$next]->id === \T_STRING || $tokens[$next]->id === \T_NAME_QUALIFIED)) {
                    $after = self::nextSignificantIndex($tokens, $next + 1, $count);
                    if ($after !== null && $tokens[$after]->text === '{') {
                        $pendingNamespace = true;
                    } elseif ($after !== null && $tokens[$after]->text === ';') {
                        $rootFrame = $scopeStack[0];
                        $rootFrame['aliases'] = [];
                        $scopeStack[0] = $rootFrame;
                    }
                }
                $atStatementStart = false;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $kind = 'block';
                if ($pendingImport) {
                    $kind = 'import';
                } elseif ($pendingShape) {
                    $kind = 'shape';
                } elseif ($pendingClassLike) {
                    $kind = 'classlike';
                } elseif ($pendingNamespace) {
                    $kind = 'namespace';
                }

                $scopeStack[] = [
                    'kind' => $kind,
                    'templates' => $pendingOwnerTemplates,
                    'aliases' => [],
                    'depth' => \count($scopeStack),
                ];

                $pendingOwnerTemplates = [];
                $pendingClassLike = false;
                $pendingCallableHeader = false;
                $pendingShape = false;
                $pendingImport = false;
                $pendingNamespace = false;
                $atStatementStart = true;

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                $popped = \count($scopeStack) > 1 ? array_pop($scopeStack) : null;
                $pendingOwnerTemplates = [];
                $pendingClassLike = false;
                $pendingCallableHeader = false;
                $pendingShape = false;
                if ($popped !== null && $popped['kind'] === 'import') {
                    $pendingImport = false;
                    $atStatementStart = false;
                } else {
                    $atStatementStart = true;
                }

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG) {
                $pendingOwnerTemplates = [];
                $pendingClassLike = false;
                $pendingCallableHeader = false;
                $pendingShape = false;
                $pendingImport = false;
                $atStatementStart = true;

                continue;
            }

            if (isset(self::TEMPLATE_OWNER_TOKENS[$tok->id])) {
                if (isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id]) && ! self::isPrecededByDoubleColon($tokens, $i)) {
                    $pendingClassLike = true;
                    $pendingCallableHeader = false;
                } elseif ($tok->id === \T_FUNCTION || $tok->id === \T_FN) {
                    $pendingClassLike = false;
                    $pendingCallableHeader = true;
                }

                $j = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($j !== null && $tokens[$j]->text === '&') {
                    $j = self::nextSignificantIndex($tokens, $j + 1, $count);
                }
                if ($j !== null && TokenStream::isIdentifierLike($tokens[$j])) {
                    $j = self::nextSignificantIndex($tokens, $j + 1, $count);
                }
                if ($tok->id !== \T_ENUM && $j !== null && $tokens[$j]->text === '<' && $tokens[$j]->pos < $clampedOffset) {
                    $afterAngle = self::collectTemplateParamsFromTokens($tokens, $j, $count, $clampedOffset, $pendingOwnerTemplates);
                    $i = $afterAngle;
                }
                $atStatementStart = false;

                continue;
            }

            if (
                (TokenStream::isIdentifierLike($tok) || TokenStream::isNameToken($tok))
                && isset($tokens[$i + 1])
                && $tokens[$i + 1]->text === '{'
                && ! $pendingClassLike
            ) {
                $pendingShape = true;
            }

            if ($atStatementStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type') {
                    $nameIdx = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($nameIdx !== null && TokenStream::isIdentifierLike($tokens[$nameIdx])) {
                        $afterIdx = self::nextSignificantIndex($tokens, $nameIdx + 1, $count);
                        if ($afterIdx !== null && ($tokens[$afterIdx]->text === '=' || $tokens[$afterIdx]->text === '<')) {
                            $topIdx = \count($scopeStack) - 1;
                            $topFrame = $scopeStack[$topIdx];
                            $topFrame['aliases'][$tokens[$nameIdx]->text] = true;
                            $scopeStack[$topIdx] = $topFrame;
                        }
                    }
                } elseif ($lower === 'import') {
                    $typeIdx = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($typeIdx !== null && strtolower($tokens[$typeIdx]->text) === 'type') {
                        $pendingImport = true;
                        $topIdx = \count($scopeStack) - 1;
                        $topFrame = $scopeStack[$topIdx];
                        $afterImport = self::collectImportedAliasesFromTokens($tokens, $typeIdx + 1, $count, $clampedOffset, $topFrame['aliases']);
                        $scopeStack[$topIdx] = $topFrame;
                        $i = $afterImport;
                        $atStatementStart = false;

                        continue;
                    }
                }
            }

            $atStatementStart = false;
        }

        /** @var array<string, 'template'|'alias'> $found */
        $found = [];

        foreach ($scopeStack as $frame) {
            foreach ($frame['templates'] as $tName => $_) {
                $found[$tName] = 'template';
            }
            foreach ($frame['aliases'] as $aName => $_) {
                $found[$aName] = 'alias';
            }
        }

        foreach ($pendingOwnerTemplates as $tName => $_) {
            $found[$tName] = 'template';
        }

        $forwardFrameIndices = [];
        foreach ($scopeStack as $idx => $frame) {
            if ($frame['kind'] === 'classlike' || $frame['kind'] === 'namespace' || $frame['kind'] === 'file') {
                $forwardFrameIndices[$idx] = true;
            }
        }
        if ($forwardFrameIndices !== []) {
            self::collectForwardClassAliases($tokens, $cursorTokenIdx, $count, \count($scopeStack) - 1, $forwardFrameIndices, $found);
        }

        if ($pendingCallableHeader || $pendingClassLike) {
            self::collectUpcomingCallableBodyAliases($tokens, $cursorTokenIdx, $count, $found);
        }

        $lowerPrefix = strtolower($prefix);
        /** @var list<array<string, mixed>> $items */
        $items = [];

        foreach ($found as $name => $kind) {
            if ($lowerPrefix !== '' && ! str_starts_with(strtolower($name), $lowerPrefix)) {
                continue;
            }

            $items[] = [
                'label' => $name,
                'kind' => 25,
                'detail' => $kind === 'template' ? 'TypePHP generic template' : 'TypePHP type alias',
                'insertText' => $name,
            ];
        }

        return $items;
    }

    /**
     * Detects `import type { ... } from Source;` or `import type ... from Source;` at `$cursorOffset`
     * and resolves exported aliases from the target class, method, or function (100% regex-free).
     *
     * @param array<string, string> $openBuffers Normalized path => unsaved source text
     *
     * @return array{matched: bool, items: list<array<string, mixed>>}
     */
    public static function importTypeCompletions(
        string $source,
        int $cursorOffset,
        string $filePath = '',
        ?string $projectRoot = null,
        array $openBuffers = [],
    ): array {
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        $count = \count($tokens);

        $prefix = self::extractTypePrefix($source, $cursorOffset);
        $prefixStart = $cursorOffset - \strlen($prefix);

        $beforeIdx = -1;
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]->pos >= $prefixStart) {
                break;
            }
            $beforeIdx = $i;
        }
        if ($beforeIdx < 0) {
            return ['matched' => false, 'items' => []];
        }

        $importIdx = null;
        $namespace = '';
        /** @var array<string, string> $classImports */
        $classImports = [];
        /** @var array<string, string> $functionImports */
        $functionImports = [];

        self::extractNamespaceAndUsesBefore($tokens, $count, $cursorOffset, $namespace, $classImports, $functionImports);

        $scan = $beforeIdx;
        $inBraces = false;
        while ($scan >= 0) {
            $t = $tokens[$scan];
            if (TokenStream::isTrivia($t)) {
                $scan--;

                continue;
            }
            if ($t->text === ';' || $t->id === \T_OPEN_TAG || $t->id === \T_CLOSE_TAG || TokenStream::isCloseBrace($t)) {
                break;
            }
            if ($t->text === '{') {
                $p1 = self::prevSignificantIndex($tokens, $scan - 1);
                $p2 = $p1 !== null ? self::prevSignificantIndex($tokens, $p1 - 1) : null;
                if (
                    $p1 !== null
                    && $p2 !== null
                    && strtolower($tokens[$p1]->text) === 'type'
                    && strtolower($tokens[$p2]->text) === 'import'
                ) {
                    $importIdx = $p2;
                    $inBraces = true;
                }

                break;
            }
            if (strtolower($t->text) === 'import') {
                $n1 = self::nextSignificantIndex($tokens, $scan + 1, $count);
                if ($n1 !== null && strtolower($tokens[$n1]->text) === 'type') {
                    $importIdx = $scan;

                    break;
                }
            }
            $scan--;
        }

        if ($importIdx === null) {
            return ['matched' => false, 'items' => []];
        }

        $typeKwIdx = self::nextSignificantIndex($tokens, $importIdx + 1, $count);
        if ($typeKwIdx === null) {
            return ['matched' => false, 'items' => []];
        }

        /** @var array<string, true> $alreadyImported */
        $alreadyImported = [];
        $k = self::nextSignificantIndex($tokens, $typeKwIdx + 1, $count);
        if ($inBraces && $k !== null && $tokens[$k]->text === '{') {
            $k = self::nextSignificantIndex($tokens, $k + 1, $count);
        }
        while ($k !== null && $tokens[$k]->pos < $prefixStart) {
            $kt = $tokens[$k];
            if (! TokenStream::isTrivia($kt)) {
                if (strtolower($kt->text) === 'from') {
                    return ['matched' => false, 'items' => []];
                }
                if (TokenStream::isIdentifierLike($kt)) {
                    $alreadyImported[$kt->text] = true;
                    $nextAfter = self::nextSignificantIndex($tokens, $k + 1, $count);
                    if ($nextAfter !== null && $tokens[$nextAfter]->id === \T_AS) {
                        $asTarget = self::nextSignificantIndex($tokens, $nextAfter + 1, $count);
                        if ($asTarget !== null && $tokens[$asTarget]->pos < $prefixStart) {
                            $k = self::nextSignificantIndex($tokens, $asTarget + 1, $count);

                            continue;
                        }
                    }
                }
            }
            $k = self::nextSignificantIndex($tokens, $k + 1, $count);
        }

        $f = 0;
        while ($f < $count && $tokens[$f]->pos < $cursorOffset) {
            $f++;
        }

        $fromIdx = null;
        while ($f < $count) {
            $ft = $tokens[$f];
            if (TokenStream::isTrivia($ft)) {
                $f++;

                continue;
            }
            if ($ft->text === ';' || $ft->id === \T_OPEN_TAG || $ft->id === \T_CLOSE_TAG) {
                break;
            }
            if (strtolower($ft->text) === 'from') {
                $fromIdx = $f;

                break;
            }
            $f++;
        }

        if ($fromIdx === null) {
            return [
                'matched' => true,
                'items' => self::importTypeWithoutFromCompletions(
                    $source,
                    $cursorOffset,
                    $prefix,
                    $inBraces,
                    $alreadyImported,
                    $namespace,
                    $classImports,
                    $functionImports,
                    $filePath,
                    $projectRoot,
                    $openBuffers,
                ),
            ];
        }

        $targetFirstIdx = self::nextSignificantIndex($tokens, $fromIdx + 1, $count);
        if ($targetFirstIdx === null) {
            return ['matched' => false, 'items' => []];
        }

        $targetKind = 'class';
        $targetRaw = '';
        $methodName = null;

        if ($tokens[$targetFirstIdx]->id === \T_FUNCTION) {
            $targetKind = 'function';
            $fnIdx = self::nextSignificantIndex($tokens, $targetFirstIdx + 1, $count);
            if ($fnIdx === null || (! TokenStream::isNameToken($tokens[$fnIdx]) && ! TokenStream::isIdentifierLike($tokens[$fnIdx]))) {
                return ['matched' => false, 'items' => []];
            }
            $targetRaw = $tokens[$fnIdx]->text;
        } elseif (TokenStream::isNameToken($tokens[$targetFirstIdx]) || TokenStream::isIdentifierLike($tokens[$targetFirstIdx])) {
            $targetRaw = $tokens[$targetFirstIdx]->text;
            $afterTarget = self::nextSignificantIndex($tokens, $targetFirstIdx + 1, $count);
            if ($afterTarget !== null && $tokens[$afterTarget]->id === \T_DOUBLE_COLON) {
                $mIdx = self::nextSignificantIndex($tokens, $afterTarget + 1, $count);
                if ($mIdx !== null && TokenStream::isIdentifierLike($tokens[$mIdx])) {
                    $targetKind = 'method';
                    $methodName = $tokens[$mIdx]->text;
                }
            }
        } else {
            return ['matched' => false, 'items' => []];
        }

        $exported = self::resolveExportedAliases(
            $targetKind,
            $targetRaw,
            $methodName,
            $namespace,
            $classImports,
            $functionImports,
            $source,
            $filePath,
            $projectRoot,
            $openBuffers,
        );

        $lowerPrefix = strtolower($prefix);
        $displaySource = $targetKind === 'function'
            ? ('function ' . $targetRaw)
            : ($methodName !== null ? ($targetRaw . '::' . $methodName) : $targetRaw);

        /** @var list<array<string, mixed>> $items */
        $items = [];
        foreach ($exported as $aliasName) {
            if (isset($alreadyImported[$aliasName])) {
                continue;
            }
            if ($lowerPrefix !== '' && ! str_starts_with(strtolower($aliasName), $lowerPrefix)) {
                continue;
            }
            $items[] = [
                'label' => $aliasName,
                'kind' => 25,
                'detail' => "TypePHP alias from {$displaySource}",
                'insertText' => $aliasName,
            ];
        }

        return ['matched' => true, 'items' => $items];
    }

    /**
     * Returns LSP `CompletionItem`s for `.tphp` built-in type keywords matching `$prefix`.
     *
     * @return list<array<string, mixed>>
     */
    public static function builtinTypeCompletionItems(string $prefix = ''): array
    {
        $lowerPrefix = strtolower($prefix);
        /** @var list<array<string, mixed>> $items */
        $items = [];

        foreach (self::TYPE_KEYWORDS as $kw) {
            if ($lowerPrefix !== '' && ! str_starts_with($kw, $lowerPrefix)) {
                continue;
            }

            $items[] = [
                'label' => $kw,
                'kind' => 14,
                'detail' => 'TypePHP built-in type',
                'insertText' => $kw,
            ];
        }

        return $items;
    }

    /**
     * Extracts the partial type identifier word immediately preceding `$byteOffset` (including hyphens).
     */
    public static function extractTypePrefix(string $source, int $byteOffset): string
    {
        $start = $byteOffset;
        while ($start > 0) {
            $ch = $source[$start - 1];
            if (ctype_alnum($ch) || $ch === '_' || $ch === '-') {
                $start--;
            } else {
                break;
            }
        }

        return substr($source, $start, $byteOffset - $start);
    }

    /**
     * Converts a 0-based LSP `(line, utf16Column)` position into a byte offset in `$source`.
     */
    public static function utf16PositionToByteOffset(string $source, int $line, int $utf16Column): int
    {
        return Utf16::positionToOffset($source, $line, $utf16Column);
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function isCursorInsideCommentOrString(array $tokens, int $cursorOffset): bool
    {
        $count = \count($tokens);
        if ($count === 0) {
            return false;
        }

        $last = $tokens[$count - 1];
        if ($last->pos + \strlen($last->text) < $cursorOffset) {
            return false;
        }

        if ($last->id === \T_COMMENT) {
            if (str_ends_with($last->text, "\n") || str_ends_with($last->text, "\r")) {
                return false;
            }

            return ! (str_starts_with($last->text, '/*') && str_ends_with($last->text, '*/'));
        }

        if ($last->id === \T_DOC_COMMENT) {
            return ! str_ends_with($last->text, '*/');
        }

        return $last->id === \T_ENCAPSED_AND_WHITESPACE
            || $last->id === \T_INLINE_HTML
            || $last->id === \T_START_HEREDOC
            || $last->text === '\''
            || $last->text === '"';
    }

    /**
     * Walks tokens strictly before `$prefixStart` to determine if the cursor sits inside
     * an unclosed generic `<...`, a non-generic type position, or a statement-start typed-local slot.
     *
     * @param list<PhpToken> $tokens
     *
     * @return array{
     *     inTypePosition: bool,
     *     allowTypedLocal: bool,
     *     openGeneric: array{line: int, isDecl: bool, expectBound: bool, needsPlaceholder: bool}|null
     * }
     */
    private static function analyzeTypeContextBefore(array $tokens, int $prefixStart): array
    {
        /**
         * @var list<array{
         *     kind: 'block'|'classlike'|'shape'|'callable_paren'|'type_paren'|'paren'|'bracket'|'generic_decl'|'generic_args',
         *     line: int,
         *     inType: bool,
         *     seenVarOrEq: bool,
         *     expectBound: bool
         * }> $delimStack
         */
        $delimStack = [];

        $atStatementStart = true;
        $inClassLikeHeader = false;
        $inExtendsOrImplements = false;
        $pendingClassLike = false;
        $pendingClassTemplate = false;
        $pendingCallableHeader = false;
        $pendingTypeAliasHeader = false;
        $justClosedCallableParen = false;
        $justClosedTemplateDecl = false;
        $inReturnType = false;
        $inAliasRhs = false;
        $inPropertyType = false;
        $inMutates = false;
        $inTemplateBound = false;
        $sawTypeIntroKeyword = false;

        /** @var list<PhpToken> $sigTokens */
        $sigTokens = [];
        foreach ($tokens as $tok) {
            if ($tok->pos >= $prefixStart) {
                break;
            }
            if (! TokenStream::isTrivia($tok)) {
                $sigTokens[] = $tok;
            }
        }

        $sigCount = \count($sigTokens);
        $lastSigBeforePrefix = $sigCount > 0 ? $sigTokens[$sigCount - 1] : null;
        $i = 0;

        while ($i < $sigCount) {
            $tok = $sigTokens[$i];
            $prevSig = $i > 0 ? $sigTokens[$i - 1] : null;
            $prev2Sig = $i > 1 ? $sigTokens[$i - 2] : null;
            $line = max(0, $tok->line - 1);

            if ($tok->id === \T_ATTRIBUTE) {
                $attrDepth = 1;
                $i++;
                while ($i < $sigCount && $attrDepth > 0) {
                    if ($sigTokens[$i]->text === '[' || $sigTokens[$i]->id === \T_ATTRIBUTE) {
                        $attrDepth++;
                    } elseif ($sigTokens[$i]->text === ']') {
                        $attrDepth--;
                    }
                    $i++;
                }

                continue;
            }

            if ($tok->id === \T_PUBLIC || $tok->id === \T_PROTECTED || $tok->id === \T_PRIVATE) {
                $nextSigAfterVis = ($i + 1 < $sigCount) ? $sigTokens[$i + 1] : null;
                $isInCallableParam = $delimStack !== [] && self::topDelim($delimStack)['kind'] === 'callable_paren';
                $isMemberBoundary = $nextSigAfterVis !== null && (
                    $nextSigAfterVis->id === \T_FUNCTION
                    || $nextSigAfterVis->id === \T_CONST
                    || $nextSigAfterVis->id === \T_STATIC
                );

                if (! $isInCallableParam || $isMemberBoundary) {
                    while (
                        $delimStack !== []
                        && \in_array(self::topDelim($delimStack)['kind'], ['callable_paren', 'shape', 'type_paren', 'paren', 'generic_args', 'generic_decl'], true)
                    ) {
                        array_pop($delimStack);
                    }
                    $inReturnType = false;
                    $inAliasRhs = false;
                    $inMutates = false;
                    $inTemplateBound = false;
                    $justClosedCallableParen = false;
                    $justClosedTemplateDecl = false;
                    $atStatementStart = true;
                }
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                while (
                    $delimStack !== []
                    && \in_array(self::topDelim($delimStack)['kind'], ['generic_args', 'generic_decl', 'shape'], true)
                ) {
                    array_pop($delimStack);
                }
                $atStatementStart = true;
                $inClassLikeHeader = false;
                $inExtendsOrImplements = false;
                $pendingClassLike = false;
                $pendingClassTemplate = false;
                $pendingCallableHeader = false;
                $pendingTypeAliasHeader = false;
                $justClosedCallableParen = false;
                $justClosedTemplateDecl = false;
                $inReturnType = false;
                $inAliasRhs = false;
                $inPropertyType = false;
                $inMutates = false;
                $inTemplateBound = false;
                $sawTypeIntroKeyword = false;
                $i++;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $isShape = false;
                if (
                    $prevSig !== null
                    && $prevSig->pos + \strlen($prevSig->text) === $tok->pos
                    && self::isCurrentlyInTypeSlot($delimStack, $inReturnType, $inAliasRhs, $inPropertyType, $inMutates, $inTemplateBound, $sawTypeIntroKeyword)
                    && (TokenStream::isNameToken($prevSig) || TokenStream::isIdentifierLike($prevSig) || isset(TphpSyntax::SHAPE_BASE_WORDS[strtolower($prevSig->text)]))
                ) {
                    $isShape = true;
                }

                if ($isShape) {
                    $delimStack[] = ['kind' => 'shape', 'line' => $line, 'inType' => true, 'seenVarOrEq' => false, 'expectBound' => false];
                } else {
                    $blockKind = $pendingClassLike ? 'classlike' : 'block';
                    $delimStack[] = ['kind' => $blockKind, 'line' => $line, 'inType' => false, 'seenVarOrEq' => false, 'expectBound' => false];
                    $pendingClassLike = false;
                    $pendingClassTemplate = false;
                    $inClassLikeHeader = false;
                    $inExtendsOrImplements = false;
                    $inReturnType = false;
                    $inAliasRhs = false;
                    $inPropertyType = false;
                    $inMutates = false;
                }

                $pendingCallableHeader = false;
                $justClosedCallableParen = false;
                $justClosedTemplateDecl = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = true;
                $i++;

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                while ($delimStack !== []) {
                    $top = array_pop($delimStack);
                    if ($top['kind'] === 'block' || $top['kind'] === 'classlike' || $top['kind'] === 'shape') {
                        break;
                    }
                }
                $atStatementStart = true;
                $inReturnType = false;
                $inAliasRhs = false;
                $inPropertyType = false;
                $inMutates = false;
                $sawTypeIntroKeyword = false;
                $i++;

                continue;
            }

            if ($tok->text === '(') {
                $isPrimaryCtorParen = $pendingClassLike
                    && ! $inExtendsOrImplements
                    && $prevSig !== null
                    && $prevSig->id !== \T_CLASS;
                $isCallableParam = $pendingCallableHeader || $justClosedTemplateDecl || $isPrimaryCtorParen;
                if (! $isCallableParam && $prevSig !== null) {
                    $pLower = strtolower($prevSig->text);
                    if (
                        ($pLower === 'closure' || $pLower === '\closure' || $pLower === 'callable' || $pLower === 'pure-callable' || $pLower === 'pure-closure' || $pLower === 'static-closure' || $pLower === 'static-pure-closure')
                        && self::isCurrentlyInTypeSlot($delimStack, $inReturnType, $inAliasRhs, $inPropertyType, $inMutates, $inTemplateBound, $sawTypeIntroKeyword)
                    ) {
                        $isCallableParam = true;
                    } elseif (
                        $pLower === 'set'
                        && self::isInsideClasslike($delimStack)
                    ) {
                        $isCallableParam = true;
                    }
                }

                if ($isCallableParam) {
                    $delimStack[] = ['kind' => 'callable_paren', 'line' => $line, 'inType' => true, 'seenVarOrEq' => false, 'expectBound' => false];
                } elseif (self::isCurrentlyInTypeSlot($delimStack, $inReturnType, $inAliasRhs, $inPropertyType, $inMutates, $inTemplateBound, $sawTypeIntroKeyword)) {
                    $delimStack[] = ['kind' => 'type_paren', 'line' => $line, 'inType' => true, 'seenVarOrEq' => false, 'expectBound' => false];
                } else {
                    $delimStack[] = ['kind' => 'paren', 'line' => $line, 'inType' => false, 'seenVarOrEq' => false, 'expectBound' => false];
                }

                $pendingClassTemplate = false;
                $pendingCallableHeader = false;
                $justClosedTemplateDecl = false;
                $justClosedCallableParen = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text === ')') {
                $closedCallable = false;
                while ($delimStack !== []) {
                    $top = array_pop($delimStack);
                    if ($top['kind'] === 'callable_paren' || $top['kind'] === 'type_paren' || $top['kind'] === 'paren') {
                        $closedCallable = ($top['kind'] === 'callable_paren' || $top['kind'] === 'type_paren');

                        break;
                    }
                }
                $justClosedCallableParen = $closedCallable;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text === '[') {
                $delimStack[] = ['kind' => 'bracket', 'line' => $line, 'inType' => false, 'seenVarOrEq' => false, 'expectBound' => false];
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text === ']') {
                while ($delimStack !== []) {
                    $top = array_pop($delimStack);
                    if ($top['kind'] === 'bracket') {
                        break;
                    }
                }
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text === '<') {
                $isTemplateDecl = $pendingClassTemplate || $pendingCallableHeader || $pendingTypeAliasHeader;
                $pendingClassTemplate = false;
                if (! $isTemplateDecl && $atStatementStart && $prevSig === null) {
                    $isTemplateDecl = true;
                } elseif (! $isTemplateDecl && $prevSig !== null && ($prevSig->text === '=' || $prevSig->text === ',' || $prevSig->text === '(' || $prevSig->id === \T_RETURN || $prevSig->id === \T_DOUBLE_ARROW)) {
                    $isTemplateDecl = true;
                }

                $isGenericOpener = $isTemplateDecl || self::looksLikeGenericOpenAngle($prevSig, $prev2Sig, $tok, self::isCurrentlyInTypeSlot($delimStack, $inReturnType, $inAliasRhs, $inPropertyType, $inMutates, $inTemplateBound, $sawTypeIntroKeyword));

                if ($isGenericOpener) {
                    $delimStack[] = [
                        'kind' => $isTemplateDecl ? 'generic_decl' : 'generic_args',
                        'line' => $line,
                        'inType' => ! $isTemplateDecl,
                        'seenVarOrEq' => false,
                        'expectBound' => false,
                    ];
                }

                $justClosedCallableParen = false;
                $justClosedTemplateDecl = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text === '>' || $tok->id === \T_SR) {
                $pops = $tok->id === \T_SR ? 2 : 1;
                for ($p = 0; $p < $pops; $p++) {
                    if ($delimStack !== []) {
                        $topKind = self::topDelim($delimStack)['kind'];
                        if ($topKind === 'generic_decl' || $topKind === 'generic_args') {
                            array_pop($delimStack);
                            if ($topKind === 'generic_decl' && $p === $pops - 1) {
                                $justClosedTemplateDecl = true;
                            }
                        }
                    }
                }
                $inTemplateBound = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if (isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id]) && $prevSig?->id !== \T_DOUBLE_COLON) {
                $pendingClassLike = true;
                $pendingClassTemplate = true;
                $inClassLikeHeader = true;
                $inPropertyType = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->id === \T_FUNCTION || $tok->id === \T_FN) {
                $pendingCallableHeader = true;
                $inPropertyType = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->id === \T_EXTENDS || $tok->id === \T_IMPLEMENTS) {
                $inExtendsOrImplements = true;
                $pendingClassTemplate = false;
                $inPropertyType = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if (
                TphpSyntax::isModifierToken($tok)
                && $prevSig?->id !== \T_OBJECT_OPERATOR
                && $prevSig?->id !== \T_NULLSAFE_OBJECT_OPERATOR
                && $prevSig?->id !== \T_DOUBLE_COLON
            ) {
                if (self::isInsideClasslike($delimStack) && ! $inClassLikeHeader) {
                    $inPropertyType = true;
                }
                $sawTypeIntroKeyword = true;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->id === \T_CONST) {
                $sawTypeIntroKeyword = true;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($atStatementStart && $tok->id === \T_STRING && strtolower($tok->text) === 'type') {
                $nextSig = ($i + 1 < $sigCount) ? $sigTokens[$i + 1] : null;
                $next2Sig = ($i + 2 < $sigCount) ? $sigTokens[$i + 2] : null;
                if ($nextSig !== null && TokenStream::isIdentifierLike($nextSig) && $next2Sig !== null && ($next2Sig->text === '=' || $next2Sig->text === '<')) {
                    $pendingTypeAliasHeader = true;
                }
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text === ':' && $justClosedCallableParen) {
                $inReturnType = true;
                $justClosedCallableParen = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text === '=') {
                if ($pendingTypeAliasHeader) {
                    $pendingTypeAliasHeader = false;
                    $inAliasRhs = true;
                } elseif ($delimStack !== []) {
                    $topIdx = \count($delimStack) - 1;
                    if ($delimStack[$topIdx]['kind'] === 'callable_paren') {
                        $delimStack[$topIdx]['seenVarOrEq'] = true;
                    } elseif ($delimStack[$topIdx]['kind'] === 'generic_decl') {
                        $delimStack[$topIdx]['expectBound'] = true;
                        $inTemplateBound = true;
                    }
                }
                $inPropertyType = false;
                $justClosedCallableParen = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text === ',') {
                if ($delimStack !== []) {
                    $topIdx = \count($delimStack) - 1;
                    if ($delimStack[$topIdx]['kind'] === 'callable_paren') {
                        $delimStack[$topIdx]['seenVarOrEq'] = false;
                    } elseif ($delimStack[$topIdx]['kind'] === 'generic_decl') {
                        $delimStack[$topIdx]['expectBound'] = false;
                        $inTemplateBound = false;
                    }
                }
                $justClosedCallableParen = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->id === \T_VARIABLE) {
                if ($delimStack !== []) {
                    $topIdx = \count($delimStack) - 1;
                    if ($delimStack[$topIdx]['kind'] === 'callable_paren') {
                        $delimStack[$topIdx]['seenVarOrEq'] = true;
                    }
                }
                $inPropertyType = false;
                $inReturnType = false;
                $justClosedCallableParen = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            $lowerTok = strtolower($tok->text);
            if ($lowerTok === 'mutates' && $prevSig?->id !== \T_OBJECT_OPERATOR && $prevSig?->id !== \T_DOUBLE_COLON) {
                $inMutates = true;
                $inReturnType = false;
                $sawTypeIntroKeyword = true;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($lowerTok === 'of' && $delimStack !== [] && self::topDelim($delimStack)['kind'] === 'generic_decl') {
                $topIdx = \count($delimStack) - 1;
                $delimStack[$topIdx]['expectBound'] = true;
                $inTemplateBound = true;
                $sawTypeIntroKeyword = true;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($lowerTok === 'out' && $delimStack !== [] && self::topDelim($delimStack)['kind'] === 'callable_paren') {
                $sawTypeIntroKeyword = true;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->id === \T_DOUBLE_ARROW) {
                $inReturnType = false;
                $inMutates = false;
                $justClosedCallableParen = false;
                $sawTypeIntroKeyword = false;
                $atStatementStart = false;
                $i++;

                continue;
            }

            if ($tok->text !== '?' && $tok->text !== '|' && $tok->text !== '&' && $tok->text !== '\\' && $tok->text !== ':') {
                $sawTypeIntroKeyword = false;
            }

            if ($tok->text !== '?' && ! TokenStream::isNameToken($tok) && ! TokenStream::isIdentifierLike($tok) && $tok->text !== '|' && $tok->text !== '&') {
                $justClosedCallableParen = false;
            }

            $atStatementStart = false;
            $i++;
        }

        $openGeneric = null;
        for ($d = \count($delimStack) - 1; $d >= 0; $d--) {
            $frame = $delimStack[$d];
            if ($frame['kind'] === 'block' || $frame['kind'] === 'classlike') {
                break;
            }
            if ($frame['kind'] === 'generic_args' || $frame['kind'] === 'generic_decl') {
                $needsPlaceholder = $lastSigBeforePrefix === null
                    || $lastSigBeforePrefix->text === '<'
                    || $lastSigBeforePrefix->text === ','
                    || $lastSigBeforePrefix->text === '|'
                    || $lastSigBeforePrefix->text === '&'
                    || $lastSigBeforePrefix->text === '?'
                    || $lastSigBeforePrefix->text === '='
                    || strtolower($lastSigBeforePrefix->text) === 'of';

                $openGeneric = [
                    'line' => $frame['line'],
                    'isDecl' => $frame['kind'] === 'generic_decl',
                    'expectBound' => $frame['expectBound'],
                    'needsPlaceholder' => $needsPlaceholder,
                ];

                break;
            }
        }

        $inTypePosition = self::isCurrentlyInTypeSlot(
            $delimStack,
            $inReturnType,
            $inAliasRhs,
            $inPropertyType,
            $inMutates,
            $inTemplateBound,
            $sawTypeIntroKeyword,
        );

        $isMemberAccess = $lastSigBeforePrefix !== null && (
            $lastSigBeforePrefix->id === \T_OBJECT_OPERATOR
            || $lastSigBeforePrefix->id === \T_NULLSAFE_OBJECT_OPERATOR
            || $lastSigBeforePrefix->id === \T_DOUBLE_COLON
        );

        $allowTypedLocal = ! $inTypePosition
            && $atStatementStart
            && ! $isMemberAccess
            && ! $inExtendsOrImplements
            && ! self::isTopScopeClasslike($delimStack);

        return [
            'inTypePosition' => $inTypePosition,
            'allowTypedLocal' => $allowTypedLocal,
            'openGeneric' => $openGeneric,
        ];
    }

    /**
     * @param list<array{
     *     kind: 'block'|'classlike'|'shape'|'callable_paren'|'type_paren'|'paren'|'bracket'|'generic_decl'|'generic_args',
     *     line: int,
     *     inType: bool,
     *     seenVarOrEq: bool,
     *     expectBound: bool
     * }> $delimStack
     */
    private static function isCurrentlyInTypeSlot(
        array $delimStack,
        bool $inReturnType,
        bool $inAliasRhs,
        bool $inPropertyType,
        bool $inMutates,
        bool $inTemplateBound,
        bool $sawTypeIntroKeyword,
    ): bool {
        if ($inReturnType || $inAliasRhs || $inPropertyType || $inMutates || $inTemplateBound || $sawTypeIntroKeyword) {
            return true;
        }

        if ($delimStack === []) {
            return false;
        }

        $top = $delimStack[\count($delimStack) - 1];
        if ($top['kind'] === 'generic_args' || $top['kind'] === 'shape' || $top['kind'] === 'type_paren') {
            return true;
        }

        if ($top['kind'] === 'generic_decl') {
            return $top['expectBound'];
        }

        if ($top['kind'] === 'callable_paren') {
            return ! $top['seenVarOrEq'];
        }

        return false;
    }

    /**
     * @param list<array{
     *     kind: 'block'|'classlike'|'shape'|'callable_paren'|'type_paren'|'paren'|'bracket'|'generic_decl'|'generic_args',
     *     line: int,
     *     inType: bool,
     *     seenVarOrEq: bool,
     *     expectBound: bool
     * }> $delimStack
     *
     * @return array{
     *     kind: 'block'|'classlike'|'shape'|'callable_paren'|'type_paren'|'paren'|'bracket'|'generic_decl'|'generic_args',
     *     line: int,
     *     inType: bool,
     *     seenVarOrEq: bool,
     *     expectBound: bool
     * }
     */
    private static function topDelim(array $delimStack): array
    {
        return $delimStack[\count($delimStack) - 1];
    }

    /**
     * @param list<array{
     *     kind: 'block'|'classlike'|'shape'|'callable_paren'|'type_paren'|'paren'|'bracket'|'generic_decl'|'generic_args',
     *     line: int,
     *     inType: bool,
     *     seenVarOrEq: bool,
     *     expectBound: bool
     * }> $delimStack
     */
    private static function isInsideClasslike(array $delimStack): bool
    {
        for ($i = \count($delimStack) - 1; $i >= 0; $i--) {
            $k = $delimStack[$i]['kind'];
            if ($k === 'classlike') {
                return true;
            }
            if ($k === 'block') {
                return false;
            }
        }

        return false;
    }

    /**
     * @param list<array{
     *     kind: 'block'|'classlike'|'shape'|'callable_paren'|'type_paren'|'paren'|'bracket'|'generic_decl'|'generic_args',
     *     line: int,
     *     inType: bool,
     *     seenVarOrEq: bool,
     *     expectBound: bool
     * }> $delimStack
     */
    private static function isTopScopeClasslike(array $delimStack): bool
    {
        for ($i = \count($delimStack) - 1; $i >= 0; $i--) {
            $k = $delimStack[$i]['kind'];
            if ($k === 'classlike') {
                return true;
            }
            if ($k === 'block') {
                return false;
            }
        }

        return false;
    }

    private static function looksLikeGenericOpenAngle(?PhpToken $prevSig, ?PhpToken $prev2Sig, PhpToken $angleTok, bool $inTypeSlot): bool
    {
        if ($prevSig === null) {
            return false;
        }

        if (strtolower($prevSig->text) === 'mutates') {
            return true;
        }

        $isName = TokenStream::isNameToken($prevSig)
            || TokenStream::isIdentifierLike($prevSig)
            || $prevSig->id === \T_VARIABLE;

        if (! $isName) {
            return false;
        }

        if ($inTypeSlot) {
            return true;
        }

        if ($prev2Sig !== null && ($prev2Sig->id === \T_NEW || $prev2Sig->id === \T_EXTENDS || $prev2Sig->id === \T_IMPLEMENTS || $prev2Sig->id === \T_USE)) {
            return true;
        }

        return $prevSig->pos + \strlen($prevSig->text) === $angleTok->pos && $prevSig->id !== \T_VARIABLE;
    }

    private static function hasClosingAngleAhead(string $afterCursor): bool
    {
        if ($afterCursor === '') {
            return false;
        }

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize('<?php ' . $afterCursor);
        $count = \count($tokens);
        $angleDepth = 0;
        $parenDepth = 0;
        $bracketDepth = 0;
        $braceDepth = 0;

        for ($i = 1; $i < $count; $i++) {
            $t = $tokens[$i];
            if (TokenStream::isTrivia($t)) {
                continue;
            }

            if ($t->text === '(') {
                $parenDepth++;

                continue;
            }
            if ($t->text === ')') {
                if ($parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
                    return false;
                }
                if ($parenDepth > 0) {
                    $parenDepth--;
                }

                continue;
            }
            if ($t->text === '[') {
                $bracketDepth++;

                continue;
            }
            if ($t->text === ']') {
                if ($bracketDepth === 0 && $parenDepth === 0 && $braceDepth === 0) {
                    return false;
                }
                if ($bracketDepth > 0) {
                    $bracketDepth--;
                }

                continue;
            }
            if (TokenStream::isOpenBrace($t)) {
                $braceDepth++;

                continue;
            }
            if (TokenStream::isCloseBrace($t)) {
                if ($braceDepth === 0 && $parenDepth === 0 && $bracketDepth === 0) {
                    return false;
                }
                if ($braceDepth > 0) {
                    $braceDepth--;
                }

                continue;
            }

            if ($parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
                if ($t->text === '<') {
                    $angleDepth++;

                    continue;
                }
                if ($t->text === '>' || $t->id === \T_SR) {
                    if ($angleDepth === 0) {
                        return true;
                    }
                    $angleDepth -= ($t->id === \T_SR ? 2 : 1);
                    if ($angleDepth < 0) {
                        return true;
                    }

                    continue;
                }
                if ($t->text === ';') {
                    return false;
                }
                if (isset(self::LOOKAHEAD_ABORT_KEYWORDS[$t->id])) {
                    return false;
                }
            }
        }

        return false;
    }

    /**
     * When the cursor sits inside a function/method/closure header (before its `{`),
     * scans direct depth-1 statements of that callable's body for `type` / `import type` aliases.
     *
     * @param list<PhpToken> $tokens
     * @param array<string, 'template'|'alias'> $found
     */
    private static function collectUpcomingCallableBodyAliases(
        array $tokens,
        int $startTokenIdx,
        int $count,
        array &$found,
    ): void {
        $openBraceIdx = null;
        $parenDepth = 0;

        for ($i = $startTokenIdx; $i < $count; $i++) {
            $t = $tokens[$i];
            if (TokenStream::isTrivia($t)) {
                continue;
            }
            if ($t->text === '(') {
                $parenDepth++;

                continue;
            }
            if ($t->text === ')') {
                if ($parenDepth > 0) {
                    $parenDepth--;
                }

                continue;
            }
            if ($parenDepth === 0) {
                if (TokenStream::isOpenBrace($t)) {
                    $prev = $i > 0 ? $tokens[$i - 1] : null;
                    if ($prev !== null && ! TokenStream::isTrivia($prev) && (TokenStream::isIdentifierLike($prev) || TokenStream::isNameToken($prev))) {
                        $shapeDepth = 1;
                        $i++;
                        while ($i < $count && $shapeDepth > 0) {
                            if (TokenStream::isOpenBrace($tokens[$i])) {
                                $shapeDepth++;
                            } elseif (TokenStream::isCloseBrace($tokens[$i])) {
                                $shapeDepth--;
                            }
                            $i++;
                        }
                        $i--;

                        continue;
                    }

                    $openBraceIdx = $i;

                    break;
                }
                if (
                    $t->text === ';'
                    || $t->id === \T_FUNCTION
                    || isset(TphpSyntax::CLASSLIKE_TOKENS[$t->id])
                    || TokenStream::isCloseBrace($t)
                ) {
                    return;
                }
            }
        }

        if ($openBraceIdx === null) {
            return;
        }

        $depth = 1;
        $atStatementStart = true;

        for ($i = $openBraceIdx + 1; $i < $count && $depth > 0; $i++) {
            $tok = $tokens[$i];
            if (TokenStream::isTrivia($tok)) {
                continue;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $depth++;
                $atStatementStart = true;

                continue;
            }
            if (TokenStream::isCloseBrace($tok)) {
                $depth--;
                $atStatementStart = true;

                continue;
            }
            if ($tok->text === ';') {
                $atStatementStart = true;

                continue;
            }

            if ($depth === 1 && $atStatementStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type') {
                    $nameIdx = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($nameIdx !== null && TokenStream::isIdentifierLike($tokens[$nameIdx])) {
                        $afterIdx = self::nextSignificantIndex($tokens, $nameIdx + 1, $count);
                        if ($afterIdx !== null && ($tokens[$afterIdx]->text === '=' || $tokens[$afterIdx]->text === '<')) {
                            $found[$tokens[$nameIdx]->text] = 'alias';
                        }
                    }
                } elseif ($lower === 'import') {
                    $typeIdx = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($typeIdx !== null && strtolower($tokens[$typeIdx]->text) === 'type') {
                        /** @var array<string, true> $imported */
                        $imported = [];
                        $maxOffset = $tokens[$count - 1]->pos + \strlen($tokens[$count - 1]->text);
                        $i = self::collectImportedAliasesFromTokens($tokens, $typeIdx + 1, $count, $maxOffset, $imported);
                        foreach ($imported as $aName => $_) {
                            $found[$aName] = 'alias';
                        }
                        $atStatementStart = false;

                        continue;
                    }
                }
            }

            $atStatementStart = false;
        }
    }

    /**
     * Forward-scans any currently open classlike scopes for `type Name` / `import type ...`
     * declared below `$cursorOffset` at depth 1 of that classlike body.
     *
     * @param list<PhpToken> $tokens
     * @param array<int, true> $classFrameIndices
     * @param array<string, 'template'|'alias'> $found
     */
    private static function collectForwardClassAliases(
        array $tokens,
        int $startTokenIdx,
        int $count,
        int $currentDepth,
        array $classFrameIndices,
        array &$found,
    ): void {
        $depth = $currentDepth;
        $atStatementStart = true;

        for ($i = $startTokenIdx; $i < $count && $depth >= 0; $i++) {
            $tok = $tokens[$i];
            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            if ($depth === 0 && $tok->id === \T_NAMESPACE) {
                $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($next !== null && ($tokens[$next]->text === '{' || $tokens[$next]->id === \T_STRING || $tokens[$next]->id === \T_NAME_QUALIFIED)) {
                    break;
                }
            }

            if (TokenStream::isOpenBrace($tok)) {
                $depth++;
                $atStatementStart = true;

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                unset($classFrameIndices[$depth]);
                $depth--;
                $atStatementStart = true;

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG) {
                $atStatementStart = true;

                continue;
            }

            if ($tok->id === \T_PUBLIC || $tok->id === \T_PROTECTED || $tok->id === \T_PRIVATE) {
                $atStatementStart = true;
                $i++;

                continue;
            }

            if (isset($classFrameIndices[$depth]) && $atStatementStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type') {
                    $nameIdx = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($nameIdx !== null && TokenStream::isIdentifierLike($tokens[$nameIdx])) {
                        $afterIdx = self::nextSignificantIndex($tokens, $nameIdx + 1, $count);
                        if ($afterIdx !== null && ($tokens[$afterIdx]->text === '=' || $tokens[$afterIdx]->text === '<')) {
                            $found[$tokens[$nameIdx]->text] = 'alias';
                        }
                    }
                } elseif ($lower === 'import') {
                    $typeIdx = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($typeIdx !== null && strtolower($tokens[$typeIdx]->text) === 'type') {
                        /** @var array<string, true> $imported */
                        $imported = [];
                        $i = self::collectImportedAliasesFromTokens($tokens, $typeIdx + 1, $count, \strlen($tokens[$count - 1]->text) + $tokens[$count - 1]->pos, $imported);
                        foreach ($imported as $aName => $_) {
                            $found[$aName] = 'alias';
                        }
                        $atStatementStart = false;

                        continue;
                    }
                }
            }

            $atStatementStart = false;
        }
    }

    /**
     * @param list<array{
     *     kind: 'file'|'namespace'|'classlike'|'block'|'shape'|'import',
     *     templates: array<string, true>,
     *     aliases: array<string, true>,
     *     depth: int
     * }> $stack
     *
     * @return array{
     *     kind: 'file'|'namespace'|'classlike'|'block'|'shape'|'import',
     *     templates: array<string, true>,
     *     aliases: array<string, true>,
     *     depth: int
     * }
     */
    private static function topScope(array $stack): array
    {
        return $stack[\count($stack) - 1];
    }

    private static function hasBracedNamespace(string $php): bool
    {
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($php);
        $count = \count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]->id !== \T_NAMESPACE) {
                continue;
            }

            for ($j = $i + 1; $j < $count; $j++) {
                $t = $tokens[$j];
                if (TokenStream::isTrivia($t) || $t->id === \T_STRING || $t->id === \T_NAME_QUALIFIED) {
                    continue;
                }
                if ($t->text === '{') {
                    return true;
                }

                break;
            }
        }

        return false;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function isPrecededByDoubleColon(array $tokens, int $beforeIndex): bool
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            if (TokenStream::isTrivia($tokens[$i])) {
                continue;
            }

            return $tokens[$i]->id === \T_DOUBLE_COLON;
        }

        return false;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function nextSignificantIndex(array $tokens, int $from, int $count): ?int
    {
        for ($i = $from; $i < $count; $i++) {
            if (! TokenStream::isTrivia($tokens[$i])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function prevSignificantIndex(array $tokens, int $from): ?int
    {
        for ($i = $from; $i >= 0; $i--) {
            if (! TokenStream::isTrivia($tokens[$i])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     * @param array<string, true> $found
     */
    private static function collectTemplateParamsFromTokens(
        array $tokens,
        int $openIdx,
        int $count,
        int $maxOffset,
        array &$found,
    ): int {
        $depth = 1;
        $expectName = true;

        for ($i = $openIdx + 1; $i < $count; $i++) {
            $t = $tokens[$i];
            if ($t->pos >= $maxOffset) {
                return $i - 1;
            }
            if (TokenStream::isTrivia($t)) {
                continue;
            }
            if ($t->text === ';' || TokenStream::isOpenBrace($t) || TokenStream::isCloseBrace($t)) {
                return $i - 1;
            }
            if ($t->text === '<') {
                $depth++;

                continue;
            }
            if ($t->id === \T_SR) {
                $depth -= 2;
                if ($depth <= 0) {
                    return $i;
                }

                continue;
            }
            if ($t->text === '>') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }

                continue;
            }
            if ($depth === 1) {
                if ($t->text === ',') {
                    $expectName = true;

                    continue;
                }
                if ($expectName && TokenStream::isIdentifierLike($t)) {
                    $lower = strtolower($t->text);
                    if ($lower !== 'covariant' && $lower !== 'contravariant') {
                        $found[$t->text] = true;
                        $expectName = false;
                    }
                }
            }
        }

        return $openIdx;
    }

    /**
     * @param list<PhpToken> $tokens
     * @param array<string, true> $found
     */
    private static function collectImportedAliasesFromTokens(
        array $tokens,
        int $from,
        int $count,
        int $maxOffset,
        array &$found,
    ): int {
        $idx = self::nextSignificantIndex($tokens, $from, $count);
        if ($idx === null || $tokens[$idx]->pos >= $maxOffset) {
            return $from;
        }

        if ($tokens[$idx]->text === '{') {
            $i = $idx + 1;
            while ($i < $count) {
                $t = $tokens[$i];
                if ($t->pos >= $maxOffset) {
                    return $i - 1;
                }
                if (TokenStream::isTrivia($t)) {
                    $i++;

                    continue;
                }
                if ($t->text === '}' || $t->text === ';') {
                    return $i;
                }
                if (TokenStream::isIdentifierLike($t)) {
                    $localName = $t->text;
                    $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($next !== null && $tokens[$next]->pos < $maxOffset && $tokens[$next]->id === \T_AS) {
                        $asIdx = self::nextSignificantIndex($tokens, $next + 1, $count);
                        if ($asIdx !== null && $tokens[$asIdx]->pos < $maxOffset && TokenStream::isIdentifierLike($tokens[$asIdx])) {
                            $localName = $tokens[$asIdx]->text;
                            $i = $asIdx + 1;
                            $found[$localName] = true;

                            continue;
                        }
                    }
                    $found[$localName] = true;
                }
                $i++;
            }

            return $idx;
        }

        if (TokenStream::isIdentifierLike($tokens[$idx])) {
            $localName = $tokens[$idx]->text;
            $next = self::nextSignificantIndex($tokens, $idx + 1, $count);
            if ($next !== null && $tokens[$next]->pos < $maxOffset && $tokens[$next]->id === \T_AS) {
                $asIdx = self::nextSignificantIndex($tokens, $next + 1, $count);
                if ($asIdx !== null && $tokens[$asIdx]->pos < $maxOffset && TokenStream::isIdentifierLike($tokens[$asIdx])) {
                    $found[$tokens[$asIdx]->text] = true;

                    return $asIdx;
                }
            }
            $found[$localName] = true;
        }

        return $idx;
    }

    /**
     * @param list<PhpToken> $tokens
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     */
    private static function extractNamespaceAndUsesBefore(
        array $tokens,
        int $count,
        int $cursorOffset,
        string &$namespace,
        array &$classImports,
        array &$functionImports,
    ): void {
        $depth = 0;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok->pos >= $cursorOffset) {
                break;
            }
            if (TokenStream::isTrivia($tok)) {
                continue;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $depth++;

                continue;
            }
            if (TokenStream::isCloseBrace($tok)) {
                if ($depth > 0) {
                    $depth--;
                }

                continue;
            }

            if ($depth === 0 && $tok->id === \T_NAMESPACE) {
                $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($next !== null && ($tokens[$next]->id === \T_STRING || $tokens[$next]->id === \T_NAME_QUALIFIED)) {
                    $after = self::nextSignificantIndex($tokens, $next + 1, $count);
                    if ($after !== null && ($tokens[$after]->text === ';' || $tokens[$after]->text === '{')) {
                        $namespace = trim($tokens[$next]->text, '\\');
                        $classImports = [];
                        $functionImports = [];
                        $i = $after;
                    }
                }

                continue;
            }

            if ($depth === 0 && $tok->id === \T_USE) {
                $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($next !== null && $tokens[$next]->text === '(') {
                    continue;
                }

                $kind = 'class';
                if ($next !== null && $tokens[$next]->id === \T_FUNCTION) {
                    $kind = 'function';
                    $next = self::nextSignificantIndex($tokens, $next + 1, $count);
                }

                if ($next !== null && TokenStream::isNameToken($tokens[$next])) {
                    $base = ltrim($tokens[$next]->text, '\\');
                    $after = self::nextSignificantIndex($tokens, $next + 1, $count);
                    $alias = TphpSyntax::shortName($base);
                    if ($after !== null && $tokens[$after]->id === \T_AS) {
                        $asTok = self::nextSignificantIndex($tokens, $after + 1, $count);
                        if ($asTok !== null && TokenStream::isIdentifierLike($tokens[$asTok])) {
                            $alias = $tokens[$asTok]->text;
                        }
                    }
                    if ($kind === 'function') {
                        $functionImports[strtolower($alias)] = $base;
                    } else {
                        $classImports[$alias] = $base;
                    }
                }
            }
        }
    }

    /**
     * Resolves whether an `import type` target (class, method, or function) can be located
     * and returns all exported type alias names declared or re-exported on it.
     *
     * @param 'class'|'method'|'function' $targetKind
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     * @param array<string, string> $openBuffers Normalized path => unsaved source text
     *
     * @return array{found: bool, aliases: list<string>}
     */
    public static function inspectExportedAliases(
        string $targetKind,
        string $targetRaw,
        ?string $methodName,
        string $namespace,
        array $classImports,
        array $functionImports,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): array {
        if ($targetKind === 'function') {
            $lowerRaw = strtolower($targetRaw);
            /** @var list<string> $candidates */
            $candidates = [];
            if (str_starts_with($targetRaw, '\\')) {
                $candidates[] = ltrim($targetRaw, '\\');
            } elseif (isset($functionImports[$lowerRaw])) {
                $candidates[] = $functionImports[$lowerRaw];
            } else {
                if ($namespace !== '') {
                    $candidates[] = $namespace . '\\' . $targetRaw;
                }
                $candidates[] = $targetRaw;
            }

            foreach ($candidates as $cand) {
                $res = self::inspectFunctionExportedAliases($cand, $currentSource, $projectRoot, $openBuffers);
                if ($res['found']) {
                    return $res;
                }
            }

            return ['found' => false, 'aliases' => []];
        }

        $fqcn = HierarchySymbolScanner::resolveName($targetRaw, $namespace, $classImports);
        $targetSource = self::loadSourceForClass($fqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
        if ($targetSource === null) {
            return ['found' => false, 'aliases' => []];
        }

        if ($targetKind === 'method' && $methodName !== null) {
            return self::extractMethodExportedAliasesWithStatus($targetSource, $fqcn, $methodName);
        }

        $classRes = self::extractClassExportedAliasesWithStatus($targetSource, $fqcn);
        if (! $classRes['found']) {
            return ['found' => false, 'aliases' => []];
        }

        /** @var array<string, true> $allAliases */
        $allAliases = array_fill_keys($classRes['aliases'], true);
        /** @var array<string, true> $visited */
        $visited = [strtolower(ltrim($fqcn, '\\')) => true];
        $queue = $classRes['parents'];
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $parentFqcn = ltrim($queue[$qIdx++], '\\');
            $parentLower = strtolower($parentFqcn);
            if ($parentLower === '' || isset($visited[$parentLower])) {
                continue;
            }
            $visited[$parentLower] = true;

            $parentSrc = self::loadSourceForClass($parentFqcn, $currentSource, $currentFilePath, $projectRoot, $openBuffers);
            if ($parentSrc === null) {
                continue;
            }
            $parentRes = self::extractClassExportedAliasesWithStatus($parentSrc, $parentFqcn);
            if (! $parentRes['found']) {
                continue;
            }
            foreach ($parentRes['aliases'] as $a) {
                $allAliases[$a] = true;
            }
            foreach ($parentRes['parents'] as $gp) {
                $queue[] = $gp;
            }
        }

        return ['found' => true, 'aliases' => array_keys($allAliases)];
    }

    /**
     * @param 'class'|'method'|'function' $targetKind
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     * @param array<string, string> $openBuffers
     *
     * @return list<string>
     */
    private static function resolveExportedAliases(
        string $targetKind,
        string $targetRaw,
        ?string $methodName,
        string $namespace,
        array $classImports,
        array $functionImports,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): array {
        return self::inspectExportedAliases(
            $targetKind,
            $targetRaw,
            $methodName,
            $namespace,
            $classImports,
            $functionImports,
            $currentSource,
            $currentFilePath,
            $projectRoot,
            $openBuffers,
        )['aliases'];
    }

    /**
     * @param array<string, string> $openBuffers
     *
     * @return array{found: bool, aliases: list<string>}
     */
    private static function inspectFunctionExportedAliases(
        string $fqcn,
        string $currentSource,
        ?string $projectRoot,
        array $openBuffers,
    ): array {
        $sameFile = self::extractFunctionExportedAliasesWithStatus($currentSource, $fqcn);
        if ($sameFile['found']) {
            return $sameFile;
        }

        foreach ($openBuffers as $bufSource) {
            $found = self::extractFunctionExportedAliasesWithStatus($bufSource, $fqcn);
            if ($found['found']) {
                return $found;
            }
        }

        if (\function_exists($fqcn)) {
            $rf = new ReflectionFunction($fqcn);
            if (! $rf->isInternal()) {
                $fnFile = $rf->getFileName();
                if (\is_string($fnFile) && $fnFile !== '' && is_file($fnFile)) {
                    $raw = @file_get_contents($fnFile);
                    if ($raw !== false) {
                        $found = self::extractFunctionExportedAliasesWithStatus($raw, $fqcn);
                        if ($found['found']) {
                            return $found;
                        }
                    }
                }
            }
        }

        if ($projectRoot !== null) {
            foreach (self::readProjectFiles($projectRoot) as $projFile) {
                $raw = @file_get_contents($projFile);
                if ($raw === false) {
                    continue;
                }
                $found = self::extractFunctionExportedAliasesWithStatus($raw, $fqcn);
                if ($found['found']) {
                    return $found;
                }
            }
        }

        return ['found' => false, 'aliases' => []];
    }

    /**
     * @param array<string, string> $openBuffers
     */
    private static function loadSourceForClass(
        string $fqcn,
        string $currentSource,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): ?string {
        $clean = ltrim($fqcn, '\\');
        if (self::sourceDeclaresClass($currentSource, $clean)) {
            return $currentSource;
        }

        foreach ($openBuffers as $bufSource) {
            if (self::sourceDeclaresClass($bufSource, $clean)) {
                return $bufSource;
            }
        }

        $candidateFile = self::locateClassFile($clean, $projectRoot);
        if ($candidateFile !== null) {
            $norm = UriMapper::normalizePath($candidateFile);
            if ($norm === UriMapper::normalizePath($currentFilePath)) {
                return $currentSource;
            }
            if (isset($openBuffers[$norm])) {
                return $openBuffers[$norm];
            }
            $raw = @file_get_contents($norm);
            if ($raw !== false) {
                return $raw;
            }
        }

        if (class_exists($clean, false) || interface_exists($clean, false) || trait_exists($clean, false)) {
            /** @var class-string $clean */
            $ref = new ReflectionClass($clean);
            if (! $ref->isInternal()) {
                $refFile = $ref->getFileName();
                if (\is_string($refFile) && $refFile !== '' && is_file($refFile)) {
                    $raw = @file_get_contents($refFile);
                    if ($raw !== false) {
                        return $raw;
                    }
                }
            }
        }

        return null;
    }

    private static function sourceDeclaresClass(string $source, string $fqcn): bool
    {
        $lower = strtolower($fqcn);
        foreach (ClassMapScanner::extractDeclaredSymbols($source) as $declared) {
            if (strtolower($declared) === $lower) {
                return true;
            }
        }

        return false;
    }

    /**
     * Suggests exported type aliases inside `import type { |` or `import type |` even before
     * `from Source;` has been typed, inserting or appending the matching `from Source;` clause.
     *
     * @param array<string, true> $alreadyImported
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     * @param array<string, string> $openBuffers
     *
     * @return list<array<string, mixed>>
     */
    private static function importTypeWithoutFromCompletions(
        string $source,
        int $cursorOffset,
        string $prefix,
        bool $inBraces,
        array $alreadyImported,
        string $namespace,
        array $classImports,
        array $functionImports,
        string $filePath,
        ?string $projectRoot,
        array $openBuffers,
    ): array {
        $candidates = self::collectCandidateExportedAliases(
            $source,
            $namespace,
            $classImports,
            $functionImports,
            $filePath,
            $projectRoot,
            $openBuffers,
        );

        $lowerPrefix = strtolower($prefix);
        $after = substr($source, $cursorOffset);
        $lineEndRel = strpos($after, "\n");
        $afterOnLine = $lineEndRel !== false ? substr($after, 0, $lineEndRel) : $after;
        $closeBraceRel = $inBraces ? strpos($afterOnLine, '}') : false;
        $hasSemiAfter = str_contains($afterOnLine, ';');

        /** @var list<array<string, mixed>> $items */
        $items = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($candidates as $entry) {
            $alias = $entry['alias'];
            if (isset($alreadyImported[$alias])) {
                continue;
            }
            if ($lowerPrefix !== '' && ! str_starts_with(strtolower($alias), $lowerPrefix)) {
                continue;
            }

            $dedupeKey = $alias . '|' . $entry['importSource'];
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $suffix = $hasSemiAfter ? '' : ';';
            /** @var array<string, mixed> $item */
            $item = [
                'label' => $alias,
                'kind' => 25,
                'detail' => "TypePHP alias from {$entry['importSource']}",
            ];

            if ($inBraces && $closeBraceRel !== false) {
                $afterBraceOffset = $cursorOffset + $closeBraceRel + 1;
                $afterBracePos = Utf16::offsetToPosition($source, $afterBraceOffset);
                $item['insertText'] = $alias;
                $item['additionalTextEdits'] = [[
                    'range' => [
                        'start' => ['line' => $afterBracePos['line'], 'character' => $afterBracePos['column']],
                        'end' => ['line' => $afterBracePos['line'], 'character' => $afterBracePos['column']],
                    ],
                    'newText' => " from {$entry['importSource']}{$suffix}",
                ]];
            } elseif ($inBraces) {
                $item['insertText'] = "{$alias} } from {$entry['importSource']}{$suffix}";
            } else {
                $item['insertText'] = "{$alias} from {$entry['importSource']}{$suffix}";
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Suggests unimported cross-file type aliases at usage sites (parameters, returns, properties,
     * unions, shapes, generics, typed locals) with an `additionalTextEdits` patch inserting
     * `import type Alias from Source;` into the enclosing class, standalone callable, or file header.
     *
     * @param array<string, string> $openBuffers Normalized path => unsaved source text
     * @param array<string, true> $alreadyInScope Lowercased or exact labels already in scope
     *
     * @return list<array<string, mixed>>
     */
    public static function unimportedAliasCompletions(
        string $source,
        int $cursorOffset,
        string $prefix,
        array $alreadyInScope = [],
        string $filePath = '',
        ?string $projectRoot = null,
        array $openBuffers = [],
    ): array {
        $clamped = max(0, min($cursorOffset, \strlen($source)));
        $insertion = self::findImportTypeInsertionPoint($source, $clamped);
        if ($insertion === null) {
            return [];
        }

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        $count = \count($tokens);
        $namespace = '';
        /** @var array<string, string> $classImports */
        $classImports = [];
        /** @var array<string, string> $functionImports */
        $functionImports = [];

        self::extractNamespaceAndUsesBefore($tokens, $count, $clamped, $namespace, $classImports, $functionImports);

        $candidates = self::collectCandidateExportedAliases(
            $source,
            $namespace,
            $classImports,
            $functionImports,
            $filePath,
            $projectRoot,
            $openBuffers,
        );

        $lowerPrefix = strtolower($prefix);
        $trailing = $insertion['addBlankLineAfter'] ? "\n\n" : "\n";

        /** @var list<array<string, mixed>> $items */
        $items = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($candidates as $entry) {
            $alias = $entry['alias'];
            if (isset($alreadyInScope[$alias])) {
                continue;
            }
            if ($lowerPrefix !== '' && ! str_starts_with(strtolower($alias), $lowerPrefix)) {
                continue;
            }

            $dedupeKey = $alias . '|' . $entry['importSource'];
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $items[] = [
                'label' => $alias,
                'kind' => 25,
                'detail' => "Auto-import from {$entry['importSource']}",
                'insertText' => $alias,
                'additionalTextEdits' => [[
                    'range' => [
                        'start' => ['line' => $insertion['line'], 'character' => 0],
                        'end' => ['line' => $insertion['line'], 'character' => 0],
                    ],
                    'newText' => $insertion['indent'] . "import type {$alias} from {$entry['importSource']};{$trailing}",
                ]],
            ];
        }

        return $items;
    }

    /**
     * Collects exported aliases from the current file, open buffers, `use`-imported symbols
     * (including `vendor/` via `ComposerProjectIndex`), and project-owned autoload files.
     *
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     * @param array<string, string> $openBuffers
     *
     * @return list<array{alias: string, importSource: string}>
     */
    private static function collectCandidateExportedAliases(
        string $currentSource,
        string $namespace,
        array $classImports,
        array $functionImports,
        string $currentFilePath,
        ?string $projectRoot,
        array $openBuffers,
    ): array {
        /** @var list<array{alias: string, sourceKind: 'class'|'method'|'function', sourceFqcn: string, memberName: ?string}> $raw */
        $raw = [];
        /** @var array<string, true> $scannedPaths */
        $scannedPaths = [];

        $normCurrent = $currentFilePath !== '' ? UriMapper::normalizePath($currentFilePath) : '';
        if ($normCurrent !== '') {
            $scannedPaths[$normCurrent] = true;
        }
        foreach (self::extractAllExportedAliasesFromSource($currentSource) as $a) {
            $raw[] = $a;
        }

        foreach ($openBuffers as $bufPath => $bufSource) {
            $normBuf = UriMapper::normalizePath($bufPath);
            if (isset($scannedPaths[$normBuf])) {
                continue;
            }
            $scannedPaths[$normBuf] = true;
            foreach (self::extractAllExportedAliasesFromSource($bufSource) as $a) {
                $raw[] = $a;
            }
        }

        foreach ($classImports as $fqcn) {
            $file = ComposerProjectIndex::locateClassFile($fqcn, $projectRoot);
            if ($file === null) {
                continue;
            }
            $norm = UriMapper::normalizePath($file);
            if (isset($scannedPaths[$norm])) {
                continue;
            }
            $scannedPaths[$norm] = true;
            foreach (self::extractAllExportedAliasesFromFile($norm) as $a) {
                $raw[] = $a;
            }
        }

        if ($projectRoot !== null && $projectRoot !== '') {
            foreach (ComposerProjectIndex::listProjectSourceFiles($projectRoot) as $projFile) {
                $norm = UriMapper::normalizePath($projFile);
                if (isset($scannedPaths[$norm])) {
                    continue;
                }
                $scannedPaths[$norm] = true;
                foreach (self::extractAllExportedAliasesFromFile($norm) as $a) {
                    $raw[] = $a;
                }
            }
        }

        /** @var list<array{alias: string, importSource: string}> $formatted */
        $formatted = [];
        foreach ($raw as $entry) {
            $importSource = self::formatImportSourceExpr(
                $entry['sourceKind'],
                $entry['sourceFqcn'],
                $entry['memberName'],
                $namespace,
                $classImports,
                $functionImports,
            );
            $formatted[] = [
                'alias' => $entry['alias'],
                'importSource' => $importSource,
            ];
        }

        return $formatted;
    }

    /**
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     */
    private static function formatImportSourceExpr(
        string $sourceKind,
        string $sourceFqcn,
        ?string $memberName,
        string $currentNamespace,
        array $classImports,
        array $functionImports,
    ): string {
        $clean = ltrim($sourceFqcn, '\\');
        $lowerClean = strtolower($clean);

        if ($sourceKind === 'function') {
            foreach ($functionImports as $alias => $importedFqcn) {
                if (strtolower(ltrim($importedFqcn, '\\')) === $lowerClean) {
                    return 'function ' . $alias;
                }
            }
            if ($currentNamespace !== '' && str_starts_with($lowerClean, strtolower($currentNamespace) . '\\')) {
                $short = substr($clean, \strlen($currentNamespace) + 1);
                if (! str_contains($short, '\\')) {
                    return 'function ' . $short;
                }
            }
            if ($currentNamespace === '' && ! str_contains($clean, '\\')) {
                return 'function ' . $clean;
            }

            return 'function \\' . $clean;
        }

        $classExpr = null;
        foreach ($classImports as $alias => $importedFqcn) {
            if (strtolower(ltrim($importedFqcn, '\\')) === $lowerClean) {
                $classExpr = $alias;

                break;
            }
        }

        if ($classExpr === null) {
            if ($currentNamespace !== '' && str_starts_with($lowerClean, strtolower($currentNamespace) . '\\')) {
                $short = substr($clean, \strlen($currentNamespace) + 1);
                if (! str_contains($short, '\\')) {
                    $classExpr = $short;
                }
            } elseif ($currentNamespace === '' && ! str_contains($clean, '\\')) {
                $classExpr = $clean;
            }
        }

        $classExpr ??= '\\' . $clean;

        return ($sourceKind === 'method' && $memberName !== null)
            ? ($classExpr . '::' . $memberName)
            : $classExpr;
    }

    /**
     * @return list<array{alias: string, sourceKind: 'class'|'method'|'function', sourceFqcn: string, memberName: ?string}>
     */
    private static function extractAllExportedAliasesFromFile(string $normFile): array
    {
        clearstatcache(true, $normFile);
        $mtime = @filemtime($normFile);
        $mtimeInt = $mtime !== false ? $mtime : 0;

        if (isset(self::$exportedAliasesCache[$normFile]) && self::$exportedAliasesCache[$normFile]['mtime'] === $mtimeInt) {
            return self::$exportedAliasesCache[$normFile]['aliases'];
        }

        $raw = @file_get_contents($normFile);
        $aliases = (\is_string($raw) && $raw !== '')
            ? self::extractAllExportedAliasesFromSource($raw)
            : [];

        self::$exportedAliasesCache[$normFile] = [
            'mtime' => $mtimeInt,
            'aliases' => $aliases,
        ];

        return $aliases;
    }

    /**
     * Extracts all class-, method-, and function-exported `.tphp` `type` and PHPDoc `@type`
     * aliases from `$source` in a single pass.
     *
     * @return list<array{alias: string, sourceKind: 'class'|'method'|'function', sourceFqcn: string, memberName: ?string}>
     */
    private static function extractAllExportedAliasesFromSource(string $source): array
    {
        if (stripos($source, 'type') === false) {
            return [];
        }

        $stream = TokenStream::fromSource($source);
        $namespace = '';
        /** @var list<array{alias: string, sourceKind: 'class'|'method'|'function', sourceFqcn: string, memberName: ?string}> $out */
        $out = [];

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
                $doc = TphpSyntax::findDeclarationDocblock($stream, $stream->index());
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    continue;
                }
                $classFqcn = $namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text;
                $stream->advance();

                if ($doc !== null) {
                    foreach (self::extractDocblockTypeAliasNames($doc->text) as $alias) {
                        $out[] = ['alias' => $alias, 'sourceKind' => 'class', 'sourceFqcn' => $classFqcn, 'memberName' => null];
                    }
                }

                if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                    $stream->advance();
                    $depth = 1;
                    $atStmtStart = true;

                    while (! $stream->eof() && $depth > 0) {
                        $stream->skipTrivia();
                        $mt = $stream->current();
                        if ($mt === null) {
                            break;
                        }
                        if (TokenStream::isOpenBrace($mt)) {
                            $depth++;
                            $stream->advance();
                            $atStmtStart = true;

                            continue;
                        }
                        if (TokenStream::isCloseBrace($mt)) {
                            $depth--;
                            $stream->advance();
                            $atStmtStart = true;

                            continue;
                        }
                        if ($mt->text === ';') {
                            $stream->advance();
                            $atStmtStart = true;

                            continue;
                        }
                        if ($depth === 1 && $atStmtStart && $mt->id === \T_STRING && strtolower($mt->text) === 'type') {
                            $aTok = $stream->peekSignificant(1);
                            $afterTok = $stream->peekSignificant(2);
                            if ($aTok !== null && TokenStream::isIdentifierLike($aTok) && $afterTok !== null && ($afterTok->text === '=' || $afterTok->text === '<')) {
                                $out[] = ['alias' => $aTok->text, 'sourceKind' => 'class', 'sourceFqcn' => $classFqcn, 'memberName' => null];
                            }
                        } elseif ($depth === 1 && $mt->id === \T_FUNCTION) {
                            $mDoc = TphpSyntax::findDeclarationDocblock($stream, $stream->index());
                            $stream->advance();
                            $stream->skipTrivia();
                            if ($stream->currentText() === '&') {
                                $stream->advance();
                                $stream->skipTrivia();
                            }
                            $mNameTok = $stream->current();
                            if ($mNameTok !== null && TokenStream::isIdentifierLike($mNameTok)) {
                                $methodName = $mNameTok->text;
                                if ($mDoc !== null) {
                                    foreach (self::extractDocblockTypeAliasNames($mDoc->text) as $alias) {
                                        $out[] = ['alias' => $alias, 'sourceKind' => 'method', 'sourceFqcn' => $classFqcn, 'memberName' => $methodName];
                                    }
                                }
                                while (! $stream->eof()) {
                                    $cur = $stream->current();
                                    if ($cur === null || $cur->text === ';' || TokenStream::isOpenBrace($cur)) {
                                        break;
                                    }
                                    $stream->advance();
                                }
                                if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                                    /** @var array<string, true> $mAliases */
                                    $mAliases = [];
                                    self::collectDirectBodyTypeAliases($stream, $mAliases);
                                    foreach (array_keys($mAliases) as $alias) {
                                        $out[] = ['alias' => $alias, 'sourceKind' => 'method', 'sourceFqcn' => $classFqcn, 'memberName' => $methodName];
                                    }
                                }
                                $atStmtStart = true;

                                continue;
                            }
                        }

                        $stream->advance();
                        $atStmtStart = false;
                    }
                }

                continue;
            }

            if ($tok->id === \T_FUNCTION) {
                $doc = $stream->findPrecedingDocblock($stream->index());
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                $fnTok = $stream->current();
                if ($fnTok !== null && TokenStream::isIdentifierLike($fnTok)) {
                    $fnFqcn = $namespace !== '' ? ($namespace . '\\' . $fnTok->text) : $fnTok->text;
                    $stream->advance();
                    if ($doc !== null) {
                        foreach (self::extractDocblockTypeAliasNames($doc->text) as $alias) {
                            $out[] = ['alias' => $alias, 'sourceKind' => 'function', 'sourceFqcn' => $fnFqcn, 'memberName' => null];
                        }
                    }
                    while (! $stream->eof()) {
                        $cur = $stream->current();
                        if ($cur === null || $cur->text === ';' || TokenStream::isOpenBrace($cur)) {
                            break;
                        }
                        $stream->advance();
                    }
                    if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                        /** @var array<string, true> $fnAliases */
                        $fnAliases = [];
                        self::collectDirectBodyTypeAliases($stream, $fnAliases);
                        foreach (array_keys($fnAliases) as $alias) {
                            $out[] = ['alias' => $alias, 'sourceKind' => 'function', 'sourceFqcn' => $fnFqcn, 'memberName' => null];
                        }
                    }

                    continue;
                }
            }

            $stream->advance();
        }

        return $out;
    }

    /**
     * Computes the target line, indentation, and blank-line spacing for auto-inserting
     * `import type Alias from Source;` inside the enclosing class, standalone callable, or file header.
     *
     * @return array{line: int, indent: string, addBlankLineAfter: bool}|null
     */
    private static function findImportTypeInsertionPoint(string $source, int $cursorOffset): ?array
    {
        $lines = explode("\n", $source);
        $cursorLine = substr_count(substr($source, 0, $cursorOffset), "\n");

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        $count = \count($tokens);

        /**
         * @var list<array{
         *     kind: 'file'|'namespace'|'classlike'|'callable'|'hook'|'block'|'shape'|'import',
         *     openLine: int,
         *     lastImportLine: ?int
         * }> $stack
         */
        $stack = [[
            'kind' => 'file',
            'openLine' => 0,
            'lastImportLine' => null,
        ]];

        $fileOpenLine = 0;

        $pendingClassLike = false;
        $pendingCallable = false;
        $pendingNamespace = false;
        $pendingImport = false;
        $atStmtStart = true;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if ($tok->pos >= $cursorOffset) {
                break;
            }
            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            $line0 = max(0, $tok->line - 1);

            if ($tok->id === \T_OPEN_TAG) {
                $fileOpenLine = $line0;
                $atStmtStart = true;

                continue;
            }

            if ($tok->id === \T_NAMESPACE && \count($stack) === 1) {
                $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($next !== null && ($tokens[$next]->text === '{' || $tokens[$next]->id === \T_STRING || $tokens[$next]->id === \T_NAME_QUALIFIED)) {
                    $after = $tokens[$next]->text === '{' ? $next : self::nextSignificantIndex($tokens, $next + 1, $count);
                    if ($after !== null && $tokens[$after]->text === '{') {
                        $pendingNamespace = true;
                    } elseif ($after !== null && $tokens[$after]->text === ';') {
                        $fileOpenLine = max(0, $tokens[$after]->line - 1);
                    }
                }
                $atStmtStart = false;

                continue;
            }

            if ($tok->id === \T_USE && \count($stack) === 1) {
                $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($next !== null && $tokens[$next]->text !== '(') {
                    $j = $i;
                    while ($j < $count && $tokens[$j]->text !== ';') {
                        $j++;
                    }
                    if ($j < $count) {
                        $fileOpenLine = max($fileOpenLine, $tokens[$j]->line - 1);
                    }
                }
            }

            if (TokenStream::isOpenBrace($tok)) {
                $kind = 'block';
                if ($pendingImport) {
                    $kind = 'import';
                } elseif ($pendingClassLike) {
                    $kind = 'classlike';
                } elseif ($pendingCallable) {
                    $kind = 'callable';
                } elseif ($pendingNamespace) {
                    $kind = 'namespace';
                }

                $stack[] = [
                    'kind' => $kind,
                    'openLine' => $line0,
                    'lastImportLine' => null,
                ];

                $pendingClassLike = false;
                $pendingCallable = false;
                $pendingNamespace = false;
                $pendingImport = false;
                $atStmtStart = true;

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                if (\count($stack) > 1) {
                    array_pop($stack);
                }
                $pendingImport = false;
                $atStmtStart = true;

                continue;
            }

            if ($tok->text === ';') {
                $atStmtStart = true;
                $pendingClassLike = false;
                $pendingCallable = false;
                $pendingImport = false;

                continue;
            }

            if (isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id]) && ! self::isPrecededByDoubleColon($tokens, $i)) {
                $pendingClassLike = true;
                $pendingCallable = false;
                $atStmtStart = false;

                continue;
            }

            if ($tok->id === \T_FUNCTION) {
                $pendingCallable = true;
                $pendingClassLike = false;
                $atStmtStart = false;

                continue;
            }

            if ($atStmtStart && $tok->id === \T_STRING && strtolower($tok->text) === 'import') {
                $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($next !== null && strtolower($tokens[$next]->text) === 'type') {
                    $pendingImport = true;
                    $j = $i;
                    while ($j < $count && $tokens[$j]->pos < $cursorOffset && $tokens[$j]->text !== ';') {
                        $j++;
                    }
                    $topIdx = \count($stack) - 1;
                    if ($j < $count && $tokens[$j]->text === ';' && $tokens[$j]->pos < $cursorOffset) {
                        $topIdx = \count($stack) - 1;
                        $topFrame = $stack[$topIdx];
                        $topFrame['lastImportLine'] = max(0, $tokens[$j]->line - 1);
                        $stack[$topIdx] = $topFrame;
                        $pendingImport = false;
                    }
                }
            }

            $atStmtStart = false;
        }

        $targetFrame = null;
        for ($s = \count($stack) - 1; $s >= 0; $s--) {
            if ($stack[$s]['kind'] === 'classlike') {
                $targetFrame = $stack[$s];

                break;
            }
        }
        if ($targetFrame === null) {
            for ($s = \count($stack) - 1; $s >= 0; $s--) {
                $k = $stack[$s]['kind'];
                if ($k === 'callable' || $k === 'namespace' || $k === 'file') {
                    $targetFrame = $stack[$s];

                    break;
                }
            }
        }

        if ($targetFrame === null) {
            return null;
        }

        $targetOpenLine = $targetFrame['kind'] === 'file' ? $fileOpenLine : $targetFrame['openLine'];
        if ($targetOpenLine === $cursorLine && $targetFrame['kind'] !== 'file') {
            return null;
        }

        $insertLine = ($targetFrame['lastImportLine'] ?? $targetOpenLine) + 1;
        if ($insertLine > $cursorLine || $insertLine >= \count($lines)) {
            return null;
        }

        $indent = ($targetFrame['kind'] === 'file' || $targetFrame['kind'] === 'namespace') ? '' : '    ';
        if ($targetFrame['lastImportLine'] !== null && isset($lines[$targetFrame['lastImportLine']])) {
            $prevLine = $lines[$targetFrame['lastImportLine']];
            $indent = substr($prevLine, 0, \strlen($prevLine) - \strlen(ltrim($prevLine, " \t")));
        } elseif (isset($lines[$insertLine]) && trim($lines[$insertLine]) !== '') {
            $curLine = $lines[$insertLine];
            $indent = substr($curLine, 0, \strlen($curLine) - \strlen(ltrim($curLine, " \t")));
        }

        $nextLineTrimmed = isset($lines[$insertLine]) ? trim(rtrim($lines[$insertLine], "\r")) : '';
        $addBlankLineAfter = $targetFrame['lastImportLine'] === null && $nextLineTrimmed !== '' && ! str_starts_with($nextLineTrimmed, 'import type');

        return [
            'line' => $insertLine,
            'indent' => $indent,
            'addBlankLineAfter' => $addBlankLineAfter,
        ];
    }

    /**
     * Suggests auto-capturable outer variables when typing `$...` inside a multi-line
     * `fn (...) { ... }` closure body (before `ClosureCaptureScanner` has seen the completed
     * variable name and emitted `use (...)` in the shadow PHP file).
     *
     * @return list<array<string, mixed>>
     */
    public static function shortClosureOuterVariableCompletions(
        string $source,
        int $cursorOffset,
        int $realLine,
        int $realCursorCol,
    ): array {
        $clamped = max(0, min($cursorOffset, \strlen($source)));
        $varPrefix = self::extractVariablePrefix($source, $clamped);
        if ($varPrefix === '') {
            return [];
        }

        $prefixStart = $clamped - \strlen($varPrefix);
        $before = substr($source, 0, $clamped);
        /** @var list<PhpToken> $beforeTokens */
        $beforeTokens = PhpToken::tokenize($before);
        if (self::isCursorInsideCommentOrString($beforeTokens, $clamped)) {
            return [];
        }

        $stream = TokenStream::fromSource($source);
        $count = $stream->count();

        /**
         * @var list<array{
         *     kind: 'file'|'classlike'|'init'|'callable'|'short_fn'|'short_arrow'|'block',
         *     startIdx: int,
         *     fnIdx: int,
         *     params: array<string, true>,
         *     pDepth: int,
         *     bDepth: int,
         *     cDepth: int,
         *     tDepth: int
         * }> $stack
         */
        $stack = [[
            'kind' => 'file',
            'startIdx' => 0,
            'fnIdx' => 0,
            'params' => [],
            'pDepth' => 0,
            'bDepth' => 0,
            'cDepth' => 0,
            'tDepth' => 0,
        ]];

        $pendingClassLike = false;
        /** @var array<string, true> $pendingClassPrimaryParams */
        $pendingClassPrimaryParams = [];
        $pendingInitBlock = false;
        $pendingCallable = false;
        $pendingShortFn = false;
        $pendingShortFnIdx = 0;
        $pendingCallableStartIdx = 0;
        /** @var array<string, true> $pendingShortFnParams */
        $pendingShortFnParams = [];

        for ($i = 0; $i < $count; $i++) {
            $tok = $stream->tokenAt($i);
            if ($tok === null || $tok->pos >= $prefixStart) {
                break;
            }
            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $attrDepth = 1;
                $i++;
                while ($i < $count && $attrDepth > 0) {
                    $at = $stream->tokenAt($i);
                    if ($at !== null) {
                        if ($at->text === '[' || $at->id === \T_ATTRIBUTE) {
                            $attrDepth++;
                        } elseif ($at->text === ']') {
                            $attrDepth--;
                        }
                    }
                    $i++;
                }
                $i--;

                continue;
            }

            while ($stack !== []) {
                $topArrow = $stack[\count($stack) - 1];
                if ($topArrow['kind'] !== 'short_arrow') {
                    break;
                }
                if (
                    $topArrow['pDepth'] === 0
                    && $topArrow['bDepth'] === 0
                    && $topArrow['cDepth'] === 0
                    && (
                        $tok->text === ';'
                        || $tok->text === ','
                        || $tok->text === ')'
                        || $tok->text === ']'
                        || TokenStream::isCloseBrace($tok)
                        || ($tok->text === ':' && $topArrow['tDepth'] === 0)
                    )
                ) {
                    array_pop($stack);

                    continue;
                }

                break;
            }

            if (TokenStream::isOpenBrace($tok)) {
                if ($pendingShortFn) {
                    $stack[] = [
                        'kind' => 'short_fn',
                        'startIdx' => $i + 1,
                        'fnIdx' => $pendingShortFnIdx,
                        'params' => $pendingShortFnParams,
                        'pDepth' => 0,
                        'bDepth' => 0,
                        'cDepth' => 0,
                        'tDepth' => 0,
                    ];
                } elseif ($pendingInitBlock) {
                    $stack[] = [
                        'kind' => 'init',
                        'startIdx' => $i + 1,
                        'fnIdx' => $i,
                        'params' => ($stack !== [] && $stack[\count($stack) - 1]['kind'] === 'classlike') ? $stack[\count($stack) - 1]['params'] : [],
                        'pDepth' => 0,
                        'bDepth' => 0,
                        'cDepth' => 0,
                        'tDepth' => 0,
                    ];
                } elseif ($pendingClassLike) {
                    $stack[] = [
                        'kind' => 'classlike',
                        'startIdx' => $i + 1,
                        'fnIdx' => $i,
                        'params' => $pendingClassPrimaryParams,
                        'pDepth' => 0,
                        'bDepth' => 0,
                        'cDepth' => 0,
                        'tDepth' => 0,
                    ];
                } elseif ($pendingCallable) {
                    $stack[] = [
                        'kind' => 'callable',
                        'startIdx' => $pendingCallableStartIdx,
                        'fnIdx' => $i,
                        'params' => [],
                        'pDepth' => 0,
                        'bDepth' => 0,
                        'cDepth' => 0,
                        'tDepth' => 0,
                    ];
                } else {
                    $stack[] = [
                        'kind' => 'block',
                        'startIdx' => $i + 1,
                        'fnIdx' => $i,
                        'params' => [],
                        'pDepth' => 0,
                        'bDepth' => 0,
                        'cDepth' => 0,
                        'tDepth' => 0,
                    ];
                }

                $pendingClassLike = false;
                $pendingClassPrimaryParams = [];
                $pendingInitBlock = false;
                $pendingCallable = false;
                $pendingShortFn = false;
                $pendingShortFnParams = [];

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                if (\count($stack) > 1) {
                    array_pop($stack);
                }
                $pendingClassLike = false;
                $pendingClassPrimaryParams = [];
                $pendingInitBlock = false;
                $pendingCallable = false;
                $pendingShortFn = false;
                $pendingShortFnParams = [];

                continue;
            }

            if ($tok->text === ';') {
                $pendingClassLike = false;
                $pendingClassPrimaryParams = [];
                $pendingInitBlock = false;
                $pendingCallable = false;
                $pendingShortFn = false;
                $pendingShortFnParams = [];

                continue;
            }

            if ($pendingShortFn && $tok->id === \T_DOUBLE_ARROW) {
                $stack[] = [
                    'kind' => 'short_arrow',
                    'startIdx' => $i + 1,
                    'fnIdx' => $pendingShortFnIdx,
                    'params' => $pendingShortFnParams,
                    'pDepth' => 0,
                    'bDepth' => 0,
                    'cDepth' => 0,
                    'tDepth' => 0,
                ];
                $pendingShortFn = false;
                $pendingShortFnParams = [];

                continue;
            }

            if (isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id])) {
                $prev = TphpSyntax::previousSignificantToken($stream, $i);
                if ($prev?->id !== \T_DOUBLE_COLON) {
                    $pendingClassLike = true;
                    $pendingClassPrimaryParams = [];
                    $pendingCallable = false;
                    $pendingShortFn = false;

                    if ($tok->id === \T_CLASS && $prev?->id !== \T_NEW) {
                        $j = $i + 1;
                        while ($j < $count) {
                            $wt = $stream->tokenAt($j);
                            if ($wt === null || ! TokenStream::isTrivia($wt)) {
                                break;
                            }
                            $j++;
                        }
                        $nameTok = $stream->tokenAt($j);
                        if ($nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
                            $j++;
                            while ($j < $count) {
                                $nt = $stream->tokenAt($j);
                                if ($nt === null || TokenStream::isTrivia($nt)) {
                                    $j++;

                                    continue;
                                }
                                if ($nt->text === '<') {
                                    $aDepth = 1;
                                    $j++;
                                    while ($j < $count && $aDepth > 0) {
                                        $at = $stream->tokenAt($j);
                                        if ($at !== null) {
                                            if ($at->text === '<') {
                                                $aDepth++;
                                            } elseif ($at->id === \T_SR) {
                                                $aDepth -= 2;
                                            } elseif ($at->text === '>') {
                                                $aDepth--;
                                            }
                                        }
                                        $j++;
                                    }

                                    continue;
                                }
                                if ($nt->text === '(') {
                                    $pDepth = 1;
                                    $inDefault = false;
                                    $j++;
                                    while ($j < $count && $pDepth > 0) {
                                        $pt = $stream->tokenAt($j);
                                        if ($pt === null) {
                                            break;
                                        }
                                        if ($pt->text === '(') {
                                            $pDepth++;
                                        } elseif ($pt->text === ')') {
                                            $pDepth--;
                                        } elseif ($pDepth === 1 && $pt->text === ',') {
                                            $inDefault = false;
                                        } elseif ($pDepth === 1 && $pt->text === '=') {
                                            $inDefault = true;
                                        } elseif ($pDepth === 1 && ! $inDefault && $pt->id === \T_VARIABLE) {
                                            $pendingClassPrimaryParams[$pt->text] = true;
                                        }
                                        $j++;
                                    }
                                }

                                break;
                            }
                        }
                    }
                }

                continue;
            }

            if ($stack !== []) {
                $topScopeKind = $stack[\count($stack) - 1]['kind'];
                $lowerTok = strtolower($tok->text);
                $matchedInit = false;
                foreach (FeatureRegistry::completionHandlers() as $completionHandler) {
                    if ($completionHandler->classifyBlockStart($topScopeKind, $tok, $lowerTok) === 'init') {
                        $matchedInit = true;

                        break;
                    }
                }
                if ($matchedInit) {
                    $prevTok = TphpSyntax::previousSignificantToken($stream, $i);
                    if (
                        $prevTok === null
                        || $prevTok->text === '{'
                        || $prevTok->text === '}'
                        || $prevTok->text === ';'
                        || $prevTok->text === ']'
                    ) {
                        $pendingInitBlock = true;

                        continue;
                    }
                }
            }

            if ($tok->id === \T_FUNCTION) {
                $pendingCallable = true;
                $pendingClassLike = false;
                $pendingShortFn = false;
                $pendingCallableStartIdx = $i + 1;

                continue;
            }

            if ($tok->id === \T_FN) {
                $pendingShortFn = true;
                $pendingShortFnIdx = $i;
                $pendingShortFnParams = [];
                $pendingClassLike = false;
                $pendingCallable = false;

                $j = $i + 1;
                while ($j < $count) {
                    $nt = $stream->tokenAt($j);
                    if ($nt === null || TokenStream::isTrivia($nt) || $nt->text === '&') {
                        $j++;

                        continue;
                    }
                    if ($nt->text === '<') {
                        $aDepth = 1;
                        $j++;
                        while ($j < $count && $aDepth > 0) {
                            $at = $stream->tokenAt($j);
                            if ($at !== null) {
                                if ($at->text === '<') {
                                    $aDepth++;
                                } elseif ($at->id === \T_SR) {
                                    $aDepth -= 2;
                                } elseif ($at->text === '>') {
                                    $aDepth--;
                                }
                            }
                            $j++;
                        }

                        continue;
                    }
                    if ($nt->text === '(') {
                        $pDepth = 1;
                        $inDefault = false;
                        $j++;
                        while ($j < $count && $pDepth > 0) {
                            $pt = $stream->tokenAt($j);
                            if ($pt === null) {
                                break;
                            }
                            if ($pt->text === '(') {
                                $pDepth++;
                            } elseif ($pt->text === ')') {
                                $pDepth--;
                            } elseif ($pDepth === 1 && $pt->text === ',') {
                                $inDefault = false;
                            } elseif ($pDepth === 1 && $pt->text === '=') {
                                $inDefault = true;
                            } elseif ($pDepth === 1 && ! $inDefault && $pt->id === \T_VARIABLE) {
                                $pendingShortFnParams[$pt->text] = true;
                            }
                            $j++;
                        }
                    }

                    break;
                }
            }

            if ($stack !== [] && $stack[\count($stack) - 1]['kind'] === 'short_arrow') {
                $topIdx = \count($stack) - 1;
                $arrowFrame = $stack[$topIdx];
                if ($tok->text === '(') {
                    $arrowFrame['pDepth']++;
                } elseif ($tok->text === ')' && $arrowFrame['pDepth'] > 0) {
                    $arrowFrame['pDepth']--;
                } elseif ($tok->text === '[') {
                    $arrowFrame['bDepth']++;
                } elseif ($tok->text === ']' && $arrowFrame['bDepth'] > 0) {
                    $arrowFrame['bDepth']--;
                } elseif ($arrowFrame['pDepth'] === 0 && $arrowFrame['bDepth'] === 0 && $tok->text === '?') {
                    $arrowFrame['tDepth']++;
                } elseif ($arrowFrame['pDepth'] === 0 && $arrowFrame['bDepth'] === 0 && $tok->text === ':' && $arrowFrame['tDepth'] > 0) {
                    $arrowFrame['tDepth']--;
                }
                $stack[$topIdx] = $arrowFrame;
            }
        }

        /** @var list<array{kind: 'file'|'classlike'|'init'|'callable'|'short_fn'|'short_arrow'|'block', startIdx: int, fnIdx: int, params: array<string, true>, pDepth: int, bDepth: int, cDepth: int, tDepth: int}> $shortFnChain */
        $shortFnChain = [];
        $anchorFrame = null;

        if ($stack === [] || $stack[\count($stack) - 1]['kind'] !== 'short_fn') {
            return [];
        }

        for ($s = \count($stack) - 1; $s >= 0; $s--) {
            $frame = $stack[$s];
            if ($frame['kind'] === 'block') {
                continue;
            }
            if ($frame['kind'] === 'short_fn' || $frame['kind'] === 'short_arrow') {
                $shortFnChain[] = $frame;

                continue;
            }
            $anchorFrame = $frame;

            break;
        }

        if ($shortFnChain === [] || $anchorFrame === null) {
            return [];
        }

        $shortFnChain = array_reverse($shortFnChain);
        $outermost = $shortFnChain[0];

        $outerScanEnd = ClosureCaptureScanner::resolveOuterScanEnd($stream, $outermost['fnIdx']);

        $anchorStart = $anchorFrame['startIdx'];
        if ($anchorFrame['kind'] === 'callable') {
            $j = $anchorStart;
            while ($j < $count) {
                $nt = $stream->tokenAt($j);
                if ($nt === null || TokenStream::isTrivia($nt) || $nt->text === '&') {
                    $j++;

                    continue;
                }
                if (TokenStream::isIdentifierLike($nt)) {
                    $j++;

                    continue;
                }
                $anchorStart = $j;

                break;
            }
        }

        $anchorInherited = $anchorFrame['kind'] === 'init' ? $anchorFrame['params'] : [];
        $availableVars = ClosureCaptureScanner::collectOuterVars($stream, $anchorStart, $outerScanEnd, $anchorInherited);
        $chainCount = \count($shortFnChain);

        for ($c = 0; $c < $chainCount - 1; $c++) {
            $cur = $shortFnChain[$c];
            $next = $shortFnChain[$c + 1];

            $nextScanEnd = ClosureCaptureScanner::resolveOuterScanEnd($stream, $next['fnIdx']);

            foreach ($cur['params'] as $pName => $_) {
                $availableVars[$pName] = true;
            }
            $availableVars = ClosureCaptureScanner::collectOuterVars($stream, $cur['startIdx'], $nextScanEnd, $availableVars);
        }

        $innermost = $shortFnChain[$chainCount - 1];
        $innermostParams = $innermost['params'];
        foreach ($innermostParams as $pName => $_) {
            unset($availableVars[$pName]);
        }

        if ($availableVars === []) {
            return [];
        }

        $prefixStartCol = Utf16::offsetToPosition($source, $prefixStart)['column'];
        /** @var list<array<string, mixed>> $items */
        $items = [];

        foreach (array_keys($availableVars) as $varName) {
            if (! str_starts_with($varName, $varPrefix)) {
                continue;
            }

            $items[] = [
                'label' => $varName,
                'kind' => 6,
                'detail' => 'Auto-captured variable (by value)',
                'sortText' => '0_' . ltrim($varName, '$'),
                'textEdit' => [
                    'range' => [
                        'start' => ['line' => $realLine, 'character' => $prefixStartCol],
                        'end' => ['line' => $realLine, 'character' => $realCursorCol],
                    ],
                    'newText' => $varName,
                ],
            ];
        }

        return $items;
    }

    /**
     * Extracts a partial PHP variable token (`$` or `$foo`) immediately before `$byteOffset`,
     * returning `''` for static property accesses (`Foo::$bar`).
     */
    private static function extractVariablePrefix(string $source, int $byteOffset): string
    {
        $start = $byteOffset;
        while ($start > 0) {
            $ch = $source[$start - 1];
            if (ctype_alnum($ch) || $ch === '_' || \ord($ch) >= 128) {
                $start--;
            } else {
                break;
            }
        }

        if ($start === 0 || $source[$start - 1] !== '$') {
            return '';
        }

        $dollarPos = $start - 1;
        if ($dollarPos >= 2 && substr($source, $dollarPos - 2, 2) === '::') {
            return '';
        }

        return substr($source, $dollarPos, $byteOffset - $dollarPos);
    }

    private static function locateClassFile(string $fqcn, ?string $projectRoot): ?string
    {
        return ComposerProjectIndex::locateClassFile($fqcn, $projectRoot);
    }

    /**
     * @return list<string>
     */
    private static function readProjectFiles(string $projectRoot): array
    {
        return ComposerProjectIndex::listAutoloadFiles($projectRoot);
    }

    /**
     * @return array{found: bool, aliases: list<string>, parents: list<string>}
     */
    private static function extractClassExportedAliasesWithStatus(string $source, string $targetFqcn): array
    {
        $stream = TokenStream::fromSource($source);
        $targetLower = strtolower(ltrim($targetFqcn, '\\'));
        $namespace = '';
        /** @var array<string, string> $classImports */
        $classImports = [];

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

                    continue;
                }
            }
            if ($tok->id === \T_USE) {
                TphpSyntax::consumeFileUseImports($stream, $classImports);

                continue;
            }
            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $doc = TphpSyntax::findDeclarationDocblock($stream, $stream->index());
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    continue;
                }
                $fqcn = strtolower($namespace !== '' ? $namespace . '\\' . $nameTok->text : $nameTok->text);
                $stream->advance();

                /** @var list<string> $parents */
                $parents = [];
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $c = $stream->current();
                    if ($c === null || TokenStream::isOpenBrace($c)) {
                        break;
                    }
                    if ($fqcn === $targetLower && ($c->id === \T_EXTENDS || $c->id === \T_IMPLEMENTS)) {
                        $stream->advance();
                        while (! $stream->eof()) {
                            $stream->skipTrivia();
                            $pTok = $stream->current();
                            if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                                break;
                            }
                            $parents[] = HierarchySymbolScanner::resolveName($pTok->text, $namespace, $classImports);
                            $stream->advance();
                            if ($stream->rawPeek()?->text === '<') {
                                TphpSyntax::skipAngles($stream);
                            }
                            $stream->skipTrivia();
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

                if ($fqcn === $targetLower) {
                    /** @var array<string, true> $aliases */
                    $aliases = [];
                    if ($doc !== null) {
                        foreach (self::extractDocblockTypeAliasNames($doc->text) as $name) {
                            $aliases[$name] = true;
                        }
                    }
                    if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                        self::collectDirectBodyTypeAliases($stream, $aliases, $namespace, $classImports, $parents);
                    }

                    return ['found' => true, 'aliases' => array_keys($aliases), 'parents' => $parents];
                }

                if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                    $stream->skipBalanced('{', '}');
                }

                continue;
            }
            $stream->advance();
        }

        return ['found' => false, 'aliases' => [], 'parents' => []];
    }

    /**
     * @return array{found: bool, aliases: list<string>}
     */
    private static function extractMethodExportedAliasesWithStatus(string $source, string $targetFqcn, string $methodName): array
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
                $fqcn = strtolower($namespace !== '' ? $namespace . '\\' . $nameTok->text : $nameTok->text);
                $stream->advance();

                $hasBody = TphpSyntax::advanceToClassBodyOpenBrace($stream);

                if ($fqcn !== $targetLower) {
                    if ($hasBody) {
                        $stream->skipBalanced('{', '}');
                    }

                    continue;
                }

                if ($hasBody) {
                    $stream->advance();
                    $depth = 1;
                    while (! $stream->eof() && $depth > 0) {
                        $stream->skipTrivia();
                        $mt = $stream->current();
                        if ($mt === null) {
                            break;
                        }
                        if (TokenStream::isOpenBrace($mt)) {
                            $depth++;
                            $stream->advance();

                            continue;
                        }
                        if (TokenStream::isCloseBrace($mt)) {
                            $depth--;
                            $stream->advance();

                            continue;
                        }
                        if ($depth === 1 && $mt->id === \T_FUNCTION) {
                            $doc = TphpSyntax::findDeclarationDocblock($stream, $stream->index());
                            $stream->advance();
                            $stream->skipTrivia();
                            if ($stream->currentText() === '&') {
                                $stream->advance();
                                $stream->skipTrivia();
                            }
                            $mNameTok = $stream->current();
                            if ($mNameTok !== null && TokenStream::isIdentifierLike($mNameTok) && strtolower($mNameTok->text) === $methodLower) {
                                while (! $stream->eof()) {
                                    $cur = $stream->current();
                                    if ($cur === null || $cur->text === ';' || TokenStream::isOpenBrace($cur)) {
                                        break;
                                    }
                                    $stream->advance();
                                }
                                /** @var array<string, true> $aliases */
                                $aliases = [];
                                if ($doc !== null) {
                                    foreach (self::extractDocblockTypeAliasNames($doc->text) as $name) {
                                        $aliases[$name] = true;
                                    }
                                }
                                if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                                    self::collectDirectBodyTypeAliases($stream, $aliases);
                                }

                                return ['found' => true, 'aliases' => array_keys($aliases)];
                            }
                        }
                        $stream->advance();
                    }
                }

                return ['found' => false, 'aliases' => []];
            }
            $stream->advance();
        }

        return ['found' => false, 'aliases' => []];
    }

    /**
     * @return array{found: bool, aliases: list<string>}
     */
    private static function extractFunctionExportedAliasesWithStatus(string $source, string $targetFqcn): array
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
                $doc = $stream->findPrecedingDocblock($stream->index());
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                $fnTok = $stream->current();
                if ($fnTok !== null && TokenStream::isIdentifierLike($fnTok)) {
                    $fqcn = strtolower($namespace !== '' ? $namespace . '\\' . $fnTok->text : $fnTok->text);
                    $stream->advance();

                    while (! $stream->eof()) {
                        $cur = $stream->current();
                        if ($cur === null || $cur->text === ';' || TokenStream::isOpenBrace($cur)) {
                            break;
                        }
                        $stream->advance();
                    }

                    if ($fqcn === $targetLower) {
                        /** @var array<string, true> $aliases */
                        $aliases = [];
                        if ($doc !== null) {
                            foreach (self::extractDocblockTypeAliasNames($doc->text) as $name) {
                                $aliases[$name] = true;
                            }
                        }
                        if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                            self::collectDirectBodyTypeAliases($stream, $aliases);
                        }

                        return ['found' => true, 'aliases' => array_keys($aliases)];
                    }

                    if ($stream->current() !== null && TokenStream::isOpenBrace($stream->current())) {
                        $stream->skipBalanced('{', '}');
                    }

                    continue;
                }
            }
            $stream->advance();
        }

        return ['found' => false, 'aliases' => []];
    }

    /**
     * @param array<string, true> $aliases
     * @param array<string, string> $classImports
     * @param list<string> $traitParents
     */
    private static function collectDirectBodyTypeAliases(
        TokenStream $stream,
        array &$aliases,
        string $namespace = '',
        array $classImports = [],
        array &$traitParents = [],
    ): void {
        $stream->advance();
        $depth = 1;
        $atStmtStart = true;

        while (! $stream->eof() && $depth > 0) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $depth++;
                $stream->advance();
                $atStmtStart = true;

                continue;
            }
            if (TokenStream::isCloseBrace($tok)) {
                $depth--;
                $stream->advance();
                $atStmtStart = true;

                continue;
            }
            if ($tok->text === ';') {
                $stream->advance();
                $atStmtStart = true;

                continue;
            }
            if ($depth === 1 && $atStmtStart && $tok->id === \T_USE) {
                $stream->advance();
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $tTok = $stream->current();
                    if ($tTok === null || ! TokenStream::isNameToken($tTok)) {
                        break;
                    }
                    $traitParents[] = HierarchySymbolScanner::resolveName($tTok->text, $namespace, $classImports);
                    $stream->advance();
                    if ($stream->rawPeek()?->text === '<') {
                        TphpSyntax::skipAngles($stream);
                    }
                    $stream->skipTrivia();
                    if ($stream->currentText() === ',') {
                        $stream->advance();

                        continue;
                    }

                    break;
                }
                $atStmtStart = false;

                continue;
            }
            if ($depth === 1 && $atStmtStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type') {
                    $nameTok = $stream->peekSignificant(1);
                    $afterTok = $stream->peekSignificant(2);
                    if ($nameTok !== null && TokenStream::isIdentifierLike($nameTok) && $afterTok !== null && ($afterTok->text === '=' || $afterTok->text === '<')) {
                        $aliases[$nameTok->text] = true;
                    }
                } elseif ($lower === 'import' && TphpSyntax::isImportTypeStart($stream)) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '{') {
                        $stream->advance();
                        while (! $stream->eof() && $stream->currentText() !== '}') {
                            $t = $stream->current();
                            if ($t !== null && TokenStream::isIdentifierLike($t)) {
                                $local = $t->text;
                                $stream->advance();
                                $stream->skipTrivia();
                                if ($stream->currentId() === \T_AS) {
                                    $stream->advance();
                                    $stream->skipTrivia();
                                    $as = $stream->current();
                                    if ($as !== null && TokenStream::isIdentifierLike($as)) {
                                        $local = $as->text;
                                        $stream->advance();
                                    }
                                }
                                $aliases[$local] = true;

                                continue;
                            }
                            $stream->advance();
                        }
                        if ($stream->currentText() === '}') {
                            $stream->advance();
                        }
                    } else {
                        $t = $stream->current();
                        if ($t !== null && TokenStream::isIdentifierLike($t)) {
                            $local = $t->text;
                            $stream->advance();
                            $stream->skipTrivia();
                            if ($stream->currentId() === \T_AS) {
                                $stream->advance();
                                $stream->skipTrivia();
                                $as = $stream->current();
                                if ($as !== null && TokenStream::isIdentifierLike($as)) {
                                    $local = $as->text;
                                    $stream->advance();
                                }
                            }
                            $aliases[$local] = true;
                        }
                    }
                    $atStmtStart = false;

                    continue;
                }
            }
            $stream->advance();
            $atStmtStart = false;
        }
    }

    /**
     * @return list<string>
     */
    private static function extractDocblockTypeAliasNames(string $docText): array
    {
        /** @var list<string> $names */
        $names = [];

        foreach (TphpSyntax::extractNormalizedDocTags($docText) as $entry) {
            if ($entry['tag'] === '@type') {
                $rest = $entry['body'];
                $end = 0;
                $len = \strlen($rest);
                while ($end < $len && (ctype_alnum($rest[$end]) || $rest[$end] === '_' || \ord($rest[$end]) >= 128)) {
                    $end++;
                }
                if ($end > 0) {
                    $names[] = substr($rest, 0, $end);
                }

                continue;
            }

            if ($entry['tag'] === '@import-type') {
                $words = array_values(array_filter(
                    explode(' ', str_replace("\t", ' ', $entry['body'])),
                    static fn (string $w): bool => $w !== '',
                ));
                if ($words === []) {
                    continue;
                }
                $local = $words[0];
                if (isset($words[1]) && strtolower($words[1]) === 'from') {
                    $asIdx = (isset($words[2]) && strtolower($words[2]) === 'function') ? 4 : 3;
                    if (isset($words[$asIdx], $words[$asIdx + 1]) && strtolower($words[$asIdx]) === 'as') {
                        $local = $words[$asIdx + 1];
                    }
                }
                $end = 0;
                $len = \strlen($local);
                while ($end < $len && (ctype_alnum($local[$end]) || $local[$end] === '_' || \ord($local[$end]) >= 128)) {
                    $end++;
                }
                if ($end > 0) {
                    $names[] = substr($local, 0, $end);
                }
            }
        }

        return $names;
    }

    /**
     * Strips auto-inserted `$param` argument placeholders from callable/constructor LSP snippets
     * (e.g. `add(${1:\$element})$0` -> `add($0)`), or strips the trailing `(...)` entirely when
     * `$stripParens` is true (used for class completions so users can type `<T>` generics cleanly).
     */
    public static function stripCallableSnippetArgs(string $snippet, bool $stripParens = false): string
    {
        $openPos = strpos($snippet, '(');
        if ($openPos === false || $openPos === 0) {
            return $snippet;
        }

        $prefix = substr($snippet, 0, $openPos);
        if (str_contains($prefix, ' ') || str_contains($prefix, "\t") || str_contains($prefix, "\n")) {
            return $snippet;
        }

        $closePos = self::findMatchingSnippetParen($snippet, $openPos);
        if ($closePos === null) {
            return $snippet;
        }

        $afterClose = trim(substr($snippet, $closePos + 1));
        if ($afterClose !== '' && $afterClose !== '$0' && $afterClose !== '${0}') {
            return $snippet;
        }

        $inside = trim(substr($snippet, $openPos + 1, $closePos - $openPos - 1));
        if ($inside === '' || $inside === '$0' || $inside === '$1' || $inside === '${0}' || $inside === '${1}') {
            return $stripParens ? $prefix : $snippet;
        }

        if (! str_contains($inside, '${')) {
            return $snippet;
        }

        if (! self::isOnlySnippetPlaceholders($inside)) {
            return $snippet;
        }

        return $stripParens ? $prefix : ($prefix . '($0)');
    }

    private static function findMatchingSnippetParen(string $text, int $openIdx): ?int
    {
        $len = \strlen($text);
        $parenDepth = 0;
        $braceDepth = 0;

        for ($i = $openIdx; $i < $len; $i++) {
            $ch = $text[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $i++;

                continue;
            }
            if ($ch === '{') {
                $braceDepth++;
            } elseif ($ch === '}' && $braceDepth > 0) {
                $braceDepth--;
            } elseif ($braceDepth === 0) {
                if ($ch === '(') {
                    $parenDepth++;
                } elseif ($ch === ')') {
                    $parenDepth--;
                    if ($parenDepth === 0) {
                        return $i;
                    }
                }
            }
        }

        return null;
    }

    private static function isOnlySnippetPlaceholders(string $inside): bool
    {
        $len = \strlen($inside);
        $i = 0;
        $count = 0;

        while ($i < $len) {
            while ($i < $len && ($inside[$i] === ' ' || $inside[$i] === "\t")) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }

            if ($inside[$i] !== '$') {
                return false;
            }

            $i++;
            if ($i < $len && $inside[$i] === '{') {
                $i++;
                $digitStart = $i;
                while ($i < $len && ctype_digit($inside[$i])) {
                    $i++;
                }
                if ($i === $digitStart) {
                    return false;
                }

                $braceDepth = 1;
                while ($i < $len && $braceDepth > 0) {
                    if ($inside[$i] === '\\' && $i + 1 < $len) {
                        $i += 2;

                        continue;
                    }
                    if ($inside[$i] === '{') {
                        $braceDepth++;
                    } elseif ($inside[$i] === '}') {
                        $braceDepth--;
                    }
                    $i++;
                }
                if ($braceDepth !== 0) {
                    return false;
                }
                $count++;
            } else {
                $digitStart = $i;
                while ($i < $len && ctype_digit($inside[$i])) {
                    $i++;
                }
                if ($i === $digitStart) {
                    return false;
                }
                $count++;
            }

            while ($i < $len && ($inside[$i] === ' ' || $inside[$i] === "\t")) {
                $i++;
            }
            if ($i < $len) {
                if ($inside[$i] !== ',') {
                    return false;
                }
                $i++;
            }
        }

        return $count > 0;
    }
}
