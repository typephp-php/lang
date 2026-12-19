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
 *
 * @internal
 */
final class GenericArityChecker
{
    private const CLASSLIKE_TOKENS = [
        \T_CLASS => 'class',
        \T_INTERFACE => 'interface',
        \T_TRAIT => 'trait',
        \T_ENUM => 'enum',
    ];

    private const MODIFIER_TOKENS = [
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_STATIC => true,
        \T_FINAL => true,
        \T_ABSTRACT => true,
        \T_READONLY => true,
        \T_VAR => true,
    ];

    private const DISALLOWED_LOCAL_TYPE_STARTERS = [
        \T_RETURN => true,
        \T_ECHO => true,
        \T_PRINT => true,
        \T_THROW => true,
        \T_YIELD => true,
        \T_YIELD_FROM => true,
        \T_STATIC => true,
        \T_CASE => true,
        \T_DEFAULT => true,
        \T_CLONE => true,
        \T_NEW => true,
        \T_GLOBAL => true,
        \T_INCLUDE => true,
        \T_INCLUDE_ONCE => true,
        \T_REQUIRE => true,
        \T_REQUIRE_ONCE => true,
        \T_EXIT => true,
        \T_BREAK => true,
        \T_CONTINUE => true,
        \T_GOTO => true,
        \T_IF => true,
        \T_ELSE => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_DO => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_SWITCH => true,
        \T_MATCH => true,
        \T_TRY => true,
        \T_CATCH => true,
        \T_FINALLY => true,
        \T_NAMESPACE => true,
        \T_USE => true,
        \T_CONST => true,
        \T_FUNCTION => true,
        \T_FN => true,
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_ABSTRACT => true,
        \T_FINAL => true,
        \T_READONLY => true,
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_VAR => true,
        \T_DECLARE => true,
        \T_UNSET => true,
        \T_ISSET => true,
        \T_EMPTY => true,
        \T_EVAL => true,
        \T_ENDIF => true,
        \T_ENDFOR => true,
        \T_ENDFOREACH => true,
        \T_ENDWHILE => true,
        \T_ENDSWITCH => true,
        \T_ENDDECLARE => true,
        \T_INSTANCEOF => true,
        \T_EXTENDS => true,
        \T_IMPLEMENTS => true,
    ];

