<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;
use TypePHP\Internal\Util\StubManager;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * Conservative, 100% regex-free Tier A LSP linter warning when `<...>` type arguments are passed
 * to non-generic userland symbols or exceed/miss declared template counts.
 *
 * Static methods inside generic classes inherit their declaring class's template slots when they
 * reference an unshadowed class template, whereas instance methods only accept their own method-level
 * `<...>` / `@template` parameters. Bails out silently on PHP internal classes/functions, unresolved
 * receivers/symbols, `__call` / `__callStatic`, `@method`, scoped aliases, and built-in types to
 * guarantee zero false positives.
 *
 * @phpstan-type FuncSymbolMeta array{
 *     minTemplates: int,
 *     maxTemplates: int,
 *     isStatic: bool,
 *     returnClass: ?string
 * }
 * @phpstan-type ClassSymbolMeta array{
 *     kind: 'class'|'interface'|'trait'|'enum',
 *     minTemplates: int,
 *     maxTemplates: int,
 *     isInternal: bool,
 *     extendsParent: ?string,
 *     parents: list<string>,
 *     methods: array<string, FuncSymbolMeta>,
 *     properties: array<string, string>,
 *     docMethods: array<string, true>,
 *     hasMagicCall: bool,
 *     hasMagicCallStatic: bool
 * }
 * @phpstan-type FileSymbols array{
 *     classes: array<string, ClassSymbolMeta>,
 *     functions: array<string, FuncSymbolMeta>
 * }
 * @phpstan-type ScopeAliases array<string, array{min: int, max: int}|null>
 *
 * @internal
 */
final class GenericArityChecker extends TphpWalker
{
    private const array CLASSLIKE_KIND_MAP = [
        \T_CLASS => 'class',
        \T_INTERFACE => 'interface',
        \T_TRAIT => 'trait',
        \T_ENUM => 'enum',
    ];

    private const array NON_TEMPLATE_REF_PREV_TOKENS = [
        \T_OBJECT_OPERATOR => true,
        \T_NULLSAFE_OBJECT_OPERATOR => true,
        \T_DOUBLE_COLON => true,
        \T_FUNCTION => true,
        \T_CONST => true,
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_NAMESPACE => true,
        \T_AS => true,
        \T_USE => true,
    ];

    private const array BUILTIN_TYPE_CONSTRUCTORS = [
        'array' => true,
        'list' => true,
        'non-empty-array' => true,
        'non-empty-list' => true,
        'non-empty-array-list' => true,
        'iterable' => true,
        'int' => true,
        'integer' => true,
        'positive-int' => true,
        'negative-int' => true,
        'non-negative-int' => true,
        'non-positive-int' => true,
        'non-zero-int' => true,
        'unsigned-int' => true,
        'int-mask' => true,
        'int-mask-of' => true,
        'float' => true,
        'double' => true,
        'positive-float' => true,
        'negative-float' => true,
        'non-negative-float' => true,
        'non-positive-float' => true,
        'non-zero-float' => true,
        'finite-float' => true,
        'string' => true,
        'non-empty-string' => true,
        'numeric-string' => true,
        'lowercase-string' => true,
        'non-empty-lowercase-string' => true,
        'uppercase-string' => true,
        'non-empty-uppercase-string' => true,
        'literal-string' => true,
        'truthy-string' => true,
        'non-falsy-string' => true,
        'class-string' => true,
        'interface-string' => true,
        'trait-string' => true,
        'enum-string' => true,
        'callable-string' => true,
        'class-string-map' => true,
        'key-of' => true,
        'value-of' => true,
        'closure' => true,
        '\closure' => true,
        'callable' => true,
        'pure-callable' => true,
        'pure-closure' => true,
        'static-closure' => true,
        'static-pure-closure' => true,
        'new' => true,
        'object' => true,
        'mixed' => true,
        'static' => true,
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
        'truthy' => true,
        'falsy' => true,
        'falsey' => true,
        'scalar' => true,
        'number' => true,
        'numeric' => true,
        'array-key' => true,
        'resource' => true,
        'open-resource' => true,
        'closed-resource' => true,
    ];

    /**
     * Built-in generic arity rules: lowercased name => [min, max, optional hint].
     * Built-ins absent from this map and from ALLOWED_VARIADIC_OR_CONTEXTUAL_BUILTINS
     * accept 0 type arguments (callable keywords are skipped earlier when followed by `(`).
     *
     * @var array<string, array{min: int, max: int, hint?: string}>
     */
    private const array BUILTIN_TYPE_ARITY = [
        'list' => ['min' => 1, 'max' => 1, 'hint' => 'use array<K, V>'],
        'non-empty-list' => ['min' => 1, 'max' => 1, 'hint' => 'use non-empty-array<K, V>'],
        'non-empty-array-list' => ['min' => 1, 'max' => 1, 'hint' => 'use non-empty-array<K, V>'],
        'array' => ['min' => 1, 'max' => 2],
        'non-empty-array' => ['min' => 1, 'max' => 2],
        'iterable' => ['min' => 1, 'max' => 2],
        'class-string' => ['min' => 1, 'max' => 1],
        'interface-string' => ['min' => 1, 'max' => 1],
        'trait-string' => ['min' => 1, 'max' => 1],
        'enum-string' => ['min' => 1, 'max' => 1],
        'key-of' => ['min' => 1, 'max' => 1],
        'value-of' => ['min' => 1, 'max' => 1],
        'new' => ['min' => 1, 'max' => 1],
        'int-mask-of' => ['min' => 1, 'max' => 1, 'hint' => 'use int-mask-of<A|B> or int-mask<...>'],
        'class-string-map' => ['min' => 2, 'max' => 2],
        'int' => ['min' => 2, 'max' => 2, 'hint' => 'use int<0, max> or int<min, 0>'],
        'float' => ['min' => 2, 'max' => 2, 'hint' => 'use float<0.0, max> or float<min, 0.0>'],
    ];

    private const array ALLOWED_VARIADIC_OR_CONTEXTUAL_BUILTINS = [
        'self' => true,
        'static' => true,
        'parent' => true,
        'int-mask' => true,
    ];

    /**
     * @var array<string, array{mtime: int, symbols: FileSymbols}>
     */
    private static array $diskSymbolsCache = [];

    /**
     * @var FileSymbols
     */
    private readonly array $sameFileSymbols;

    private readonly string $normalizedFilePath;

    private readonly ?string $normalizedProjectRoot;

    /**
     * @var array<string, string>
     */
    private readonly array $openBuffers;

    /**
     * @var array<string, FileSymbols>
     */
    private array $openBufferSymbols = [];

    private string $namespace = '';

    /**
     * @var array<string, string>
     */
    private array $classImports = [];

    /**
     * @var array<string, string>
     */
    private array $functionImports = [];

    private ?string $currentClassFqcn = null;

    private ?string $currentClassExtends = null;

    /**
     * @var ScopeAliases
     */
    private array $scopeAliases = [];

    /**
     * @var array<string, ?string>
     */
    private array $localVarTypes = [];

    /**
     * @var array<string, ?string>
     */
    private array $primaryCtorVarTypes = [];

    /**
     * @var list<array{var: string, type: ?string}>
     */
    private array $pendingVarUpdates = [];

    /**
     * @var list<array<string, ?string>>
     */
    private array $varBlockStack = [];

    /**
     * @var list<array{
     *     classFqcn: ?string,
     *     classExtends: ?string,
     *     aliases: ScopeAliases,
     *     dummy: array<string, string>,
     *     localVars: array<string, ?string>,
     *     primaryCtorVars: array<string, ?string>,
     *     pendingUpdates: list<array{var: string, type: ?string}>,
     *     varBlocks: list<array<string, ?string>>
     * }>
     */
    private array $classStateStack = [];

    /**
     * @var list<array{
     *     aliases: ScopeAliases,
     *     dummy: array<string, string>,
     *     localVars: array<string, ?string>,
     *     pendingUpdates: list<array{var: string, type: ?string}>,
     *     varBlocks: list<array<string, ?string>>
     * }>
     */
    private array $callableStateStack = [];

    /**
     * @param array<string, string> $openBuffers
     */
    private function __construct(
        string $source,
        string $filePath,
        ?string $projectRoot,
        array $openBuffers,
    ) {
        parent::__construct($source, $filePath);

        $this->normalizedFilePath = $filePath !== '' ? UriMapper::normalizePath($filePath) : '';
        $this->normalizedProjectRoot = $projectRoot !== null && $projectRoot !== ''
            ? UriMapper::normalizePath($projectRoot)
            : null;

        /** @var array<string, string> $normBuffers */
        $normBuffers = [];
        foreach ($openBuffers as $path => $buf) {
            $normBuffers[UriMapper::normalizePath($path)] = $buf;
        }
        $this->openBuffers = $normBuffers;

        $this->sameFileSymbols = self::scanSymbolsFromStream($this->stream);
    }

    public static function reset(): void
    {
        self::$diskSymbolsCache = [];
        ComposerProjectIndex::reset();
    }

    /**
     * Analyzes `.tphp` source and returns LSP warning diagnostics for non-generic type arguments
     * or invalid generic argument counts.
     *
     * @param array<string, string> $openBuffers Normalized path => unsaved source text
     *
     * @return list<array<string, mixed>>
     */
    public static function check(
        string $source,
        string $filePath = '',
        ?string $projectRoot = null,
        array $openBuffers = [],
    ): array {
        if ($source === '' || ! str_contains($source, '<')) {
            return [];
        }

        $checker = new self($source, $filePath, $projectRoot, $openBuffers);
        $checker->scanBlock(stopAtCloseBrace: false);

        return $checker->diagnostics;
    }

    protected function onNamespaceDeclaration(string $namespace): void
    {
        $this->namespace = $namespace;
        $this->classImports = [];
        $this->functionImports = [];
        $this->scopeAliases = [];
        $this->dummyAliasNatives = [];
        $this->localVarTypes = [];
        $this->pendingVarUpdates = [];
        $this->varBlockStack = [];
    }

    protected function onBracedNamespaceExit(): void
    {
        $this->scopeAliases = [];
        $this->dummyAliasNatives = [];
        $this->localVarTypes = [];
        $this->pendingVarUpdates = [];
        $this->varBlockStack = [];
    }

    protected function onFileUse(): bool
    {
        TphpSyntax::consumeFileUseImports($this->stream, $this->classImports, $this->functionImports);

        return true;
    }

    protected function onEnterClassLike(string $name, ?PhpToken $precedingDoc): void
    {
        $this->classStateStack[] = [
            'classFqcn' => $this->currentClassFqcn,
            'classExtends' => $this->currentClassExtends,
            'aliases' => $this->scopeAliases,
            'dummy' => $this->dummyAliasNatives,
            'localVars' => $this->localVarTypes,
            'primaryCtorVars' => $this->primaryCtorVarTypes,
            'pendingUpdates' => $this->pendingVarUpdates,
            'varBlocks' => $this->varBlockStack,
        ];
        $this->currentClassFqcn = $this->namespace !== '' ? $this->namespace . '\\' . $name : $name;
        $this->currentClassExtends = null;
        $this->localVarTypes = [];
        $this->primaryCtorVarTypes = [];
        $this->pendingVarUpdates = [];
        $this->varBlockStack = [];
    }

    protected function onClassLikeParent(bool $isExtends, string $rawParentName): void
    {
        if ($isExtends && $this->currentClassExtends === null) {
            $this->currentClassExtends = $this->resolveClassName($rawParentName);
        }
    }

    protected function onBeforeClassLikeBody(): void
    {
        $bodyCp = $this->stream->checkpoint();
        $prescanned = $this->prescanScopeAliases($this->scopeAliases);
        $this->scopeAliases = $prescanned;
        $this->dummyAliasNatives = self::toDummyMap($prescanned);
        $this->stream->rollback($bodyCp);
    }

    protected function onClassLikeBodyOpened(bool $isNonEmpty): void
    {
        $this->localVarTypes = [];
    }

    protected function onExitClassLike(): void
    {
        $saved = array_pop($this->classStateStack);
        if ($saved !== null) {
            $this->currentClassFqcn = $saved['classFqcn'];
            $this->currentClassExtends = $saved['classExtends'];
            $this->scopeAliases = $saved['aliases'];
            $this->dummyAliasNatives = $saved['dummy'];
            $this->localVarTypes = $saved['localVars'];
            $this->primaryCtorVarTypes = $saved['primaryCtorVars'];
            $this->pendingVarUpdates = $saved['pendingUpdates'];
            $this->varBlockStack = $saved['varBlocks'];
        }
    }

    protected function onEnterAnonymousClass(): void
    {
        $this->classStateStack[] = [
            'classFqcn' => $this->currentClassFqcn,
            'classExtends' => $this->currentClassExtends,
            'aliases' => $this->scopeAliases,
            'dummy' => $this->dummyAliasNatives,
            'localVars' => $this->localVarTypes,
            'primaryCtorVars' => $this->primaryCtorVarTypes,
            'pendingUpdates' => $this->pendingVarUpdates,
            'varBlocks' => $this->varBlockStack,
        ];
        $this->currentClassFqcn = null;
        $this->currentClassExtends = null;
        $this->localVarTypes = [];
        $this->primaryCtorVarTypes = [];
        $this->pendingVarUpdates = [];
        $this->varBlockStack = [];
    }

