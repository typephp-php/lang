<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use Composer\Autoload\ClassLoader;
use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Autoload\ClassMapScanner;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * Conservative, 100% regex-free Tier A LSP linter warning when `<...>` type arguments are passed
 * to non-generic userland symbols or exceed/miss declared template counts.
 *
 * Bails out silently on PHP internal classes/functions, unresolved symbols, dynamic instance/variable
 * calls (`$obj->m<T>()`, `$fn<T>()`), `__callStatic`, `@method`, scoped aliases, and built-in types
 * to guarantee zero false positives.
 *
 * @phpstan-type FuncSymbolMeta array{minTemplates: int, maxTemplates: int}
 * @phpstan-type ClassSymbolMeta array{
 *     kind: 'class'|'interface'|'trait'|'enum',
 *     minTemplates: int,
 *     maxTemplates: int,
 *     isInternal: bool,
 *     extendsParent: ?string,
 *     parents: list<string>,
 *     methods: array<string, FuncSymbolMeta>,
 *     docMethods: array<string, true>,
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
    private const CLASSLIKE_KIND_MAP = [
        \T_CLASS => 'class',
        \T_INTERFACE => 'interface',
        \T_TRAIT => 'trait',
        \T_ENUM => 'enum',
    ];

    private const BUILTIN_TYPE_CONSTRUCTORS = [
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
        'scalar' => true,
        'number' => true,
        'numeric' => true,
        'array-key' => true,
        'resource' => true,
        'open-resource' => true,
        'closed-resource' => true,
    ];

    /**
     * @var array<string, array{mtime: int, symbols: FileSymbols}>
     */
    private static array $diskSymbolsCache = [];

    /**
     * @var array<string, array{
     *     mtime: int,
     *     psr4: array<string, list<string>>,
     *     fallback: list<string>,
     *     classmap: list<string>,
     *     files: list<string>
     * }>
     */
    private static array $composerCache = [];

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
     * @var list<array{classFqcn: ?string, classExtends: ?string, aliases: ScopeAliases, dummy: array<string, string>}>
     */
    private array $classStateStack = [];

    /**
     * @var list<array{aliases: ScopeAliases, dummy: array<string, string>}>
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
        self::$composerCache = [];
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
    }

    protected function onBracedNamespaceExit(): void
    {
        $this->scopeAliases = [];
        $this->dummyAliasNatives = [];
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
        ];
        $this->currentClassFqcn = $this->namespace !== '' ? $this->namespace . '\\' . $name : $name;
        $this->currentClassExtends = null;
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

    protected function onExitClassLike(): void
    {
        $saved = array_pop($this->classStateStack);
        if ($saved !== null) {
            $this->currentClassFqcn = $saved['classFqcn'];
            $this->currentClassExtends = $saved['classExtends'];
            $this->scopeAliases = $saved['aliases'];
            $this->dummyAliasNatives = $saved['dummy'];
        }
    }

    protected function onEnterAnonymousClass(): void
    {
        $this->classStateStack[] = [
            'classFqcn' => $this->currentClassFqcn,
            'classExtends' => $this->currentClassExtends,
            'aliases' => $this->scopeAliases,
            'dummy' => $this->dummyAliasNatives,
        ];
        $this->currentClassFqcn = null;
        $this->currentClassExtends = null;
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
        ];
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
        }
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

            if (TokenStream::isNameToken($tok) || $tok->id === \T_STATIC) {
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
     */
    private function checkTypePositionUsage(
        string $name,
        int $argCount,
        int $genStartOffset,
        int $genEndOffset,
        array $templates,
        array $aliases,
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

        $methodMeta = $this->resolveStaticMethodMeta($fqcn, $methodName);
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
                    'docMethods' => [],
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
    private function resolveStaticMethodMeta(string $fqcn, string $methodName): ?array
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

            if ($meta['hasMagicCallStatic'] || isset($meta['docMethods'][$methodLower])) {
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

        $bestMin = 0;
        $bestMax = 0;
        foreach ($foundDeclarations as $decl) {
            if ($decl['maxTemplates'] > $bestMax) {
                $bestMax = $decl['maxTemplates'];
                $bestMin = $decl['minTemplates'];
            }
        }

        if ($bestMax > 0) {
            return ['minTemplates' => $bestMin, 'maxTemplates' => $bestMax];
        }

        return ['minTemplates' => 0, 'maxTemplates' => 0];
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

                return self::countTemplatesMap($tpls);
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
        if ($this->normalizedProjectRoot !== null) {
            $composer = self::getProjectComposerInfo($this->normalizedProjectRoot);
            $relative = str_replace('\\', '/', $fqcn);

            foreach ($composer['psr4'] as $prefix => $dirs) {
                if (! str_starts_with($fqcn, $prefix)) {
                    continue;
                }
                $relSub = str_replace('\\', '/', substr($fqcn, \strlen($prefix)));
                foreach ($dirs as $dir) {
                    $base = $dir . '/' . $relSub;
                    if (is_file($base . '.tphp')) {
                        return $base . '.tphp';
                    }
                    if (is_file($base . '.php')) {
                        return $base . '.php';
                    }
                }
            }

            foreach ($composer['fallback'] as $dir) {
                $base = $dir . '/' . $relative;
                if (is_file($base . '.tphp')) {
                    return $base . '.tphp';
                }
                if (is_file($base . '.php')) {
                    return $base . '.php';
                }
            }

            $lowerFqcn = strtolower($fqcn);
            foreach ($composer['classmap'] as $scanTarget) {
                $tphpMap = ClassMapScanner::scanPath($scanTarget);
                if (isset($tphpMap[$lowerFqcn])) {
                    return $tphpMap[$lowerFqcn];
                }
            }

            foreach ($composer['files'] as $autoloadFile) {
                $symbols = $this->loadFileSymbols($autoloadFile);
                if (isset($symbols['classes'][$lowerFqcn])) {
                    return $autoloadFile;
                }
            }
        }

        $tphpFile = TphpAutoloader::findFile($fqcn);
        if ($tphpFile !== null && is_file($tphpFile)) {
            return $tphpFile;
        }

        foreach (spl_autoload_functions() as $autoloader) {
            if (\is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
                $phpFile = $autoloader[0]->findFile($fqcn);
                if (\is_string($phpFile) && $phpFile !== '' && is_file($phpFile)) {
                    return $phpFile;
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

        $composer = self::getProjectComposerInfo($this->normalizedProjectRoot);
        foreach ($composer['files'] as $file) {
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
     * @return array{
     *     mtime: int,
     *     psr4: array<string, list<string>>,
     *     fallback: list<string>,
     *     classmap: list<string>,
     *     files: list<string>
     * }
     */
    private static function getProjectComposerInfo(string $projectRoot): array
    {
        $composerFile = $projectRoot . '/composer.json';
        clearstatcache(true, $composerFile);
        $mtime = is_file($composerFile) ? (@filemtime($composerFile) ?: 0) : -1;

        if (isset(self::$composerCache[$projectRoot]) && self::$composerCache[$projectRoot]['mtime'] === $mtime) {
            return self::$composerCache[$projectRoot];
        }

        /** @var array<string, list<string>> $psr4 */
        $psr4 = [];
        /** @var list<string> $fallback */
        $fallback = [];
        /** @var list<string> $classmap */
        $classmap = [];
        /** @var list<string> $files */
        $files = [];

        if (is_file($composerFile)) {
            $raw = @file_get_contents($composerFile);
            $decoded = \is_string($raw) ? json_decode($raw, true) : null;
            if (\is_array($decoded)) {
                foreach (['autoload', 'autoload-dev'] as $section) {
                    $sectionData = $decoded[$section] ?? null;
                    if (! \is_array($sectionData)) {
                        continue;
                    }

                    $rawPsr4 = $sectionData['psr-4'] ?? null;
                    if (\is_array($rawPsr4)) {
                        foreach ($rawPsr4 as $prefix => $paths) {
                            if (! \is_string($prefix)) {
                                continue;
                            }
                            $pathList = \is_array($paths) ? $paths : [$paths];
                            foreach ($pathList as $p) {
                                if (! \is_string($p) || trim($p) === '') {
                                    continue;
                                }
                                $absDir = self::resolveProjectRelativePath($projectRoot, $p);
                                $trimmedPrefix = trim($prefix, '\\');
                                if ($trimmedPrefix === '') {
                                    if (! \in_array($absDir, $fallback, true)) {
                                        $fallback[] = $absDir;
                                    }
                                } else {
                                    $normPrefix = $trimmedPrefix . '\\';
                                    $existing = $psr4[$normPrefix] ?? [];
                                    if (! \in_array($absDir, $existing, true)) {
                                        $existing[] = $absDir;
                                        $psr4[$normPrefix] = $existing;
                                    }
                                }
                            }
                        }
                    }

                    $rawClassmap = $sectionData['classmap'] ?? null;
                    if (\is_array($rawClassmap)) {
                        foreach ($rawClassmap as $entry) {
                            if (\is_string($entry) && trim($entry) !== '') {
                                $abs = self::resolveProjectRelativePath($projectRoot, $entry);
                                if (! \in_array($abs, $classmap, true)) {
                                    $classmap[] = $abs;
                                }
                            }
                        }
                    }

                    $rawFiles = $sectionData['files'] ?? null;
                    if (\is_array($rawFiles)) {
                        foreach ($rawFiles as $entry) {
                            if (\is_string($entry) && trim($entry) !== '') {
                                $abs = self::resolveProjectRelativePath($projectRoot, $entry);
                                if (is_file($abs) && ! \in_array($abs, $files, true)) {
                                    $files[] = $abs;
                                }
                            }
                        }
                    }
                }
            }
        }

        uksort($psr4, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return self::$composerCache[$projectRoot] = [
            'mtime' => $mtime,
            'psr4' => $psr4,
            'fallback' => $fallback,
            'classmap' => $classmap,
            'files' => $files,
        ];
    }

    private static function resolveProjectRelativePath(string $projectRoot, string $entry): string
    {
        $normEntry = rtrim(str_replace('\\', '/', trim($entry)), '/');
        $isAbs = str_starts_with($normEntry, '/')
            || (\strlen($normEntry) >= 3 && ctype_alpha($normEntry[0]) && $normEntry[1] === ':' && $normEntry[2] === '/');

        if ($isAbs) {
            return $normEntry;
        }

        $rel = ltrim($normEntry, '/');

        return $rel === '' ? $projectRoot : ($projectRoot . '/' . $rel);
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

                if (isset(self::CLASSLIKE_KIND_MAP[$tok->id]) && $stream->rawPeek(1)?->text !== '-') {
                    if (TphpSyntax::previousSignificantToken($stream, $stream->index())?->id === \T_DOUBLE_COLON) {
                        $stream->advance();

                        continue;
                    }

                    $kind = self::CLASSLIKE_KIND_MAP[$tok->id];
                    $doc = $stream->findPrecedingDocblock($stream->index());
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
                    $hasMagicCallStatic = false;
                    $openBrace = $stream->current();
                    if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                        self::scanClassBodyMembers(
                            $stream,
                            $namespace,
                            $classImports,
                            $parents,
                            $methods,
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
                        'docMethods' => $docMethods,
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
                            $functions[strtolower($fnFqcn)] = self::countTemplatesMap($tplMap);

                            self::skipCallableRest($stream);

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
     * @param array<string, string> $classImports
     * @param list<string> $parents
     * @param array<string, FuncSymbolMeta> $methods
     */
    private static function scanClassBodyMembers(
        TokenStream $stream,
        string $namespace,
        array $classImports,
        array &$parents,
        array &$methods,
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
                while (true) {
                    $mTok = $stream->current();
                    if ($mTok === null || ! TphpSyntax::isModifierToken($mTok) || $stream->rawPeek(1)?->text === '-') {
                        break;
                    }
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(') {
                        $stream->skipBalanced('(', ')');
                        $stream->skipTrivia();
                    }
                }

                $afterMods = $stream->current();
                if ($afterMods === null) {
                    break;
                }

                if ($afterMods->id === \T_FUNCTION) {
                    self::parseClassMethodMeta($stream, $memberIdx, $methods, $hasMagicCallStatic);

                    continue;
                }

                self::skipMemberToEnd($stream);

                continue;
            }

            if ($depth === 1 && $tok->id === \T_FUNCTION) {
                self::parseClassMethodMeta($stream, $stream->index(), $methods, $hasMagicCallStatic);

                continue;
            }

            $stream->advance();
        }
    }

    /**
     * @param array<string, FuncSymbolMeta> $methods
     */
    private static function parseClassMethodMeta(
        TokenStream $stream,
        int $docSearchIdx,
        array &$methods,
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
        }
        $stream->advance();

        $tplMap = $doc !== null ? self::extractDocblockTemplates($doc->text) : [];
        if ($stream->rawPeek()?->text === '<') {
            self::mergeTphpTemplatesFromStream($stream, $tplMap);
        }

        $methods[$methodLower] = self::countTemplatesMap($tplMap);
        self::skipCallableRest($stream);
    }

    private static function skipCallableRest(TokenStream $stream): void
    {
        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            $stream->skipBalanced('(', ')');
        }

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $stream->skipBalanced('{', '}');

                return;
            }
            if ($tok->text === ';') {
                $stream->advance();

                return;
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

        /** @var array<string, FuncSymbolMeta> $methods */
        $methods = [];
        $hasMagicCallStatic = false;
        foreach ($ref->getMethods() as $m) {
            if ($m->getDeclaringClass()->getName() !== $ref->getName()) {
                continue;
            }
            $mLower = strtolower($m->getName());
            if ($mLower === '__callstatic') {
                $hasMagicCallStatic = true;
            }
            $mDoc = $m->getDocComment();
            $mTpl = \is_string($mDoc) ? self::extractDocblockTemplates($mDoc) : [];
            $methods[$mLower] = self::countTemplatesMap($mTpl);
        }

        return [
            'kind' => $ref->isInterface() ? 'interface' : ($ref->isTrait() ? 'trait' : ($ref->isEnum() ? 'enum' : 'class')),
            'minTemplates' => $counts['minTemplates'],
            'maxTemplates' => $counts['maxTemplates'],
            'isInternal' => false,
            'extendsParent' => $extendsParent,
            'parents' => $parents,
            'methods' => $methods,
            'docMethods' => $docMethods,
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
     * @param array<string, bool> $tplMap
     *
     * @return FuncSymbolMeta
     */
    private static function countTemplatesMap(array $tplMap): array
    {
        $max = \count($tplMap);
        $min = 0;
        foreach ($tplMap as $hasDefault) {
            if (! $hasDefault) {
                $min++;
            }
        }

        return ['minTemplates' => $min, 'maxTemplates' => $max];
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