    private const HYPHENATED_KEYWORD_TYPE_STARTERS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_STATIC => true,
    ];

    private const CAST_TOKENS = [
        \T_INT_CAST => true,
        \T_STRING_CAST => true,
        \T_BOOL_CAST => true,
        \T_DOUBLE_CAST => true,
        \T_ARRAY_CAST => true,
        \T_OBJECT_CAST => true,
        \T_UNSET_CAST => true,
    ];

    private const CALLABLE_KEYWORDS = [
        'callable' => true,
        'pure-callable' => true,
        'closure' => true,
        '\closure' => true,
        'static-closure' => true,
        'static-pure-closure' => true,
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
     * @var list<int>
     */
    private readonly array $lineStarts;

    private readonly TokenStream $stream;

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

    /**
     * @var list<array<string, mixed>>
     */
    private array $diagnostics = [];

    private string $namespace = '';

    /**
     * @var array<string, string>
     */
    private array $classImports = [];

    /**
     * @var array<string, string>
     */
    private array $functionImports = [];

    /**
     * @var 'file'|'classlike'|'callable'|'hook'
     */
    private string $scopeKind = 'file';

    private ?string $currentClassFqcn = null;

    private ?string $currentClassExtends = null;

    /**
     * @var array<string, true>
     */
    private array $templates = [];

    /**
     * @var array<string, array{min: int, max: int}|null>
     */
    private array $scopeAliases = [];

    /**
     * @var array<string, string>
     */
    private array $dummyAliasNatives = [];

    /**
     * @param array<string, string> $openBuffers
     */
    private function __construct(
        private readonly string $source,
        string $filePath,
        ?string $projectRoot,
        array $openBuffers,
    ) {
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

        $this->lineStarts = self::computeLineStarts($source);
        $this->stream = TokenStream::fromSource($source, $filePath);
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

    private function scanBlock(bool $stopAtCloseBrace): void
    {
        $stream = $this->stream;
        $atStatementStart = true;
        $expectingCaseColon = false;
        $expectingControlParen = false;
        $controlParenDepth = 0;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($stopAtCloseBrace && TokenStream::isCloseBrace($tok)) {
                $stream->advance();

                return;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($this->scopeKind === 'file' && $tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $this->namespace = $parsedNs;
                    $this->classImports = [];
                    $this->functionImports = [];
                    $this->scopeAliases = [];
                    $this->dummyAliasNatives = [];
                    $atStatementStart = true;

                    $stream->skipTrivia();
                    $afterNs = $stream->current();
                    if ($afterNs !== null && TokenStream::isOpenBrace($afterNs)) {
                        $stream->advance();
                        $this->scanBlock(stopAtCloseBrace: true);
                        $this->scopeAliases = [];
                        $this->dummyAliasNatives = [];
                    }

                    continue;
                }
            }

            if ($this->scopeKind === 'file' && $tok->id === \T_USE) {
                self::consumeFileUseImports($stream, $this->classImports, $this->functionImports);
                $atStatementStart = true;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $expectingCaseColon = false;
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
                $atStatementStart = true;

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                $expectingCaseColon = false;
                $stream->advance();
                $atStatementStart = true;

                continue;
            }

            if ($tok->id === \T_CASE || $tok->id === \T_DEFAULT) {
                $expectingCaseColon = true;
                $stream->advance();
                $atStatementStart = false;

                continue;
            }

            if ($tok->text === ':' && $expectingCaseColon) {
                $expectingCaseColon = false;
                $stream->advance();
                $atStatementStart = true;

                continue;
            }

            if ($atStatementStart && ($tok->id === \T_ELSE || $tok->id === \T_DO)) {
                $stream->advance();
                $stream->skipTrivia();
                if ($tok->id === \T_ELSE && $stream->currentText() === ':') {
                    $stream->advance();
                }
                $atStatementStart = true;

                continue;
            }

            if ($atStatementStart && ($tok->id === \T_IF || $tok->id === \T_ELSEIF || $tok->id === \T_WHILE || $tok->id === \T_FOR || $tok->id === \T_FOREACH)) {
                $expectingControlParen = true;
                $stream->advance();
                $atStatementStart = false;

                continue;
            }

            if ($expectingControlParen) {
                $expectingControlParen = false;
                if ($tok->text === '(') {
                    $controlParenDepth = 1;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
            } elseif ($controlParenDepth > 0) {
                if ($tok->text === '(') {
                    $controlParenDepth++;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
                if ($tok->text === ')') {
                    $controlParenDepth--;
                    $stream->advance();
                    if ($controlParenDepth === 0) {
                        $stream->skipTrivia();
                        if ($stream->currentText() === ':') {
                            $stream->advance();
                        }
                        $atStatementStart = true;
                    } else {
                        $atStatementStart = false;
                    }

                    continue;
                }
            }

            if ($atStatementStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type' && $this->isTypeAliasDeclarationStart()) {
                    $this->processTypeAlias();
                    $atStatementStart = true;

                    continue;
                }

                if ($lower === 'import' && $this->isImportTypeStart()) {
                    $this->processImportType();
                    $atStatementStart = true;

                    continue;
                }
            }

            if ($atStatementStart && $this->scopeKind === 'classlike' && $tok->id === \T_USE) {
                $this->processTraitUse();
                $atStatementStart = true;

                continue;
            }

            if ($tok->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                $this->processAnonymousClass();
                $atStatementStart = false;

                continue;
            }

            if ($tok->text === '<' && $this->tryProcessShorthandGenericArrow()) {
                $atStatementStart = false;

                continue;
            }

            if (
                $tok->id === \T_STATIC
                && ! $this->startsHyphenatedType()
                && $stream->peekSignificant(1)?->text === '<'
            ) {
                $cp = $stream->checkpoint();
                $stream->advance();
                $stream->skipTrivia();
                if ($this->tryProcessShorthandGenericArrow()) {
                    $atStatementStart = false;

                    continue;
                }
                $stream->rollback($cp);
            }

            if (
                ! $this->startsHyphenatedType()
                && (self::isModifierToken($tok) || isset(self::CLASSLIKE_TOKENS[$tok->id]) || $tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_CONST)
            ) {
                if ($this->tryProcessDeclaration()) {
                    $atStatementStart = true;

                    continue;
                }
            }

            if ($atStatementStart && $this->scopeKind !== 'classlike' && $this->tryProcessTypedLocal()) {
                $atStatementStart = false;

                continue;
            }

            if ($this->tryProcessExpressionToken()) {
                $atStatementStart = false;

                continue;
            }

            $stream->advance();
            $atStatementStart = false;
        }
    }

    private function scanArrowBody(): void
    {
        $stream = $this->stream;
        $stream->skipTrivia();
        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            return;
        }
        $stream->advance();

        $parenDepth = 0;
        $bracketDepth = 0;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if (
                $parenDepth === 0
                && $bracketDepth === 0
                && (
                    $tok->text === ';'
                    || $tok->text === ','
                    || $tok->text === ')'
                    || $tok->text === ']'
                    || TokenStream::isCloseBrace($tok)
                    || $tok->id === \T_CLOSE_TAG
                )
            ) {
                return;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->text === '(') {
                $parenDepth++;
                $stream->advance();

                continue;
            }

            if ($tok->text === ')') {
                $parenDepth--;
                $stream->advance();

                continue;
            }

            if ($tok->text === '[') {
                $bracketDepth++;
                $stream->advance();

                continue;
            }

            if ($tok->text === ']') {
                $bracketDepth--;
                $stream->advance();

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $stream->advance();
                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    $this->scanBlock(stopAtCloseBrace: true);
                } finally {
                    $this->scopeKind = $prevScope;
                }

                continue;
            }

            if ($tok->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                $this->processAnonymousClass();

                continue;
            }

            if ($tok->text === '<' && $this->tryProcessShorthandGenericArrow()) {
                continue;
            }

            if (
                $tok->id === \T_STATIC
                && ! $this->startsHyphenatedType()
                && $stream->peekSignificant(1)?->text === '<'
            ) {
                $cp = $stream->checkpoint();
                $stream->advance();
                $stream->skipTrivia();
                if ($this->tryProcessShorthandGenericArrow()) {
                    continue;
                }
                $stream->rollback($cp);
            }

            if (($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC) && ! $this->startsHyphenatedType()) {
                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    if ($this->tryProcessDeclaration()) {
                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
                }
            }

            if ($this->tryProcessExpressionToken()) {
                continue;
            }

            $stream->advance();
        }
    }

    private function tryProcessDeclaration(): bool
    {
        $stream = $this->stream;
        $startCp = $stream->checkpoint();
        $firstTokenIdx = $stream->index();
        $firstTok = $stream->current();
        if ($firstTok === null) {
            return false;
        }

        $prevSig = $this->previousSignificantToken($firstTokenIdx);
        if ($prevSig !== null && $prevSig->id === \T_DOUBLE_COLON) {
            return false;
        }

        $isStatic = false;
        $hasModifiers = false;

        while (true) {
            $curr = $stream->current();
            if ($curr === null) {
                break;
            }

            if (self::isModifierToken($curr) && ! $this->startsHyphenatedType()) {
                $hasModifiers = true;
                if ($curr->id === \T_STATIC) {
                    $isStatic = true;
                }
                $stream->advance();
                $stream->skipTrivia();

                if ($stream->currentText() === '(') {
                    $stream->skipBalanced('(', ')');
                    $stream->skipTrivia();
                }

                continue;
            }

            break;
        }

        $targetTok = $stream->current();
        if ($targetTok === null) {
            $stream->rollback($startCp);

            return false;
        }

        if (isset(self::CLASSLIKE_TOKENS[$targetTok->id]) && ! $this->startsHyphenatedType()) {
            $this->processClassLike();

            return true;
        }

        if ($targetTok->id === \T_FUNCTION) {
            $nextSig = $stream->peekSignificant(1);
            $afterAmp = ($nextSig !== null && $nextSig->text === '&') ? $stream->peekSignificant(2) : $nextSig;
            $isClosure = $afterAmp !== null && ($afterAmp->text === '(' || $afterAmp->text === '<');

            if ($isClosure) {
                $this->processClosure();
            } else {
                $this->processFunctionOrMethod($isStatic);
            }

            return true;
        }

        if ($targetTok->id === \T_FN) {
            $this->processArrowFunction();

            return true;
        }

        if ($targetTok->id === \T_CONST) {
            $this->processConst();

            return true;
        }

        if ($hasModifiers && $this->scopeKind === 'classlike') {
            if ($targetTok->id === \T_VARIABLE) {
                $this->processUntypedProperty();

                return true;
            }
            if ($isStatic && $targetTok->id === \T_DOUBLE_COLON) {
                $stream->rollback($startCp);

                return false;
            }
            if ($this->tryProcessTypedProperty()) {
                return true;
            }
        }

        $stream->rollback($startCp);

        return false;
    }

    private function processClassLike(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }

        $classFqcn = $this->namespace !== '' ? $this->namespace . '\\' . $nameTok->text : $nameTok->text;
        $stream->advance();

        $prevScopeKind = $this->scopeKind;
        $prevClassFqcn = $this->currentClassFqcn;
        $prevClassExtends = $this->currentClassExtends;
        $prevTemplates = $this->templates;
        $prevAliases = $this->scopeAliases;
        $prevDummy = $this->dummyAliasNatives;

        $this->scopeKind = 'classlike';
        $this->currentClassFqcn = $classFqcn;
        $this->currentClassExtends = null;

        try {
            if ($stream->rawPeek()?->text === '<') {
                $this->consumeTemplateDeclarationHeader();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->current() !== null) {
                    $stream->advance();
                }
            }

            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr)) {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $isExtends = $curr->id === \T_EXTENDS;
                    $stream->advance();

                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $parentTok = $stream->current();
                        if ($parentTok === null || ! TokenStream::isNameToken($parentTok)) {
                            break;
                        }

                        $parentFqcn = $this->resolveClassName($parentTok->text);
                        if ($isExtends && $this->currentClassExtends === null) {
                            $this->currentClassExtends = $parentFqcn;
                        }
                        $stream->advance();

                        if ($stream->rawPeek()?->text === '<') {
                            $this->consumeAndCheckGenericArgs(
                                rawTargetName: $parentTok->text,
                                kind: 'classlike',
                                allowVariance: false,
                            );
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

                break;
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                $bodyCp = $stream->checkpoint();
                $prescanned = $this->prescanScopeAliases($this->scopeAliases);
                $this->scopeAliases = $prescanned;
                $this->dummyAliasNatives = self::toDummyMap($prescanned);
                $stream->rollback($bodyCp);

                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            }
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->currentClassFqcn = $prevClassFqcn;
            $this->currentClassExtends = $prevClassExtends;
            $this->templates = $prevTemplates;
            $this->scopeAliases = $prevAliases;
            $this->dummyAliasNatives = $prevDummy;
        }
    }

    private function isAnonymousClassAfterNew(): bool
    {
        $stream = $this->stream;
        if ($stream->currentId() !== \T_NEW) {
            return false;
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $stream->skipAttributeGroups();
            $stream->skipTrivia();

            if ($stream->currentId() === \T_READONLY) {
                $stream->advance();
                $stream->skipTrivia();
            }

            return $stream->currentId() === \T_CLASS;
        } finally {
            $stream->rollback($cp);
        }
    }

    private function processAnonymousClass(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipAttributeGroups();
        $stream->skipTrivia();

        if ($stream->currentId() === \T_READONLY) {
            $stream->advance();
            $stream->skipTrivia();
        }
        if ($stream->currentId() !== \T_CLASS) {
            return;
        }
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '(') {
            $this->scanParenExpressionArgs();
        }

        $prevScopeKind = $this->scopeKind;
        $prevClassFqcn = $this->currentClassFqcn;
        $prevClassExtends = $this->currentClassExtends;
        $prevAliases = $this->scopeAliases;
        $prevDummy = $this->dummyAliasNatives;

        $this->scopeKind = 'classlike';
        $this->currentClassFqcn = null;
        $this->currentClassExtends = null;

        try {
            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr)) {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $stream->advance();
                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $parentTok = $stream->current();
                        if ($parentTok === null || ! TokenStream::isNameToken($parentTok)) {
                            break;
                        }
                        $stream->advance();
                        if ($stream->rawPeek()?->text === '<') {
                            $this->consumeAndCheckGenericArgs($parentTok->text, 'classlike', allowVariance: false);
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

                break;
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                $bodyCp = $stream->checkpoint();
                $prescanned = $this->prescanScopeAliases($this->scopeAliases);
                $this->scopeAliases = $prescanned;
                $this->dummyAliasNatives = self::toDummyMap($prescanned);
                $stream->rollback($bodyCp);

                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            }
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->currentClassFqcn = $prevClassFqcn;
            $this->currentClassExtends = $prevClassExtends;
            $this->scopeAliases = $prevAliases;
            $this->dummyAliasNatives = $prevDummy;
        }
    }

    private function processTraitUse(): void
    {
        $stream = $this->stream;
        $stream->advance();

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $traitTok = $stream->current();
            if ($traitTok === null || ! TokenStream::isNameToken($traitTok)) {
                break;
            }
            $stream->advance();

            if ($stream->rawPeek()?->text === '<') {
                $this->consumeAndCheckGenericArgs($traitTok->text, 'classlike', allowVariance: false);
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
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
    }

    private function processFunctionOrMethod(bool $isStatic): void
    {
        $stream = $this->stream;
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
        $stream->advance();

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevAliases = $this->scopeAliases;
        $prevDummy = $this->dummyAliasNatives;

        $this->scopeKind = 'callable';

        try {
            if ($stream->rawPeek()?->text === '<') {
                $this->consumeTemplateDeclarationHeader();
            }

            $prescanned = $this->prescanCallableBodyAliases($this->scopeAliases);
            $this->scopeAliases = $prescanned;
            $this->dummyAliasNatives = self::toDummyMap($prescanned);

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType();
            }

            $stream->skipTrivia();
            $mutatesTok = $stream->current();
            if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
                $this->processMutatesClause($this->currentClassFqcn !== null && ! $isStatic);
            }

            $stream->skipTrivia();
            $afterSig = $stream->current();
            if ($afterSig !== null && TokenStream::isOpenBrace($afterSig)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } elseif ($afterSig !== null && $afterSig->text === ';') {
                $stream->advance();
            }
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->scopeAliases = $prevAliases;
            $this->dummyAliasNatives = $prevDummy;
        }
    }

    private function processClosure(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevAliases = $this->scopeAliases;
        $prevDummy = $this->dummyAliasNatives;

        $this->scopeKind = 'callable';

        try {
            if ($stream->currentText() === '<') {
                $this->consumeTemplateDeclarationHeader();
            }

            $prescanned = $this->prescanCallableBodyAliases($this->scopeAliases);
            $this->scopeAliases = $prescanned;
            $this->dummyAliasNatives = self::toDummyMap($prescanned);

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentId() === \T_USE) {
                $stream->advance();
                $stream->skipTrivia();
                $stream->skipBalanced('(', ')');
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType();
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            }
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->scopeAliases = $prevAliases;
            $this->dummyAliasNatives = $prevDummy;
        }
    }

    private function processArrowFunction(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $prevTemplates = $this->templates;

        try {
            if ($stream->currentText() === '<') {
                $this->consumeTemplateDeclarationHeader();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                $this->processParameterList();
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType();
            }

            $this->scanArrowBody();
        } finally {
            $this->templates = $prevTemplates;
        }
    }

    private function tryProcessShorthandGenericArrow(): bool
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();
        $prevTemplates = $this->templates;

        if ($stream->currentText() !== '<') {
            return false;
        }

        if (! $this->consumeTemplateDeclarationHeader()) {
            $this->templates = $prevTemplates;
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $this->templates = $prevTemplates;
            $stream->rollback($cp);

            return false;
        }

        $paramCp = $stream->checkpoint();
        if (! $stream->skipBalanced('(', ')')) {
            $this->templates = $prevTemplates;
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();

            try {
                $retTest = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, true, true);
            } catch (TranspileError) {
                $retTest = null;
            }
            if ($retTest === null) {
                $this->templates = $prevTemplates;
                $stream->rollback($cp);

                return false;
            }
            $stream->skipTrivia();
        }

        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            $this->templates = $prevTemplates;
            $stream->rollback($cp);

            return false;
        }

        try {
            $stream->rollback($paramCp);
            $this->processParameterList();
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $this->processReturnType();
            }
            $this->scanArrowBody();

            return true;
        } finally {
            $this->templates = $prevTemplates;
        }
    }

    private function processParameterList(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === ')') {
            $stream->advance();

            return;
        }

        while (! $stream->eof()) {
            $stream->skipAttributeGroups();
            $stream->skipTrivia();

            if ($stream->currentText() === ')') {
                break;
            }

            $isPromoted = false;
            while (true) {
                $curr = $stream->current();
                if ($curr !== null && self::isModifierToken($curr)) {
                    $isPromoted = true;
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(') {
                        $stream->skipBalanced('(', ')');
                        $stream->skipTrivia();
                    }

                    continue;
                }

                break;
            }

            $outTok = $stream->current();
            if ($outTok !== null && TokenStream::isIdentifierLike($outTok) && strtolower($outTok->text) === 'out') {
                $afterOut = $stream->peekSignificant(1);
                if ($afterOut !== null && $afterOut->id !== \T_VARIABLE && $afterOut->text !== '=') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
            }

            $curr = $stream->current();
            if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                $this->parseAndInspectType($isPromoted, false);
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

            if ($stream->currentId() === \T_VARIABLE) {
                $stream->advance();
            }

            $this->skipToParamEnd($isPromoted);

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

        if ($stream->currentText() === ')') {
            $stream->advance();
        }
    }

    private function processReturnType(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $this->parseAndInspectType(false, true);
    }

    private function processMutatesClause(bool $hasClassSelf): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '<') {
            $genStart = $stream->currentOffset();

            try {
                $gen = TypeParser::parseGenericArgumentList(
                    $stream,
                    $this->templates,
                    $this->dummyAliasNatives,
                    allowVariance: false,
                    deferUnknownError: true,
                );
            } catch (TranspileError) {
                return;
            }

            if ($hasClassSelf && $this->currentClassFqcn !== null) {
                $this->checkResolvedClassArity(
                    $this->currentClassFqcn,
                    self::shortName($this->currentClassFqcn),
                    \count($gen['phpDocArgs']),
                    $genStart,
                    $gen['endOffset'],
                );
            }

            $this->inspectNestedArgsFromOffset($genStart, $gen['endOffset'], $this->templates, $this->scopeAliases);

            return;
        }

        $this->parseAndInspectType(false, true);
    }

    private function tryProcessTypedProperty(): bool
    {
        $stream = $this->stream;
        $propType = $this->parseAndInspectType(true, false);
        if ($propType === null) {
            return false;
        }

        $stream->skipTrivia();
        $firstVar = $stream->current();
        if ($firstVar === null || $firstVar->id !== \T_VARIABLE) {
            return false;
        }

        $seenEquals = false;
        $parenDepth = 0;
        $bracketDepth = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }
            if ($t->text === ';' && $parenDepth === 0 && $bracketDepth === 0) {
                $stream->advance();

                break;
            }
            if ($t->text === '=' && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $seenEquals = true;
                $stream->advance();

                continue;
            }
            if ($parenDepth === 0 && $bracketDepth === 0 && $t->text === ',' && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
                $seenEquals = false;
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_VARIABLE) {
                    $stream->advance();
                }

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $this->processPropertyHooks();

                break;
            }
            if ($seenEquals) {
                if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                    $this->processAnonymousClass();

                    continue;
                }
                if ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! $this->startsHyphenatedType())) {
                    $prevScope = $this->scopeKind;
                    $this->scopeKind = 'callable';

                    try {
                        if ($this->tryProcessDeclaration()) {
                            continue;
                        }
                    } finally {
                        $this->scopeKind = $prevScope;
                    }
                }
                if ($this->tryProcessExpressionToken()) {
                    continue;
                }
                if ($t->id === \ord('{')) {
                    $this->processPropertyHooks();

                    break;
                }
                if (TokenStream::isOpenBrace($t)) {
                    $stream->advance();
                    $prevScope = $this->scopeKind;
                    $this->scopeKind = 'callable';

                    try {
                        $this->scanBlock(stopAtCloseBrace: true);
                    } finally {
                        $this->scopeKind = $prevScope;
                    }

                    continue;
                }
            }

            if ($t->text === '(') {
                $parenDepth++;
            } elseif ($t->text === ')' && $parenDepth > 0) {
                $parenDepth--;
            } elseif ($t->text === '[') {
                $bracketDepth++;
            } elseif ($t->text === ']' && $bracketDepth > 0) {
                $bracketDepth--;
            }

            $stream->advance();
        }

        return true;
    }

    private function processUntypedProperty(): void
    {
        $stream = $this->stream;
        $firstVar = $stream->current();
        if ($firstVar === null || $firstVar->id !== \T_VARIABLE) {
            return;
        }

        $stream->advance();
        $seenEquals = false;
        $parenDepth = 0;
        $bracketDepth = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }
            if ($t->text === ';' && $parenDepth === 0 && $bracketDepth === 0) {
                $stream->advance();

                break;
            }
            if ($t->text === '=' && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $seenEquals = true;
                $stream->advance();

                continue;
            }
            if ($parenDepth === 0 && $bracketDepth === 0 && $t->text === ',' && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
                $seenEquals = false;
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_VARIABLE) {
                    $stream->advance();
                }

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $this->processPropertyHooks();

                break;
            }
            if ($seenEquals) {
                if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                    $this->processAnonymousClass();

                    continue;
                }
                if ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! $this->startsHyphenatedType())) {
                    $prevScope = $this->scopeKind;
                    $this->scopeKind = 'callable';

                    try {
                        if ($this->tryProcessDeclaration()) {
                            continue;
                        }
                    } finally {
                        $this->scopeKind = $prevScope;
                    }
                }
                if ($this->tryProcessExpressionToken()) {
                    continue;
                }
                if ($t->id === \ord('{') && $parenDepth === 0 && $bracketDepth === 0) {
                    $this->processPropertyHooks();

                    break;
                }
                if (TokenStream::isOpenBrace($t)) {
                    $stream->advance();
                    $prevScope = $this->scopeKind;
                    $this->scopeKind = 'callable';

                    try {
                        $this->scanBlock(stopAtCloseBrace: true);
                    } finally {
                        $this->scopeKind = $prevScope;
                    }

                    continue;
                }
            }

            if ($t->text === '(') {
                $parenDepth++;
            } elseif ($t->text === ')' && $parenDepth > 0) {
                $parenDepth--;
            } elseif ($t->text === '[') {
                $bracketDepth++;
            } elseif ($t->text === ']' && $bracketDepth > 0) {
                $bracketDepth--;
            }

            $stream->advance();
        }
    }

    private function processPropertyHooks(): void
    {
        $stream = $this->stream;
        $stream->advance();

        $prevScope = $this->scopeKind;
        $this->scopeKind = 'hook';

        try {
            while (! $stream->eof()) {
                $stream->skipTrivia();
                $tok = $stream->current();
                if ($tok === null) {
                    return;
                }

                if (TokenStream::isCloseBrace($tok)) {
                    $stream->advance();

                    return;
                }

                if ($tok->id === \T_ATTRIBUTE) {
                    $stream->skipAttributeGroups();

                    continue;
                }

                if ($tok->id === \T_FINAL || $tok->text === '&') {
                    $stream->advance();

                    continue;
                }

                if (TokenStream::isIdentifierLike($tok) && \in_array(strtolower($tok->text), ['get', 'set'], true)) {
                    $stream->advance();
                    $stream->skipTrivia();

                    if ($stream->currentText() === '(') {
                        $this->processParameterList();
                        $stream->skipTrivia();
                    }

                    $bodyStart = $stream->current();
                    if ($bodyStart === null) {
                        return;
                    }

                    if ($bodyStart->id === \T_DOUBLE_ARROW) {
                        $this->scanArrowBody();
                        $stream->skipTrivia();
                        if ($stream->currentText() === ';') {
                            $stream->advance();
                        }

                        continue;
                    }

                    if (TokenStream::isOpenBrace($bodyStart)) {
                        $stream->advance();
                        $this->scanBlock(stopAtCloseBrace: true);

                        continue;
                    }

                    if ($bodyStart->text === ';') {
                        $stream->advance();

                        continue;
                    }
                }

                $stream->advance();
            }
        } finally {
            $this->scopeKind = $prevScope;
        }
    }

    private function processConst(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $cp = $stream->checkpoint();
        $afterConst = $stream->current();
        $secondSig = $stream->peekSignificant(1);

        if ($afterConst !== null && TokenStream::isIdentifierLike($afterConst) && $secondSig !== null && $secondSig->text === '=') {
            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }

            return;
        }

        $constType = $this->parseAndInspectType(false, false);
        $stream->skipTrivia();
        $nameTok = $stream->current();

        if ($constType === null || $nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            $stream->rollback($cp);
        }

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null || $t->text === ';') {
                if ($t !== null) {
                    $stream->advance();
                }

                break;
            }
            if ($t->text === '[') {
                $stream->skipBalanced('[', ']');

                continue;
            }
            if ($t->text === '(') {
                $stream->skipBalanced('(', ')');

                continue;
            }
            $stream->advance();
        }
    }

    private function processTypeAlias(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $aliasName = $nameTok->text;
        $stream->advance();
        $stream->skipTrivia();

        $prevTemplates = $this->templates;
        $minArgs = 0;
        $maxArgs = 0;

        try {
            if ($stream->currentText() === '<') {
                $counts = $this->parseAliasTemplateHeader();
                $minArgs = $counts['min'];
                $maxArgs = $counts['max'];
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== '=') {
                return;
            }
            $stream->advance();
            $stream->skipTrivia();

            $this->scopeAliases[$aliasName] = ['min' => $minArgs, 'max' => $maxArgs];
            $this->dummyAliasNatives[$aliasName] = 'mixed';

            $this->parseAndInspectType(false, false);

            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }
            if ($stream->currentText() === ';') {
                $stream->advance();
            }
        } finally {
            $this->templates = $prevTemplates;
        }
    }

    private function processImportType(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '{') {
            $stream->advance();
            while (! $stream->eof() && $stream->currentText() !== '}') {
                $t = $stream->current();
                if ($t !== null && TokenStream::isIdentifierLike($t)) {
                    $localName = $t->text;
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentId() === \T_AS) {
                        $stream->advance();
                        $stream->skipTrivia();
                        $as = $stream->current();
                        if ($as !== null && TokenStream::isIdentifierLike($as)) {
                            $localName = $as->text;
                            $stream->advance();
                        }
                    }
                    $this->scopeAliases[$localName] = null;
                    $this->dummyAliasNatives[$localName] = 'mixed';

                    continue;
                }
                $stream->advance();
            }
        } else {
            $t = $stream->current();
            if ($t !== null && TokenStream::isIdentifierLike($t)) {
                $localName = $t->text;
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $as = $stream->current();
                    if ($as !== null && TokenStream::isIdentifierLike($as)) {
                        $localName = $as->text;
                        $stream->advance();
                    }
                }
                $this->scopeAliases[$localName] = null;
                $this->dummyAliasNatives[$localName] = 'mixed';
            }
        }

        while (! $stream->eof() && $stream->currentText() !== ';') {
            $stream->advance();
        }
        if ($stream->currentText() === ';') {
            $stream->advance();
        }
    }

    private function tryProcessTypedLocal(): bool
    {
        $stream = $this->stream;
        $firstTok = $stream->current();
        if ($firstTok === null || $firstTok->id === \T_VARIABLE) {
            return false;
        }

        if (
            isset(self::DISALLOWED_LOCAL_TYPE_STARTERS[$firstTok->id])
            && ! (isset(self::HYPHENATED_KEYWORD_TYPE_STARTERS[$firstTok->id]) && $this->startsHyphenatedType())
        ) {
            return false;
        }

        if (
            $firstTok->id === \T_STRING
            && $stream->rawPeek(1)?->text === '('
            && strtolower($firstTok->text) !== 'closure'
        ) {
            return false;
        }

        $startCp = $stream->checkpoint();

        try {
            $localType = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, false, false, true);
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        if ($localType === null) {
            $stream->rollback($startCp);

            return false;
        }

        if (
            isset(self::CAST_TOKENS[$firstTok->id])
            && $localType->endOffset === $firstTok->pos + \strlen($firstTok->text)
        ) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->skipTrivia();
        $varTok = $stream->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE || $varTok->text === '$this') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $stream->skipTrivia();

        $nextText = $stream->currentText();
        if ($nextText === ';') {
            $this->inspectTypeSpanFromOffsets($localType->startOffset, $localType->endOffset);

            return true;
        }

        if ($nextText === ',') {
            $afterVarsCp = $stream->checkpoint();
            while ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();
                $extraVar = $stream->current();
                if ($extraVar === null || $extraVar->id !== \T_VARIABLE || $extraVar->text === '$this') {
                    $stream->rollback($startCp);

                    return false;
                }
                $stream->advance();
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== ';') {
                $stream->rollback($startCp);

                return false;
            }

            $stream->rollback($afterVarsCp);
            $this->inspectTypeSpanFromOffsets($localType->startOffset, $localType->endOffset);

            return true;
        }

        if ($nextText !== '=') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $afterEqCp = $stream->checkpoint();
        $this->inspectTypeSpanFromOffsets($localType->startOffset, $localType->endOffset);
        $stream->rollback($afterEqCp);

        return true;
    }

    private function tryProcessExpressionToken(): bool
    {
        $tok = $this->stream->current();
        if ($tok === null) {
            return false;
        }

        if ($tok->id === \T_NEW) {
            return $this->tryProcessGenericNew();
        }

        if (
            $tok->id === \T_OBJECT_OPERATOR
            || $tok->id === \T_NULLSAFE_OBJECT_OPERATOR
            || $tok->id === \T_DOUBLE_COLON
        ) {
            return $this->tryProcessMemberCallGeneric();
        }

        if (TokenStream::isNameToken($tok) || $tok->id === \T_VARIABLE) {
            return $this->tryProcessDirectCallGeneric();
        }

        return false;
    }

    private function tryProcessGenericNew(): bool
    {
        $stream = $this->stream;
        $startCp = $stream->checkpoint();

        $stream->advance();
        $stream->skipTrivia();

        $classTok = $stream->current();
        if ($classTok === null || (! TokenStream::isNameToken($classTok) && $classTok->id !== \T_STATIC)) {
            $stream->rollback($startCp);

            return false;
        }

        if ($stream->rawPeek(1)?->text !== '<') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $genStart = $stream->currentOffset();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->dummyAliasNatives,
                allowVariance: false,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        $afterGenCp = $stream->checkpoint();

        if ($classTok->id !== \T_STATIC) {
            $this->checkClasslikeArity($classTok->text, \count($gen['phpDocArgs']), $genStart, $gen['endOffset']);
        }

        $this->inspectNestedArgsFromOffset($genStart, $gen['endOffset'], $this->templates, $this->scopeAliases);
        $stream->rollback($afterGenCp);

        return true;
    }

    private function tryProcessMemberCallGeneric(): bool
    {
        $stream = $this->stream;
        $opTok = $stream->current();
        if ($opTok === null) {
            return false;
        }

        $opIdx = $stream->index();
        $startCp = $stream->checkpoint();

        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '<') {
            $stream->rollback($startCp);

            return false;
        }

        $methodTok = $stream->current();
        if ($methodTok === null || ! TokenStream::isIdentifierLike($methodTok)) {
            $stream->rollback($startCp);

            return false;
        }

        if ($stream->rawPeek(1)?->text !== '<') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $genStart = $stream->currentOffset();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->dummyAliasNatives,
                allowVariance: false,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        $afterGenCp = $stream->checkpoint();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $stream->rollback($startCp);

            return false;
        }

        if ($opTok->id === \T_DOUBLE_COLON) {
            $classTok = $this->previousSignificantToken($opIdx);
            if ($classTok !== null && TokenStream::isNameToken($classTok)) {
                $this->checkStaticMethodArity(
                    $classTok->text,
                    $methodTok->text,
                    \count($gen['phpDocArgs']),
                    $genStart,
                    $gen['endOffset'],
                );
            }
        }

        $this->inspectNestedArgsFromOffset($genStart, $gen['endOffset'], $this->templates, $this->scopeAliases);
        $stream->rollback($afterGenCp);

        return true;
    }

    private function tryProcessDirectCallGeneric(): bool
    {
        $stream = $this->stream;
        $tok = $stream->current();
        if ($tok === null) {
            return false;
        }

        if ($tok->id === \T_STRING && \in_array(strtolower($tok->text), ['true', 'false', 'null'], true)) {
            return false;
        }

        if ($stream->rawPeek(1)?->text !== '<') {
            return false;
        }

        $callIdx = $stream->index();
        $prevSig = $this->previousSignificantToken($callIdx);
        if (
            $prevSig !== null
            && (
                $prevSig->id === \T_OBJECT_OPERATOR
                || $prevSig->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $prevSig->id === \T_DOUBLE_COLON
                || $prevSig->id === \T_NEW
                || $prevSig->id === \T_FUNCTION
                || isset(self::CLASSLIKE_TOKENS[$prevSig->id])
            )
        ) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $stream->advance();
        $genStart = $stream->currentOffset();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->dummyAliasNatives,
                allowVariance: false,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        $afterGenCp = $stream->checkpoint();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $stream->rollback($startCp);

            return false;
        }

        if (TokenStream::isNameToken($tok)) {
            $this->checkFunctionArity(
                $tok->text,
                \count($gen['phpDocArgs']),
                $genStart,
                $gen['endOffset'],
            );
        }

        $this->inspectNestedArgsFromOffset($genStart, $gen['endOffset'], $this->templates, $this->scopeAliases);
        $stream->rollback($afterGenCp);

        return true;
    }

    /**
     * Parses a `.tphp` type expression and checks every generic `Name<...>` inside it.
     */
    private function parseAndInspectType(bool $isProperty, bool $isReturn): ?\TypePHP\Lang\Internal\Transpiler\TypeExpression
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            $expr = TypeParser::parse($stream, $this->templates, $this->dummyAliasNatives, $isProperty, $isReturn, true);
        } catch (TranspileError) {
            $stream->rollback($cp);

            return null;
        }

        if ($expr === null) {
            return null;
        }

        $afterCp = $stream->checkpoint();
        $this->inspectTypeSpanFromOffsets($expr->startOffset, $expr->endOffset);
        $stream->rollback($afterCp);

        return $expr;
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, array{min: int, max: int}|null> $aliases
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
     * @param array<string, array{min: int, max: int}|null>|null $aliasesOverride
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
     * @param array<string, array{min: int, max: int}|null> $aliases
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

                    if (isset(self::CALLABLE_KEYWORDS[strtolower($name)])) {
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
     * @param array<string, array{min: int, max: int}|null> $aliases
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
        $lowerRaw = strtolower($rawName);
        if (isset(self::BUILTIN_TYPE_CONSTRUCTORS[$lowerRaw])) {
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

        $startPos = self::offsetToUtf16Position($this->source, $this->lineStarts, $genStartOffset);
        $endPos = self::offsetToUtf16Position($this->source, $this->lineStarts, $genEndOffset);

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
                    self::consumeFileUseImports($stream, $classImports, $functionImports);

                    continue;
                }

                if (isset(self::CLASSLIKE_TOKENS[$tok->id]) && $stream->rawPeek(1)?->text !== '-') {
                    if (self::isPrecededByDoubleColon($stream, $stream->index())) {
                        $stream->advance();

                        continue;
                    }

                    $kind = self::CLASSLIKE_TOKENS[$tok->id];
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

                    $tplMap = $doc !== null ? self::extractDocblockTemplates($doc->text) : [];
                    $docMethods = $doc !== null ? self::extractDocblockMethods($doc->text) : [];

                    if ($stream->rawPeek()?->text === '<') {
                        self::mergeTphpTemplatesFromStream($stream, $tplMap);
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
                                    self::skipAngles($stream);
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
                            self::skipAngles($stream);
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

            if ($depth === 1 && self::isModifierToken($tok) && $stream->rawPeek(1)?->text !== '-') {
                $memberIdx = $stream->index();
                while (true) {
                    $mTok = $stream->current();
                    if ($mTok === null || ! self::isModifierToken($mTok) || $stream->rawPeek(1)?->text === '-') {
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
        $tplMap = \is_string($doc) ? self::extractDocblockTemplates($doc) : [];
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
        $lines = explode("\n", str_replace("\r\n", "\n", $docText));

        foreach ($lines as $line) {
            $trimmed = ltrim($line, " \t/*");
            if (str_ends_with(rtrim($trimmed), '*/')) {
                $trimmed = rtrim(substr(rtrim($trimmed), 0, -2));
            }
            if (! str_starts_with($trimmed, '@')) {
                continue;
            }

            $parts = explode(' @', $trimmed);
            foreach ($parts as $idx => $part) {
                $chunk = $idx === 0 ? $part : ('@' . $part);
                $spacePos = strcspn($chunk, " \t");
                $tagName = strtolower(substr($chunk, 0, $spacePos));
                $rest = ltrim(substr($chunk, $spacePos));

                if (str_starts_with($tagName, '@phpstan-')) {
                    $tagName = '@' . substr($tagName, 9);
                } elseif (str_starts_with($tagName, '@psalm-')) {
                    $tagName = '@' . substr($tagName, 7);
                }

                if (
                    $tagName !== '@template'
                    && $tagName !== '@template-covariant'
                    && $tagName !== '@template-contravariant'
                ) {
                    continue;
                }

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
        $lines = explode("\n", str_replace("\r\n", "\n", $docText));

        foreach ($lines as $line) {
            $trimmed = ltrim($line, " \t/*");
            if (str_ends_with(rtrim($trimmed), '*/')) {
                $trimmed = rtrim(substr(rtrim($trimmed), 0, -2));
            }
            if (! str_starts_with($trimmed, '@')) {
                continue;
            }

            $parts = explode(' @', $trimmed);
            foreach ($parts as $idx => $part) {
                $chunk = $idx === 0 ? $part : ('@' . $part);
                $spacePos = strcspn($chunk, " \t");
                $tagName = strtolower(substr($chunk, 0, $spacePos));
                if (str_starts_with($tagName, '@phpstan-')) {
                    $tagName = '@' . substr($tagName, 9);
                } elseif (str_starts_with($tagName, '@psalm-')) {
                    $tagName = '@' . substr($tagName, 7);
                }

                if ($tagName !== '@method') {
                    continue;
                }

                $body = ltrim(substr($chunk, $spacePos));
                $methodName = self::extractMethodNameFromTagBody($body);
                if ($methodName !== null) {
                    $methods[strtolower($methodName)] = true;
                }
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
     * Parses namespace `use` imports (classes, functions, groups, `as` aliases) with zero regexes.
     *
     * @param array<string, string> $classImports
     * @param array<string, string> $functionImports
     */
    private static function consumeFileUseImports(
        TokenStream $stream,
        array &$classImports,
        array &$functionImports,
    ): void {
        $nextSig = $stream->peekSignificant(1);
        if ($nextSig !== null && $nextSig->text === '(') {
            $stream->advance();

            return;
        }

        $stream->advance();
        $stream->skipTrivia();

        $defaultKind = 'class';
        $first = $stream->current();
        if ($first !== null && $first->id === \T_FUNCTION) {
            $defaultKind = 'function';
            $stream->advance();
            $stream->skipTrivia();
        } elseif ($first !== null && $first->id === \T_CONST) {
            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }

            return;
        }

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null || $tok->text === ';') {
                if ($tok !== null) {
                    $stream->advance();
                }

                break;
            }

            if (! TokenStream::isNameToken($tok)) {
                $stream->advance();

                continue;
            }

            $baseName = ltrim($tok->text, '\\');
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentText() === '{') {
                $prefix = rtrim($baseName, '\\');
                $stream->advance();

                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    if ($stream->currentText() === '}') {
                        $stream->advance();

                        break;
                    }

                    $entryKind = $defaultKind;
                    $gTok = $stream->current();
                    if ($gTok !== null && $gTok->id === \T_FUNCTION) {
                        $entryKind = 'function';
                        $stream->advance();
                        $stream->skipTrivia();
                        $gTok = $stream->current();
                    } elseif ($gTok !== null && $gTok->id === \T_CONST) {
                        $entryKind = 'const';
                        $stream->advance();
                        $stream->skipTrivia();
                        $gTok = $stream->current();
                    }

                    if ($gTok !== null && TokenStream::isNameToken($gTok)) {
                        $fqcn = $prefix !== '' ? ($prefix . '\\' . ltrim($gTok->text, '\\')) : ltrim($gTok->text, '\\');
                        $stream->advance();
                        $stream->skipTrivia();

                        $alias = self::shortName($fqcn);
                        if ($stream->currentId() === \T_AS) {
                            $stream->advance();
                            $stream->skipTrivia();
                            $asTok = $stream->current();
                            if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                                $alias = $asTok->text;
                                $stream->advance();
                                $stream->skipTrivia();
                            }
                        }

                        if ($entryKind === 'function' && $alias !== '') {
                            $functionImports[strtolower($alias)] = $fqcn;
                        } elseif ($entryKind === 'class' && $alias !== '') {
                            $classImports[$alias] = $fqcn;
                        }
                    } else {
                        $stream->advance();
                    }

                    if ($stream->currentText() === ',') {
                        $stream->advance();
                    }
                }

                while (! $stream->eof() && $stream->currentText() !== ';') {
                    $stream->advance();
                }
                if ($stream->currentText() === ';') {
                    $stream->advance();
                }

                break;
            }

            $alias = self::shortName($baseName);
            if ($stream->currentId() === \T_AS) {
                $stream->advance();
                $stream->skipTrivia();
                $asTok = $stream->current();
                if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                    $alias = $asTok->text;
                    $stream->advance();
                    $stream->skipTrivia();
                }
            }

            if ($defaultKind === 'function' && $alias !== '') {
                $functionImports[strtolower($alias)] = $baseName;
            } elseif ($defaultKind === 'class' && $alias !== '') {
                $classImports[$alias] = $baseName;
            }

            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
            }
        }
    }

    private function consumeTemplateDeclarationHeader(): bool
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '<') {
            return false;
        }

        $stream->advance();
        $stream->skipTrivia();
        if ($stream->isClosingAngle()) {
            return false;
        }

        while (true) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return false;
            }

            $lower = strtolower($tok->text);
            if ($lower === 'covariant' || $lower === 'contravariant') {
                $stream->advance();
                $stream->skipTrivia();
                $tok = $stream->current();
            }

            if ($tok === null || ! TokenStream::isIdentifierLike($tok)) {
                return false;
            }

            $this->templates[$tok->text] = true;
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentText() !== null && strtolower($stream->currentText()) === 'of') {
                $stream->advance();
                $stream->skipTrivia();
                $this->parseAndInspectType(false, false);
                $stream->skipTrivia();
            }

            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();
                $this->parseAndInspectType(false, false);
                $stream->skipTrivia();
            }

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

            return false;
        }

        return $stream->consumeClosingAngle() !== null;
    }

    /**
     * @return array{min: int, max: int}
     */
    private function parseAliasTemplateHeader(): array
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '<') {
            return ['min' => 0, 'max' => 0];
        }

        $stream->advance();
        $min = 0;
        $max = 0;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            if ($stream->isClosingAngle()) {
                break;
            }
            $tok = $stream->current();
            if ($tok === null || ! TokenStream::isIdentifierLike($tok)) {
                break;
            }

            $this->templates[$tok->text] = true;
            $max++;
            $hasDefault = false;
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentText() !== null && strtolower($stream->currentText()) === 'of') {
                $stream->advance();
                $stream->skipTrivia();
                $this->parseAndInspectType(false, false);
                $stream->skipTrivia();
            }

            if ($stream->currentText() === '=') {
                $hasDefault = true;
                $stream->advance();
                $stream->skipTrivia();
                $this->parseAndInspectType(false, false);
                $stream->skipTrivia();
            }

            if (! $hasDefault) {
                $min++;
            }

            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
            }

            break;
        }

        if ($stream->isClosingAngle()) {
            $stream->consumeClosingAngle();
        }

        return ['min' => $min, 'max' => $max];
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

    private function consumeAndCheckGenericArgs(
        string $rawTargetName,
        string $kind,
        bool $allowVariance,
    ): void {
        $stream = $this->stream;
        if ($stream->currentText() !== '<') {
            return;
        }

        $genStart = $stream->currentOffset();

        try {
            $gen = TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->dummyAliasNatives,
                allowVariance: $allowVariance,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            return;
        }

        if ($kind === 'classlike') {
            $this->checkClasslikeArity($rawTargetName, \count($gen['phpDocArgs']), $genStart, $gen['endOffset']);
        }

        $this->inspectNestedArgsFromOffset($genStart, $gen['endOffset'], $this->templates, $this->scopeAliases);
    }

    /**
     * @param array<string, array{min: int, max: int}|null> $baseAliases
     *
     * @return array<string, array{min: int, max: int}|null>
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
     * @param array<string, array{min: int, max: int}|null> $baseAliases
     *
     * @return array<string, array{min: int, max: int}|null>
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
                if ($lower === 'type' && $this->isTypeAliasDeclarationStart()) {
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

                if ($lower === 'import' && $this->isImportTypeStart()) {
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

    private function scanParenExpressionArgs(): void
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '(') {
            return;
        }

        $stream->advance();
        $depth = 1;

        while (! $stream->eof() && $depth > 0) {
            $stream->skipTrivia();
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->text === '(') {
                $depth++;
                $stream->advance();

                continue;
            }
            if ($t->text === ')') {
                $depth--;
                $stream->advance();

                continue;
            }
            if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                $this->processAnonymousClass();

                continue;
            }
            if (($t->id === \T_FUNCTION || $t->id === \T_FN || $t->id === \T_STATIC) && ! $this->startsHyphenatedType()) {
                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    if ($this->tryProcessDeclaration()) {
                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
                }
            }
            if ($this->tryProcessExpressionToken()) {
                continue;
            }
            $stream->advance();
        }
    }

    private function skipToParamEnd(bool $isPromoted = false): void
    {
        $stream = $this->stream;
        $paren = 0;
        $bracket = 0;
        $brace = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }

            if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                $this->processAnonymousClass();

                continue;
            }

            if (
                $t->id === \T_FUNCTION
                || $t->id === \T_FN
                || ($t->id === \T_STATIC && ! $this->startsHyphenatedType())
            ) {
                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    if ($this->tryProcessDeclaration()) {
                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
                }
            }

            if ($isPromoted && $paren === 0 && $bracket === 0 && $brace === 0 && $t->id === \ord('{')) {
                $this->processPropertyHooks();

                continue;
            }

            if ($t->text === '(') {
                $paren++;
            } elseif ($t->text === ')') {
                if ($paren === 0 && $bracket === 0 && $brace === 0) {
                    return;
                }
                if ($paren > 0) {
                    $paren--;
                }
            } elseif ($t->text === '[') {
                $bracket++;
            } elseif ($t->text === ']') {
                if ($bracket > 0) {
                    $bracket--;
                }
            } elseif (TokenStream::isOpenBrace($t)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($t)) {
                if ($brace > 0) {
                    $brace--;
                }
            } elseif ($t->text === ',' && $paren === 0 && $bracket === 0 && $brace === 0) {
                return;
            } elseif ($this->tryProcessExpressionToken()) {
                continue;
            }

            $stream->advance();
        }
    }

    private function startsHyphenatedType(): bool
    {
        return $this->stream->rawPeek(1)?->text === '-'
            && TokenStream::isIdentifierLike($this->stream->rawPeek(2));
    }

    private function isTypeAliasDeclarationStart(): bool
    {
        $second = $this->stream->peekSignificant(1);
        if ($second === null || ! TokenStream::isIdentifierLike($second)) {
            return false;
        }
        $third = $this->stream->peekSignificant(2);

        return $third !== null && ($third->text === '=' || $third->text === '<');
    }

    private function isImportTypeStart(): bool
    {
        $second = $this->stream->peekSignificant(1);
        if ($second === null || strtolower($second->text) !== 'type') {
            return false;
        }
        $third = $this->stream->peekSignificant(2);

        return $third !== null && (TokenStream::isIdentifierLike($third) || $third->text === '{');
    }

    private function previousSignificantToken(int $beforeIndex): ?PhpToken
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $this->stream->tokenAt($i);
            if ($tok !== null && ! TokenStream::isTrivia($tok)) {
                return $tok;
            }
        }

        return null;
    }

    private static function isPrecededByDoubleColon(TokenStream $stream, int $beforeIndex): bool
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $stream->tokenAt($i);
            if ($tok === null || TokenStream::isTrivia($tok)) {
                continue;
            }

            return $tok->id === \T_DOUBLE_COLON;
        }

        return false;
    }

    private static function isModifierToken(PhpToken $tok): bool
    {
        if (isset(self::MODIFIER_TOKENS[$tok->id])) {
            return true;
        }

        return (\defined('T_PUBLIC_SET') && $tok->id === \constant('T_PUBLIC_SET'))
            || (\defined('T_PROTECTED_SET') && $tok->id === \constant('T_PROTECTED_SET'))
            || (\defined('T_PRIVATE_SET') && $tok->id === \constant('T_PRIVATE_SET'));
    }

    /**
     * @param array<string, array{min: int, max: int}|null> $aliases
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

    private static function shortName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');

        return $pos !== false ? substr($fqcn, $pos + 1) : $fqcn;
    }

    private static function skipAngles(TokenStream $stream): void
    {
        if ($stream->currentText() !== '<') {
            return;
        }
        $stream->advance();
        $depth = 1;
        while (! $stream->eof() && $depth > 0) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }
            if ($t->text === '<') {
                $depth++;
                $stream->advance();
            } elseif ($stream->isClosingAngle()) {
                $stream->consumeClosingAngle();
                $depth--;
            } else {
                $stream->advance();
            }
        }
    }

    /**
     * @return list<int>
     */
    private static function computeLineStarts(string $text): array
    {
        /** @var list<int> $starts */
        $starts = [0];
        $offset = 0;

        while (($nlPos = strpos($text, "\n", $offset)) !== false) {
            $starts[] = $nlPos + 1;
            $offset = $nlPos + 1;
        }

        return $starts;
    }

    /**
     * @param list<int> $lineStarts
     *
     * @return array{line: int, column: int}
     */
    private static function offsetToUtf16Position(string $text, array $lineStarts, int $offset): array
    {
        $clamped = max(0, min($offset, \strlen($text)));
        $low = 0;
        $high = \count($lineStarts) - 1;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($lineStarts[$mid] <= $clamped) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        $lineStart = $lineStarts[$low];
        $pos = $lineStart;
        $units = 0;

        while ($pos < $clamped) {
            $byte = \ord($text[$pos]);
            if ($byte < 0x80) {
                $pos += 1;
                $units += 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $pos += 2;
                $units += 1;
            } elseif (($byte & 0xF0) === 0xE0) {
                $pos += 3;
                $units += 1;
            } elseif (($byte & 0xF8) === 0xF0) {
                $pos += 4;
                $units += 2;
            } else {
                $pos += 1;
                $units += 1;
            }
        }

        return ['line' => $low, 'column' => $units];
    }
}