    protected function onBeforeAnonymousClassBody(): void
    {
        $this->onBeforeClassLikeBody();
    }

    protected function onExitAnonymousClass(): void
    {
        $this->onExitClassLike();
    }

    protected function onEnterCallable(bool $isStatic, ?PhpToken $precedingDoc): void
    {
        $this->callableStateStack[] = [
            'aliases' => $this->scopeAliases,
            'dummy' => $this->dummyAliasNatives,
            'localVars' => $this->localVarTypes,
            'pendingUpdates' => $this->pendingVarUpdates,
            'varBlocks' => $this->varBlockStack,
        ];
        $this->pendingVarUpdates = [];
        $this->varBlockStack = [];

        if ($this->callableKind !== 'arrow') {
            $this->localVarTypes = [];
        }
    }

    protected function onCallableUseCapture(array $byValueVars): void
    {
        if ($this->callableStateStack === []) {
            return;
        }

        $outerVars = $this->callableStateStack[\count($this->callableStateStack) - 1]['localVars'];
        foreach ($byValueVars as $varName) {
            if (! \array_key_exists($varName, $this->localVarTypes) && isset($outerVars[$varName])) {
                $this->localVarTypes[$varName] = $outerVars[$varName];
            }
        }
    }

    protected function onBeforeCallableSignature(): void
    {
        $prescanned = $this->prescanCallableBodyAliases($this->scopeAliases);
        $this->scopeAliases = $prescanned;
        $this->dummyAliasNatives = self::toDummyMap($prescanned);
    }

    protected function onExitCallable(): void
    {
        $saved = array_pop($this->callableStateStack);
        if ($saved !== null) {
            $this->scopeAliases = $saved['aliases'];
            $this->dummyAliasNatives = $saved['dummy'];
            $this->localVarTypes = $saved['localVars'];
            $this->pendingVarUpdates = $saved['pendingUpdates'];
            $this->varBlockStack = $saved['varBlocks'];
        }
    }

    protected function onPrimaryConstructorParamsFinished(): void
    {
        $this->primaryCtorVarTypes = $this->localVarTypes;
    }

    protected function onEnterInitBlock(?PhpToken $precedingDoc): void
    {
        $this->callableStateStack[] = [
            'aliases' => $this->scopeAliases,
            'dummy' => $this->dummyAliasNatives,
            'localVars' => $this->localVarTypes,
            'pendingUpdates' => $this->pendingVarUpdates,
            'varBlocks' => $this->varBlockStack,
        ];
        $this->pendingVarUpdates = [];
        $this->varBlockStack = [];
        $this->localVarTypes = $this->primaryCtorVarTypes;
    }

    protected function onExitInitBlock(): void
    {
        $this->onExitCallable();
    }

    protected function onEnterNestedBlock(): void
    {
        $this->flushPendingVarUpdates();
        $this->varBlockStack[] = $this->localVarTypes;
    }

    protected function onExitNestedBlock(): void
    {
        $this->flushPendingVarUpdates();
        $before = array_pop($this->varBlockStack);
        if ($before === null) {
            return;
        }

        /** @var array<string, ?string> $merged */
        $merged = [];
        foreach ($before as $var => $beforeType) {
            if (\array_key_exists($var, $this->localVarTypes) && $this->localVarTypes[$var] === $beforeType) {
                $merged[$var] = $beforeType;
            } else {
                $merged[$var] = null;
            }
        }
        foreach ($this->localVarTypes as $var => $_) {
            if (! \array_key_exists($var, $merged)) {
                $merged[$var] = null;
            }
        }

        $this->localVarTypes = $merged;
    }

    protected function onStatementEnd(): void
    {
        $this->flushPendingVarUpdates();
    }

    protected function onParameterDeclared(string $varName, ?TypeExpression $type): void
    {
        $this->localVarTypes[$varName] = $type !== null
            ? $this->resolveSingleClassInCurrentScope($type->phpDocType)
            : null;
    }

    protected function onTypedLocalDeclared(array $varNames, TypeExpression $type, bool $hasInitializer): void
    {
        $resolved = $this->inBracelessControl
            ? null
            : $this->resolveSingleClassInCurrentScope($type->phpDocType);

        if ($hasInitializer) {
            foreach ($varNames as $varName) {
                $this->pendingVarUpdates[] = ['var' => $varName, 'type' => $resolved];
            }

            return;
        }

        foreach ($varNames as $varName) {
            $this->localVarTypes[$varName] = $resolved;
        }
    }

    protected function onVariableAssigned(string $varName, int $rhsStartIdx, bool $isConditional): void
    {
        $resolved = $isConditional ? null : $this->resolveRhsClassFqcn($rhsStartIdx);
        $this->pendingVarUpdates[] = ['var' => $varName, 'type' => $resolved];
    }

    protected function onVariableInvalidated(string $varName): void
    {
        $this->localVarTypes[$varName] = null;
    }

    private function flushPendingVarUpdates(): void
    {
        if ($this->pendingVarUpdates === []) {
            return;
        }

        foreach ($this->pendingVarUpdates as $update) {
            $this->localVarTypes[$update['var']] = $update['type'];
        }
        $this->pendingVarUpdates = [];
    }

    protected function onTemplateEntriesCommitted(string $ownerKind, array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry['bound'] !== null) {
                $this->onTypeExpression($entry['bound']);
            }
            if ($entry['default'] !== null) {
                $this->onTypeExpression($entry['default']);
            }
        }
    }

    protected function onEnterTypeAlias(string $aliasName, array $entries): void
    {
        $min = 0;
        $max = \count($entries);
        foreach ($entries as $entry) {
            if ($entry['bound'] !== null) {
                $this->onTypeExpression($entry['bound']);
            }
            if ($entry['default'] !== null) {
                $this->onTypeExpression($entry['default']);
            } else {
                $min++;
            }
        }

        $this->scopeAliases[$aliasName] = ['min' => $min, 'max' => $max];
        $this->dummyAliasNatives[$aliasName] = 'mixed';
    }

    protected function onImportTypeNames(array $localNames): void
    {
        foreach ($localNames as $name) {
            $this->scopeAliases[$name] = null;
            $this->dummyAliasNatives[$name] = 'mixed';
        }
    }

    protected function onTypeExpression(TypeExpression $expr): void
    {
        $this->inspectTypeSpanFromOffsets($expr->startOffset, $expr->endOffset);
    }

    protected function onGenericArgs(
        string $context,
        ?string $rawTarget,
        ?string $memberName,
        array $phpDocArgs,
        int $genStart,
        int $genEnd,
    ): void {
        $argCount = \count($phpDocArgs);

        if (($context === 'classlike' || $context === 'trait_use' || $context === 'new') && $rawTarget !== null) {
            $this->checkClasslikeArity($rawTarget, $argCount, $genStart, $genEnd);
        } elseif ($context === 'static_call' && $rawTarget !== null && $memberName !== null) {
            $this->checkStaticMethodArity($rawTarget, $memberName, $argCount, $genStart, $genEnd);
        } elseif ($context === 'member_call' && $memberName !== null && $this->lastMemberOpIdx >= 0) {
            $this->checkInstanceMethodArity($this->lastMemberOpIdx, $memberName, $argCount, $genStart, $genEnd);
        } elseif ($context === 'direct_call' && $rawTarget !== null) {
            $this->checkFunctionArity($rawTarget, $argCount, $genStart, $genEnd);
        }

        $this->inspectNestedArgsFromOffset($genStart, $genEnd, $this->templates, $this->scopeAliases);
    }

    protected function onMutatesGenericArgs(bool $isStatic, array $phpDocArgs, int $genStart, int $genEnd): void
    {
        if (! $isStatic && $this->currentClassFqcn !== null) {
            $this->checkResolvedClassArity(
                $this->currentClassFqcn,
                TphpSyntax::shortName($this->currentClassFqcn),
                \count($phpDocArgs),
                $genStart,
                $genEnd,
            );
        }

        $this->inspectNestedArgsFromOffset($genStart, $genEnd, $this->templates, $this->scopeAliases);
    }

    /**
     * @param array<string, true> $templates
     * @param ScopeAliases $aliases
     */
    private function inspectNestedArgsFromOffset(
        int $genStartOffset,
        int $genEndOffset,
        array $templates,
        array $aliases,
    ): void {
        if ($genEndOffset - $genStartOffset <= 2) {
            return;
        }

        $this->inspectTypeSpanFromOffsets($genStartOffset + 1, $genEndOffset - 1, $templates, $aliases);
    }

    /**
     * @param array<string, true>|null $templatesOverride
     * @param ScopeAliases|null $aliasesOverride
     */
    private function inspectTypeSpanFromOffsets(
        int $startOffset,
        int $endOffset,
        ?array $templatesOverride = null,
        ?array $aliasesOverride = null,
    ): void {
        $slice = $this->stream->slice($startOffset, $endOffset);
        if (! str_contains($slice, '<')) {
            return;
        }

        $templates = $templatesOverride ?? $this->templates;
        $aliases = $aliasesOverride ?? $this->scopeAliases;
        $dummyMap = self::toDummyMap($aliases);

        $sub = TokenStream::fromSource('<?php ' . $slice);
        $sub->advance();
        $baseOffset = $startOffset - 6;

        $this->inspectSubStream($sub, $baseOffset, \strlen('<?php ' . $slice), $templates, $aliases, $dummyMap);
    }

    /**
     * @param array<string, true> $templates
     * @param ScopeAliases $aliases
     * @param array<string, string> $dummyMap
     */
    private function inspectSubStream(
        TokenStream $sub,
        int $baseOffset,
        int $endSubOffset,
        array $templates,
        array $aliases,
        array $dummyMap,
    ): void {
        while (! $sub->eof() && $sub->currentOffset() < $endSubOffset) {
            $sub->skipTrivia();
            if ($sub->eof() || $sub->currentOffset() >= $endSubOffset) {
                break;
            }

            $tok = $sub->current();
            if ($tok === null) {
                break;
            }

            if ($tok->text === '\'' || $tok->id === \T_CONSTANT_ENCAPSED_STRING) {
                $sub->advance();

                continue;
            }

            if (TokenStream::isNameToken($tok) || TokenStream::isIdentifierLike($tok)) {
                $name = $tok->text;
                $sub->advance();

                if (TokenStream::isIdentifierLike($tok)) {
                    while ($sub->peekText() === '-' && TokenStream::isIdentifierLike($sub->rawPeek(1))) {
                        $sub->advance();
                        $part = $sub->advance();
                        if ($part !== null) {
                            $name .= '-' . $part->text;
                        }
                    }
                }

                if ($sub->peekId() === \T_DOUBLE_COLON) {
                    $sub->advance();
                    if ($sub->rawPeek() !== null) {
                        $sub->advance();
                    }

                    continue;
                }

                if ($sub->rawPeek()?->text === '<') {
                    $genStartSub = $sub->currentOffset();
                    $cp = $sub->checkpoint();

                    try {
                        $gen = TypeParser::parseGenericArgumentList($sub, $templates, $dummyMap, allowVariance: true, deferUnknownError: true);
                        $genEndSub = $gen['endOffset'];
                        $argCount = \count($gen['phpDocArgs']);
                    } catch (TranspileError) {
                        $sub->rollback($cp);

                        continue;
                    }

                    if (isset(TphpSyntax::CALLABLE_KEYWORDS[strtolower($name)])) {
                        $afterGenCp = $sub->checkpoint();
                        $sub->skipTrivia();
                        $isCallableTpl = $sub->currentText() === '(';
                        $sub->rollback($afterGenCp);

                        if ($isCallableTpl) {
                            $innerTemplates = $templates;
                            $sub->rollback($cp);
                            $this->collectHeaderTemplateNamesInto($sub, $innerTemplates);
                            $sub->rollback($cp);
                            $sub->advance();
                            $this->inspectSubStream($sub, $baseOffset, $genEndSub - 1, $innerTemplates, $aliases, $dummyMap);
                            if ($sub->isClosingAngle()) {
                                $sub->consumeClosingAngle();
                            }
                            $templates = $innerTemplates;

                            continue;
                        }
                    }

                    $this->checkTypePositionUsage(
                        $name,
                        $argCount,
                        $baseOffset + $genStartSub,
                        $baseOffset + $genEndSub,
                        $templates,
                        $aliases,
                        $gen['phpDocArgs'],
                    );

                    $sub->rollback($cp);
                    $sub->advance();
                    $this->inspectSubStream($sub, $baseOffset, $genEndSub - 1, $templates, $aliases, $dummyMap);
                    if ($sub->isClosingAngle()) {
                        $sub->consumeClosingAngle();
                    }

                    continue;
                }

                continue;
            }

            $sub->advance();
        }
    }

    /**
     * @param array<string, true> $templates
     * @param ScopeAliases $aliases
     * @param list<string> $phpDocArgs
     */
    private function checkTypePositionUsage(
        string $name,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
        array $templates,
        array $aliases,
        array $phpDocArgs = [],
    ): void {
        if (isset($templates[$name])) {
            return;
        }

        if (\array_key_exists($name, $aliases)) {
            $aliasArity = $aliases[$name];
            if ($aliasArity !== null) {
                $this->emitArityDiagnostic(
                    'Type alias',
                    $name,
                    $aliasArity['min'],
                    $aliasArity['max'],
                    $argCount,
                    $genStartOffset,
                    $genEndOffset,
                    checkMin: true,
                );
            }

            return;
        }

        if (isset(self::BUILTIN_TYPE_CONSTRUCTORS[strtolower($name)])) {
            $this->checkBuiltinTypeArity($name, $argCount, $genStartOffset, $genEndOffset, $phpDocArgs);

            return;
        }

        $this->checkClasslikeArity($name, $argCount, $genStartOffset, $genEndOffset);
    }

    private function checkClasslikeArity(
        string $rawName,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
    ): void {
        if (isset(self::BUILTIN_TYPE_CONSTRUCTORS[strtolower($rawName)])) {
            return;
        }

        $fqcn = $this->resolveClassName($rawName);
        if ($fqcn === null) {
            return;
        }

        $this->checkResolvedClassArity($fqcn, $rawName, $argCount, $genStartOffset, $genEndOffset);
    }

    private function checkResolvedClassArity(
        string $fqcn,
        string $displayName,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
    ): void {
        $meta = $this->resolveClassMeta($fqcn);
        if ($meta === null || $meta['isInternal']) {
            return;
        }

        // a stub can make a vendor class generic
        $stubDoc = StubManager::getClassDoc(ltrim($fqcn, '\\'));
        if ($stubDoc !== null) {
            $stubCounts = self::countTemplatesMap(self::extractDocblockTemplates($stubDoc));
            if ($stubCounts['maxTemplates'] > 0) {
                $meta['minTemplates'] = $stubCounts['minTemplates'];
                $meta['maxTemplates'] = $stubCounts['maxTemplates'];
            }
        }

        $kindLabel = match ($meta['kind']) {
            'interface' => 'Interface',
            'trait' => 'Trait',
            'enum' => 'Enum',
            default => 'Class',
        };

        $this->emitArityDiagnostic(
            $kindLabel,
            $displayName,
            $meta['minTemplates'],
            $meta['maxTemplates'],
            $argCount,
            $genStartOffset,
            $genEndOffset,
            checkMin: true,
        );
    }

    private function checkStaticMethodArity(
        string $rawClassName,
        string $methodName,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
    ): void {
        if (strtolower($rawClassName) === 'static') {
            return;
        }

        $fqcn = $this->resolveClassName($rawClassName);
        if ($fqcn === null) {
            return;
        }

        $methodMeta = $this->resolveMethodMeta($fqcn, $methodName, isStaticCall: true);
        if ($methodMeta === null) {
            return;
        }

        $this->emitArityDiagnostic(
            'Method',
            $rawClassName . '::' . $methodName . '()',
            $methodMeta['minTemplates'],
            $methodMeta['maxTemplates'],
            $argCount,
            $genStartOffset,
            $genEndOffset,
            checkMin: false,
        );
    }

    private function checkInstanceMethodArity(
        int $opIdx,
        string $methodName,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
    ): void {
        $receiverFqcn = $this->resolveReceiverClassBefore($opIdx);
        if ($receiverFqcn === null) {
            return;
        }

        $methodMeta = $this->resolveMethodMeta($receiverFqcn, $methodName, isStaticCall: false);
        if ($methodMeta === null) {
            return;
        }

        $this->emitArityDiagnostic(
            'Method',
            TphpSyntax::shortName($receiverFqcn) . '::' . $methodName . '()',
            $methodMeta['minTemplates'],
            $methodMeta['maxTemplates'],
            $argCount,
            $genStartOffset,
            $genEndOffset,
            checkMin: false,
        );
    }

    private function checkFunctionArity(
        string $rawFnName,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
    ): void {
        $fnMeta = $this->resolveFunctionMeta($rawFnName);
        if ($fnMeta === null) {
            return;
        }

        $this->emitArityDiagnostic(
            'Function',
            $rawFnName . '()',
            $fnMeta['minTemplates'],
            $fnMeta['maxTemplates'],
            $argCount,
            $genStartOffset,
            $genEndOffset,
            checkMin: false,
        );
    }

    private function emitArityDiagnostic(
        string $kindLabel,
        string $displayName,
        int $min,
        int $max,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
        bool $checkMin,
    ): void {
        $code = null;
        $message = null;

        if ($max === 0) {
            $code = 'non_generic_type_arguments';
            $message = "{$kindLabel} '{$displayName}' is not generic and does not accept type arguments";
        } elseif ($argCount > $max) {
            $code = 'invalid_type_argument_count';
            $unit = $max === 1 ? 'argument' : 'arguments';
            $message = "Expected at most {$max} type {$unit} for '{$displayName}', got {$argCount}";
        } elseif ($checkMin && $argCount < $min) {
            $code = 'invalid_type_argument_count';
            $unit = $min === 1 ? 'argument' : 'arguments';
            $message = "Expected at least {$min} type {$unit} for '{$displayName}', got {$argCount}";
        }

        if ($code === null || $message === null) {
            return;
        }

        $this->emitWarningDiagnostic($code, $message, $genStartOffset, $genEndOffset);
    }

    /**
     * @param list<string> $phpDocArgs
     */
    private function checkBuiltinTypeArity(
        string $name,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
        array $phpDocArgs,
    ): void {
        $lower = strtolower($name);
        if (isset(self::ALLOWED_VARIADIC_OR_CONTEXTUAL_BUILTINS[$lower])) {
            return;
        }

        $rule = self::BUILTIN_TYPE_ARITY[$lower] ?? null;
        if ($rule === null) {
            $hint = isset(TphpSyntax::CALLABLE_KEYWORDS[$lower])
                ? " (use {$name}<T>(...): R for generic callable signatures)"
                : '';

            $this->emitWarningDiagnostic(
                'non_generic_type_arguments',
                "Type '{$name}' is not generic and does not accept type arguments{$hint}",
                $genStartOffset,
                $genEndOffset,
            );

            return;
        }

        $min = $rule['min'];
        $max = $rule['max'];
        if ($argCount < $min || $argCount > $max) {
            $hint = isset($rule['hint']) ? " ({$rule['hint']})" : '';
            if ($min === $max) {
                $unit = $min === 1 ? 'argument' : 'arguments';
                $message = "Expected exactly {$min} type {$unit} for '{$name}', got {$argCount}{$hint}";
            } elseif ($argCount > $max) {
                $unit = $max === 1 ? 'argument' : 'arguments';
                $message = "Expected at most {$max} type {$unit} for '{$name}', got {$argCount}{$hint}";
            } else {
                $unit = $min === 1 ? 'argument' : 'arguments';
                $message = "Expected at least {$min} type {$unit} for '{$name}', got {$argCount}{$hint}";
            }

            $this->emitWarningDiagnostic(
                'invalid_type_argument_count',
                $message,
                $genStartOffset,
                $genEndOffset,
            );

            return;
        }

        if (($lower === 'int' || $lower === 'float') && $argCount === 2 && isset($phpDocArgs[0], $phpDocArgs[1])) {
            $low = self::parseNumericBound($phpDocArgs[0]);
            $high = self::parseNumericBound($phpDocArgs[1]);
            if ($low !== null && $high !== null && self::isInvertedNumericBound($low, $high)) {
                $minRaw = trim($phpDocArgs[0]);
                $maxRaw = trim($phpDocArgs[1]);
                $this->emitWarningDiagnostic(
                    'invalid_type_range',
                    "Range minimum '{$minRaw}' cannot exceed maximum '{$maxRaw}' in '{$name}<{$minRaw}, {$maxRaw}>'",
                    $genStartOffset,
                    $genEndOffset,
                );
            }
        }
    }

    /**
     * Parses a numeric range bound (`min`, `max`, integer, or float literal) without regexes,
     * returning `null` for symbolic constants or template names.
     *
     * @return array{kind: 'min'|'max'|'int'|'float', value: int|float}|null
     */
    private static function parseNumericBound(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $lower = strtolower($trimmed);
        if ($lower === 'min') {
            return ['kind' => 'min', 'value' => 0];
        }
        if ($lower === 'max') {
            return ['kind' => 'max', 'value' => 0];
        }

        $clean = str_replace('_', '', $trimmed);
        $unsigned = ($clean[0] === '+' || $clean[0] === '-') ? substr($clean, 1) : $clean;
        if ($unsigned === '') {
            return null;
        }

        if (ctype_digit($unsigned)) {
            $filtered = filter_var($clean, \FILTER_VALIDATE_INT);
            if (\is_int($filtered)) {
                return ['kind' => 'int', 'value' => $filtered];
            }

            return ['kind' => 'float', 'value' => (float) $clean];
        }

        $dotPos = strpos($unsigned, '.');
        if ($dotPos !== false && strpos($unsigned, '.', $dotPos + 1) === false) {
            $left = substr($unsigned, 0, $dotPos);
            $right = substr($unsigned, $dotPos + 1);
            if (($left === '' || ctype_digit($left)) && ($right === '' || ctype_digit($right)) && ($left !== '' || $right !== '')) {
                return ['kind' => 'float', 'value' => (float) $clean];
            }
        }

        return null;
    }

    /**
     * @param array{kind: 'min'|'max'|'int'|'float', value: int|float} $low
     * @param array{kind: 'min'|'max'|'int'|'float', value: int|float} $high
     */
    private static function isInvertedNumericBound(array $low, array $high): bool
    {
        if ($low['kind'] === 'min' || $high['kind'] === 'max') {
            return false;
        }
        if ($low['kind'] === 'max' || $high['kind'] === 'min') {
            return true;
        }

        return $low['value'] > $high['value'];
    }

    private function emitWarningDiagnostic(
        string $code,
        string $message,
        int $genStartOffset,
        int $genEndOffset,
    ): void {
        $startPos = $this->offsetToUtf16Position($genStartOffset);
        $endPos = $this->offsetToUtf16Position($genEndOffset);

        $this->diagnostics[] = [
            'range' => [
                'start' => ['line' => $startPos['line'], 'character' => $startPos['column']],
                'end' => ['line' => $endPos['line'], 'character' => $endPos['column']],
            ],
            'severity' => 2,
            'source' => 'tphp',
            'code' => $code,
            'message' => $message,
        ];
    }

    private function resolveClassName(string $rawName): ?string
    {
        $lower = strtolower($rawName);
        if ($lower === 'self') {
            return $this->currentClassFqcn;
        }
        if ($lower === 'parent') {
            return $this->currentClassExtends;
        }
        if ($lower === 'static') {
            return null;
        }

        if (str_starts_with($rawName, '\\')) {
            return ltrim($rawName, '\\');
        }

        if (str_starts_with($lower, 'namespace\\')) {
            $rest = substr($rawName, 10);

            return $this->namespace !== '' ? $this->namespace . '\\' . $rest : $rest;
        }

        return HierarchySymbolScanner::resolveName($rawName, $this->namespace, $this->classImports);
    }

    /**
     * @return ClassSymbolMeta|null
     */
    private function resolveClassMeta(string $fqcn): ?array
    {
        $clean = ltrim($fqcn, '\\');
        if ($clean === '') {
            return null;
        }
        $lower = strtolower($clean);

        if (isset($this->sameFileSymbols['classes'][$lower])) {
            return $this->sameFileSymbols['classes'][$lower];
        }

        if (class_exists($clean, false) || interface_exists($clean, false) || trait_exists($clean, false)) {
            /** @var class-string $clean */
            $ref = new ReflectionClass($clean);
            if ($ref->isInternal()) {
                return [
                    'kind' => $ref->isInterface() ? 'interface' : ($ref->isTrait() ? 'trait' : ($ref->isEnum() ? 'enum' : 'class')),
                    'minTemplates' => 0,
                    'maxTemplates' => 0,
                    'isInternal' => true,
                    'extendsParent' => null,
                    'parents' => [],
                    'methods' => [],
                    'properties' => [],
                    'docMethods' => [],
                    'hasMagicCall' => false,
                    'hasMagicCallStatic' => false,
                ];
            }
        }

        $file = $this->findClassFile($clean);
        if ($file !== null) {
            $symbols = $this->loadFileSymbols($file);
            if (isset($symbols['classes'][$lower])) {
                return $symbols['classes'][$lower];
            }
        }

        if (class_exists($clean, false) || interface_exists($clean, false) || trait_exists($clean, false)) {
            /** @var class-string $clean */
            $ref = new ReflectionClass($clean);
            $refFile = $ref->getFileName();
            if (\is_string($refFile) && $refFile !== '' && is_file($refFile)) {
                $symbols = $this->loadFileSymbols($refFile);
                if (isset($symbols['classes'][$lower])) {
                    return $symbols['classes'][$lower];
                }
            }

            return self::inspectClassReflectionFallback($ref);
        }

        return null;
    }

    /**
     * @return FuncSymbolMeta|null
     */
    private function resolveMethodMeta(string $fqcn, string $methodName, bool $isStaticCall): ?array
    {
        $methodLower = strtolower($methodName);
        /** @var array<string, true> $visited */
        $visited = [];
        $queue = [ltrim($fqcn, '\\')];
        $qIdx = 0;

        /** @var list<FuncSymbolMeta> $foundDeclarations */
        $foundDeclarations = [];

        while (isset($queue[$qIdx])) {
            $curFqcn = $queue[$qIdx++];
            $lower = strtolower($curFqcn);
            if ($curFqcn === '' || isset($visited[$lower])) {
                continue;
            }
            $visited[$lower] = true;

            $meta = $this->resolveClassMeta($curFqcn);
            if ($meta === null || $meta['isInternal']) {
                continue;
            }

            $hasMagic = $isStaticCall ? $meta['hasMagicCallStatic'] : $meta['hasMagicCall'];
            if ($hasMagic || isset($meta['docMethods'][$methodLower])) {
                return null;
            }

            if (isset($meta['methods'][$methodLower])) {
                $foundDeclarations[] = $meta['methods'][$methodLower];
            }

            foreach ($meta['parents'] as $parent) {
                $queue[] = $parent;
            }
        }

        if ($foundDeclarations === []) {
            return null;
        }

        $best = $foundDeclarations[0];
        foreach ($foundDeclarations as $decl) {
            if ($decl['maxTemplates'] > $best['maxTemplates']) {
                $best = $decl;
            }
        }

        return $best;
    }

    private function resolveMethodReturnClass(string $receiverFqcn, string $methodName): ?string
    {
        $methodLower = strtolower($methodName);
        /** @var array<string, true> $visited */
        $visited = [];
        $queue = [ltrim($receiverFqcn, '\\')];
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $curFqcn = $queue[$qIdx++];
            $lower = strtolower($curFqcn);
            if ($curFqcn === '' || isset($visited[$lower])) {
                continue;
            }
            $visited[$lower] = true;

            $meta = $this->resolveClassMeta($curFqcn);
            if ($meta === null || $meta['isInternal']) {
                continue;
            }

            if (isset($meta['methods'][$methodLower]) && $meta['methods'][$methodLower]['returnClass'] !== null) {
                $ret = $meta['methods'][$methodLower]['returnClass'];

                return $ret === '$self' ? ltrim($receiverFqcn, '\\') : $ret;
            }

            foreach ($meta['parents'] as $parent) {
                $queue[] = $parent;
            }
        }

        return null;
    }

    private function resolvePropertyClass(string $receiverFqcn, string $propName): ?string
    {
        /** @var array<string, true> $visited */
        $visited = [];
        $queue = [ltrim($receiverFqcn, '\\')];
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $curFqcn = $queue[$qIdx++];
            $lower = strtolower($curFqcn);
            if ($curFqcn === '' || isset($visited[$lower])) {
                continue;
            }
            $visited[$lower] = true;

            $meta = $this->resolveClassMeta($curFqcn);
            if ($meta === null || $meta['isInternal']) {
                continue;
            }

            if (isset($meta['properties'][$propName])) {
                $prop = $meta['properties'][$propName];

                return $prop === '$self' ? ltrim($receiverFqcn, '\\') : $prop;
            }

            foreach ($meta['parents'] as $parent) {
                $queue[] = $parent;
            }
        }

        return null;
    }

    private function resolveFunctionReturnClass(string $rawName): ?string
    {
        $meta = $this->resolveFunctionMeta($rawName);
        if ($meta === null || $meta['returnClass'] === null || $meta['returnClass'] === '$self') {
            return null;
        }

        return $meta['returnClass'];
    }

    private function resolveRhsClassFqcn(int $rhsStartIdx): ?string
    {
        $count = $this->stream->count();
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $endIdx = $rhsStartIdx;

        for ($i = $rhsStartIdx; $i < $count; $i++) {
            $t = $this->stream->tokenAt($i);
            if ($t === null) {
                break;
            }
            if ($paren === 0 && $bracket === 0 && $brace === 0) {
                if ($t->text === ';' || $t->text === ',' || $t->text === ')' || $t->text === ']' || TokenStream::isCloseBrace($t)) {
                    break;
                }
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
            } elseif (TokenStream::isCloseBrace($t) && $brace > 0) {
                $brace--;
            }
            $endIdx = $i + 1;
        }

        return $this->resolveExpressionSpanClass($rhsStartIdx, $endIdx);
    }

    private function resolveExpressionSpanClass(int $startIdx, int $endExclusiveIdx, int $depth = 0): ?string
    {
        if ($depth > 16) {
            return null;
        }

        while ($startIdx < $endExclusiveIdx) {
            $t = $this->stream->tokenAt($startIdx);
            if ($t === null || ! TokenStream::isTrivia($t)) {
                break;
            }
            $startIdx++;
        }

        while ($endExclusiveIdx > $startIdx) {
            $t = $this->stream->tokenAt($endExclusiveIdx - 1);
            if ($t === null || ! TokenStream::isTrivia($t)) {
                break;
            }
            $endExclusiveIdx--;
        }

        if ($startIdx >= $endExclusiveIdx) {
            return null;
        }

        $prevNonTrivia = null;
        for ($i = $startIdx; $i < $endExclusiveIdx; $i++) {
            $tok = $this->stream->tokenAt($i);
            if ($tok === null || TokenStream::isTrivia($tok)) {
                continue;
            }

            if ($tok->text === '(') {
                $pDepth = 1;
                $j = $i + 1;
                while ($j < $endExclusiveIdx && $pDepth > 0) {
                    $inner = $this->stream->tokenAt($j);
                    if ($inner !== null) {
                        if ($inner->text === '(') {
                            $pDepth++;
                        } elseif ($inner->text === ')') {
                            $pDepth--;
                        }
                    }
                    $j++;
                }
                if ($pDepth !== 0) {
                    return null;
                }
                $prevNonTrivia = $this->stream->tokenAt($j - 1);
                $i = $j - 1;

                continue;
            }

            if ($tok->text === '<') {
                $aDepth = 1;
                $j = $i + 1;
                while ($j < $endExclusiveIdx && $aDepth > 0) {
                    $inner = $this->stream->tokenAt($j);
                    if ($inner !== null) {
                        if ($inner->id === \T_BOOLEAN_AND || $inner->id === \T_BOOLEAN_OR || ($inner->id === \T_VARIABLE && $inner->text !== '$this')) {
                            return null;
                        }
                        if ($inner->text === '<') {
                            $aDepth++;
                        } elseif ($inner->id === \T_SR) {
                            $aDepth -= 2;
                        } elseif ($inner->text === '>') {
                            $aDepth--;
                        }
                    }
                    $j++;
                }
                if ($aDepth !== 0) {
                    return null;
                }
                $prevNonTrivia = $this->stream->tokenAt($j - 1);
                $i = $j - 1;

                continue;
            }

            $isLeadingNewOrClone = $i === $startIdx && ($tok->id === \T_NEW || $tok->id === \T_CLONE);
            $isMemberOp = $tok->id === \T_OBJECT_OPERATOR
                || $tok->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $tok->id === \T_DOUBLE_COLON;
            $afterMemberOp = $prevNonTrivia !== null && (
                $prevNonTrivia->id === \T_OBJECT_OPERATOR
                || $prevNonTrivia->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $prevNonTrivia->id === \T_DOUBLE_COLON
            );
            $isAllowedVar = $tok->id === \T_VARIABLE && ($i === $startIdx || $prevNonTrivia?->id === \T_CLONE);
            $isAllowedIdent = TokenStream::isNameToken($tok)
                || $tok->id === \T_STATIC
                || ($afterMemberOp && TokenStream::isIdentifierLike($tok));

            if (! $isLeadingNewOrClone && ! $isMemberOp && ! $isAllowedVar && ! $isAllowedIdent) {
                return null;
            }

            $prevNonTrivia = $tok;
        }

        return $this->resolveReceiverClassBefore($endExclusiveIdx, $depth + 1);
    }

    private function resolveReceiverClassBefore(int $opIdx, int $depth = 0): ?string
    {
        if ($depth > 16) {
            return null;
        }

        $prevIdx = TphpSyntax::previousSignificantIndex($this->stream, $opIdx);
        if ($prevIdx === null) {
            return null;
        }

        $prevTok = $this->stream->tokenAt($prevIdx);
        if ($prevTok === null) {
            return null;
        }

        if ($prevTok->id === \T_VARIABLE) {
            $beforeVar = TphpSyntax::previousSignificantToken($this->stream, $prevIdx);
            if (
                $beforeVar !== null
                && (
                    $beforeVar->id === \T_OBJECT_OPERATOR
                    || $beforeVar->id === \T_NULLSAFE_OBJECT_OPERATOR
                    || $beforeVar->id === \T_DOUBLE_COLON
                )
            ) {
                return null;
            }

            if ($prevTok->text === '$this') {
                return $this->currentClassFqcn;
            }

            return $this->localVarTypes[$prevTok->text] ?? null;
        }

        if ($prevTok->text === ')') {
            $openParenIdx = $this->findMatchingOpenParenBackwards($prevIdx);
            if ($openParenIdx === null) {
                return null;
            }

            $beforeOpenIdx = TphpSyntax::previousSignificantIndex($this->stream, $openParenIdx);
            $beforeOpenTok = $beforeOpenIdx !== null ? $this->stream->tokenAt($beforeOpenIdx) : null;

            $targetIdx = null;
            if ($beforeOpenIdx !== null && $beforeOpenTok !== null && ($beforeOpenTok->text === '>' || $beforeOpenTok->id === \T_SR)) {
                $openAngleIdx = $this->skipAnglesBackwards($beforeOpenIdx);
                if ($openAngleIdx !== null) {
                    $candIdx = TphpSyntax::previousSignificantIndex($this->stream, $openAngleIdx);
                    $candTok = $candIdx !== null ? $this->stream->tokenAt($candIdx) : null;
                    if ($candIdx !== null && $candTok !== null && (TokenStream::isNameToken($candTok) || TokenStream::isIdentifierLike($candTok))) {
                        $targetIdx = $candIdx;
                    }
                }
            } elseif ($beforeOpenIdx !== null && $beforeOpenTok !== null) {
                $beforeTargetTok = TphpSyntax::previousSignificantToken($this->stream, $beforeOpenIdx);
                $isMemberName = $beforeTargetTok !== null && (
                    $beforeTargetTok->id === \T_OBJECT_OPERATOR
                    || $beforeTargetTok->id === \T_NULLSAFE_OBJECT_OPERATOR
                    || $beforeTargetTok->id === \T_DOUBLE_COLON
                );
                if (TokenStream::isNameToken($beforeOpenTok) || ($isMemberName && TokenStream::isIdentifierLike($beforeOpenTok))) {
                    $targetIdx = $beforeOpenIdx;
                }
            }

            if ($targetIdx === null) {
                return $this->resolveExpressionSpanClass($openParenIdx + 1, $prevIdx, $depth + 1);
            }

            $targetTok = $this->stream->tokenAt($targetIdx);
            if ($targetTok === null) {
                return null;
            }

            $beforeTargetIdx = TphpSyntax::previousSignificantIndex($this->stream, $targetIdx);
            $beforeTargetTok = $beforeTargetIdx !== null ? $this->stream->tokenAt($beforeTargetIdx) : null;

            if ($beforeTargetTok?->id === \T_NEW) {
                return TokenStream::isNameToken($targetTok) ? $this->resolveClassName($targetTok->text) : null;
            }

            if ($beforeTargetIdx !== null && $beforeTargetTok?->id === \T_DOUBLE_COLON) {
                $clsIdx = TphpSyntax::previousSignificantIndex($this->stream, $beforeTargetIdx);
                $clsTok = $clsIdx !== null ? $this->stream->tokenAt($clsIdx) : null;
                if ($clsTok !== null && TokenStream::isNameToken($clsTok)) {
                    $clsFqcn = $this->resolveClassName($clsTok->text);

                    return $clsFqcn !== null ? $this->resolveMethodReturnClass($clsFqcn, $targetTok->text) : null;
                }

                return null;
            }

            if (
                $beforeTargetIdx !== null
                && ($beforeTargetTok?->id === \T_OBJECT_OPERATOR || $beforeTargetTok?->id === \T_NULLSAFE_OBJECT_OPERATOR)
            ) {
                $recvFqcn = $this->resolveReceiverClassBefore($beforeTargetIdx, $depth + 1);

                return $recvFqcn !== null ? $this->resolveMethodReturnClass($recvFqcn, $targetTok->text) : null;
            }

            if (TokenStream::isNameToken($targetTok)) {
                return $this->resolveFunctionReturnClass($targetTok->text);
            }

            return null;
        }

        if ($prevTok->text === '>' || $prevTok->id === \T_SR) {
            $openAngleIdx = $this->skipAnglesBackwards($prevIdx);
            if ($openAngleIdx === null) {
                return null;
            }
            $clsIdx = TphpSyntax::previousSignificantIndex($this->stream, $openAngleIdx);
            $clsTok = $clsIdx !== null ? $this->stream->tokenAt($clsIdx) : null;
            $beforeCls = $clsIdx !== null ? TphpSyntax::previousSignificantToken($this->stream, $clsIdx) : null;

            if ($beforeCls?->id === \T_NEW && $clsTok !== null && TokenStream::isNameToken($clsTok)) {
                return $this->resolveClassName($clsTok->text);
            }

            return null;
        }

        if (TokenStream::isNameToken($prevTok) || TokenStream::isIdentifierLike($prevTok)) {
            $beforeIdx = TphpSyntax::previousSignificantIndex($this->stream, $prevIdx);
            $beforeTok = $beforeIdx !== null ? $this->stream->tokenAt($beforeIdx) : null;

            if ($beforeTok?->id === \T_NEW && TokenStream::isNameToken($prevTok)) {
                return $this->resolveClassName($prevTok->text);
            }

            if ($beforeIdx !== null && ($beforeTok?->id === \T_OBJECT_OPERATOR || $beforeTok?->id === \T_NULLSAFE_OBJECT_OPERATOR)) {
                $recvFqcn = $this->resolveReceiverClassBefore($beforeIdx, $depth + 1);

                return $recvFqcn !== null ? $this->resolvePropertyClass($recvFqcn, $prevTok->text) : null;
            }

            if ($beforeIdx !== null && $beforeTok?->id === \T_DOUBLE_COLON) {
                $clsIdx = TphpSyntax::previousSignificantIndex($this->stream, $beforeIdx);
                $clsTok = $clsIdx !== null ? $this->stream->tokenAt($clsIdx) : null;
                if ($clsTok !== null && TokenStream::isNameToken($clsTok)) {
                    $clsFqcn = $this->resolveClassName($clsTok->text);
                    if ($clsFqcn !== null) {
                        $meta = $this->resolveClassMeta($clsFqcn);
                        if ($meta !== null && $meta['kind'] === 'enum') {
                            return $clsFqcn;
                        }
                    }
                }
            }
        }

        return null;
    }

    private function findMatchingOpenParenBackwards(int $closeParenIdx): ?int
    {
        $depth = 1;
        for ($i = $closeParenIdx - 1; $i >= 0; $i--) {
            $t = $this->stream->tokenAt($i);
            if ($t === null) {
                return null;
            }
            if ($t->text === ')') {
                $depth++;
            } elseif ($t->text === '(') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function skipAnglesBackwards(int $closeAngleIdx): ?int
    {
        $closeTok = $this->stream->tokenAt($closeAngleIdx);
        if ($closeTok === null) {
            return null;
        }

        $depth = $closeTok->id === \T_SR ? 2 : 1;
        for ($i = $closeAngleIdx - 1; $i >= 0; $i--) {
            $t = $this->stream->tokenAt($i);
            if ($t === null) {
                return null;
            }
            if ($t->id === \T_SR) {
                $depth += 2;
            } elseif ($t->text === '>') {
                $depth++;
            } elseif ($t->text === '<') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @return FuncSymbolMeta|null
     */
    private function resolveFunctionMeta(string $rawName): ?array
    {
        $lowerRaw = strtolower($rawName);
        /** @var list<string> $candidates */
        $candidates = [];

        if (str_starts_with($rawName, '\\')) {
            $candidates[] = ltrim($rawName, '\\');
        } elseif (str_starts_with($lowerRaw, 'namespace\\')) {
            $rest = substr($rawName, 10);
            $candidates[] = $this->namespace !== '' ? $this->namespace . '\\' . $rest : $rest;
        } elseif (! str_contains($rawName, '\\')) {
            if (isset($this->functionImports[$lowerRaw])) {
                $candidates[] = $this->functionImports[$lowerRaw];
            } else {
                if ($this->namespace !== '') {
                    $candidates[] = $this->namespace . '\\' . $rawName;
                }
                $candidates[] = $rawName;
            }
        } else {
            $candidates[] = HierarchySymbolScanner::resolveName($rawName, $this->namespace, $this->classImports);
        }

        foreach ($candidates as $candidate) {
            $lowerCand = strtolower($candidate);

            if (isset($this->sameFileSymbols['functions'][$lowerCand])) {
                return $this->sameFileSymbols['functions'][$lowerCand];
            }

            if (\function_exists($candidate)) {
                $rf = new ReflectionFunction($candidate);
                if ($rf->isInternal()) {
                    return null;
                }

                $fnFile = $rf->getFileName();
                if (\is_string($fnFile) && $fnFile !== '' && is_file($fnFile)) {
                    $symbols = $this->loadFileSymbols($fnFile);
                    if (isset($symbols['functions'][$lowerCand])) {
                        return $symbols['functions'][$lowerCand];
                    }
                }

                $doc = $rf->getDocComment();
                $tpls = \is_string($doc) ? self::extractDocblockTemplates($doc) : [];
                $counts = self::countTemplatesMap($tpls);

                return [
                    'minTemplates' => $counts['minTemplates'],
                    'maxTemplates' => $counts['maxTemplates'],
                    'isStatic' => false,
                    'returnClass' => self::reflectionTypeToClass($rf->getReturnType(), null, null),
                ];
            }

            $projectFn = $this->findFunctionInProjectFiles($lowerCand);
            if ($projectFn !== null) {
                return $projectFn;
            }
        }

        return null;
    }

    private function findClassFile(string $fqcn): ?string
    {
        $located = ComposerProjectIndex::locateClassFile($fqcn, $this->normalizedProjectRoot);
        if ($located !== null) {
            return $located;
        }

        if ($this->normalizedProjectRoot !== null) {
            $lowerFqcn = strtolower($fqcn);
            foreach (ComposerProjectIndex::listAutoloadFiles($this->normalizedProjectRoot) as $autoloadFile) {
                $symbols = $this->loadFileSymbols($autoloadFile);
                if (isset($symbols['classes'][$lowerFqcn])) {
                    return $autoloadFile;
                }
            }
        }

        return null;
    }

    /**
     * @return FuncSymbolMeta|null
     */
    private function findFunctionInProjectFiles(string $lowerFqcn): ?array
    {
        if ($this->normalizedProjectRoot === null) {
            return null;
        }

        foreach (ComposerProjectIndex::listAutoloadFiles($this->normalizedProjectRoot) as $file) {
            $symbols = $this->loadFileSymbols($file);
            if (isset($symbols['functions'][$lowerFqcn])) {
                return $symbols['functions'][$lowerFqcn];
            }
        }

        return null;
    }

    /**
     * @return FileSymbols
     */
    private function loadFileSymbols(string $filePath): array
    {
        $real = realpath($filePath);
        $norm = UriMapper::normalizePath($real !== false ? $real : $filePath);

        if ($norm === $this->normalizedFilePath) {
            return $this->sameFileSymbols;
        }

        if (isset($this->openBuffers[$norm])) {
            if (! isset($this->openBufferSymbols[$norm])) {
                $this->openBufferSymbols[$norm] = self::scanSymbolsFromStream(
                    TokenStream::fromSource($this->openBuffers[$norm], $norm),
                );
            }

            return $this->openBufferSymbols[$norm];
        }

        clearstatcache(true, $norm);
        $mtime = @filemtime($norm);
        $mtimeInt = $mtime !== false ? $mtime : 0;

        if (isset(self::$diskSymbolsCache[$norm]) && self::$diskSymbolsCache[$norm]['mtime'] === $mtimeInt) {
            return self::$diskSymbolsCache[$norm]['symbols'];
        }

        $src = @file_get_contents($norm);
        if ($src === false || $src === '') {
            /** @var FileSymbols $empty */
            $empty = ['classes' => [], 'functions' => []];
            self::$diskSymbolsCache[$norm] = ['mtime' => $mtimeInt, 'symbols' => $empty];

            return $empty;
        }

        $symbols = self::scanSymbolsFromStream(TokenStream::fromSource($src, $norm));
        self::$diskSymbolsCache[$norm] = ['mtime' => $mtimeInt, 'symbols' => $symbols];

        return $symbols;
    }

    /**
     * Scans a stream's classes, interfaces, traits, enums, methods, and functions
     * without moving the caller's stream cursor.
     *
     * @return FileSymbols
     */
    private static function scanSymbolsFromStream(TokenStream $stream): array
    {
        $cp = $stream->checkpoint();

        try {
            /** @var array<string, ClassSymbolMeta> $classes */
            $classes = [];
            /** @var array<string, FuncSymbolMeta> $functions */
            $functions = [];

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

                if ($tok->id === \T_ATTRIBUTE) {
                    $stream->skipAttributeGroups();

                    continue;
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

                if (isset(self::CLASSLIKE_KIND_MAP[$tok->id]) && TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                    $kind = self::CLASSLIKE_KIND_MAP[$tok->id];
                    $doc = TphpSyntax::findDeclarationDocblock($stream, $stream->index());
                    $stream->advance();
                    $stream->skipTrivia();

                    $nameTok = $stream->current();
                    if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                        continue;
                    }

                    $fqcn = $namespace !== '' ? $namespace . '\\' . $nameTok->text : $nameTok->text;
                    $lowerFqcn = strtolower($fqcn);
                    $stream->advance();

                    $tplMap = ($kind !== 'enum' && $doc !== null) ? self::extractDocblockTemplates($doc->text) : [];
                    $docMethods = $doc !== null ? self::extractDocblockMethods($doc->text) : [];

                    if ($stream->rawPeek()?->text === '<') {
                        if ($kind === 'enum') {
                            TphpSyntax::skipAngles($stream);
                        } else {
                            self::mergeTphpTemplatesFromStream($stream, $tplMap);
                        }
                    }
                    $counts = self::countTemplatesMap($tplMap);

                    $primaryCtorCp = null;
                    $stream->skipTrivia();
                    if ($kind === 'class' && $stream->currentText() === '(') {
                        $primaryCtorCp = $stream->checkpoint();
                        $stream->skipBalanced('(', ')');
                    }

                    $extendsParent = null;
                    /** @var list<string> $parents */
                    $parents = [];

                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $c = $stream->current();
                        if ($c === null || TokenStream::isOpenBrace($c)) {
                            break;
                        }

                        if ($c->id === \T_EXTENDS || $c->id === \T_IMPLEMENTS) {
                            $isExt = $c->id === \T_EXTENDS;
                            $stream->advance();
                            while (! $stream->eof()) {
                                $stream->skipTrivia();
                                $pTok = $stream->current();
                                if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                                    break;
                                }
                                $resolvedParent = HierarchySymbolScanner::resolveName($pTok->text, $namespace, $classImports);
                                if ($isExt && $extendsParent === null) {
                                    $extendsParent = $resolvedParent;
                                }
                                $parents[] = $resolvedParent;
                                $stream->advance();

                                if ($stream->rawPeek()?->text === '<') {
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

                    /** @var array<string, FuncSymbolMeta> $methods */
                    $methods = [];
                    /** @var array<string, string> $properties */
                    $properties = [];

                    if ($primaryCtorCp !== null) {
                        $bodyAnchorCp = $stream->checkpoint();
                        $stream->rollback($primaryCtorCp);
                        self::parsePromotedPropertiesFromParams(
                            $stream,
                            array_fill_keys(array_keys($tplMap), true),
                            $fqcn,
                            $extendsParent,
                            $namespace,
                            $classImports,
                            $properties,
                        );
                        $stream->rollback($bodyAnchorCp);
                    }

                    $hasMagicCall = false;
                    $hasMagicCallStatic = false;
                    $openBrace = $stream->current();
                    if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                        self::scanClassBodyMembers(
                            $stream,
                            $tplMap,
                            $fqcn,
                            $extendsParent,
                            $namespace,
                            $classImports,
                            $parents,
                            $methods,
                            $properties,
                            $hasMagicCall,
                            $hasMagicCallStatic,
                        );
                    }

                    $classes[$lowerFqcn] = [
                        'kind' => $kind,
                        'minTemplates' => $counts['minTemplates'],
                        'maxTemplates' => $counts['maxTemplates'],
                        'isInternal' => false,
                        'extendsParent' => $extendsParent,
                        'parents' => $parents,
                        'methods' => $methods,
                        'properties' => $properties,
                        'docMethods' => $docMethods,
                        'hasMagicCall' => $hasMagicCall,
                        'hasMagicCallStatic' => $hasMagicCallStatic,
                    ];

                    continue;
                }

                if ($tok->id === \T_FUNCTION) {
                    $fnIdx = $stream->index();
                    $nextSig = $stream->peekSignificant(1);
                    $afterAmp = ($nextSig !== null && $nextSig->text === '&') ? $stream->peekSignificant(2) : $nextSig;

                    if ($afterAmp !== null && TokenStream::isIdentifierLike($afterAmp)) {
                        $doc = $stream->findPrecedingDocblock($fnIdx);
                        $stream->advance();
                        $stream->skipTrivia();
                        if ($stream->currentText() === '&') {
                            $stream->advance();
                            $stream->skipTrivia();
                        }

                        $fnNameTok = $stream->current();
                        if ($fnNameTok !== null && TokenStream::isIdentifierLike($fnNameTok)) {
                            $fnFqcn = $namespace !== '' ? $namespace . '\\' . $fnNameTok->text : $fnNameTok->text;
                            $stream->advance();

                            $tplMap = $doc !== null ? self::extractDocblockTemplates($doc->text) : [];
                            if ($stream->rawPeek()?->text === '<') {
                                self::mergeTphpTemplatesFromStream($stream, $tplMap);
                            }
                            $counts = self::countTemplatesMap($tplMap);
                            $dummyProps = [];
                            $returnClass = self::consumeSignatureAndBodyExtractingReturnClass(
                                $stream,
                                $doc,
                                array_fill_keys(array_keys($tplMap), true),
                                null,
                                null,
                                $namespace,
                                $classImports,
                                false,
                                $dummyProps,
                            );
                            $functions[strtolower($fnFqcn)] = [
                                'minTemplates' => $counts['minTemplates'],
                                'maxTemplates' => $counts['maxTemplates'],
                                'isStatic' => false,
                                'returnClass' => $returnClass,
                            ];

                            continue;
                        }
                    }
                }

                if (TokenStream::isOpenBrace($tok)) {
                    $stream->skipBalanced('{', '}');

                    continue;
                }

                $stream->advance();
            }

            return ['classes' => $classes, 'functions' => $functions];
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * @param array<string, bool> $classTplMap
     * @param array<string, string> $classImports
     * @param list<string> $parents
     * @param array<string, FuncSymbolMeta> $methods
     * @param array<string, string> $properties
     */
    private static function scanClassBodyMembers(
        TokenStream $stream,
        array $classTplMap,
        string $declaringFqcn,
        ?string $extendsParent,
        string $namespace,
        array $classImports,
        array &$parents,
        array &$methods,
        array &$properties,
        bool &$hasMagicCall,
        bool &$hasMagicCallStatic,
    ): void {
        $stream->advance();
        $depth = 1;

        while (! $stream->eof() && $depth > 0) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $depth++;
                $stream->advance();

                continue;
            }
            if (TokenStream::isCloseBrace($tok)) {
                $depth--;
                $stream->advance();

                continue;
            }

            if ($depth === 1 && $tok->id === \T_USE) {
                $stream->advance();
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $tTok = $stream->current();
                    if ($tTok !== null && TokenStream::isNameToken($tTok)) {
                        $parents[] = HierarchySymbolScanner::resolveName($tTok->text, $namespace, $classImports);
                        $stream->advance();
                        if ($stream->rawPeek()?->text === '<') {
                            TphpSyntax::skipAngles($stream);
                        }
                        $stream->skipTrivia();
                        if ($stream->currentText() === ',') {
                            $stream->advance();

                            continue;
                        }
                    }

                    break;
                }
                $stream->skipTrivia();
                $afterUse = $stream->current();
                if ($afterUse !== null && TokenStream::isOpenBrace($afterUse)) {
                    $stream->skipBalanced('{', '}');
                } elseif ($stream->currentText() === ';') {
                    $stream->advance();
                }

                continue;
            }

            if ($depth === 1 && TphpSyntax::isModifierToken($tok) && $stream->rawPeek(1)?->text !== '-') {
                $memberIdx = $stream->index();
                $isStatic = false;
                while (true) {
                    $mTok = $stream->current();
                    if ($mTok === null || ! TphpSyntax::isModifierToken($mTok) || $stream->rawPeek(1)?->text === '-') {
                        break;
                    }
                    if ($mTok->id === \T_STATIC) {
                        $isStatic = true;
                    }
                    $stream->advance();
                    $stream->skipTrivia();
                    TphpSyntax::skipAsymmetricVisibilityParens($stream);
                }

                $afterMods = $stream->current();
                if ($afterMods === null) {
                    break;
                }

                if ($afterMods->id === \T_FUNCTION) {
                    self::parseClassMethodMeta(
                        $stream,
                        $memberIdx,
                        $isStatic,
                        $classTplMap,
                        $declaringFqcn,
                        $extendsParent,
                        $namespace,
                        $classImports,
                        $methods,
                        $properties,
                        $hasMagicCall,
                        $hasMagicCallStatic,
                    );

                    continue;
                }

                if ($afterMods->id !== \T_CONST) {
                    self::parsePropertyMetaIntoMap(
                        $stream,
                        $memberIdx,
                        $classTplMap,
                        $declaringFqcn,
                        $extendsParent,
                        $namespace,
                        $classImports,
                        $properties,
                    );

                    continue;
                }

                self::skipMemberToEnd($stream);

                continue;
            }

            if ($depth === 1 && $tok->id === \T_FUNCTION) {
                self::parseClassMethodMeta(
                    $stream,
                    $stream->index(),
                    false,
                    $classTplMap,
                    $declaringFqcn,
                    $extendsParent,
                    $namespace,
                    $classImports,
                    $methods,
                    $properties,
                    $hasMagicCall,
                    $hasMagicCallStatic,
                );

                continue;
            }

            $stream->advance();
        }
    }

    /**
     * @param array<string, bool> $classTplMap
     * @param array<string, string> $classImports
     * @param array<string, FuncSymbolMeta> $methods
     * @param array<string, string> $properties
     */
    private static function parseClassMethodMeta(
        TokenStream $stream,
        int $docSearchIdx,
        bool $isStatic,
        array $classTplMap,
        string $declaringFqcn,
        ?string $extendsParent,
        string $namespace,
        array $classImports,
        array &$methods,
        array &$properties,
        bool &$hasMagicCall,
        bool &$hasMagicCallStatic,
    ): void {
        $doc = $stream->findPrecedingDocblock($docSearchIdx);
        $stream->advance();
        $stream->skipTrivia();
        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $methodLower = strtolower($nameTok->text);
        if ($methodLower === '__callstatic') {
            $hasMagicCallStatic = true;
        } elseif ($methodLower === '__call') {
            $hasMagicCall = true;
        }
        $stream->advance();

        $ownTplMap = $doc !== null ? self::extractDocblockTemplates($doc->text) : [];
        if ($stream->rawPeek()?->text === '<') {
            self::mergeTphpTemplatesFromStream($stream, $ownTplMap);
        }

        $sigStartIdx = $stream->index();
        $allTplNames = array_fill_keys(array_keys($ownTplMap + $classTplMap), true);
        $returnClass = self::consumeSignatureAndBodyExtractingReturnClass(
            $stream,
            $doc,
            $allTplNames,
            $declaringFqcn,
            $extendsParent,
            $namespace,
            $classImports,
            $methodLower === '__construct',
            $properties,
        );
        $methodEndIdx = $stream->index();

        $effectiveTplMap = $ownTplMap;
        if ($isStatic && $classTplMap !== []) {
            $unshadowedClassTpls = array_diff_key($classTplMap, $ownTplMap);
            if (
                $unshadowedClassTpls !== []
                && self::methodReferencesAnyTemplate($stream, $sigStartIdx, $methodEndIdx, $doc?->text, $unshadowedClassTpls)
            ) {
                $effectiveTplMap = $ownTplMap + $classTplMap;
            }
        }

        $counts = self::countTemplatesMap($effectiveTplMap);
        $methods[$methodLower] = [
            'minTemplates' => $counts['minTemplates'],
            'maxTemplates' => $counts['maxTemplates'],
            'isStatic' => $isStatic,
            'returnClass' => $returnClass,
        ];
    }

    /**
     * @param array<string, bool> $classTplMap
     * @param array<string, string> $classImports
     * @param array<string, string> $properties
     */
    private static function parsePropertyMetaIntoMap(
        TokenStream $stream,
        int $docSearchIdx,
        array $classTplMap,
        string $declaringFqcn,
        ?string $extendsParent,
        string $namespace,
        array $classImports,
        array &$properties,
    ): void {
        $doc = $stream->findPrecedingDocblock($docSearchIdx);
        $tplNames = array_fill_keys(array_keys($classTplMap), true);
        $propClass = null;

        if ($stream->current()?->id !== \T_VARIABLE) {
            try {
                $parsed = TypeParser::parse($stream, $tplNames, [], true, false, true);
                if ($parsed !== null) {
                    $propClass = self::resolveSingleClassFromPhpDoc(
                        $parsed->phpDocType,
                        $tplNames,
                        [],
                        $declaringFqcn,
                        $extendsParent,
                        $namespace,
                        $classImports,
                        allowSelfSentinel: true,
                    );
                }
            } catch (TranspileError) {
                $propClass = null;
            }
            $stream->skipTrivia();
        }

        if ($propClass === null && $doc !== null) {
            $varDocType = self::extractVarTypeFromDocblock($doc->text);
            if ($varDocType !== null) {
                $propClass = self::resolveSingleClassFromPhpDoc(
                    $varDocType,
                    $tplNames,
                    [],
                    $declaringFqcn,
                    $extendsParent,
                    $namespace,
                    $classImports,
                    allowSelfSentinel: true,
                );
            }
        }

        $varTok = $stream->current();
        if ($varTok !== null && $varTok->id === \T_VARIABLE && $propClass !== null) {
            $properties[ltrim($varTok->text, '$')] = $propClass;
        }

        $beforeSkip = $stream->index();
        self::skipMemberToEnd($stream);
        if ($stream->index() === $beforeSkip && ! $stream->eof()) {
            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $allTplNames
     * @param array<string, string> $classImports
     * @param array<string, string> $properties
     */
    private static function consumeSignatureAndBodyExtractingReturnClass(
        TokenStream $stream,
        ?PhpToken $doc,
        array $allTplNames,
        ?string $declaringFqcn,
        ?string $extendsParent,
        string $namespace,
        array $classImports,
        bool $capturePromotedProps,
        array &$properties,
    ): ?string {
        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            if ($capturePromotedProps) {
                self::parsePromotedPropertiesFromParams(
                    $stream,
                    $allTplNames,
                    $declaringFqcn,
                    $extendsParent,
                    $namespace,
                    $classImports,
                    $properties,
                );
            } else {
                $stream->skipBalanced('(', ')');
            }
        }

        $returnClass = null;
        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();

            try {
                $retType = TypeParser::parse($stream, $allTplNames, [], false, true, true);
                if ($retType !== null) {
                    $returnClass = self::resolveSingleClassFromPhpDoc(
                        $retType->phpDocType,
                        $allTplNames,
                        [],
                        $declaringFqcn,
                        $extendsParent,
                        $namespace,
                        $classImports,
                        allowSelfSentinel: true,
                    );
                }
            } catch (TranspileError) {
                $returnClass = null;
            }
        }

        if ($returnClass === null && $doc !== null) {
            $docRetType = self::extractReturnTypeFromDocblock($doc->text);
            if ($docRetType !== null) {
                $returnClass = self::resolveSingleClassFromPhpDoc(
                    $docRetType,
                    $allTplNames,
                    [],
                    $declaringFqcn,
                    $extendsParent,
                    $namespace,
                    $classImports,
                    allowSelfSentinel: true,
                );
            }
        }

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return $returnClass;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $stream->skipBalanced('{', '}');

                return $returnClass;
            }
            if ($tok->text === ';') {
                $stream->advance();

                return $returnClass;
            }
            if ($tok->text === '(') {
                $stream->skipBalanced('(', ')');

                continue;
            }
            if ($tok->text === '[') {
                $stream->skipBalanced('[', ']');

                continue;
            }
            $stream->advance();
        }

        return $returnClass;
    }

    /**
     * @param array<string, true> $allTplNames
     * @param array<string, string> $classImports
     * @param array<string, string> $properties
     */
    private static function parsePromotedPropertiesFromParams(
        TokenStream $stream,
        array $allTplNames,
        ?string $declaringFqcn,
        ?string $extendsParent,
        string $namespace,
        array $classImports,
        array &$properties,
    ): void {
        $stream->advance();

        while (! $stream->eof()) {
            $stream->skipAttributeGroups();
            $stream->skipTrivia();
            if ($stream->currentText() === ')') {
                $stream->advance();

                return;
            }

            $isPromoted = false;
            while (($m = $stream->current()) !== null && TphpSyntax::isModifierToken($m) && ! TphpSyntax::startsHyphenatedType($stream)) {
                $isPromoted = true;
                $stream->advance();
                $stream->skipTrivia();
                TphpSyntax::skipAsymmetricVisibilityParens($stream);
            }

            $paramClass = null;
            if ($isPromoted) {
                $curr = $stream->current();
                if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                    try {
                        $parsed = TypeParser::parse($stream, $allTplNames, [], true, false, true);
                        if ($parsed !== null) {
                            $paramClass = self::resolveSingleClassFromPhpDoc(
                                $parsed->phpDocType,
                                $allTplNames,
                                [],
                                $declaringFqcn,
                                $extendsParent,
                                $namespace,
                                $classImports,
                                allowSelfSentinel: true,
                            );
                        }
                    } catch (TranspileError) {
                        $paramClass = null;
                    }
                    $stream->skipTrivia();
                }

                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                if ($stream->currentId() === \T_ELLIPSIS) {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                $varTok = $stream->current();
                if ($varTok !== null && $varTok->id === \T_VARIABLE) {
                    if ($paramClass !== null) {
                        $properties[ltrim($varTok->text, '$')] = $paramClass;
                    }
                    $stream->advance();
                }
            }

            $paren = 0;
            $bracket = 0;
            $brace = 0;
            while (! $stream->eof()) {
                $t = $stream->current();
                if ($t === null) {
                    return;
                }
                if ($t->text === '(') {
                    $paren++;
                } elseif ($t->text === ')') {
                    if ($paren === 0 && $bracket === 0 && $brace === 0) {
                        $stream->advance();

                        return;
                    }
                    if ($paren > 0) {
                        $paren--;
                    }
                } elseif ($t->text === '[') {
                    $bracket++;
                } elseif ($t->text === ']' && $bracket > 0) {
                    $bracket--;
                } elseif (TokenStream::isOpenBrace($t)) {
                    $brace++;
                } elseif (TokenStream::isCloseBrace($t) && $brace > 0) {
                    $brace--;
                } elseif ($t->text === ',' && $paren === 0 && $bracket === 0 && $brace === 0) {
                    $stream->advance();

                    break;
                }
                $stream->advance();
            }
        }
    }

    private static function skipMemberToEnd(TokenStream $stream): void
    {
        $seenEquals = false;
        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->text === ';') {
                $stream->advance();

                return;
            }
            if ($t->text === '=') {
                $seenEquals = true;
                $stream->advance();

                continue;
            }
            if ($t->text === '(') {
                $stream->skipBalanced('(', ')');

                continue;
            }
            if ($t->text === '[') {
                $stream->skipBalanced('[', ']');

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals) {
                $stream->skipBalanced('{', '}');

                return;
            }
            if (TokenStream::isOpenBrace($t)) {
                $stream->skipBalanced('{', '}');

                continue;
            }
            $stream->advance();
        }
    }

    /**
     * @param ReflectionClass<object> $ref
     *
     * @return ClassSymbolMeta
     */
    private static function inspectClassReflectionFallback(ReflectionClass $ref): array
    {
        $doc = $ref->getDocComment();
        $tplMap = (! $ref->isEnum() && \is_string($doc)) ? self::extractDocblockTemplates($doc) : [];
        $counts = self::countTemplatesMap($tplMap);
        $docMethods = \is_string($doc) ? self::extractDocblockMethods($doc) : [];

        /** @var list<string> $parents */
        $parents = [];
        $parentCls = $ref->getParentClass();
        $extendsParent = $parentCls !== false ? $parentCls->getName() : null;
        if ($extendsParent !== null) {
            $parents[] = $extendsParent;
        }
        foreach ($ref->getInterfaceNames() as $iface) {
            $parents[] = $iface;
        }
        foreach ($ref->getTraitNames() as $trait) {
            $parents[] = $trait;
        }

        /** @var array<string, string> $properties */
        $properties = [];
        foreach ($ref->getProperties() as $p) {
            if ($p->getDeclaringClass()->getName() !== $ref->getName()) {
                continue;
            }
            $pClass = self::reflectionTypeToClass($p->getType(), $ref->getName(), $extendsParent);
            if ($pClass !== null) {
                $properties[$p->getName()] = $pClass;
            }
        }

        /** @var array<string, FuncSymbolMeta> $methods */
        $methods = [];
        $hasMagicCall = false;
        $hasMagicCallStatic = false;
        foreach ($ref->getMethods() as $m) {
            if ($m->getDeclaringClass()->getName() !== $ref->getName()) {
                continue;
            }
            $mLower = strtolower($m->getName());
            if ($mLower === '__callstatic') {
                $hasMagicCallStatic = true;
            } elseif ($mLower === '__call') {
                $hasMagicCall = true;
            }
            $mDoc = $m->getDocComment();
            $mTpl = \is_string($mDoc) ? self::extractDocblockTemplates($mDoc) : [];
            if ($m->isStatic() && $tplMap !== [] && \is_string($mDoc)) {
                $unshadowed = array_diff_key($tplMap, $mTpl);
                if ($unshadowed !== [] && self::docblockReferencesAnyTemplate($mDoc, $unshadowed)) {
                    $mTpl += $tplMap;
                }
            }
            $mCounts = self::countTemplatesMap($mTpl);
            $methods[$mLower] = [
                'minTemplates' => $mCounts['minTemplates'],
                'maxTemplates' => $mCounts['maxTemplates'],
                'isStatic' => $m->isStatic(),
                'returnClass' => self::reflectionTypeToClass($m->getReturnType(), $ref->getName(), $extendsParent),
            ];
        }

        return [
            'kind' => $ref->isInterface() ? 'interface' : ($ref->isTrait() ? 'trait' : ($ref->isEnum() ? 'enum' : 'class')),
            'minTemplates' => $counts['minTemplates'],
            'maxTemplates' => $counts['maxTemplates'],
            'isInternal' => false,
            'extendsParent' => $extendsParent,
            'parents' => $parents,
            'methods' => $methods,
            'properties' => $properties,
            'docMethods' => $docMethods,
            'hasMagicCall' => $hasMagicCall,
            'hasMagicCallStatic' => $hasMagicCallStatic,
        ];
    }

    /**
     * Parses `@template` / `@template-covariant` / `@template-contravariant` (plus `@phpstan-` / `@psalm-` aliases)
     * into `name => hasDefault` without regexes.
     *
     * @return array<string, bool>
     */
    private static function extractDocblockTemplates(string $docText): array
    {
        /** @var array<string, bool> $found */
        $found = [];

        foreach (TphpSyntax::extractNormalizedDocTags($docText) as $entry) {
            $tagName = $entry['tag'];
            if (
                $tagName !== '@template'
                && $tagName !== '@template-covariant'
                && $tagName !== '@template-contravariant'
            ) {
                continue;
            }

            $rest = $entry['body'];
            $nameEnd = 0;
            $restLen = \strlen($rest);
            while ($nameEnd < $restLen && (ctype_alnum($rest[$nameEnd]) || $rest[$nameEnd] === '_' || \ord($rest[$nameEnd]) >= 128)) {
                $nameEnd++;
            }
            if ($nameEnd === 0) {
                continue;
            }

            $tName = substr($rest, 0, $nameEnd);
            $afterName = substr($rest, $nameEnd);
            $hasDefault = self::hasTopLevelEquals($afterName);
            $found[$tName] = $hasDefault || ($found[$tName] ?? false);
        }

        return $found;
    }

    /**
     * Extracts declared `@method` names from a class docblock without regexes.
     *
     * @return array<string, true>
     */
    private static function extractDocblockMethods(string $docText): array
    {
        /** @var array<string, true> $methods */
        $methods = [];

        foreach (TphpSyntax::extractNormalizedDocTags($docText) as $entry) {
            if ($entry['tag'] !== '@method') {
                continue;
            }

            $methodName = self::extractMethodNameFromTagBody($entry['body']);
            if ($methodName !== null) {
                $methods[strtolower($methodName)] = true;
            }
        }

        return $methods;
    }

    private static function extractMethodNameFromTagBody(string $body): ?string
    {
        $len = \strlen($body);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }
            if ($ch === '{') {
                $brace++;

                continue;
            }
            if ($ch === '}' && $brace > 0) {
                $brace--;

                continue;
            }
            if ($ch === '[') {
                $bracket++;

                continue;
            }
            if ($ch === ']' && $bracket > 0) {
                $bracket--;

                continue;
            }
            if ($ch === '<') {
                $angle++;

                continue;
            }
            if ($ch === '>' && $angle > 0) {
                $angle--;

                continue;
            }
            if ($ch === '(' && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                $closeIdx = self::findMatchingParen($body, $i);
                $afterClose = $closeIdx !== null ? ltrim(substr($body, $closeIdx + 1)) : '';
                if (str_starts_with($afterClose, ':')) {
                    $paren++;

                    continue;
                }

                $pos = $i - 1;
                while ($pos >= 0 && ($body[$pos] === ' ' || $body[$pos] === "\t")) {
                    $pos--;
                }
                if ($pos >= 0 && $body[$pos] === '>') {
                    $aDepth = 1;
                    $pos--;
                    while ($pos >= 0 && $aDepth > 0) {
                        if ($body[$pos] === '>') {
                            $aDepth++;
                        } elseif ($body[$pos] === '<') {
                            $aDepth--;
                        }
                        $pos--;
                    }
                    while ($pos >= 0 && ($body[$pos] === ' ' || $body[$pos] === "\t")) {
                        $pos--;
                    }
                }

                $end = $pos + 1;
                while ($pos >= 0 && (ctype_alnum($body[$pos]) || $body[$pos] === '_' || \ord($body[$pos]) >= 128)) {
                    $pos--;
                }
                $start = $pos + 1;
                if ($end > $start) {
                    return substr($body, $start, $end - $start);
                }
            } elseif ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            }
        }

        return null;
    }

    private static function findMatchingParen(string $text, int $openIdx): ?int
    {
        $len = \strlen($text);
        $depth = 0;
        $inQuote = null;

        for ($i = $openIdx; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private static function hasTopLevelEquals(string $text): bool
    {
        $len = \strlen($text);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            } elseif ($ch === '{') {
                $brace++;
            } elseif ($ch === '}' && $brace > 0) {
                $brace--;
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($ch === '<') {
                $angle++;
            } elseif ($ch === '>' && $angle > 0) {
                $angle--;
            } elseif ($ch === '=' && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $targetNames
     */
    private static function methodReferencesAnyTemplate(
        TokenStream $stream,
        int $startIdx,
        int $endIdx,
        ?string $docText,
        array $targetNames,
    ): bool {
        if ($docText !== null && self::docblockReferencesAnyTemplate($docText, $targetNames)) {
            return true;
        }

        for ($i = $startIdx; $i < $endIdx; $i++) {
            $tok = $stream->tokenAt($i);
            if ($tok === null) {
                continue;
            }

            if ($tok->id === \T_DOC_COMMENT && self::docblockReferencesAnyTemplate($tok->text, $targetNames)) {
                return true;
            }

            if ($tok->id !== \T_STRING || ! isset($targetNames[$tok->text])) {
                continue;
            }

            $prev = TphpSyntax::previousSignificantToken($stream, $i);
            if ($prev !== null && isset(self::NON_TEMPLATE_REF_PREV_TOKENS[$prev->id])) {
                continue;
            }

            $nextIsColon = false;
            for ($j = $i + 1; $j < $endIdx; $j++) {
                $nt = $stream->tokenAt($j);
                if ($nt === null || TokenStream::isTrivia($nt)) {
                    continue;
                }
                $nextIsColon = $nt->text === ':';

                break;
            }

            if (! $nextIsColon) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $targetNames
     */
    private static function docblockReferencesAnyTemplate(string $docText, array $targetNames): bool
    {
        if (! str_contains($docText, '@')) {
            return false;
        }

        foreach (TphpSyntax::extractNormalizedDocTags($docText) as $entry) {
            $tag = $entry['tag'];
            if ($tag === '@template' || $tag === '@template-covariant' || $tag === '@template-contravariant') {
                continue;
            }
            if ($entry['body'] !== '' && self::phpDocContainsAnyIdentifier($entry['body'], $targetNames)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $targetNames
     */
    private static function phpDocContainsAnyIdentifier(string $phpDoc, array $targetNames): bool
    {
        foreach (TphpSyntax::extractPhpDocTypeIdentifiers($phpDoc) as $ident) {
            if (isset($targetNames[$ident])) {
                return true;
            }
        }

        return false;
    }

    private function resolveSingleClassInCurrentScope(string $phpDocType): ?string
    {
        return self::resolveSingleClassFromPhpDoc(
            $phpDocType,
            $this->templates,
            $this->scopeAliases,
            $this->currentClassFqcn,
            $this->currentClassExtends,
            $this->namespace,
            $this->classImports,
            allowSelfSentinel: false,
        );
    }

    /**
     * @param array<string, true> $templates
     * @param ScopeAliases $aliases
     * @param array<string, string> $classImports
     */
    private static function resolveSingleClassFromPhpDoc(
        string $phpDocType,
        array $templates,
        array $aliases,
        ?string $declaringFqcn,
        ?string $extendsParent,
        string $namespace,
        array $classImports,
        bool $allowSelfSentinel,
    ): ?string {
        $base = self::extractBareSingleClassToken($phpDocType);
        if ($base === null) {
            return null;
        }

        if ($base === '$self') {
            return $allowSelfSentinel ? '$self' : $declaringFqcn;
        }
        if ($base === 'self') {
            return $declaringFqcn;
        }
        if ($base === 'parent') {
            return $extendsParent;
        }

        if (isset($templates[$base]) || \array_key_exists($base, $aliases)) {
            return null;
        }

        if (str_starts_with($base, '\\')) {
            return ltrim($base, '\\');
        }

        if (str_starts_with(strtolower($base), 'namespace\\')) {
            $rest = substr($base, 10);

            return $namespace !== '' ? $namespace . '\\' . $rest : $rest;
        }

        return HierarchySymbolScanner::resolveName($base, $namespace, $classImports);
    }

    private static function extractBareSingleClassToken(string $phpDocType): ?string
    {
        $s = TphpSyntax::unwrapOuterParens(trim($phpDocType));
        if ($s === '') {
            return null;
        }

        /** @var list<string> $parts */
        $parts = [];
        $len = \strlen($s);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;
        $start = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            } elseif ($ch === '{') {
                $brace++;
            } elseif ($ch === '}' && $brace > 0) {
                $brace--;
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($ch === '<') {
                $angle++;
            } elseif ($ch === '>' && $angle > 0) {
                $angle--;
            } elseif ($ch === '|' && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                $part = trim(substr($s, $start, $i - $start));
                if ($part !== '' && strtolower($part) !== 'null') {
                    $parts[] = $part;
                }
                $start = $i + 1;
            }
        }

        $tail = trim(substr($s, $start));
        if ($tail !== '' && strtolower($tail) !== 'null') {
            $parts[] = $tail;
        }

        if (\count($parts) !== 1) {
            return null;
        }

        $single = ltrim($parts[0], '?');
        $single = TphpSyntax::unwrapOuterParens(trim($single));
        if ($single === '') {
            return null;
        }

        $anglePos = strpos($single, '<');
        if ($anglePos !== false) {
            if (! str_ends_with($single, '>')) {
                return null;
            }
            $base = trim(substr($single, 0, $anglePos));
        } else {
            $base = $single;
        }

        $lower = strtolower($base);
        if ($lower === '$this' || $lower === 'static') {
            return '$self';
        }
        if ($lower === 'self') {
            return 'self';
        }
        if ($lower === 'parent') {
            return 'parent';
        }
        if (isset(self::BUILTIN_TYPE_CONSTRUCTORS[$lower])) {
            return null;
        }

        $baseLen = \strlen($base);
        if ($baseLen === 0) {
            return null;
        }
        for ($i = 0; $i < $baseLen; $i++) {
            $c = $base[$i];
            if (! (ctype_alnum($c) || $c === '_' || $c === '\\' || \ord($c) >= 128)) {
                return null;
            }
        }

        return $base;
    }

    private static function extractReturnTypeFromDocblock(string $docText): ?string
    {
        foreach (TphpSyntax::extractNormalizedDocTags($docText) as $entry) {
            if ($entry['tag'] === '@return' && $entry['body'] !== '') {
                return self::extractLeadingTypeFromTagBody($entry['body']);
            }
        }

        return null;
    }

    private static function extractVarTypeFromDocblock(string $docText): ?string
    {
        foreach (TphpSyntax::extractNormalizedDocTags($docText) as $entry) {
            if ($entry['tag'] === '@var' && $entry['body'] !== '') {
                return self::extractLeadingTypeFromTagBody($entry['body']);
            }
        }

        return null;
    }

    private static function extractLeadingTypeFromTagBody(string $body): ?string
    {
        $body = ltrim($body);
        $len = \strlen($body);
        if ($len === 0) {
            return null;
        }

        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
            } elseif ($ch === '(') {
                $paren++;
            } elseif ($ch === ')' && $paren > 0) {
                $paren--;
            } elseif ($ch === '{') {
                $brace++;
            } elseif ($ch === '}' && $brace > 0) {
                $brace--;
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($ch === '<') {
                $angle++;
            } elseif ($ch === '>' && $angle > 0) {
                $angle--;
            } elseif (($ch === ' ' || $ch === "\t") && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                $prev = $i > 0 ? $body[$i - 1] : '';
                $nextIdx = $i;
                while ($nextIdx < $len && ($body[$nextIdx] === ' ' || $body[$nextIdx] === "\t")) {
                    $nextIdx++;
                }
                $next = $nextIdx < $len ? $body[$nextIdx] : '';
                if ($prev === '|' || $prev === '&' || $next === '|' || $next === '&') {
                    $i = $nextIdx - 1;

                    continue;
                }

                return trim(substr($body, 0, $i));
            }
        }

        return trim($body);
    }

    private static function reflectionTypeToClass(
        ?\ReflectionType $type,
        ?string $declaringFqcn,
        ?string $extendsParent,
    ): ?string {
        if (! ($type instanceof ReflectionNamedType) || $type->isBuiltin()) {
            return null;
        }

        $name = $type->getName();
        $lower = strtolower($name);
        if ($lower === 'static') {
            return '$self';
        }
        if ($lower === 'self') {
            return $declaringFqcn;
        }
        if ($lower === 'parent') {
            return $extendsParent;
        }

        return ltrim($name, '\\');
    }

    /**
     * @param array<string, bool> $tplMap
     *
     * @return FuncSymbolMeta
     */
    private static function countTemplatesMap(
        array $tplMap,
        bool $isStatic = false,
        ?string $returnClass = null,
    ): array {
        $max = \count($tplMap);
        $min = 0;
        foreach ($tplMap as $hasDefault) {
            if (! $hasDefault) {
                $min++;
            }
        }

        return [
            'minTemplates' => $min,
            'maxTemplates' => $max,
            'isStatic' => $isStatic,
            'returnClass' => $returnClass,
        ];
    }

    /**
     * @param array<string, bool> $tplMap
     */
    private static function mergeTphpTemplatesFromStream(TokenStream $stream, array &$tplMap): void
    {
        if ($stream->currentText() !== '<') {
            return;
        }

        $stream->advance();
        $depth = 1;
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $expectName = true;
        $currentName = null;
        $currentHasDefault = false;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if ($tok->text === '(') {
                $paren++;
                $stream->advance();

                continue;
            }
            if ($tok->text === ')' && $paren > 0) {
                $paren--;
                $stream->advance();

                continue;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $brace++;
                $stream->advance();

                continue;
            }
            if (TokenStream::isCloseBrace($tok) && $brace > 0) {
                $brace--;
                $stream->advance();

                continue;
            }
            if ($tok->text === '[') {
                $bracket++;
                $stream->advance();

                continue;
            }
            if ($tok->text === ']' && $bracket > 0) {
                $bracket--;
                $stream->advance();

                continue;
            }

            if ($paren === 0 && $brace === 0 && $bracket === 0) {
                if ($tok->text === '<') {
                    $depth++;
                    $stream->advance();

                    continue;
                }
                if ($stream->isClosingAngle()) {
                    $stream->consumeClosingAngle();
                    $depth--;
                    if ($depth === 0) {
                        if ($currentName !== null) {
                            $tplMap[$currentName] = $currentHasDefault || ($tplMap[$currentName] ?? false);
                        }

                        return;
                    }

                    continue;
                }
            }

            if ($depth === 1 && $paren === 0 && $brace === 0 && $bracket === 0) {
                if ($tok->text === ',') {
                    if ($currentName !== null) {
                        $tplMap[$currentName] = $currentHasDefault || ($tplMap[$currentName] ?? false);
                    }
                    $currentName = null;
                    $currentHasDefault = false;
                    $expectName = true;
                    $stream->advance();

                    continue;
                }
                if ($tok->text === '=' && $currentName !== null) {
                    $currentHasDefault = true;
                    $stream->advance();

                    continue;
                }
                if ($expectName && TokenStream::isIdentifierLike($tok)) {
                    $lower = strtolower($tok->text);
                    if ($lower !== 'covariant' && $lower !== 'contravariant') {
                        $currentName = $tok->text;
                        $expectName = false;
                    }
                    $stream->advance();

                    continue;
                }
            }

            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $templates
     */
    private function collectHeaderTemplateNamesInto(TokenStream $stream, array &$templates): void
    {
        if ($stream->currentText() !== '<') {
            return;
        }

        $stream->advance();
        $depth = 1;
        $expectName = true;

        while (! $stream->eof() && $depth > 0) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }
            if ($tok->text === '<') {
                $depth++;
                $stream->advance();

                continue;
            }
            if ($stream->isClosingAngle()) {
                $stream->consumeClosingAngle();
                $depth--;
                if ($depth === 1) {
                    $expectName = false;
                }

                continue;
            }
            if ($depth === 1) {
                if ($tok->text === ',') {
                    $expectName = true;
                    $stream->advance();

                    continue;
                }
                if ($expectName && TokenStream::isIdentifierLike($tok)) {
                    $lower = strtolower($tok->text);
                    if ($lower !== 'covariant' && $lower !== 'contravariant') {
                        $templates[$tok->text] = true;
                        $expectName = false;
                    }
                }
            }
            $stream->advance();
        }
    }

    /**
     * @param ScopeAliases $baseAliases
     *
     * @return ScopeAliases
     */
    private function prescanCallableBodyAliases(array $baseAliases): array
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            $stream->skipTrivia();
            if ($stream->currentText() === '(' && ! $stream->skipBalanced('(', ')')) {
                return $baseAliases;
            }
            $stream->skipTrivia();
            if ($stream->currentId() === \T_USE) {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '(' && ! $stream->skipBalanced('(', ')')) {
                    return $baseAliases;
                }
            }
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $stream->advance();
                $stream->skipTrivia();

                try {
                    TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, true, true);
                } catch (TranspileError) {
                    return $baseAliases;
                }
            }
            $stream->skipTrivia();
            $mutTok = $stream->current();
            if ($mutTok !== null && TokenStream::isIdentifierLike($mutTok) && strtolower($mutTok->text) === 'mutates') {
                $stream->advance();
                $stream->skipTrivia();

                try {
                    if ($stream->currentText() === '<') {
                        TypeParser::parseGenericArgumentList($stream, $this->templates, $this->dummyAliasNatives, false, true);
                    } else {
                        TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, true, true);
                    }
                } catch (TranspileError) {
                    return $baseAliases;
                }
            }
            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                return $this->prescanScopeAliases($baseAliases);
            }

            return $baseAliases;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * @param ScopeAliases $baseAliases
     *
     * @return ScopeAliases
     */
    private function prescanScopeAliases(array $baseAliases): array
    {
        $stream = $this->stream;
        $aliases = $baseAliases;
        $atStmtStart = true;

        $stream->advance();
        $depth = 1;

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

            if ($depth === 1 && $atStmtStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type' && TphpSyntax::isTypeAliasDeclarationStart($stream)) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $nameTok = $stream->current();
                    if ($nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
                        $aliasName = $nameTok->text;
                        $stream->advance();
                        $stream->skipTrivia();
                        if ($stream->currentText() === '<') {
                            $tplMap = [];
                            self::mergeTphpTemplatesFromStream($stream, $tplMap);
                            $counts = self::countTemplatesMap($tplMap);
                            $aliases[$aliasName] = ['min' => $counts['minTemplates'], 'max' => $counts['maxTemplates']];
                        } else {
                            $aliases[$aliasName] = ['min' => 0, 'max' => 0];
                        }
                    }
                    self::skipPrescanStmt($stream);
                    $atStmtStart = false;

                    continue;
                }

                if ($lower === 'import' && TphpSyntax::isImportTypeStart($stream)) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '{') {
                        $stream->advance();
                        while (! $stream->eof() && $stream->currentText() !== '}') {
                            $t = $stream->current();
                            if ($t !== null && TokenStream::isIdentifierLike($t)) {
                                $name = $t->text;
                                $stream->advance();
                                $stream->skipTrivia();
                                if ($stream->currentId() === \T_AS) {
                                    $stream->advance();
                                    $stream->skipTrivia();
                                    $as = $stream->current();
                                    if ($as !== null && TokenStream::isIdentifierLike($as)) {
                                        $name = $as->text;
                                        $stream->advance();
                                    }
                                }
                                $aliases[$name] = null;

                                continue;
                            }
                            $stream->advance();
                        }
                    } else {
                        $t = $stream->current();
                        if ($t !== null && TokenStream::isIdentifierLike($t)) {
                            $name = $t->text;
                            $stream->advance();
                            $stream->skipTrivia();
                            if ($stream->currentId() === \T_AS) {
                                $stream->advance();
                                $stream->skipTrivia();
                                $as = $stream->current();
                                if ($as !== null && TokenStream::isIdentifierLike($as)) {
                                    $name = $as->text;
                                    $stream->advance();
                                }
                            }
                            $aliases[$name] = null;
                        }
                    }
                    self::skipPrescanStmt($stream);
                    $atStmtStart = false;

                    continue;
                }
            }

            $stream->advance();
            $atStmtStart = false;
        }

        return $aliases;
    }

    private static function skipPrescanStmt(TokenStream $stream): void
    {
        $brace = 0;
        $paren = 0;
        $bracket = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if (TokenStream::isOpenBrace($t)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($t)) {
                if ($brace === 0) {
                    return;
                }
                $brace--;
            } elseif ($t->text === '(') {
                $paren++;
            } elseif ($t->text === ')' && $paren > 0) {
                $paren--;
            } elseif ($t->text === '[') {
                $bracket++;
            } elseif ($t->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($t->text === ';' && $brace === 0 && $paren === 0 && $bracket === 0) {
                return;
            }
            $stream->advance();
        }
    }

    /**
     * @param ScopeAliases $aliases
     *
     * @return array<string, string>
     */
    private static function toDummyMap(array $aliases): array
    {
        /** @var array<string, string> $map */
        $map = [];
        foreach ($aliases as $name => $_) {
            $map[$name] = 'mixed';
        }

        return $map;
    }
}
