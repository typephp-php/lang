<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\SourceMap;
use TypePHP\Lang\TranspileResult;

/**
 * Structural Phase 1 transpiler converting .tphp source into valid PHP 8.3+ with squished PHPDocs
 * (or multi-line PHPDocs in LSP mode) and exact 1-to-1 line preservation.
 *
 * Instantiated once per transpilation pass with flat declared properties for direct Zend Engine
 * property-slot access, zero closure allocations, and zero reference-boxed scope parameters.
 *
 * @phpstan-type FileClassMap array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}>
 *
 * @internal
 */
final class Transpiler
{
    public const string CACHE_VERSION = '8';

    private const array CONTROL_PAREN_TOKENS = [
        \T_IF => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_FOR => true,
        \T_FOREACH => true,
    ];

    private const array RESERVED_TYPE_NAMES = [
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
        'array' => true,
        'list' => true,
        'iterable' => true,
        'object' => true,
        'callable' => true,
        'mixed' => true,
        'resource' => true,
        'self' => true,
        'static' => true,
        'parent' => true,
        'scalar' => true,
        'number' => true,
        'numeric' => true,
        'truthy' => true,
        'falsy' => true,
        'falsey' => true,
    ];

    private const array UNAMBIGUOUS_CALL_TYPE_NAMES = [
        'int' => true,
        'integer' => true,
        'string' => true,
        'float' => true,
        'double' => true,
        'bool' => true,
        'boolean' => true,
        'object' => true,
        'mixed' => true,
        'void' => true,
        'never' => true,
        'iterable' => true,
        'callable' => true,
        'self' => true,
        'parent' => true,
        'static' => true,
        'scalar' => true,
        'number' => true,
        'numeric' => true,
        'array-key' => true,
        'resource' => true,
        'closure' => true,
        '\closure' => true,
    ];

    private readonly string $source;

    private readonly string $nl;

    /**
     * @var list<TranspileError>
     */
    private array $diagnostics = [];

    /**
     * Source byte offsets of closure/arrow assignment variables that received a synthesized `@var \Closure` tag in LSP mode.
     *
     * @var list<int>
     */
    private array $syntheticClosureVarOffsets = [];

    private string $namespace = '';

    /**
     * @var array<string, string>
     */
    private array $useImports = [];

    /**
     * @var FileClassMap
     */
    private array $fileClasses;

    /**
     * @var 'file'|'classlike'|'callable'|'hook'
     */
    private string $scopeKind = 'file';

    /**
     * @var array<string, true>
     */
    private array $templates = [];

    /**
     * @var array<string, string>
     */
    private array $aliasNativeTypes = [];

    /**
     * File/namespace-level `type` / `import type` definitions available for hoisting or top-level expansion.
     *
     * @var array<string, array{
     *     kind: 'type'|'import',
     *     tag: DocblockTag,
     *     phpDocRhs: ?string,
     *     nativeType: string,
     *     isGeneric: bool,
     *     deps: list<string>
     * }>
     */
    private array $fileAliases = [];

    /**
     * Tracks which file-level aliases have already emitted `SourceMap` relocations once.
     *
     * @var array<string, true>
     */
    private array $emittedFileAliasRelocations = [];

    /**
     * File-level alias names referenced inside the current top-level declaration.
     *
     * @var array<string, true>
     */
    private array $referencedFileAliases = [];

    /**
     * Alias names locally declared in the active classlike/callable scope (shadowing file-level aliases).
     *
     * @var array<string, true>
     */
    private array $localDeclaredAliases = [];

    /**
     * Alias names declared or imported directly in the active scope (for duplicate & cycle checks).
     *
     * @var array<string, array{line: int, start: int, end: int}>
     */
    private array $declaredScopeAliases = [];

    /**
     * Direct unguarded alias references in the active scope (for degenerate cycle detection).
     *
     * @var array<string, list<string>>
     */
    private array $scopeAliasUnguardedDeps = [];

    /**
     * @var list<string|DocblockTag>
     */
    private array $headerTags = [];

    /**
     * @var array<string, true>
     */
    private array $inheritedGenericArgTypes = [];

    /**
     * @var list<string>
     */
    private array $classParents = [];

    /**
     * @var array<string, list<bool>>
     */
    private array $classMethodMap = [];

    /**
     * @var array<string, 'untyped'|'mixed'>
     */
    private array $classPropMap = [];

    /**
     * @var 'class'|'interface'|'trait'|'enum'|null
     */
    private ?string $currentClassKind = null;

    private bool $hasThisScope = false;

    private int $enclosingScopeStartIdx = 0;

    /**
     * @var array<string, true>
     */
    private array $inheritedOuterVars = [];

    /**
     * Explicitly typed parameter and local variable names (`$var`) in the active scope.
     *
     * @var array<string, true>
     */
    private array $typedVars = [];

    private bool $inAnonymousClass = false;

    /**
     * Pending primary constructor state waiting to be emitted at a named class's `init { ... }` block.
     *
     * @var array{
     *     ctorTags: list<DocblockTag>,
     *     ctorParamNames: list<string>,
     *     ctorTypedVars: array<string, true>,
     *     relocatedParams: array{code: string, relocations: list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}>},
     *     relocatedParentArgs: array{code: string, relocations: list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}>}|null,
     *     emitted: bool
     * }|null
     */
    private ?array $pendingPrimaryInit = null;

    private function __construct(
        private readonly TokenStream $stream,
        private PatchSet $patches,
        private readonly bool $tolerant,
        private readonly bool $lspMode,
    ) {
        $this->source = $stream->source();
        $this->nl = str_contains($this->source, "\r\n") ? "\r\n" : "\n";
        $this->fileClasses = self::mayContainClassLike($this->source)
            ? HierarchySymbolScanner::extractClassesFromStream($stream)
            : [];
    }

    public static function transpile(string $source, string $filePath = ''): string
    {
        if ($source === '') {
            return '';
        }

        $stream = TokenStream::fromSource($source, $filePath);
        $patches = new PatchSet();

        StrictTypesEnforcer::process($stream, $patches);

        $transpiler = new self($stream, $patches, tolerant: false, lspMode: false);
        $transpiler->prescanFileNamespaceAliases(stopAtCloseBrace: false);
        $transpiler->scanBlock(stopAtCloseBrace: false);
        $transpiler->checkCurrentScopeAliasCycles();

        return $patches->apply($source);
    }

    public static function transpileWithMap(
        string $source,
        string $filePath = '',
        bool $tolerant = false,
        bool $lspMode = false,
    ): TranspileResult {
        if ($source === '') {
            return new TranspileResult('', SourceMap::fromSegments('', '', []), []);
        }

        $stream = TokenStream::fromSource($source, $filePath);
        $patches = new PatchSet();
        $transpiler = new self($stream, $patches, $tolerant, $lspMode);

        if ($tolerant) {
            $strictPatchCp = $patches->checkpoint();

            try {
                StrictTypesEnforcer::process($stream, $patches);
            } catch (TranspileError $e) {
                $patches->rollback($strictPatchCp);
                $transpiler->diagnostics[] = $e;
            }
        } else {
            StrictTypesEnforcer::process($stream, $patches);
        }

        $transpiler->prescanFileNamespaceAliases(stopAtCloseBrace: false);
        $transpiler->scanBlock(stopAtCloseBrace: false);
        $transpiler->checkCurrentScopeAliasCycles();

        usort(
            $transpiler->diagnostics,
            static fn (TranspileError $a, TranspileError $b): int => ($a->sourceLine <=> $b->sourceLine)
                ?: ($a->startOffset <=> $b->startOffset),
        );

        $applied = $patches->applyWithSegments($source);
        $sourceMap = SourceMap::fromSegments($source, $applied['code'], $applied['segments'], $applied['relocations']);

        return new TranspileResult(
            code: $applied['code'],
            sourceMap: $sourceMap,
            diagnostics: $transpiler->diagnostics,
            syntheticClosureVarOffsets: $transpiler->syntheticClosureVarOffsets,
        );
    }

    /**
     * Scans statements and declarations within a file/namespace, classlike, callable, or hook body.
     */
    private function scanBlock(bool $stopAtCloseBrace): void
    {
        $stream = $this->stream;
        $patches = $this->patches;
        $atStatementStart = true;
        $expectingCaseColon = false;
        $caseParenDepth = 0;
        $caseBracketDepth = 0;
        $caseTernaryDepth = 0;
        $expectingControlParen = false;
        $controlParenDepth = 0;
        $pendingAttrStartIdx = null;
        $pendingAttrStartOffset = null;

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
                if ($pendingAttrStartIdx === null) {
                    $pendingAttrStartIdx = $stream->index();
                    $pendingAttrStartOffset = $tok->pos;
                }
                $stream->skipAttributeGroups();

                continue;
            }

            if ($this->scopeKind === 'file' && $tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $this->checkCurrentScopeAliasCycles();
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $this->namespace = $parsedNs;
                    $this->useImports = [];
                    $this->fileAliases = [];
                    $this->aliasNativeTypes = [];
                    $this->emittedFileAliasRelocations = [];
                    $this->declaredScopeAliases = [];
                    $this->scopeAliasUnguardedDeps = [];
                    $prevTypedVars = $this->typedVars;
                    $this->typedVars = [];
                    $atStatementStart = true;

                    $stream->skipTrivia();
                    $afterNs = $stream->current();
                    if ($afterNs !== null && TokenStream::isOpenBrace($afterNs)) {
                        $stream->advance();
                        $this->prescanFileNamespaceAliases(stopAtCloseBrace: true);
                        $this->scanBlock(stopAtCloseBrace: true);
                        $this->checkCurrentScopeAliasCycles();
                        $this->fileAliases = [];
                        $this->aliasNativeTypes = [];
                        $this->emittedFileAliasRelocations = [];
                        $this->declaredScopeAliases = [];
                        $this->scopeAliasUnguardedDeps = [];
                        $this->typedVars = $prevTypedVars;
                    } else {
                        $this->prescanFileNamespaceAliases(stopAtCloseBrace: false);
                    }

                    continue;
                }
            }

            if ($this->scopeKind === 'file' && $tok->id === \T_USE) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                TphpSyntax::consumeFileUseImports($stream, $this->useImports);
                $atStatementStart = true;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $expectingCaseColon = false;
                $caseParenDepth = 0;
                $caseBracketDepth = 0;
                $caseTernaryDepth = 0;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
                $atStatementStart = true;

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                $expectingCaseColon = false;
                $caseParenDepth = 0;
                $caseBracketDepth = 0;
                $caseTernaryDepth = 0;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                $atStatementStart = true;

                continue;
            }

            if ($tok->id === \T_CASE || $tok->id === \T_DEFAULT) {
                $expectingCaseColon = true;
                $caseParenDepth = 0;
                $caseBracketDepth = 0;
                $caseTernaryDepth = 0;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                $atStatementStart = false;

                continue;
            }

            if ($expectingCaseColon) {
                if ($tok->text === '(') {
                    $caseParenDepth++;
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
                if ($tok->text === ')' && $caseParenDepth > 0) {
                    $caseParenDepth--;
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
                if ($tok->text === '[') {
                    $caseBracketDepth++;
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
                if ($tok->text === ']' && $caseBracketDepth > 0) {
                    $caseBracketDepth--;
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
                if ($tok->text === '?' && $caseParenDepth === 0 && $caseBracketDepth === 0) {
                    $caseTernaryDepth++;
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
                if ($tok->text === ':') {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    if ($caseParenDepth === 0 && $caseBracketDepth === 0 && $caseTernaryDepth === 0) {
                        $expectingCaseColon = false;
                        $stream->advance();
                        $atStatementStart = true;

                        continue;
                    }
                    if ($caseParenDepth === 0 && $caseBracketDepth === 0 && $caseTernaryDepth > 0) {
                        $caseTernaryDepth--;
                    }
                    $stream->advance();
                    $atStatementStart = false;

                    continue;
                }
            }

            if ($atStatementStart && ($tok->id === \T_ELSE || $tok->id === \T_DO)) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                $stream->skipTrivia();
                if ($tok->id === \T_ELSE && $stream->currentText() === ':') {
                    $stream->advance();
                }
                $atStatementStart = true;

                continue;
            }

            if ($atStatementStart && isset(self::CONTROL_PAREN_TOKENS[$tok->id])) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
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

            $stmtStartIdx = $stream->index();
            $stmtStreamCp = $this->tolerant ? $stream->checkpoint() : null;
            $stmtPatchCp = $this->tolerant ? $patches->checkpoint() : null;

            try {
                if ($atStatementStart && $tok->id === \T_STRING) {
                    $lower = strtolower($tok->text);
                    if ($lower === 'type' && TphpSyntax::isTypeAliasDeclarationStart($stream)) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        $this->processTypeAlias();
                        $atStatementStart = true;

                        continue;
                    }

                    if ($lower === 'import' && TphpSyntax::isImportTypeStart($stream)) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        $this->processImportType();
                        $atStatementStart = true;

                        continue;
                    }

                    if ($lower === 'export') {
                        $second = $stream->peekSignificant(1);
                        $third = $stream->peekSignificant(2);
                        $fourth = $stream->peekSignificant(3);
                        if (
                            $second !== null
                            && $second->id === \T_STRING
                            && strtolower($second->text) === 'type'
                            && $third !== null
                            && TokenStream::isIdentifierLike($third)
                            && $fourth !== null
                            && ($fourth->text === '=' || TphpSyntax::isGenericOpenToken($fourth))
                        ) {
                            throw new TranspileError(
                                "Remove `export` before `type {$third->text}`; `.tphp` type aliases are automatically importable via `import type`",
                                $stream->sourceFile(),
                                $tok->line,
                                'export_type_not_supported',
                                $tok->pos,
                                $tok->pos + \strlen($tok->text),
                            );
                        }
                    }
                }

                if ($atStatementStart && $this->scopeKind === 'classlike' && $tok->id === \T_USE) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $this->processTraitUse();
                    $atStatementStart = true;

                    continue;
                }

                if (
                    $atStatementStart
                    && $tok->id === \T_STRING
                    && strtolower($tok->text) === 'init'
                ) {
                    $nextAfterInit = $stream->peekSignificant(1);
                    if ($nextAfterInit !== null && $nextAfterInit->id === \ord('{')) {
                        $attrIdx = $pendingAttrStartIdx;
                        $attrOffset = $pendingAttrStartOffset;
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;

                        if ($this->scopeKind === 'classlike') {
                            $this->processInitBlock($attrIdx, $attrOffset);
                        } else {
                            $this->reportOrThrow(new TranspileError(
                                'Initialization block `init {}` is only allowed in a named class with a primary constructor',
                                $stream->sourceFile(),
                                $tok->line,
                                'invalid_init_block',
                                $tok->pos,
                                $tok->pos + \strlen($tok->text),
                            ));
                            $stream->advance();
                            $stream->skipTrivia();
                            if ($stream->current()?->id === \ord('{')) {
                                $stream->skipBalanced('{', '}');
                            }
                        }
                        $atStatementStart = true;

                        continue;
                    }

                    if ($this->scopeKind === 'classlike' && $nextAfterInit !== null && $nextAfterInit->text === '(') {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;

                        throw new TranspileError(
                            'Use `init { ... }` without parentheses for primary constructor initialization blocks',
                            $stream->sourceFile(),
                            $tok->line,
                            'invalid_init_block',
                            $tok->pos,
                            $tok->pos + \strlen($tok->text),
                        );
                    }
                }

                if ($tok->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $this->processAnonymousClass();
                    $atStatementStart = false;

                    continue;
                }

                if (
                    $tok->text === '<'
                    && $this->canStartShorthandGenericArrow($pendingAttrStartIdx ?? $stream->index())
                    && $this->tryProcessShorthandGenericArrow(
                        null,
                        null,
                        $pendingAttrStartIdx,
                        $pendingAttrStartOffset,
                        $this->hasThisScope,
                    )
                ) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $atStatementStart = false;

                    continue;
                }

                if (
                    $tok->id === \T_STATIC
                    && ! TphpSyntax::startsHyphenatedType($stream)
                    && $stream->peekSignificant(1)?->text === '<'
                    && $this->canStartShorthandGenericArrow($pendingAttrStartIdx ?? $stream->index())
                ) {
                    $staticTok = $tok;
                    $staticIdx = $stream->index();
                    $cp = $stream->checkpoint();
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($this->tryProcessShorthandGenericArrow(
                        $staticTok,
                        $staticIdx,
                        $pendingAttrStartIdx,
                        $pendingAttrStartOffset,
                        false,
                    )) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        $atStatementStart = false;

                        continue;
                    }
                    $stream->rollback($cp);
                }

                if (
                    ! TphpSyntax::startsHyphenatedType($stream)
                    && (TphpSyntax::isModifierToken($tok) || isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id]) || $tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_CONST)
                ) {
                    $attrIdx = $pendingAttrStartIdx;
                    $attrOffset = $pendingAttrStartOffset;
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;

                    if ($this->tryProcessDeclaration($attrIdx, $attrOffset)) {
                        $atStatementStart = true;

                        continue;
                    }
                }

                if (
                    $atStatementStart
                    && $this->scopeKind !== 'classlike'
                    && $tok->id === \T_VARIABLE
                ) {
                    $this->recordByRefAliasIfTyped($tok);
                    if ($this->tryProcessStatementVarNew()) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        $atStatementStart = false;

                        continue;
                    }
                    if ($this->lspMode && $this->tryProcessAssignedClosure()) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        $atStatementStart = false;

                        continue;
                    }
                }

                if (
                    $atStatementStart
                    && $this->scopeKind !== 'classlike'
                    && $this->tryProcessTypedLocal()
                ) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $atStatementStart = false;

                    continue;
                }

                if ($this->tryProcessExpressionToken()) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $atStatementStart = false;

                    continue;
                }
            } catch (TranspileError $e) {
                if (! $this->tolerant || $stmtStreamCp === null || $stmtPatchCp === null) {
                    throw $e;
                }

                $patches->rollback($stmtPatchCp);
                $this->diagnostics[] = $e;
                $stream->rollback($stmtStreamCp);
                $this->recoverFromError($stmtStartIdx);
                $expectingControlParen = false;
                $controlParenDepth = 0;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $atStatementStart = true;

                continue;
            }

            $pendingAttrStartIdx = null;
            $pendingAttrStartOffset = null;
            $stream->advance();
            $atStatementStart = false;
        }
    }

    /**
     * Scans the expression body of an arrow function (`=> expr`) using active template and alias scopes,
     * stopping before any unmatched `,`, `;`, `)`, `]`, or `}`.
     */
    private function scanArrowBody(?int &$lastExprEndOffset = null): void
    {
        $lastExprEndOffset = null;
        $stream = $this->stream;
        $stream->skipTrivia();
        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            return;
        }
        $stream->advance();

        $parenDepth = 0;
        $bracketDepth = 0;
        $ternaryDepth = 0;
        $pendingAttrStartIdx = null;
        $pendingAttrStartOffset = null;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                $lastExprEndOffset = $tok->pos + \strlen($tok->text);

                continue;
            }

            if (
                $parenDepth === 0
                && $bracketDepth === 0
                && (
                    $tok->text === ';'
                    || $tok->text === ','
                    || $tok->text === ')'
                    || $tok->text === ']'
                    || ($tok->text === ':' && $ternaryDepth === 0)
                    || TokenStream::isCloseBrace($tok)
                    || $tok->id === \T_CLOSE_TAG
                )
            ) {
                return;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                if ($pendingAttrStartIdx === null) {
                    $pendingAttrStartIdx = $stream->index();
                    $pendingAttrStartOffset = $tok->pos;
                }
                $stream->skipAttributeGroups();
                $lastExprEndOffset = $stream->currentOffset();

                continue;
            }

            if ($tok->text === '(') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $parenDepth++;
                $stream->advance();
                $lastExprEndOffset = $tok->pos + 1;

                continue;
            }

            if ($tok->text === ')') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $parenDepth--;
                $stream->advance();
                $lastExprEndOffset = $tok->pos + 1;

                continue;
            }

            if ($tok->text === '[') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $bracketDepth++;
                $stream->advance();
                $lastExprEndOffset = $tok->pos + 1;

                continue;
            }

            if ($tok->text === ']') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $bracketDepth--;
                $stream->advance();
                $lastExprEndOffset = $tok->pos + 1;

                continue;
            }

            if ($parenDepth === 0 && $bracketDepth === 0 && $tok->text === '?') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $ternaryDepth++;
                $stream->advance();
                $lastExprEndOffset = $tok->pos + 1;

                continue;
            }

            if ($parenDepth === 0 && $bracketDepth === 0 && $tok->text === ':' && $ternaryDepth > 0) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $ternaryDepth--;
                $stream->advance();
                $lastExprEndOffset = $tok->pos + 1;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();

                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    $this->scanBlock(stopAtCloseBrace: true);
                } finally {
                    $this->scopeKind = $prevScope;
                }
                $lastExprEndOffset = $stream->currentOffset();

                continue;
            }

            if ($tok->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $this->processAnonymousClass();
                $lastExprEndOffset = $stream->currentOffset();

                continue;
            }

            if (
                $tok->text === '<'
                && $this->canStartShorthandGenericArrow($pendingAttrStartIdx ?? $stream->index())
                && $this->tryProcessShorthandGenericArrow(
                    null,
                    null,
                    $pendingAttrStartIdx,
                    $pendingAttrStartOffset,
                    $this->hasThisScope,
                )
            ) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $lastExprEndOffset = $stream->currentOffset();

                continue;
            }

            if (
                $tok->id === \T_STATIC
                && ! TphpSyntax::startsHyphenatedType($stream)
                && $stream->peekSignificant(1)?->text === '<'
                && $this->canStartShorthandGenericArrow($pendingAttrStartIdx ?? $stream->index())
            ) {
                $staticTok = $tok;
                $staticIdx = $stream->index();
                $cp = $stream->checkpoint();
                $stream->advance();
                $stream->skipTrivia();
                if ($this->tryProcessShorthandGenericArrow(
                    $staticTok,
                    $staticIdx,
                    $pendingAttrStartIdx,
                    $pendingAttrStartOffset,
                    false,
                )) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $lastExprEndOffset = $stream->currentOffset();

                    continue;
                }
                $stream->rollback($cp);
            }

            if (($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC) && ! TphpSyntax::startsHyphenatedType($stream)) {
                $attrIdx = $pendingAttrStartIdx;
                $attrOffset = $pendingAttrStartOffset;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    if ($this->tryProcessDeclaration($attrIdx, $attrOffset)) {
                        $lastExprEndOffset = $stream->currentOffset();

                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
                }
            }

            if ($this->tryProcessExpressionToken()) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $lastExprEndOffset = $stream->currentOffset();

                continue;
            }

            $pendingAttrStartIdx = null;
            $pendingAttrStartOffset = null;
            $stream->advance();
            $lastExprEndOffset = $tok->pos + \strlen($tok->text);
        }
    }

    /**
     * Dispatches modifiers + classlike / function / fn / property / const declarations.
     */
    private function tryProcessDeclaration(
        ?int $pendingAttrStartIdx = null,
        ?int $pendingAttrStartOffset = null,
    ): bool {
        $stream = $this->stream;
        $startCp = $stream->checkpoint();
        $firstTokenIdx = $stream->index();
        $firstTok = $stream->current();
        if ($firstTok === null) {
            return false;
        }

        $prevSig = TphpSyntax::previousSignificantToken($stream, $firstTokenIdx);
        if (
            $prevSig !== null
            && (
                $prevSig->id === \T_DOUBLE_COLON
                || $prevSig->id === \T_OBJECT_OPERATOR
                || $prevSig->id === \T_NULLSAFE_OBJECT_OPERATOR
            )
        ) {
            return false;
        }

        if ($stream->peekSignificant(1)?->text === ':') {
            return false;
        }

        $isStatic = false;
        $isAbstract = false;
        $hasModifiers = false;

        while (true) {
            $curr = $stream->current();
            if ($curr === null) {
                break;
            }

            if (TphpSyntax::isModifierToken($curr) && ! TphpSyntax::startsHyphenatedType($stream)) {
                $hasModifiers = true;
                if ($curr->id === \T_STATIC) {
                    $isStatic = true;
                } elseif ($curr->id === \T_ABSTRACT) {
                    $isAbstract = true;
                }
                $stream->advance();
                $stream->skipTrivia();

                TphpSyntax::skipAsymmetricVisibilityParens($stream);

                continue;
            }

            break;
        }

        $targetTok = $stream->current();
        if ($targetTok === null) {
            $stream->rollback($startCp);

            return false;
        }

        if ($hasModifiers && TphpSyntax::isGenericOpenToken($targetTok)) {
            $span = $this->measureGenericAngleSpan($stream);
            $afterTok = null;
            if ($span !== null) {
                $afterCp = $stream->checkpoint();
                $stream->rollback($span['afterCheckpoint']);
                $stream->skipTrivia();
                $afterTok = $stream->current();
                $stream->rollback($afterCp);
            }

            if ($afterTok !== null && $afterTok->id === \T_FUNCTION) {
                $this->throwForbiddenGenericSpan(
                    'invalid_template_placement',
                    'Generic type parameters must be placed after the method name (e.g. `function name<T>(...)`)',
                );
            }

            if ($afterTok !== null && isset(TphpSyntax::CLASSLIKE_TOKENS[$afterTok->id])) {
                if ($afterTok->id === \T_ENUM) {
                    $this->throwForbiddenGenericSpan(
                        'invalid_template_placement',
                        'Enums cannot declare generic type parameters',
                    );
                }

                $kindWord = strtolower($afterTok->text);
                $this->throwForbiddenGenericSpan(
                    'invalid_template_placement',
                    "Generic type parameters must be placed after the {$kindWord} name (e.g. `{$kindWord} Name<T>`)",
                );
            }

            if ($this->scopeKind === 'classlike' && $afterTok !== null && $afterTok->id === \T_CONST) {
                $this->throwForbiddenGenericSpan(
                    'invalid_generic_constant',
                    'Constants cannot declare generic type parameters',
                );
            }

            if ($this->scopeKind === 'classlike') {
                $this->throwForbiddenGenericSpan(
                    'invalid_generic_property',
                    'Properties cannot declare generic type parameters; declare `<T>` on the enclosing class instead (e.g. `class Box<T> { public T $value; }`)',
                );
            }
        }

        $docSearchIdx = $pendingAttrStartIdx ?? $firstTokenIdx;
        $declStartOffset = $pendingAttrStartOffset ?? $firstTok->pos;

        if (isset(TphpSyntax::CLASSLIKE_TOKENS[$targetTok->id]) && ! TphpSyntax::startsHyphenatedType($stream)) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            $this->processClassLike($declStartOffset, $existingDoc);

            return true;
        }

        if ($targetTok->id === \T_FUNCTION) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            $nextSig = $stream->peekSignificant(1);
            $afterAmp = ($nextSig !== null && $nextSig->text === '&') ? $stream->peekSignificant(2) : $nextSig;
            $isClosure = $afterAmp !== null && ($afterAmp->text === '(' || TphpSyntax::isGenericOpenToken($afterAmp));

            if ($isClosure) {
                $this->processClosure($declStartOffset, $existingDoc, $isStatic);
            } else {
                $this->processFunctionOrMethod(
                    $declStartOffset,
                    $existingDoc,
                    $this->scopeKind === 'classlike',
                    $isStatic,
                    $isAbstract,
                );
            }

            return true;
        }

        if ($targetTok->id === \T_FN) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            $this->processArrowFunction($declStartOffset, $existingDoc, $isStatic);

            return true;
        }

        if ($targetTok->id === \T_CONST) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            $this->processConst($declStartOffset, $existingDoc, $this->scopeKind === 'classlike');

            return true;
        }

        if ($hasModifiers && $this->scopeKind === 'classlike') {
            if (
                $targetTok->id === \T_STRING
                && strtolower($targetTok->text) === 'init'
                && ($stream->peekSignificant(1)?->id === \ord('{') || $stream->peekSignificant(1)?->text === '(')
            ) {
                throw new TranspileError(
                    'Initialization block `init {}` cannot have modifiers; primary constructors are always public',
                    $stream->sourceFile(),
                    $firstTok->line,
                    'invalid_init_block',
                    $firstTok->pos,
                    $targetTok->pos + \strlen($targetTok->text),
                );
            }

            if ($targetTok->id === \T_VARIABLE) {
                $this->processUntypedProperty();

                return true;
            }

            if ($isStatic && $targetTok->id === \T_DOUBLE_COLON) {
                $stream->rollback($startCp);

                return false;
            }

            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            if ($this->tryProcessTypedProperty($declStartOffset, $existingDoc)) {
                return true;
            }
        }

        $stream->rollback($startCp);

        return false;
    }

    private function processClassLike(int $declStartOffset, ?PhpToken $existingDoc): void
    {
        $stream = $this->stream;
        $kindTok = $stream->advance();
        $isClass = $kindTok !== null && $kindTok->id === \T_CLASS;
        $isEnum = $kindTok !== null && $kindTok->id === \T_ENUM;
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $classFqcn = $this->namespace !== '' ? $this->namespace . '\\' . $nameTok->text : $nameTok->text;
        $stream->advance();

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevAliases = $this->aliasNativeTypes;
        $prevHeaderTags = $this->headerTags;
        $prevInheritedArgs = $this->inheritedGenericArgTypes;
        $prevClassParents = $this->classParents;
        $prevClassMethods = $this->classMethodMap;
        $prevClassProps = $this->classPropMap;
        $prevClassKind = $this->currentClassKind;
        $prevHasThis = $this->hasThisScope;
        $prevReferenced = $this->referencedFileAliases;
        $prevLocalDeclared = $this->localDeclaredAliases;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
        $prevTypedVars = $this->typedVars;
        $prevInAnonymousClass = $this->inAnonymousClass;
        $prevPendingPrimaryInit = $this->pendingPrimaryInit;
        $isTopLevelDecl = ($prevScopeKind === 'file');
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }

        $this->scopeKind = 'classlike';
        $this->headerTags = [];
        $this->inheritedGenericArgTypes = [];
        $this->classParents = [];
        $this->classMethodMap = [];
        $this->classPropMap = [];
        $this->currentClassKind = match ($kindTok?->id) {
            \T_INTERFACE => 'interface',
            \T_TRAIT => 'trait',
            \T_ENUM => 'enum',
            default => 'class',
        };
        $this->hasThisScope = false;
        $this->typedVars = [];
        $this->inAnonymousClass = false;
        $this->pendingPrimaryInit = null;

        $prevDeclaredScopeAliases = $this->declaredScopeAliases;
        $prevScopeAliasUnguardedDeps = $this->scopeAliasUnguardedDeps;
        $this->declaredScopeAliases = [];
        $this->scopeAliasUnguardedDeps = [];

        try {
            $openTok = $stream->rawPeek();
            if ($openTok !== null && TphpSyntax::isGenericOpenToken($openTok)) {
                if ($isEnum) {
                    throw new TranspileError(
                        "Enums cannot declare generic type parameters (`enum {$nameTok->text}<...>` is not allowed because enum cases are singletons)",
                        $stream->sourceFile(),
                        $openTok->line,
                    );
                }

                $tpl = $this->parseTemplateDeclarationList(allowVariance: true);
                foreach ($tpl['tags'] as $tag) {
                    $this->headerTags[] = $tag;
                }
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->current() !== null) {
                    $stream->advance();
                }
                $stream->skipTrivia();
            }

            $maybeVis = $stream->current();
            if (
                $maybeVis !== null
                && TphpSyntax::isVisibilityToken($maybeVis)
                && $stream->peekSignificant(1)?->text === '('
            ) {
                throw new TranspileError(
                    "Primary constructors are always public; remove `{$maybeVis->text}` before `(` or declare `{$maybeVis->text} function __construct(...)` inside the class body",
                    $stream->sourceFile(),
                    $maybeVis->line,
                    'invalid_primary_constructor_visibility',
                    $maybeVis->pos,
                    $maybeVis->pos + \strlen($maybeVis->text),
                );
            }

            $hasPrimaryCtor = false;
            $primaryCtorRelocated = false;
            $primaryCtorOpenIdx = 0;
            $primaryCtorOpenPos = 0;
            $primaryCtorClosePos = 0;
            $primaryCtorEnd = 0;
            $primaryCtorHasSpaceBefore = false;
            /** @var list<DocblockTag> $primaryCtorTags */
            $primaryCtorTags = [];
            /** @var list<array{name: string, line: int, startOffset: int, endOffset: int}> $unpromotedPrimaryParams */
            $unpromotedPrimaryParams = [];
            /** @var array{code: string, relocations: list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}>}|null $relocatedParams */
            $relocatedParams = null;
            /** @var array{code: string, relocations: list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}>}|null $relocatedParentArgs */
            $relocatedParentArgs = null;
            $parentArgsStart = null;
            $parentArgsEnd = null;
            $prescannedBodyAliases = false;
            $hasInitBlock = false;
            /** @var array{0: int, 1: int}|null $firstInitBraceCp */
            $firstInitBraceCp = null;
            /** @var list<string> $ctorParamNames */
            $ctorParamNames = [];
            /** @var array<string, true> $ctorTypedVars */
            $ctorTypedVars = [];
            $parentArgsDynamic = false;
            /** @var array<string, true> $referencedInParentArgs */
            $referencedInParentArgs = [];
            $parentArgsTargetName = null;

            if ($stream->currentText() === '(') {
                /** @var PhpToken $ctorOpenTok */
                $ctorOpenTok = $stream->current();
                if (! $isClass) {
                    $kindLabel = $kindTok !== null ? ucfirst(strtolower($kindTok->text)) : 'Declaration';

                    throw new TranspileError(
                        "{$kindLabel} '{$nameTok->text}' cannot declare a primary constructor; primary constructors are only supported on classes",
                        $stream->sourceFile(),
                        $ctorOpenTok->line,
                        'invalid_primary_constructor',
                        $ctorOpenTok->pos,
                        $ctorOpenTok->pos + 1,
                    );
                }

                $hasPrimaryCtor = true;
                $primaryCtorOpenIdx = $stream->index();
                $primaryCtorOpenPos = $ctorOpenTok->pos;
                $prevRaw = $stream->tokenAt($primaryCtorOpenIdx - 1);
                $primaryCtorHasSpaceBefore = $prevRaw !== null && $prevRaw->id === \T_WHITESPACE;

                $prescan = $this->prescanPrimaryConstructorContext($nameTok->text, $ctorOpenTok, $prevAliases);
                $hasInitBlock = $prescan['initBlocks'] !== [];
                $firstInitBraceCp = $hasInitBlock ? $prescan['initBlocks'][0]['braceCheckpoint'] : null;
                $primaryCtorRelocated = $prescan['hasExtendsOrImplements'] || $hasInitBlock;
                $this->classParents = $prescan['parents'];
                $this->aliasNativeTypes = $prescan['aliases'];
                $this->localDeclaredAliases = [...$prevLocalDeclared, ...$prescan['declaredAliases']];
                $prescannedBodyAliases = true;

                if ($prescan['duplicateCtorTok'] !== null) {
                    $dupTok = $prescan['duplicateCtorTok'];
                    $this->reportOrThrow(new TranspileError(
                        "Class '{$nameTok->text}' cannot declare `__construct()` alongside a primary constructor",
                        $stream->sourceFile(),
                        $dupTok->line,
                        'duplicate_constructor',
                        $dupTok->pos,
                        $dupTok->pos + \strlen($dupTok->text),
                    ));
                }

                /** @var list<bool> $ctorMixedFlags */
                $ctorMixedFlags = [];
                /** @var list<string> $ctorParamNames */
                $ctorParamNames = [];

                if ($primaryCtorRelocated) {
                    $outerPatches = $this->patches;
                    $ctorPatches = new PatchSet();
                    $this->patches = $ctorPatches;

                    try {
                        $primaryCtorTags = $this->processParameterList(
                            [],
                            $ctorMixedFlags,
                            null,
                            $ctorParamNames,
                            isPrimaryConstructor: true,
                            allowUnpromotedPrimaryParams: $prescan['hasParentCtorArgs'] || $hasInitBlock,
                            unpromotedPrimaryParams: $unpromotedPrimaryParams,
                        );
                    } finally {
                        $this->patches = $outerPatches;
                    }

                    $primaryCtorEnd = $stream->currentOffset();
                    $primaryCtorClosePos = $primaryCtorEnd - 1;
                    $relocatedParams = $this->applySubPatchesToSlice($ctorPatches, $primaryCtorOpenPos, $primaryCtorEnd);
                } else {
                    $primaryCtorTags = $this->processParameterList(
                        [],
                        $ctorMixedFlags,
                        null,
                        $ctorParamNames,
                        isPrimaryConstructor: true,
                        allowUnpromotedPrimaryParams: false,
                        unpromotedPrimaryParams: $unpromotedPrimaryParams,
                    );
                    $primaryCtorEnd = $stream->currentOffset();
                    $primaryCtorClosePos = $primaryCtorEnd - 1;
                }

                $this->classParents = [];
                $ctorTypedVars = $this->typedVars;
                $this->typedVars = [];
            }

            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr)) {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $isExtends = $curr->id === \T_EXTENDS;
                    $tagKind = $isExtends ? '@extends' : '@implements';
                    $stream->advance();

                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $parentTok = $stream->current();
                        if ($parentTok === null || ! TokenStream::isNameToken($parentTok)) {
                            break;
                        }

                        $parentName = $parentTok->text;
                        $this->classParents[] = HierarchySymbolScanner::resolveName($parentName, $this->namespace, $this->useImports);
                        $stream->advance();

                        if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                            $genStart = $stream->currentOffset();
                            $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $prevAliases, allowVariance: false);
                            $this->replacePreservingLines($genStart, $gen['endOffset'], '');
                            $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
                            $tagPrefix = $tagKind . ' ' . $parentName;
                            $this->headerTags[] = new DocblockTag($tagPrefix . $argsSpan, [[
                                'srcStart' => $genStart,
                                'srcEnd' => $gen['endOffset'],
                                'tagRelStart' => \strlen($tagPrefix),
                                'tagRelEnd' => \strlen($tagPrefix) + \strlen($argsSpan),
                            ]]);
                            $this->recordInheritedGenericArgTypes($gen['phpDocArgs']);
                            $this->recordUsedFileAliases(implode(', ', $gen['phpDocArgs']));
                        }

                        $stream->skipTrivia();
                        if ($stream->currentText() === '(') {
                            /** @var PhpToken $argOpenTok */
                            $argOpenTok = $stream->current();
                            if (! $isExtends) {
                                throw new TranspileError(
                                    "Interface '{$parentName}' cannot receive constructor arguments in `implements`",
                                    $stream->sourceFile(),
                                    $argOpenTok->line,
                                    'invalid_implements_constructor_args',
                                    $argOpenTok->pos,
                                    $argOpenTok->pos + 1,
                                );
                            }
                            if (! $hasPrimaryCtor) {
                                throw new TranspileError(
                                    "Parent constructor arguments `extends {$parentName}(...)` are only allowed on classes with a primary constructor",
                                    $stream->sourceFile(),
                                    $argOpenTok->line,
                                    'invalid_parent_constructor_args',
                                    $argOpenTok->pos,
                                    $argOpenTok->pos + 1,
                                );
                            }

                            $parentArgsTargetName = $parentName;
                            if ($unpromotedPrimaryParams !== []) {
                                if (ClosureCaptureScanner::hasDynamicVarAccessInParenArgs($stream)) {
                                    $parentArgsDynamic = true;
                                } else {
                                    /** @var array<string, true> $availableUnpromoted */
                                    $availableUnpromoted = [];
                                    foreach ($unpromotedPrimaryParams as $uParam) {
                                        $availableUnpromoted[$uParam['name']] = true;
                                    }
                                    $referencedInParentArgs = ClosureCaptureScanner::findReferencedVarsInParenArgs($stream, $availableUnpromoted);
                                }
                            }

                            $parentArgsStart = $argOpenTok->pos;
                            $outerPatches = $this->patches;
                            $parentArgPatches = new PatchSet();
                            $this->patches = $parentArgPatches;
                            $savedHasThis = $this->hasThisScope;
                            $savedScopeStart = $this->enclosingScopeStartIdx;
                            $this->hasThisScope = true;
                            $this->enclosingScopeStartIdx = $primaryCtorOpenIdx;

                            try {
                                $this->scanAnonymousClassCtorArgs();
                            } finally {
                                $this->patches = $outerPatches;
                                $this->hasThisScope = $savedHasThis;
                                $this->enclosingScopeStartIdx = $savedScopeStart;
                            }

                            $parentArgsEnd = $stream->currentOffset();
                            $relocatedParentArgs = $this->applySubPatchesToSlice($parentArgPatches, $parentArgsStart, $parentArgsEnd);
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

                break;
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                if ($hasPrimaryCtor && $unpromotedPrimaryParams !== []) {
                    $this->assertUnpromotedPrimaryParamsUsed(
                        $unpromotedPrimaryParams,
                        $parentArgsTargetName,
                        $parentArgsDynamic,
                        $referencedInParentArgs,
                        $firstInitBraceCp,
                    );
                }

                if ($hasPrimaryCtor && $hasInitBlock && $relocatedParams !== null) {
                    $this->stripPrimaryHeaderForInit(
                        $primaryCtorOpenPos,
                        $primaryCtorEnd,
                        $relocatedParams['code'],
                        $relocatedParentArgs !== null ? $relocatedParentArgs['code'] : null,
                        $parentArgsStart,
                        $parentArgsEnd,
                    );
                    $this->pendingPrimaryInit = [
                        'ctorTags' => $primaryCtorTags,
                        'ctorParamNames' => $ctorParamNames,
                        'ctorTypedVars' => $ctorTypedVars,
                        'relocatedParams' => $relocatedParams,
                        'relocatedParentArgs' => $relocatedParentArgs,
                        'emitted' => false,
                    ];
                } elseif ($hasPrimaryCtor) {
                    $this->emitPrimaryConstructorPatches(
                        $declStartOffset,
                        $primaryCtorRelocated,
                        $primaryCtorOpenPos,
                        $primaryCtorClosePos,
                        $primaryCtorEnd,
                        $primaryCtorHasSpaceBefore,
                        $openBrace->pos,
                        $primaryCtorTags,
                        $relocatedParams,
                        $relocatedParentArgs,
                        $parentArgsStart,
                        $parentArgsEnd,
                    );
                }

                if (! $prescannedBodyAliases) {
                    $bodyCp = $stream->checkpoint();
                    /** @var array<string, true> $declaredInClass */
                    $declaredInClass = [];
                    $this->aliasNativeTypes = $this->prescanScopeAliasNatives($this->templates, $prevAliases, $declaredInClass);
                    $this->localDeclaredAliases = [...$prevLocalDeclared, ...$declaredInClass];
                    $stream->rollback($bodyCp);
                }

                $this->enclosingScopeStartIdx = $stream->index();
                $this->inheritedOuterVars = [];
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            }

            $lowerFqcn = strtolower($classFqcn);
            $existingMeta = $this->fileClasses[$lowerFqcn] ?? null;
            $mergedProps = $existingMeta !== null
                ? [...$existingMeta['invariantProps'], ...$this->classPropMap]
                : $this->classPropMap;

            $this->fileClasses[$lowerFqcn] = [
                'parents' => $this->classParents,
                'methods' => $this->classMethodMap,
                'invariantProps' => $mergedProps,
                'inheritedGenericArgs' => $this->inheritedGenericArgTypes,
            ];

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($this->headerTags);
            }
            $this->addDocblock($declStartOffset, $existingDoc, $this->headerTags);
            $this->checkCurrentScopeAliasCycles();
        } finally {
            $this->declaredScopeAliases = $prevDeclaredScopeAliases;
            $this->scopeAliasUnguardedDeps = $prevScopeAliasUnguardedDeps;
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->inheritedGenericArgTypes = $prevInheritedArgs;
            $this->classParents = $prevClassParents;
            $this->classMethodMap = $prevClassMethods;
            $this->classPropMap = $prevClassProps;
            $this->currentClassKind = $prevClassKind;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            $this->typedVars = $prevTypedVars;
            $this->inAnonymousClass = $prevInAnonymousClass;
            $this->pendingPrimaryInit = $prevPendingPrimaryInit;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
        }
    }

    private function processAnonymousClass(): void
    {
        $stream = $this->stream;
        $newTok = $stream->current();
        if ($newTok === null || $newTok->id !== \T_NEW) {
            return;
        }

        $stream->advance();
        $stream->skipTrivia();

        $firstHeaderTok = $stream->current();
        if ($firstHeaderTok === null) {
            return;
        }

        $declOffset = $firstHeaderTok->pos;
        $existingDoc = $stream->findPrecedingDocblock($stream->index());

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

        if (TphpSyntax::isGenericOpenToken($stream->current())) {
            $this->throwForbiddenGenericSpan(
                'invalid_generic_anonymous_class',
                'Anonymous classes cannot declare generic type parameters; pass concrete types in `extends Base<int>` or `implements Contract<int>`',
            );
        }

        if ($stream->currentText() === '(') {
            $this->scanAnonymousClassCtorArgs();
            $stream->skipTrivia();
            if (TphpSyntax::isGenericOpenToken($stream->current())) {
                $this->throwForbiddenGenericSpan(
                    'invalid_generic_anonymous_class',
                    'Anonymous classes cannot declare generic type parameters; pass concrete types in `extends Base<int>` or `implements Contract<int>`',
                );
            }
        }

        $prevScopeKind = $this->scopeKind;
        $prevAliases = $this->aliasNativeTypes;
        $prevHeaderTags = $this->headerTags;
        $prevInheritedArgs = $this->inheritedGenericArgTypes;
        $prevClassParents = $this->classParents;
        $prevClassMethods = $this->classMethodMap;
        $prevClassProps = $this->classPropMap;
        $prevClassKind = $this->currentClassKind;
        $prevHasThis = $this->hasThisScope;
        $prevReferenced = $this->referencedFileAliases;
        $prevLocalDeclared = $this->localDeclaredAliases;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
        $prevTypedVars = $this->typedVars;
        $prevInAnonymousClass = $this->inAnonymousClass;
        $prevPendingPrimaryInit = $this->pendingPrimaryInit;
        $isTopLevelDecl = ($prevScopeKind === 'file');
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }

        $this->scopeKind = 'classlike';
        $this->headerTags = [];
        $this->inheritedGenericArgTypes = [];
        $this->classParents = [];
        $this->classMethodMap = [];
        $this->classPropMap = [];
        $this->currentClassKind = 'class';
        $this->hasThisScope = false;
        $this->typedVars = [];
        $this->inAnonymousClass = true;
        $this->pendingPrimaryInit = null;

        $prevDeclaredScopeAliases = $this->declaredScopeAliases;
        $prevScopeAliasUnguardedDeps = $this->scopeAliasUnguardedDeps;
        $this->declaredScopeAliases = [];
        $this->scopeAliasUnguardedDeps = [];

        try {
            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr)) {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $tagKind = $curr->id === \T_EXTENDS ? '@extends' : '@implements';
                    $stream->advance();

                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $parentTok = $stream->current();
                        if ($parentTok === null || ! TokenStream::isNameToken($parentTok)) {
                            break;
                        }
                        $parentName = $parentTok->text;
                        $this->classParents[] = HierarchySymbolScanner::resolveName($parentName, $this->namespace, $this->useImports);
                        $stream->advance();

                        if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                            $genStart = $stream->currentOffset();
                            $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $prevAliases, allowVariance: false);
                            $this->replacePreservingLines($genStart, $gen['endOffset'], '');
                            $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
                            $tagPrefix = $tagKind . ' ' . $parentName;
                            $this->headerTags[] = new DocblockTag($tagPrefix . $argsSpan, [[
                                'srcStart' => $genStart,
                                'srcEnd' => $gen['endOffset'],
                                'tagRelStart' => \strlen($tagPrefix),
                                'tagRelEnd' => \strlen($tagPrefix) + \strlen($argsSpan),
                            ]]);
                            $this->recordInheritedGenericArgTypes($gen['phpDocArgs']);
                            $this->recordUsedFileAliases(implode(', ', $gen['phpDocArgs']));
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
                /** @var array<string, true> $declaredInClass */
                $declaredInClass = [];
                $this->aliasNativeTypes = $this->prescanScopeAliasNatives($this->templates, $prevAliases, $declaredInClass);
                $this->localDeclaredAliases = [...$prevLocalDeclared, ...$declaredInClass];
                $stream->rollback($bodyCp);

                $this->enclosingScopeStartIdx = $stream->index();
                $this->inheritedOuterVars = [];
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            }

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($this->headerTags);
            }
            $this->addDocblock($declOffset, $existingDoc, $this->headerTags);
            $this->checkCurrentScopeAliasCycles();
        } finally {
            $this->declaredScopeAliases = $prevDeclaredScopeAliases;
            $this->scopeAliasUnguardedDeps = $prevScopeAliasUnguardedDeps;
            $this->scopeKind = $prevScopeKind;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->inheritedGenericArgTypes = $prevInheritedArgs;
            $this->classParents = $prevClassParents;
            $this->classMethodMap = $prevClassMethods;
            $this->classPropMap = $prevClassProps;
            $this->currentClassKind = $prevClassKind;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            $this->typedVars = $prevTypedVars;
            $this->inAnonymousClass = $prevInAnonymousClass;
            $this->pendingPrimaryInit = $prevPendingPrimaryInit;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
        }
    }

    private function scanAnonymousClassCtorArgs(): void
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '(') {
            return;
        }

        $stream->advance();
        $depth = 1;
        $pendingAttrStartIdx = null;
        $pendingAttrStartOffset = null;

        while (! $stream->eof() && $depth > 0) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                if ($pendingAttrStartIdx === null) {
                    $pendingAttrStartIdx = $stream->index();
                    $pendingAttrStartOffset = $tok->pos;
                }
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->text === '(') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $depth++;
                $stream->advance();

                continue;
            }

            if ($tok->text === ')') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $depth--;
                $stream->advance();

                continue;
            }

            if ($tok->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $this->processAnonymousClass();

                continue;
            }

            if (
                $tok->text === '<'
                && $this->canStartShorthandGenericArrow($pendingAttrStartIdx ?? $stream->index())
                && $this->tryProcessShorthandGenericArrow(
                    null,
                    null,
                    $pendingAttrStartIdx,
                    $pendingAttrStartOffset,
                    $this->hasThisScope,
                )
            ) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                continue;
            }

            if (
                $tok->id === \T_STATIC
                && ! TphpSyntax::startsHyphenatedType($stream)
                && $stream->peekSignificant(1)?->text === '<'
                && $this->canStartShorthandGenericArrow($pendingAttrStartIdx ?? $stream->index())
            ) {
                $staticTok = $tok;
                $staticIdx = $stream->index();
                $cp = $stream->checkpoint();
                $stream->advance();
                $stream->skipTrivia();
                if ($this->tryProcessShorthandGenericArrow(
                    $staticTok,
                    $staticIdx,
                    $pendingAttrStartIdx,
                    $pendingAttrStartOffset,
                    false,
                )) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;

                    continue;
                }
                $stream->rollback($cp);
            }

            if (($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC) && ! TphpSyntax::startsHyphenatedType($stream)) {
                $attrIdx = $pendingAttrStartIdx;
                $attrOffset = $pendingAttrStartOffset;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                $prevScope = $this->scopeKind;
                $prevTags = $this->headerTags;
                $this->scopeKind = 'callable';
                $this->headerTags = [];

                try {
                    if ($this->tryProcessDeclaration($attrIdx, $attrOffset)) {
                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
                    $this->headerTags = $prevTags;
                }
            }

            if ($this->tryProcessExpressionToken()) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                continue;
            }

            $pendingAttrStartIdx = null;
            $pendingAttrStartOffset = null;
            $stream->advance();
        }
    }

    private function processTraitUse(): void
    {
        $stream = $this->stream;
        $useTok = $stream->current();
        if ($useTok === null) {
            return;
        }

        $useIdx = $stream->index();
        $existingDoc = $stream->findPrecedingDocblock($useIdx);
        $stream->advance();

        /** @var list<DocblockTag> $useTags */
        $useTags = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $traitTok = $stream->current();
            if ($traitTok === null || ! TokenStream::isNameToken($traitTok)) {
                break;
            }

            $traitName = $traitTok->text;
            $this->classParents[] = HierarchySymbolScanner::resolveName($traitName, $this->namespace, $this->useImports);
            $stream->advance();

            if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                $genStart = $stream->currentOffset();
                $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $this->aliasNativeTypes, allowVariance: false);
                $this->replacePreservingLines($genStart, $gen['endOffset'], '');
                $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
                $tagPrefix = '@use ' . $traitName;
                $useTags[] = new DocblockTag($tagPrefix . $argsSpan, [[
                    'srcStart' => $genStart,
                    'srcEnd' => $gen['endOffset'],
                    'tagRelStart' => \strlen($tagPrefix),
                    'tagRelEnd' => \strlen($tagPrefix) + \strlen($argsSpan),
                ]]);
                $this->recordInheritedGenericArgTypes($gen['phpDocArgs']);
                $this->recordUsedFileAliases(implode(', ', $gen['phpDocArgs']));
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
            }

            break;
        }

        $stream->skipTrivia();
        $openBrace = $stream->current();
        if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
            $stream->skipBalanced('{', '}');
        } elseif ($stream->currentText() === ';') {
            $stream->advance();
        }

        $this->addDocblock($useTok->pos, $existingDoc, $useTags);
    }

    private function processFunctionOrMethod(
        int $declStartOffset,
        ?PhpToken $existingDoc,
        bool $isMethod,
        bool $isStatic,
        bool $isAbstract = false,
    ): void {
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
        $methodName = $nameTok->text;
        $stream->advance();

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevAliases = $this->aliasNativeTypes;
        $prevHeaderTags = $this->headerTags;
        $prevHasThis = $this->hasThisScope;
        $prevReferenced = $this->referencedFileAliases;
        $prevLocalDeclared = $this->localDeclaredAliases;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
        $prevTypedVars = $this->typedVars;
        $isTopLevelDecl = ($prevScopeKind === 'file');
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }

        $this->scopeKind = 'callable';
        $this->headerTags = [];
        $this->hasThisScope = $isMethod && ! $isStatic;
        $this->typedVars = [];

        $prevDeclaredScopeAliases = $this->declaredScopeAliases;
        $prevScopeAliasUnguardedDeps = $this->scopeAliasUnguardedDeps;
        $this->declaredScopeAliases = [];
        $this->scopeAliasUnguardedDeps = [];

        try {
            if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                $tpl = $this->parseTemplateDeclarationList(allowVariance: false);
                foreach ($tpl['tags'] as $tag) {
                    $this->headerTags[] = $tag;
                }
            }

            /** @var array<string, true> $declaredInFn */
            $declaredInFn = [];
            $this->aliasNativeTypes = $this->prescanCallableBodyAliases($this->templates, $prevAliases, $declaredInFn);
            $this->localDeclaredAliases = [...$prevLocalDeclared, ...$declaredInFn];

            /** @var array<int, true> $erasedParamIndices */
            $erasedParamIndices = [];
            $hasUnresolvedAncestor = false;
            /** @var array<string, true> $fallbackGenericArgs */
            $fallbackGenericArgs = $this->inheritedGenericArgTypes;

            if ($isMethod && strtolower($methodName) !== '__construct' && $this->classParents !== []) {
                $overrideInfo = HierarchySymbolScanner::resolveMethodOverrides(
                    $this->classParents,
                    strtolower($methodName),
                    $this->fileClasses,
                );
                $erasedParamIndices = $overrideInfo['erasedIndices'];
                $hasUnresolvedAncestor = $overrideInfo['hasUnresolvedAncestor'];
                foreach ($overrideInfo['fallbackGenericArgs'] as $argName => $_) {
                    $fallbackGenericArgs[$argName] = true;
                }
            }

            /** @var list<bool> $paramMixedFlags */
            $paramMixedFlags = [];
            $stream->skipTrivia();
            $this->enclosingScopeStartIdx = $stream->index();
            $this->inheritedOuterVars = [];
            if ($stream->currentText() === '(') {
                $eraseFallbackParams = $isMethod && strtolower($methodName) !== '__construct' && $hasUnresolvedAncestor && $fallbackGenericArgs !== [];
                $savedFnTemplates = $this->templates;
                if ($eraseFallbackParams) {
                    $this->templates = [...$this->templates, ...$fallbackGenericArgs];
                }

                try {
                    $paramTags = $this->processParameterList($erasedParamIndices, $paramMixedFlags);
                } finally {
                    $this->templates = $savedFnTemplates;
                }

                foreach ($paramTags as $tag) {
                    $this->headerTags[] = $tag;
                }
            }

            if ($isMethod) {
                $this->classMethodMap[strtolower($methodName)] = $paramMixedFlags;
            }

            /** @var TypeExpression|null $parsedReturnType */
            $parsedReturnType = null;
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $this->processReturnType($parsedReturnType, $isAbstract || $this->currentClassKind === 'interface');
                if ($retTag !== null) {
                    $this->headerTags[] = $retTag;
                }
            }

            $stream->skipTrivia();
            $mutatesTok = $stream->current();
            if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
                $this->headerTags[] = $this->processMutatesClause($isMethod && ! $isStatic, $mutatesTok->line);
            }

            $stream->skipTrivia();
            $afterSig = $stream->current();
            if ($afterSig !== null && TokenStream::isOpenBrace($afterSig)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } elseif ($afterSig !== null && $afterSig->text === ';') {
                $stream->advance();
            } elseif ($afterSig !== null && $afterSig->id === \T_DOUBLE_ARROW) {
                $this->processShortFunctionBody(
                    $afterSig,
                    $parsedReturnType,
                    isNamed: true,
                    methodName: $isMethod ? $methodName : null,
                    isAbstract: $isAbstract,
                );
            }

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($this->headerTags);
            }
            $this->addDocblock($declStartOffset, $existingDoc, $this->headerTags);
            $this->checkCurrentScopeAliasCycles();
        } finally {
            $this->declaredScopeAliases = $prevDeclaredScopeAliases;
            $this->scopeAliasUnguardedDeps = $prevScopeAliasUnguardedDeps;
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            $this->typedVars = $prevTypedVars;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
        }
    }

    private function shouldDiscardShortBodyReturn(?TypeExpression $parsedReturnType): bool
    {
        return $parsedReturnType !== null && (
            TypeParser::isReturnOnlyType($parsedReturnType->phpDocType, $this->templates, $this->aliasNativeTypes)
            || $parsedReturnType->nativePhpType === 'void'
            || $parsedReturnType->nativePhpType === 'never'
        );
    }

    /**
     * Lowers a short function or closure body (`=> expr;` or `=> expr`) to `{ return expr; }`
     * (or `{ expr; }` when the return type is `void` / `never` / return-only) while preserving
     * exact 1:1 line numbers.
     *
     * @throws TranspileError
     */
    private function processShortFunctionBody(
        PhpToken $arrowTok,
        ?TypeExpression $parsedReturnType,
        bool $isNamed,
        ?string $methodName = null,
        bool $isAbstract = false,
    ): void {
        $stream = $this->stream;
        $arrowStart = $arrowTok->pos;
        $arrowEnd = $arrowStart + \strlen($arrowTok->text);
        $hasError = false;

        if ($isNamed && $methodName !== null) {
            $lowerMethod = strtolower($methodName);
            if ($isAbstract) {
                $hasError = true;
                $this->reportOrThrow(new TranspileError(
                    "Abstract method '{$methodName}()' cannot declare a short function body (`=>`)",
                    $stream->sourceFile(),
                    $arrowTok->line,
                    'invalid_short_function',
                    $arrowStart,
                    $arrowEnd,
                ));
            } elseif ($this->currentClassKind === 'interface') {
                $hasError = true;
                $this->reportOrThrow(new TranspileError(
                    "Interface method '{$methodName}()' cannot declare a short function body (`=>`)",
                    $stream->sourceFile(),
                    $arrowTok->line,
                    'invalid_short_function',
                    $arrowStart,
                    $arrowEnd,
                ));
            } elseif ($lowerMethod === '__construct' || $lowerMethod === '__destruct') {
                $hasError = true;
                $this->reportOrThrow(new TranspileError(
                    "Method '{$methodName}()' cannot use short function syntax (`=>`) because it cannot return a value",
                    $stream->sourceFile(),
                    $arrowTok->line,
                    'invalid_short_function',
                    $arrowStart,
                    $arrowEnd,
                ));
            }
        }

        $discardsReturnValue = $this->shouldDiscardShortBodyReturn($parsedReturnType);

        $lastExprEndOffset = null;
        $this->scanArrowBody($lastExprEndOffset);

        if ($lastExprEndOffset === null) {
            $this->reportOrThrow(new TranspileError(
                'Expected expression after `=>` in short function body',
                $stream->sourceFile(),
                $arrowTok->line,
                'missing_short_function_expression',
                $arrowStart,
                $arrowEnd,
            ));

            if ($isNamed && $stream->currentText() === ';') {
                $stream->advance();
            }

            return;
        }

        if ($isNamed) {
            $semiTok = $stream->current();
            if ($semiTok === null || $semiTok->text !== ';') {
                $this->reportOrThrow(new TranspileError(
                    'Expected `;` at end of short function body',
                    $stream->sourceFile(),
                    $stream->currentLine(),
                    'missing_semicolon',
                    $lastExprEndOffset,
                    $lastExprEndOffset,
                ));

                return;
            }

            if (! $hasError) {
                $nextByte = $this->source[$arrowEnd] ?? '';
                $hasSpace = $nextByte === '' || $nextByte === ' ' || $nextByte === "\t" || $nextByte === "\n" || $nextByte === "\r";
                $arrowReplacement = $discardsReturnValue
                    ? ($hasSpace ? '{' : '{ ')
                    : ($hasSpace ? '{ return' : '{ return ');
                $this->patches->add($arrowStart, $arrowEnd, $arrowReplacement);
                $this->patches->add($semiTok->pos, $semiTok->pos + 1, '; }');
            }
            $stream->advance();

            return;
        }

        if (! $hasError) {
            $nextByte = $this->source[$arrowEnd] ?? '';
            $hasSpace = $nextByte === '' || $nextByte === ' ' || $nextByte === "\t" || $nextByte === "\n" || $nextByte === "\r";
            $arrowReplacement = $discardsReturnValue
                ? ($hasSpace ? '{' : '{ ')
                : ($hasSpace ? '{ return' : '{ return ');
            $this->patches->add($arrowStart, $arrowEnd, $arrowReplacement);
            $this->patches->add($lastExprEndOffset, $lastExprEndOffset, '; }');
        }
    }

    /**
     * Records type identifiers from `extends`/`implements`/`use` generic arguments so overriding
     * method parameters erase them to `mixed` natively while preserving `@param` contracts.
     *
     * @param list<string> $phpDocArgs
     */
    private function recordInheritedGenericArgTypes(array $phpDocArgs): void
    {
        foreach ($phpDocArgs as $arg) {
            $trimmed = ltrim($arg, "? \t");
            $pos = strcspn($trimmed, "<{[|& \t");
            $baseName = substr($trimmed, 0, $pos);
            if ($baseName === '' || $baseName === '*') {
                continue;
            }

            $this->inheritedGenericArgTypes[$baseName] = true;
            $shortName = TphpSyntax::shortName($baseName);
            if ($shortName !== $baseName) {
                $this->inheritedGenericArgTypes[$shortName] = true;
            }

            [$loweredNative] = NativeTypeLowerer::lowerIdentifier($baseName);
            if ($loweredNative !== 'mixed' && ! str_contains($loweredNative, '|') && ! str_contains($loweredNative, '&')) {
                $this->inheritedGenericArgTypes[$loweredNative] = true;
            }
        }
    }

    private function processClosure(
        int $declStartOffset,
        ?PhpToken $existingDoc,
        bool $isStatic,
        ?string $hoistForVar = null,
        ?DocblockTag &$hoistedTag = null,
        bool &$hoistedTrackVarLine = false,
    ): void {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $prevScopeKind = $this->scopeKind;
        $prevTemplates = $this->templates;
        $prevAliases = $this->aliasNativeTypes;
        $prevHeaderTags = $this->headerTags;
        $prevHasThis = $this->hasThisScope;
        $prevReferenced = $this->referencedFileAliases;
        $prevLocalDeclared = $this->localDeclaredAliases;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
        $prevTypedVars = $this->typedVars;
        $isTopLevelDecl = ($prevScopeKind === 'file');
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }

        $this->scopeKind = 'callable';
        $this->headerTags = [];
        $this->hasThisScope = $isStatic ? false : $prevHasThis;
        $this->typedVars = [];

        $prevDeclaredScopeAliases = $this->declaredScopeAliases;
        $prevScopeAliasUnguardedDeps = $this->scopeAliasUnguardedDeps;
        $this->declaredScopeAliases = [];
        $this->scopeAliasUnguardedDeps = [];

        try {
            /** @var list<array{name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int, line: int}> $templateParts */
            $templateParts = [];
            if (TphpSyntax::isGenericOpenToken($stream->current())) {
                $tpl = $this->parseTemplateDeclarationList(allowVariance: false, templateParts: $templateParts);
                foreach ($tpl['tags'] as $tag) {
                    $this->headerTags[] = $tag;
                }
            }

            /** @var array<string, true> $declaredInClosure */
            $declaredInClosure = [];
            $this->aliasNativeTypes = $this->prescanCallableBodyAliases($this->templates, $prevAliases, $declaredInClosure);
            $this->localDeclaredAliases = [...$prevLocalDeclared, ...$declaredInClosure];

            /** @var list<array{type: ?string, isRich: bool, isByRef: bool, isOut: bool, isVariadic: bool, hasDefault: bool, startOffset: ?int, endOffset: ?int, line: int}>|null $callableParamDocs */
            $callableParamDocs = $hoistForVar !== null ? [] : null;
            $stream->skipTrivia();
            $this->enclosingScopeStartIdx = $stream->index();
            $this->inheritedOuterVars = [];
            if ($stream->currentText() === '(') {
                foreach ($this->processParameterList(callableParamDocs: $callableParamDocs) as $tag) {
                    $this->headerTags[] = $tag;
                }
            }

            $stream->skipTrivia();
            if ($stream->currentId() === \T_USE) {
                $stream->advance();
                $stream->skipTrivia();
                $this->consumeClosureUseAndInheritTypedVars($prevTypedVars);
            }

            /** @var TypeExpression|null $parsedReturnType */
            $parsedReturnType = null;
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $this->processReturnType($parsedReturnType, false);
                if ($retTag !== null) {
                    $this->headerTags[] = $retTag;
                }
            }

            if ($hoistForVar !== null) {
                $hoistedTag = $this->buildClosureVarSignature(
                    $hoistForVar,
                    $templateParts,
                    $callableParamDocs ?? [],
                    $parsedReturnType,
                    $isTopLevelDecl,
                    $declaredInClosure,
                    $hoistedTrackVarLine,
                );
            }

            $stream->skipTrivia();
            $mutatesTok = $stream->current();
            if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
                throw new TranspileError('`mutates` is only allowed on non-static instance methods', $stream->sourceFile(), $mutatesTok->line);
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } elseif ($openBrace !== null && $openBrace->id === \T_DOUBLE_ARROW) {
                $this->processShortFunctionBody(
                    $openBrace,
                    $parsedReturnType,
                    isNamed: false,
                );
            }

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($this->headerTags);
            }
            $this->addDocblock($declStartOffset, $existingDoc, $this->headerTags);
            $this->checkCurrentScopeAliasCycles();
        } finally {
            $this->declaredScopeAliases = $prevDeclaredScopeAliases;
            $this->scopeAliasUnguardedDeps = $prevScopeAliasUnguardedDeps;
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            $this->typedVars = $prevTypedVars;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
        }
    }

    private function processArrowFunction(
        int $declStartOffset,
        ?PhpToken $existingDoc,
        bool $isStatic,
        ?string $hoistForVar = null,
        ?DocblockTag &$hoistedTag = null,
        bool &$hoistedTrackVarLine = false,
    ): void {
        $stream = $this->stream;
        $fnIdx = $stream->index();
        $fnTok = $stream->advance();
        if ($fnTok === null) {
            return;
        }
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $prevTemplates = $this->templates;
        $prevAliases = $this->aliasNativeTypes;
        $prevHeaderTags = $this->headerTags;
        $prevHasThis = $this->hasThisScope;
        $prevScopeKind = $this->scopeKind;
        $prevReferenced = $this->referencedFileAliases;
        $prevLocalDeclared = $this->localDeclaredAliases;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
        $prevTypedVars = $this->typedVars;
        $isTopLevelDecl = ($prevScopeKind === 'file');
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }
        $this->scopeKind = 'callable';
        $this->headerTags = [];
        $this->typedVars = [];

        if ($isStatic) {
            $this->hasThisScope = false;
        }

        $prevDeclaredScopeAliases = $this->declaredScopeAliases;
        $prevScopeAliasUnguardedDeps = $this->scopeAliasUnguardedDeps;
        $this->declaredScopeAliases = [];
        $this->scopeAliasUnguardedDeps = [];

        try {
            /** @var list<array{name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int, line: int}> $templateParts */
            $templateParts = [];
            if (TphpSyntax::isGenericOpenToken($stream->current())) {
                $tpl = $this->parseTemplateDeclarationList(allowVariance: false, templateParts: $templateParts);
                foreach ($tpl['tags'] as $tag) {
                    $this->headerTags[] = $tag;
                }
            }

            /** @var array<string, true> $declaredInArrow */
            $declaredInArrow = [];
            $this->aliasNativeTypes = $this->prescanCallableBodyAliases($this->templates, $prevAliases, $declaredInArrow);
            $this->localDeclaredAliases = [...$prevLocalDeclared, ...$declaredInArrow];

            /** @var list<bool> $paramMixedFlags */
            $paramMixedFlags = [];
            /** @var list<string> $paramNames */
            $paramNames = [];
            /** @var list<array{type: ?string, isRich: bool, isByRef: bool, isOut: bool, isVariadic: bool, hasDefault: bool, startOffset: ?int, endOffset: ?int, line: int}>|null $callableParamDocs */
            $callableParamDocs = $hoistForVar !== null ? [] : null;
            $afterCloseParenOffset = $stream->currentOffset();

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                foreach ($this->processParameterList([], $paramMixedFlags, null, $paramNames, callableParamDocs: $callableParamDocs) as $tag) {
                    $this->headerTags[] = $tag;
                }
                $afterCloseParenOffset = $stream->currentOffset();
            }

            $stream->skipTrivia();
            if ($stream->currentId() === \T_USE) {
                throw new TranspileError(
                    'Explicit `use (...)` is not allowed on multi-line `fn (...) { ... }` closures; outer variables are captured automatically by value. Use `function (...) use (...) { ... }` for explicit or by-reference captures',
                    $stream->sourceFile(),
                    $stream->currentLine(),
                );
            }

            /** @var TypeExpression|null $parsedReturnType */
            $parsedReturnType = null;
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $this->processReturnType($parsedReturnType, false);
                if ($retTag !== null) {
                    $this->headerTags[] = $retTag;
                }
            }

            if ($hoistForVar !== null) {
                $hoistedTag = $this->buildClosureVarSignature(
                    $hoistForVar,
                    $templateParts,
                    $callableParamDocs ?? [],
                    $parsedReturnType,
                    $isTopLevelDecl,
                    $declaredInArrow,
                    $hoistedTrackVarLine,
                );
            }

            $stream->skipTrivia();
            $mutatesTok = $stream->current();
            if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
                throw new TranspileError('`mutates` is only allowed on non-static instance methods', $stream->sourceFile(), $mutatesTok->line);
            }

            $outerScanEnd = ClosureCaptureScanner::resolveOuterScanEnd($stream, $fnIdx);
            $outerVars = ClosureCaptureScanner::collectOuterVars(
                $stream,
                $prevScopeStartIdx,
                $outerScanEnd,
                $prevInheritedOuterVars,
            );

            $innerInherited = $outerVars;
            foreach ($paramNames as $pName) {
                $innerInherited[$pName] = true;
            }

            $bodyStart = $stream->current();
            if ($bodyStart !== null && TokenStream::isOpenBrace($bodyStart)) {
                $captures = ClosureCaptureScanner::findCaptures($stream, $paramNames, $outerVars);

                $this->patches->add($fnTok->pos, $fnTok->pos + \strlen($fnTok->text), 'function');
                if ($captures !== []) {
                    $this->patches->add($afterCloseParenOffset, $afterCloseParenOffset, ' use (' . implode(', ', $captures) . ')');
                }

                $this->enclosingScopeStartIdx = $stream->index() + 1;
                $this->inheritedOuterVars = $innerInherited;

                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } elseif (
                $bodyStart !== null
                && $bodyStart->id === \T_DOUBLE_ARROW
                && $this->shouldDiscardShortBodyReturn($parsedReturnType)
            ) {
                $captures = ClosureCaptureScanner::findCapturesInArrowExpr($stream, $paramNames, $outerVars);
                $arrowStart = $bodyStart->pos;
                $arrowEnd = $arrowStart + \strlen($bodyStart->text);

                $this->enclosingScopeStartIdx = $stream->index() + 1;
                $this->inheritedOuterVars = $innerInherited;

                $lastExprEndOffset = null;
                $this->scanArrowBody($lastExprEndOffset);

                if ($lastExprEndOffset === null) {
                    $this->reportOrThrow(new TranspileError(
                        'Expected expression after `=>` in short function body',
                        $stream->sourceFile(),
                        $bodyStart->line,
                        'missing_short_function_expression',
                        $arrowStart,
                        $arrowEnd,
                    ));
                } else {
                    $this->patches->add($fnTok->pos, $fnTok->pos + \strlen($fnTok->text), 'function');
                    if ($captures !== []) {
                        $this->patches->add($afterCloseParenOffset, $afterCloseParenOffset, ' use (' . implode(', ', $captures) . ')');
                    }
                    $nextByte = $this->source[$arrowEnd] ?? '';
                    $hasSpace = $nextByte === '' || $nextByte === ' ' || $nextByte === "\t" || $nextByte === "\n" || $nextByte === "\r";
                    $this->patches->add($arrowStart, $arrowEnd, $hasSpace ? '{' : '{ ');
                    $this->patches->add($lastExprEndOffset, $lastExprEndOffset, '; }');
                }
            } else {
                $this->enclosingScopeStartIdx = $stream->index() + 1;
                $this->inheritedOuterVars = $innerInherited;
                $this->scanArrowBody();
            }

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($this->headerTags);
            }
            $this->addDocblock($declStartOffset, $existingDoc, $this->headerTags);
            $this->checkCurrentScopeAliasCycles();
        } finally {
            $this->declaredScopeAliases = $prevDeclaredScopeAliases;
            $this->scopeAliasUnguardedDeps = $prevScopeAliasUnguardedDeps;
            $this->templates = $prevTemplates;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->hasThisScope = $prevHasThis;
            $this->scopeKind = $prevScopeKind;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            $this->typedVars = $prevTypedVars;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
        }
    }

    /**
     * Parses shorthand `<T>(T $x): T => $x` (with optional preceding `static` token)
     * and emits `/** ... * / fn ... => $x`.
     */
    private function tryProcessShorthandGenericArrow(
        ?PhpToken $staticTok,
        ?int $staticIdx,
        ?int $pendingAttrStartIdx,
        ?int $pendingAttrStartOffset,
        bool $arrowHasThisScope,
        ?string $hoistForVar = null,
        ?DocblockTag &$hoistedTag = null,
        bool &$hoistedTrackVarLine = false,
    ): bool {
        $stream = $this->stream;
        $cp = $stream->checkpoint();
        $openIdx = $stream->index();
        $openTok = $stream->current();
        if ($openTok === null || $openTok->text !== '<') {
            return false;
        }

        $prevTemplates = $this->templates;
        $prevHasThis = $this->hasThisScope;
        $prevScopeKind = $this->scopeKind;
        $prevReferenced = $this->referencedFileAliases;
        $prevTypedVars = $this->typedVars;
        $isTopLevelDecl = ($prevScopeKind === 'file');

        /** @var list<array{name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int, line: int}> $templateParts */
        $templateParts = [];

        try {
            $tpl = $this->parseTemplateDeclarationList(allowVariance: false, emitPatch: false, templateParts: $templateParts);
        } catch (TranspileError) {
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

        $paramStartCp = $stream->checkpoint();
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
                $retTest = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, false, true, allowBodylessReturn: false);
            } catch (TranspileError) {
                $this->templates = $prevTemplates;
                $stream->rollback($cp);

                return false;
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

        foreach ($tpl['duplicateErrors'] as $dupError) {
            $this->reportOrThrow($dupError);
        }

        $this->hasThisScope = $arrowHasThisScope;
        $this->scopeKind = 'callable';
        $this->typedVars = [];
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }

        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;

        try {
            $stream->rollback($paramStartCp);

            $arrowTags = $tpl['tags'];
            /** @var list<bool> $paramMixedFlags */
            $paramMixedFlags = [];
            /** @var list<string> $paramNames */
            $paramNames = [];
            /** @var list<array{type: ?string, isRich: bool, isByRef: bool, isOut: bool, isVariadic: bool, hasDefault: bool, startOffset: ?int, endOffset: ?int, line: int}>|null $callableParamDocs */
            $callableParamDocs = $hoistForVar !== null ? [] : null;
            foreach ($this->processParameterList([], $paramMixedFlags, null, $paramNames, callableParamDocs: $callableParamDocs) as $tag) {
                $arrowTags[] = $tag;
            }
            $afterCloseParenOffset = $stream->currentOffset();

            /** @var TypeExpression|null $parsedReturnType */
            $parsedReturnType = null;
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $this->processReturnType($parsedReturnType, false);
                if ($retTag !== null) {
                    $arrowTags[] = $retTag;
                }
            }

            if ($hoistForVar !== null) {
                $hoistedTag = $this->buildClosureVarSignature(
                    $hoistForVar,
                    $templateParts,
                    $callableParamDocs ?? [],
                    $parsedReturnType,
                    $isTopLevelDecl,
                    [],
                    $hoistedTrackVarLine,
                );
            }

            $docSearchIdx = $pendingAttrStartIdx ?? ($staticIdx ?? $openIdx);
            $declOffset = $pendingAttrStartOffset ?? ($staticTok !== null ? $staticTok->pos : $openTok->pos);
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);

            $arrowIdx = $staticIdx ?? $openIdx;
            $outerScanEnd = ClosureCaptureScanner::resolveOuterScanEnd($stream, $arrowIdx);
            $outerVars = ClosureCaptureScanner::collectOuterVars(
                $stream,
                $prevScopeStartIdx,
                $outerScanEnd,
                $prevInheritedOuterVars,
            );
            $innerInherited = $outerVars;
            foreach ($paramNames as $pName) {
                $innerInherited[$pName] = true;
            }
            $stream->skipTrivia();
            $bodyStart = $stream->current();
            $this->enclosingScopeStartIdx = $stream->index() + 1;
            $this->inheritedOuterVars = $innerInherited;

            if (
                $bodyStart !== null
                && $bodyStart->id === \T_DOUBLE_ARROW
                && $this->shouldDiscardShortBodyReturn($parsedReturnType)
            ) {
                $captures = ClosureCaptureScanner::findCapturesInArrowExpr($stream, $paramNames, $outerVars);
                $arrowStart = $bodyStart->pos;
                $arrowEnd = $arrowStart + \strlen($bodyStart->text);

                $lastExprEndOffset = null;
                $this->scanArrowBody($lastExprEndOffset);

                if ($lastExprEndOffset === null) {
                    $this->reportOrThrow(new TranspileError(
                        'Expected expression after `=>` in short function body',
                        $stream->sourceFile(),
                        $bodyStart->line,
                        'missing_short_function_expression',
                        $arrowStart,
                        $arrowEnd,
                    ));
                } else {
                    if ($captures !== []) {
                        $this->patches->add($afterCloseParenOffset, $afterCloseParenOffset, ' use (' . implode(', ', $captures) . ')');
                    }
                    $nextByte = $this->source[$arrowEnd] ?? '';
                    $hasSpace = $nextByte === '' || $nextByte === ' ' || $nextByte === "\t" || $nextByte === "\n" || $nextByte === "\r";
                    $this->patches->add($arrowStart, $arrowEnd, $hasSpace ? '{' : '{ ');
                    $this->patches->add($lastExprEndOffset, $lastExprEndOffset, '; }');
                }

                $fnReplacement = ($staticTok !== null && $staticTok->pos + \strlen($staticTok->text) === $openTok->pos)
                    ? ' function '
                    : 'function ';
            } else {
                $this->scanArrowBody();

                $fnReplacement = ($staticTok !== null && $staticTok->pos + \strlen($staticTok->text) === $openTok->pos)
                    ? ' fn '
                    : 'fn ';
            }

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($arrowTags);
            }
            $this->addDocblock($declOffset, $existingDoc, $arrowTags);
            $this->replacePreservingLines($openTok->pos, $tpl['endOffset'], $fnReplacement);

            return true;
        } finally {
            $this->templates = $prevTemplates;
            $this->hasThisScope = $prevHasThis;
            $this->scopeKind = $prevScopeKind;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            $this->typedVars = $prevTypedVars;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
        }
    }

    /**
     * Parses `<[covariant|contravariant] T [of Bound] [= Default], ...>`, patches `<...>` away
     * (unless `$emitPatch` is false for speculative lookahead), and registers template names in `$this->templates`.
     *
     * @param list<array{name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int, line: int}> $templateParts
     *
     * @return array{tags: list<DocblockTag>, endOffset: int, duplicateErrors: list<TranspileError>}
     *
     * @throws TranspileError
     */
    private function parseTemplateDeclarationList(
        bool $allowVariance = true,
        bool $emitPatch = true,
        array &$templateParts = [],
    ): array {
        $stream = $this->stream;
        $openTok = $stream->current();
        if ($openTok !== null && $openTok->id === \T_IS_NOT_EQUAL && $openTok->text === '<>') {
            throw new TranspileError('Generic template declaration `<>` cannot be empty', $stream->sourceFile(), $openTok->line);
        }
        if ($openTok === null || $openTok->text !== '<') {
            throw new TranspileError('Expected `<` to start generic template declaration', $stream->sourceFile(), $stream->currentLine());
        }

        $openLine = $openTok->line;
        $startOffset = $openTok->pos;
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->isClosingAngle()) {
            throw new TranspileError('Generic template declaration `<>` cannot be empty', $stream->sourceFile(), $openLine);
        }

        /** @var list<array{tagName: string, name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int, line: int}> $parsedEntries */
        $parsedEntries = [];
        /** @var array<string, true> $seenInList */
        $seenInList = [];
        /** @var list<TranspileError> $duplicateErrors */
        $duplicateErrors = [];

        while (true) {
            $stream->skipTrivia();
            if ($stream->eof()) {
                throw new TranspileError('Unclosed generic template declaration `<...>`', $stream->sourceFile(), $openLine);
            }

            $tagName = '@template';
            $tok = $stream->current();
            if ($tok === null) {
                throw new TranspileError('Unclosed generic template declaration `<...>`', $stream->sourceFile(), $openLine);
            }

            $lowerTok = strtolower($tok->text);
            if ($tok->text === '+' || $tok->text === '-') {
                $nextSig = $stream->peekSignificant(1);
                if (
                    $nextSig !== null
                    && $nextSig->id === \T_STRING
                    && strtolower($nextSig->text) !== 'of'
                    && ! isset(self::RESERVED_TYPE_NAMES[strtolower($nextSig->text)])
                ) {
                    $varianceKeyword = $tok->text === '+' ? 'covariant' : 'contravariant';
                    $message = $allowVariance
                        ? "Invalid variance syntax `{$tok->text}` in `<...>`; use `{$varianceKeyword}`"
                        : "Invalid variance syntax `{$tok->text}` in `<...>`; declaration-site variance is not allowed on function/method templates";

                    throw new TranspileError(
                        $message,
                        $stream->sourceFile(),
                        $tok->line,
                        'invalid_template_variance',
                        $tok->pos,
                        $tok->pos + 1,
                    );
                }
            }

            if ($lowerTok === 'out') {
                throw new TranspileError(
                    'Invalid variance keyword `out` in `<...>`; use `covariant` (`out` is reserved for @param-out)',
                    $stream->sourceFile(),
                    $tok->line,
                    'invalid_template_variance',
                    $tok->pos,
                    $tok->pos + \strlen($tok->text),
                );
            }

            if ($lowerTok === 'in') {
                $nextSig = $stream->peekSignificant(1);
                if (
                    $nextSig !== null
                    && $nextSig->id === \T_STRING
                    && strtolower($nextSig->text) !== 'of'
                    && ! isset(self::RESERVED_TYPE_NAMES[strtolower($nextSig->text)])
                ) {
                    throw new TranspileError(
                        'Invalid variance keyword `in` in `<...>`; use `contravariant`',
                        $stream->sourceFile(),
                        $tok->line,
                        'invalid_template_variance',
                        $tok->pos,
                        $tok->pos + \strlen($tok->text),
                    );
                }
            }

            if ($lowerTok === 'covariant' || $lowerTok === 'contravariant') {
                if (! $allowVariance) {
                    throw new TranspileError(
                        "Declaration-site variance `{$lowerTok}` is not allowed on function/method templates",
                        $stream->sourceFile(),
                        $tok->line,
                        'invalid_template_variance',
                        $tok->pos,
                        $tok->pos + \strlen($tok->text),
                    );
                }
                $tagName = $lowerTok === 'covariant' ? '@template-covariant' : '@template-contravariant';
                $stream->advance();
                $stream->skipTrivia();
                $tok = $stream->current();
            }

            if ($tok === null || $tok->id !== \T_STRING || isset(self::RESERVED_TYPE_NAMES[strtolower($tok->text)])) {
                throw new TranspileError(
                    $tok !== null && TokenStream::isIdentifierLike($tok)
                        ? "Invalid template parameter name '{$tok->text}': cannot shadow a PHP keyword or built-in type"
                        : 'Expected template parameter name inside `<...>`',
                    $stream->sourceFile(),
                    $tok !== null ? $tok->line : $stream->currentLine(),
                );
            }

            $tName = $tok->text;
            $tNameStart = $tok->pos;
            $tNameEnd = $tok->pos + \strlen($tName);
            $tNameLine = $tok->line;
            $isDuplicate = isset($seenInList[$tName]);
            if ($isDuplicate) {
                $dupError = new TranspileError(
                    "Duplicate generic type parameter '{$tName}'",
                    $stream->sourceFile(),
                    $tok->line,
                    'duplicate_template_parameter',
                    $tNameStart,
                    $tNameEnd,
                );
                if ($emitPatch) {
                    $this->reportOrThrow($dupError);
                } else {
                    $duplicateErrors[] = $dupError;
                }
            } else {
                $seenInList[$tName] = true;
            }
            $this->templates[$tName] = true;
            $stream->advance();
            $stream->skipTrivia();

            $boundOpTok = $stream->current();
            if ($boundOpTok !== null && $boundOpTok->text === ':') {
                throw new TranspileError(
                    "Use `{$tName} of Bound` instead of `{$tName}: Bound` for template upper bounds",
                    $stream->sourceFile(),
                    $boundOpTok->line,
                    'invalid_template_bound',
                    $boundOpTok->pos,
                    $boundOpTok->pos + \strlen($boundOpTok->text),
                );
            }

            if ($boundOpTok !== null && $boundOpTok->id === \T_EXTENDS) {
                throw new TranspileError(
                    "Use `{$tName} of Bound` instead of `{$tName} extends Bound` for template upper bounds",
                    $stream->sourceFile(),
                    $boundOpTok->line,
                    'invalid_template_bound',
                    $boundOpTok->pos,
                    $boundOpTok->pos + \strlen($boundOpTok->text),
                );
            }

            if ($boundOpTok !== null && $boundOpTok->id === \T_AS) {
                throw new TranspileError(
                    "Use `{$tName} of Bound` instead of `{$tName} as Bound` for template upper bounds",
                    $stream->sourceFile(),
                    $boundOpTok->line,
                    'invalid_template_bound',
                    $boundOpTok->pos,
                    $boundOpTok->pos + \strlen($boundOpTok->text),
                );
            }

            $boundDoc = null;
            $boundStart = null;
            $boundEnd = null;
            $currText = $stream->currentText();
            if ($currText !== null && strtolower($currText) === 'of') {
                $stream->advance();
                $stream->skipTrivia();
                $boundExpr = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes);
                if ($boundExpr === null) {
                    throw new TranspileError("Expected bound type after `{$tName} of`", $stream->sourceFile(), $stream->currentLine());
                }
                $boundDoc = $boundExpr->phpDocType;
                $this->recordUsedFileAliases($boundDoc);
                $boundStart = $boundExpr->startOffset;
                $boundEnd = $boundExpr->endOffset;
                $stream->skipTrivia();
            }

            $defaultDoc = null;
            $defaultStart = null;
            $defaultEnd = null;
            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();
                $defaultExpr = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes);
                if ($defaultExpr === null) {
                    throw new TranspileError("Expected default type after `{$tName} =`", $stream->sourceFile(), $stream->currentLine());
                }
                $defaultDoc = $defaultExpr->phpDocType;
                $this->recordUsedFileAliases($defaultDoc);
                $defaultStart = $defaultExpr->startOffset;
                $defaultEnd = $defaultExpr->endOffset;
                $stream->skipTrivia();
            }

            if (! $isDuplicate) {
                $parsedEntries[] = [
                    'tagName' => $tagName,
                    'name' => $tName,
                    'nameStart' => $tNameStart,
                    'nameEnd' => $tNameEnd,
                    'bound' => $boundDoc,
                    'boundStart' => $boundStart,
                    'boundEnd' => $boundEnd,
                    'default' => $defaultDoc,
                    'defaultStart' => $defaultStart,
                    'defaultEnd' => $defaultEnd,
                    'line' => $tNameLine,
                ];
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

            if ($stream->eof()) {
                throw new TranspileError('Unclosed generic template declaration `<...>`', $stream->sourceFile(), $openLine);
            }

            $currAbort = $stream->current();
            if ($currAbort !== null && (TokenStream::isOpenBrace($currAbort) || $currAbort->text === ';')) {
                throw new TranspileError('Unclosed generic template declaration `<...>`', $stream->sourceFile(), $openLine);
            }

            throw new TranspileError('Expected `,` or `>` in template declaration', $stream->sourceFile(), $stream->currentLine());
        }

        $closeTok = $stream->consumeClosingAngle();
        if ($closeTok === null) {
            throw new TranspileError('Unclosed generic template declaration `<...>`', $stream->sourceFile(), $openLine);
        }

        $endOffset = $closeTok->pos + 1;
        if ($emitPatch) {
            $this->replacePreservingLines($startOffset, $endOffset, '');
        }

        /** @var list<DocblockTag> $tags */
        $tags = [];
        foreach ($parsedEntries as $entry) {
            $rels = [];
            $tag = $entry['tagName'] . ' ';
            $rels[] = [
                'srcStart' => $entry['nameStart'],
                'srcEnd' => $entry['nameEnd'],
                'tagRelStart' => \strlen($tag),
                'tagRelEnd' => \strlen($tag) + \strlen($entry['name']),
            ];
            $tag .= $entry['name'];

            if ($entry['bound'] !== null && $entry['boundStart'] !== null && $entry['boundEnd'] !== null) {
                $tag .= ' of ';
                $rels[] = [
                    'srcStart' => $entry['boundStart'],
                    'srcEnd' => $entry['boundEnd'],
                    'tagRelStart' => \strlen($tag),
                    'tagRelEnd' => \strlen($tag) + \strlen($entry['bound']),
                ];
                $tag .= $entry['bound'];
            }

            if ($entry['default'] !== null && $entry['defaultStart'] !== null && $entry['defaultEnd'] !== null) {
                $tag .= ' = ';
                $rels[] = [
                    'srcStart' => $entry['defaultStart'],
                    'srcEnd' => $entry['defaultEnd'],
                    'tagRelStart' => \strlen($tag),
                    'tagRelEnd' => \strlen($tag) + \strlen($entry['default']),
                ];
                $tag .= $entry['default'];
            }

            $tags[] = new DocblockTag($tag, $rels);
            $templateParts[] = [
                'name' => $entry['name'],
                'nameStart' => $entry['nameStart'],
                'nameEnd' => $entry['nameEnd'],
                'bound' => $entry['bound'],
                'boundStart' => $entry['boundStart'],
                'boundEnd' => $entry['boundEnd'],
                'default' => $entry['default'],
                'defaultStart' => $entry['defaultStart'],
                'defaultEnd' => $entry['defaultEnd'],
                'line' => $entry['line'],
            ];
        }

        return [
            'tags' => $tags,
            'endOffset' => $endOffset,
            'duplicateErrors' => $duplicateErrors,
        ];
    }

    /**
     * Parses `(...)` parameter list, patching rich types and `out` parameters into valid PHP hints
     * and returning generated `@param` / `@param-out` tags.
     *
     * @param array<int, true> $erasedParamIndices
     * @param list<bool> $paramMixedFlags
     * @param list<string> $paramNames
     * @param list<array{name: string, line: int, startOffset: int, endOffset: int}> $unpromotedPrimaryParams
     * @param list<array{type: ?string, isRich: bool, isByRef: bool, isOut: bool, isVariadic: bool, hasDefault: bool, startOffset: ?int, endOffset: ?int, line: int}>|null $callableParamDocs
     *
     * @return list<DocblockTag>
     *
     * @throws TranspileError
     */
    private function processParameterList(
        array $erasedParamIndices = [],
        array &$paramMixedFlags = [],
        ?string $propertyRichDocType = null,
        array &$paramNames = [],
        bool $isPrimaryConstructor = false,
        bool $allowUnpromotedPrimaryParams = false,
        array &$unpromotedPrimaryParams = [],
        ?array &$callableParamDocs = null,
    ): array {
        $stream = $this->stream;
        $openLine = $stream->currentLine();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<DocblockTag> $tags */
        $tags = [];

        if ($stream->currentText() === ')') {
            $stream->advance();

            return [];
        }

        $paramIndex = 0;

        while (! $stream->eof()) {
            $stream->skipAttributeGroups();
            $stream->skipTrivia();

            if ($stream->currentText() === ')') {
                break;
            }

            $isPromoted = false;
            $hasVisibility = false;
            /** @var PhpToken|null $readonlyOrFinalTok */
            $readonlyOrFinalTok = null;

            while (true) {
                $curr = $stream->current();
                if ($curr !== null && TphpSyntax::isModifierToken($curr) && ! TphpSyntax::startsHyphenatedType($stream)) {
                    if ($isPrimaryConstructor) {
                        if ($curr->id === \T_STATIC || $curr->id === \T_ABSTRACT || $curr->id === \T_VAR) {
                            throw new TranspileError(
                                "Modifier `{$curr->text}` is not allowed on primary constructor parameters",
                                $stream->sourceFile(),
                                $curr->line,
                                'invalid_primary_constructor_param',
                                $curr->pos,
                                $curr->pos + \strlen($curr->text),
                            );
                        }
                        if (TphpSyntax::isVisibilityToken($curr)) {
                            $hasVisibility = true;
                        } elseif ($readonlyOrFinalTok === null && ($curr->id === \T_READONLY || $curr->id === \T_FINAL)) {
                            $readonlyOrFinalTok = $curr;
                        }
                    }

                    $isPromoted = true;
                    $stream->advance();
                    $stream->skipTrivia();
                    TphpSyntax::skipAsymmetricVisibilityParens($stream);

                    continue;
                }

                break;
            }

            if ($isPrimaryConstructor) {
                if (! $hasVisibility && $readonlyOrFinalTok !== null) {
                    throw new TranspileError(
                        "Primary constructor parameter with `{$readonlyOrFinalTok->text}` must also declare a visibility modifier (e.g. `public {$readonlyOrFinalTok->text} ...`)",
                        $stream->sourceFile(),
                        $readonlyOrFinalTok->line,
                        'unpromoted_primary_constructor_param',
                        $readonlyOrFinalTok->pos,
                        $readonlyOrFinalTok->pos + \strlen($readonlyOrFinalTok->text),
                    );
                }
                $isPromoted = $hasVisibility;
            }

            $isOut = false;
            $outTok = $stream->current();
            if ($outTok !== null && TokenStream::isIdentifierLike($outTok) && strtolower($outTok->text) === 'out') {
                $afterOut = $stream->peekSignificant(1);
                if ($afterOut !== null && $afterOut->id !== \T_VARIABLE && $afterOut->text !== '=') {
                    if ($isPromoted || $isPrimaryConstructor) {
                        throw new TranspileError(
                            $isPrimaryConstructor
                                ? 'Primary constructor parameters cannot use `out`'
                                : 'Promoted constructor properties cannot use `out`',
                            $stream->sourceFile(),
                            $outTok->line,
                            'invalid_primary_constructor_param',
                            $outTok->pos,
                            $outTok->pos + \strlen($outTok->text),
                        );
                    }
                    $isOut = true;
                    $outStart = $outTok->pos;
                    $stream->advance();
                    $stream->skipTrivia();
                    $this->replacePreservingLines($outStart, $stream->currentOffset(), '');
                }
            }

            $paramType = null;
            $curr = $stream->current();
            if ($isPromoted && TphpSyntax::isGenericOpenToken($curr)) {
                $this->throwForbiddenGenericSpan(
                    'invalid_generic_property',
                    'Properties cannot declare generic type parameters; declare `<T>` on the enclosing class instead (e.g. `class Box<T> { public T $value; }`)',
                );
            }
            if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                $paramType = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, isProperty: $isPromoted, isReturn: false);
                if ($paramType !== null) {
                    $this->assertNotReturnOnlyType($paramType, 'a parameter type');
                }
                $stream->skipTrivia();
            }

            $isByRef = false;
            if ($stream->currentText() === '&') {
                $isByRef = true;
                $stream->advance();
                $stream->skipTrivia();
            }

            if ($isOut && ! $isByRef) {
                throw new TranspileError('`out` parameter must be passed by reference (`out Type &$var`)', $stream->sourceFile(), $stream->currentLine());
            }

            $isVariadic = false;
            /** @var PhpToken|null $ellipsisTok */
            $ellipsisTok = null;
            if ($stream->currentId() === \T_ELLIPSIS) {
                $isVariadic = true;
                $ellipsisTok = $stream->current();
                $stream->advance();
                $stream->skipTrivia();
            }

            $varTok = $stream->current();
            $varName = null;
            if ($varTok !== null && $varTok->id === \T_VARIABLE) {
                $varName = $varTok->text;
                $paramNames[] = $varName;
                $stream->advance();
            }

            if ($isPromoted && $varTok !== null && TphpSyntax::isGenericOpenToken($stream->peekSignificant(0))) {
                $stream->skipTrivia();
                $this->throwForbiddenGenericSpan(
                    'invalid_generic_property',
                    'Properties cannot declare generic type parameters; declare `<T>` on the enclosing class instead (e.g. `class Box<T> { public T $value; }`)',
                );
            }

            if ($isPrimaryConstructor && $isVariadic && $isPromoted && $ellipsisTok !== null) {
                $label = $varName ?? '...';

                throw new TranspileError(
                    "Promoted primary constructor parameter '{$label}' cannot be variadic",
                    $stream->sourceFile(),
                    $ellipsisTok->line,
                    'invalid_primary_constructor_param',
                    $ellipsisTok->pos,
                    $ellipsisTok->pos + 3,
                );
            }

            if ($isPrimaryConstructor && ! $isPromoted && $varTok !== null) {
                if (! $allowUnpromotedPrimaryParams) {
                    throw new TranspileError(
                        "Primary constructor parameter '{$varTok->text}' must declare a visibility modifier (e.g. `public`), or be forwarded via `extends Parent(...)`",
                        $stream->sourceFile(),
                        $varTok->line,
                        'unpromoted_primary_constructor_param',
                        $varTok->pos,
                        $varTok->pos + \strlen($varTok->text),
                    );
                }

                $unpromotedPrimaryParams[] = [
                    'name' => $varTok->text,
                    'line' => $varTok->line,
                    'startOffset' => $varTok->pos,
                    'endOffset' => $varTok->pos + \strlen($varTok->text),
                ];
            }

            $promotedPropName = ($isPromoted && $varName !== null) ? ltrim($varName, '$') : null;
            $promotedInvariance = ($promotedPropName !== null && $this->classParents !== [])
                ? HierarchySymbolScanner::resolvePropertyInvariance($this->classParents, $promotedPropName, $this->fileClasses)
                : null;

            $forceEraseToMixed = isset($erasedParamIndices[$paramIndex]) || $promotedInvariance === 'mixed';
            $emittedNative = '';

            if ($paramType !== null) {
                if ($varName !== null) {
                    $this->typedVars[$varName] = true;
                }
                $this->recordUsedFileAliases($paramType->phpDocType);
                $emittedNative = $paramType->nativePhpType;
                if ($promotedInvariance === 'untyped' && $varTok !== null) {
                    $emittedNative = '';
                    $this->replacePreservingLines($paramType->startOffset, $varTok->pos, '');
                    if ($varName !== null) {
                        $tags[] = new DocblockTag('@param ' . $paramType->phpDocType . ' ' . $varName, [[
                            'srcStart' => $paramType->startOffset,
                            'srcEnd' => $paramType->endOffset,
                            'tagRelStart' => 7,
                            'tagRelEnd' => 7 + \strlen($paramType->phpDocType),
                        ]]);
                    }
                } elseif ($isOut || $forceEraseToMixed) {
                    $emittedNative = 'mixed';
                    if ($paramType->nativePhpType !== 'mixed') {
                        $this->replacePreservingLines($paramType->startOffset, $paramType->endOffset, 'mixed');
                    }
                    if ($varName !== null) {
                        $tagPrefix = $isOut ? '@param-out ' : '@param ';
                        $variadicPrefix = (! $isOut && $isVariadic) ? '...' : '';
                        $tags[] = new DocblockTag($tagPrefix . $paramType->phpDocType . ' ' . $variadicPrefix . $varName, [[
                            'srcStart' => $paramType->startOffset,
                            'srcEnd' => $paramType->endOffset,
                            'tagRelStart' => \strlen($tagPrefix),
                            'tagRelEnd' => \strlen($tagPrefix) + \strlen($paramType->phpDocType),
                        ]]);
                    }
                } elseif ($paramType->isRich) {
                    if ($paramType->nativePhpType !== $paramType->phpDocType) {
                        $this->replacePreservingLines($paramType->startOffset, $paramType->endOffset, $paramType->nativePhpType);
                    }
                    if ($varName !== null) {
                        $prefix = $isVariadic ? '...' : '';
                        $tags[] = new DocblockTag('@param ' . $paramType->phpDocType . ' ' . $prefix . $varName, [[
                            'srcStart' => $paramType->startOffset,
                            'srcEnd' => $paramType->endOffset,
                            'tagRelStart' => 7,
                            'tagRelEnd' => 7 + \strlen($paramType->phpDocType),
                        ]]);
                    }
                } elseif ($propertyRichDocType !== null && $paramType->phpDocType !== $propertyRichDocType && $varName !== null) {
                    $tags[] = new DocblockTag('@param ' . $paramType->phpDocType . ' ' . $varName, [[
                        'srcStart' => $paramType->startOffset,
                        'srcEnd' => $paramType->endOffset,
                        'tagRelStart' => 7,
                        'tagRelEnd' => 7 + \strlen($paramType->phpDocType),
                    ]]);
                }
                $paramMixedFlags[] = ($emittedNative === 'mixed' || $emittedNative === '');
            } elseif ($varName !== null) {
                $paramMixedFlags[] = true;
            }
            $paramIndex++;

            $stream->skipTrivia();
            $paramHasDefault = $stream->currentText() === '=';
            if ($callableParamDocs !== null) {
                $callableParamDocs[] = [
                    'type' => $paramType?->phpDocType,
                    'isRich' => $paramType !== null && $paramType->isRich,
                    'isByRef' => $isByRef,
                    'isOut' => $isOut,
                    'isVariadic' => $isVariadic,
                    'hasDefault' => $paramHasDefault,
                    'startOffset' => $paramType?->startOffset,
                    'endOffset' => $paramType?->endOffset,
                    'line' => $paramType !== null ? $paramType->startLine : ($varTok !== null ? $varTok->line : $openLine),
                ];
            }

            $promotedRichDocType = ($isPromoted && $paramType !== null && $paramType->isRich) ? $paramType->phpDocType : null;
            $hasPromotedHooks = false;
            $hasPromotedSetHook = false;
            $this->skipToParamEnd(
                $isPromoted,
                $promotedRichDocType,
                $promotedInvariance !== null,
                $hasPromotedHooks,
                $hasPromotedSetHook,
            );

            if ($promotedPropName !== null) {
                if ($paramType === null || $promotedInvariance === 'untyped') {
                    $this->classPropMap[$promotedPropName] = 'untyped';
                } elseif ($emittedNative === 'mixed' && (! $hasPromotedHooks || $hasPromotedSetHook)) {
                    $this->classPropMap[$promotedPropName] = 'mixed';
                }
            }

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

        if ($stream->currentText() !== ')') {
            throw new TranspileError('Unclosed `(` in parameter list', $stream->sourceFile(), $openLine);
        }
        $stream->advance();

        return $tags;
    }

    /**
     * Parses `: ReturnType` after a parameter list, lowering rich types to native PHP.
     *
     * @param-out TypeExpression $parsedReturnType
     */
    private function processReturnType(?TypeExpression &$parsedReturnType = null, bool $allowBodylessReturn = true): ?DocblockTag
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $retType = TypeParser::parse(
            $stream,
            $this->templates,
            $this->aliasNativeTypes,
            isProperty: false,
            isReturn: true,
            allowBodylessReturn: $allowBodylessReturn,
        );
        if ($retType === null) {
            throw new TranspileError('Expected return type after `:`', $stream->sourceFile(), $stream->currentLine());
        }

        $parsedReturnType = $retType;
        $this->recordUsedFileAliases($retType->phpDocType);

        if (! $retType->isRich) {
            return null;
        }

        if ($retType->nativePhpType !== $retType->phpDocType) {
            $this->replacePreservingLines($retType->startOffset, $retType->endOffset, $retType->nativePhpType);
        }

        return new DocblockTag('@return ' . $retType->phpDocType, [[
            'srcStart' => $retType->startOffset,
            'srcEnd' => $retType->endOffset,
            'tagRelStart' => 8,
            'tagRelEnd' => 8 + \strlen($retType->phpDocType),
        ]]);
    }

    /**
     * Parses `mutates <...>` or `mutates TypeExpr`, strips it, and returns the `@phpstan-self-out` tag.
     *
     * @throws TranspileError
     */
    private function processMutatesClause(bool $isAllowed, int $mutatesLine): DocblockTag
    {
        $stream = $this->stream;

        if (! $isAllowed) {
            throw new TranspileError('`mutates` is only allowed on non-static instance methods', $stream->sourceFile(), $mutatesLine);
        }

        $stripStart = $stream->currentOffset();
        $prevTok = $stream->rawPeek(-1);
        if ($prevTok !== null && $prevTok->id === \T_WHITESPACE && ! str_contains($prevTok->text, "\n")) {
            $stripStart = $prevTok->pos;
        }

        $stream->advance();
        $stream->skipTrivia();

        if (TphpSyntax::isGenericOpenToken($stream->current())) {
            $genStart = $stream->currentOffset();
            $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $this->aliasNativeTypes, allowVariance: false);
            $this->recordUsedFileAliases(implode(', ', $gen['phpDocArgs']));
            $this->replacePreservingLines($stripStart, $gen['endOffset'], '');
            $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
            $prefix = '@phpstan-self-out self';

            return new DocblockTag($prefix . $argsSpan, [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'tagRelStart' => \strlen($prefix),
                'tagRelEnd' => \strlen($prefix) + \strlen($argsSpan),
            ]]);
        }

        $expr = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, isProperty: false, isReturn: true);
        if ($expr === null) {
            throw new TranspileError('Expected `<...>` or type expression after `mutates`', $stream->sourceFile(), $mutatesLine);
        }

        $this->recordUsedFileAliases($expr->phpDocType);
        $this->replacePreservingLines($stripStart, $expr->endOffset, '');
        $prefix = '@phpstan-self-out ';

        return new DocblockTag($prefix . $expr->phpDocType, [[
            'srcStart' => $expr->startOffset,
            'srcEnd' => $expr->endOffset,
            'tagRelStart' => \strlen($prefix),
            'tagRelEnd' => \strlen($prefix) + \strlen($expr->phpDocType),
        ]]);
    }

    private function processUntypedProperty(): void
    {
        $stream = $this->stream;
        $firstVar = $stream->current();
        if ($firstVar === null || $firstVar->id !== \T_VARIABLE) {
            return;
        }

        $this->classPropMap[ltrim($firstVar->text, '$')] = 'untyped';
        $stream->advance();

        if (TphpSyntax::isGenericOpenToken($stream->peekSignificant(0))) {
            $stream->skipTrivia();
            $this->throwForbiddenGenericSpan(
                'invalid_generic_property',
                'Properties cannot declare generic type parameters; declare `<T>` on the enclosing class instead (e.g. `class Box<T> { public T $value; }`)',
            );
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
            if (
                $parenDepth === 0
                && $bracketDepth === 0
                && $t->text === ','
                && $stream->peekSignificant(1)?->id === \T_VARIABLE
            ) {
                $seenEquals = false;
                $stream->advance();
                $stream->skipTrivia();
                $nextVar = $stream->current();
                if ($nextVar !== null && $nextVar->id === \T_VARIABLE) {
                    $this->classPropMap[ltrim($nextVar->text, '$')] = 'untyped';
                    $stream->advance();

                    if (TphpSyntax::isGenericOpenToken($stream->peekSignificant(0))) {
                        $stream->skipTrivia();
                        $this->throwForbiddenGenericSpan(
                            'invalid_generic_property',
                            'Properties cannot declare generic type parameters; declare `<T>` on the enclosing class instead (e.g. `class Box<T> { public T $value; }`)',
                        );
                    }
                }

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $hasSetHook = false;
                $this->processPropertyHooks(false, $hasSetHook, null);

                break;
            }
            if ($seenEquals) {
                if ($t->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                    $this->processAnonymousClass();

                    continue;
                }
                if ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! TphpSyntax::startsHyphenatedType($stream))) {
                    $prevScope = $this->scopeKind;
                    $prevTags = $this->headerTags;
                    $this->scopeKind = 'callable';
                    $this->headerTags = [];

                    try {
                        if ($this->tryProcessDeclaration()) {
                            continue;
                        }
                    } finally {
                        $this->scopeKind = $prevScope;
                        $this->headerTags = $prevTags;
                    }
                }
                if ($this->tryProcessExpressionToken()) {
                    continue;
                }
                if ($t->id === \ord('{') && $parenDepth === 0 && $bracketDepth === 0) {
                    $hasSetHook = false;
                    $this->processPropertyHooks(false, $hasSetHook, null);

                    break;
                }
                if (TokenStream::isOpenBrace($t)) {
                    $stream->advance();
                    $prevScope = $this->scopeKind;
                    $prevTags = $this->headerTags;
                    $this->scopeKind = 'callable';
                    $this->headerTags = [];

                    try {
                        $this->scanBlock(stopAtCloseBrace: true);
                    } finally {
                        $this->scopeKind = $prevScope;
                        $this->headerTags = $prevTags;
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

    private function tryProcessTypedProperty(int $declStartOffset, ?PhpToken $existingDoc): bool
    {
        $stream = $this->stream;
        $propType = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, isProperty: true, isReturn: false);
        if ($propType === null) {
            return false;
        }
        $this->assertNotReturnOnlyType($propType, 'a property type');

        $this->recordUsedFileAliases($propType->phpDocType);
        $propertyRichDocType = $propType->isRich ? $propType->phpDocType : null;

        $stream->skipTrivia();
        $firstVarTok = $stream->current();
        if ($firstVarTok === null || $firstVarTok->id !== \T_VARIABLE) {
            return false;
        }

        if (TphpSyntax::isGenericOpenToken($stream->peekSignificant(1))) {
            $stream->advance();
            $stream->skipTrivia();
            $this->throwForbiddenGenericSpan(
                'invalid_generic_property',
                'Properties cannot declare generic type parameters; declare `<T>` on the enclosing class instead (e.g. `class Box<T> { public T $value; }`)',
            );
        }

        /** @var list<string> $propNames */
        $propNames = [ltrim($firstVarTok->text, '$')];

        $propInvariance = null;
        if ($this->classParents !== []) {
            foreach ($this->peekDeclaredPropertyNames($stream) as $declaredName) {
                $candidate = HierarchySymbolScanner::resolvePropertyInvariance(
                    $this->classParents,
                    $declaredName,
                    $this->fileClasses,
                );
                if ($candidate === 'untyped') {
                    $propInvariance = 'untyped';

                    break;
                }
                if ($candidate === 'mixed') {
                    $propInvariance = 'mixed';
                }
            }
        }

        $emittedNative = match ($propInvariance) {
            'untyped' => '',
            'mixed' => 'mixed',
            default => $propType->nativePhpType,
        };

        $varTag = new DocblockTag('@var ' . $propType->phpDocType, [[
            'srcStart' => $propType->startOffset,
            'srcEnd' => $propType->endOffset,
            'tagRelStart' => 5,
            'tagRelEnd' => 5 + \strlen($propType->phpDocType),
        ]]);

        if ($propInvariance === 'untyped') {
            $this->replacePreservingLines($propType->startOffset, $firstVarTok->pos, '');
            $this->addDocblock($declStartOffset, $existingDoc, [$varTag]);
        } elseif ($propInvariance === 'mixed' || $propType->isRich) {
            if ($emittedNative !== $propType->phpDocType) {
                $this->replacePreservingLines($propType->startOffset, $propType->endOffset, $emittedNative);
            }
            if (($propInvariance === 'mixed' && $propType->phpDocType !== 'mixed') || $propType->isRich) {
                $this->addDocblock($declStartOffset, $existingDoc, [$varTag]);
            }
        }

        $seenEquals = false;
        $hasHooks = false;
        $hasSetHook = false;
        $parenDepth = 0;
        $bracketDepth = 0;
        $forceEraseSetToMixed = $propInvariance !== null;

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
            if (
                $parenDepth === 0
                && $bracketDepth === 0
                && $t->text === ','
                && $stream->peekSignificant(1)?->id === \T_VARIABLE
            ) {
                $seenEquals = false;
                $stream->advance();
                $stream->skipTrivia();
                $nextVar = $stream->current();
                if ($nextVar !== null && $nextVar->id === \T_VARIABLE) {
                    $propNames[] = ltrim($nextVar->text, '$');
                    $stream->advance();

                    if (TphpSyntax::isGenericOpenToken($stream->peekSignificant(0))) {
                        $stream->skipTrivia();
                        $this->throwForbiddenGenericSpan(
                            'invalid_generic_property',
                            'Properties cannot declare generic type parameters; declare `<T>` on the enclosing class instead (e.g. `class Box<T> { public T $value; }`)',
                        );
                    }
                }

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $hasHooks = true;
                $this->processPropertyHooks($forceEraseSetToMixed, $hasSetHook, $propertyRichDocType);

                break;
            }
            if ($seenEquals) {
                if ($t->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                    $this->processAnonymousClass();

                    continue;
                }
                if ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! TphpSyntax::startsHyphenatedType($stream))) {
                    $prevScope = $this->scopeKind;
                    $prevTags = $this->headerTags;
                    $this->scopeKind = 'callable';
                    $this->headerTags = [];

                    try {
                        if ($this->tryProcessDeclaration()) {
                            continue;
                        }
                    } finally {
                        $this->scopeKind = $prevScope;
                        $this->headerTags = $prevTags;
                    }
                }
                if ($this->tryProcessExpressionToken()) {
                    continue;
                }
                if ($t->id === \ord('{')) {
                    $hasHooks = true;
                    $this->processPropertyHooks($forceEraseSetToMixed, $hasSetHook, $propertyRichDocType);

                    break;
                }
                if (TokenStream::isOpenBrace($t)) {
                    $stream->advance();
                    $prevScope = $this->scopeKind;
                    $prevTags = $this->headerTags;
                    $this->scopeKind = 'callable';
                    $this->headerTags = [];

                    try {
                        $this->scanBlock(stopAtCloseBrace: true);
                    } finally {
                        $this->scopeKind = $prevScope;
                        $this->headerTags = $prevTags;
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

        if ($emittedNative === '') {
            foreach ($propNames as $pName) {
                $this->classPropMap[$pName] = 'untyped';
            }
        } elseif ($emittedNative === 'mixed' && (! $hasHooks || $hasSetHook)) {
            foreach ($propNames as $pName) {
                $this->classPropMap[$pName] = 'mixed';
            }
        }

        return true;
    }

    /**
     * Looks ahead across a single or comma-separated property declaration starting at the
     * first `$prop` token and returns all declared property names without advancing the stream.
     *
     * @return list<string>
     */
    private function peekDeclaredPropertyNames(TokenStream $stream): array
    {
        $cp = $stream->checkpoint();
        /** @var list<string> $names */
        $names = [];
        $parenDepth = 0;
        $bracketDepth = 0;
        $braceDepth = 0;
        $seenEquals = false;

        try {
            $first = $stream->current();
            if ($first === null || $first->id !== \T_VARIABLE) {
                return [];
            }

            $names[] = ltrim($first->text, '$');
            $stream->advance();

            while (! $stream->eof()) {
                $tok = $stream->current();
                if ($tok === null) {
                    break;
                }

                if ($parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
                    if ($tok->text === ';') {
                        break;
                    }
                    if ($tok->text === '=' && ! $seenEquals) {
                        $seenEquals = true;
                        $stream->advance();

                        continue;
                    }
                    if ($tok->text === ',' && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
                        $seenEquals = false;
                        $stream->advance();
                        $stream->skipTrivia();
                        $nextVar = $stream->current();
                        if ($nextVar !== null && $nextVar->id === \T_VARIABLE) {
                            $names[] = ltrim($nextVar->text, '$');
                            $stream->advance();
                        }

                        continue;
                    }
                    if ($tok->id === \ord('{') && ! $seenEquals) {
                        break;
                    }
                }

                if ($tok->text === '(') {
                    $parenDepth++;
                } elseif ($tok->text === ')' && $parenDepth > 0) {
                    $parenDepth--;
                } elseif ($tok->text === '[') {
                    $bracketDepth++;
                } elseif ($tok->text === ']' && $bracketDepth > 0) {
                    $bracketDepth--;
                } elseif (TokenStream::isOpenBrace($tok)) {
                    $braceDepth++;
                } elseif (TokenStream::isCloseBrace($tok) && $braceDepth > 0) {
                    $braceDepth--;
                }

                $stream->advance();
            }

            return $names;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Scans PHP 8.4 property hooks `{ get { ... } set(Type $v) { ... } }` and interface hooks `{ get; set; }`.
     * Emits `@param` on `set(...)` parameters when lowered or rich, and preserves 1-to-1 line numbers.
     */
    private function processPropertyHooks(
        bool $forceEraseSetToMixed,
        bool &$hasSetHook,
        ?string $propertyRichDocType = null,
    ): void {
        $stream = $this->stream;
        $stream->advance();

        $prevScopeKind = $this->scopeKind;
        $prevHeaderTags = $this->headerTags;
        $prevHasThis = $this->hasThisScope;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
        $prevTypedVars = $this->typedVars;

        $this->scopeKind = 'hook';
        $this->headerTags = [];
        $this->hasThisScope = true;
        $this->enclosingScopeStartIdx = $stream->index();
        $this->inheritedOuterVars = [];
        $this->typedVars = [];

        $hookStartIdx = null;
        $hookStartOffset = null;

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
                    $hookStartIdx ??= $stream->index();
                    $hookStartOffset ??= $tok->pos;
                    $stream->skipAttributeGroups();

                    continue;
                }

                if ($tok->id === \T_FINAL || $tok->text === '&') {
                    $hookStartIdx ??= $stream->index();
                    $hookStartOffset ??= $tok->pos;
                    $stream->advance();

                    continue;
                }

                if (TokenStream::isIdentifierLike($tok) && \in_array(strtolower($tok->text), ['get', 'set'], true)) {
                    $isSet = strtolower($tok->text) === 'set';
                    if ($isSet) {
                        $hasSetHook = true;
                    }

                    $docIdx = $hookStartIdx ?? $stream->index();
                    $docOffset = $hookStartOffset ?? $tok->pos;
                    $hookStartIdx = null;
                    $hookStartOffset = null;
                    $this->typedVars = [];

                    $stream->advance();
                    $stream->skipTrivia();

                    if ($stream->currentText() === '(') {
                        $erasedIndices = ($isSet && $forceEraseSetToMixed) ? [0 => true] : [];
                        /** @var list<bool> $paramMixedFlags */
                        $paramMixedFlags = [];
                        $paramTags = $this->processParameterList($erasedIndices, $paramMixedFlags, $isSet ? $propertyRichDocType : null);
                        if ($paramTags !== []) {
                            $existingDoc = $stream->findPrecedingDocblock($docIdx);
                            $this->addDocblock($docOffset, $existingDoc, $paramTags);
                        }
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

                $hookStartIdx = null;
                $hookStartOffset = null;
                $stream->advance();
            }
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->headerTags = $prevHeaderTags;
            $this->hasThisScope = $prevHasThis;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            $this->typedVars = $prevTypedVars;
        }
    }

    private function processConst(int $declStartOffset, ?PhpToken $existingDoc, bool $isClassConst): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        if (TphpSyntax::isGenericOpenToken($stream->current())) {
            $this->throwForbiddenGenericSpan(
                'invalid_generic_constant',
                'Constants cannot declare generic type parameters',
            );
        }

        $cp = $stream->checkpoint();
        $afterConst = $stream->current();
        $secondSig = $stream->peekSignificant(1);

        if ($afterConst !== null && TokenStream::isIdentifierLike($afterConst) && TphpSyntax::isGenericOpenToken($secondSig)) {
            $stream->advance();
            $stream->skipTrivia();
            $span = $this->measureGenericAngleSpan($stream);
            $isGenericConstName = false;
            if ($span !== null) {
                $afterSpanCp = $stream->checkpoint();
                $stream->rollback($span['afterCheckpoint']);
                $stream->skipTrivia();
                $isGenericConstName = $stream->currentText() === '=';
                $stream->rollback($afterSpanCp);
            }
            if ($isGenericConstName) {
                $this->throwForbiddenGenericSpan(
                    'invalid_generic_constant',
                    'Constants cannot declare generic type parameters',
                );
            }
            $stream->rollback($cp);
        }

        if ($afterConst !== null && TokenStream::isIdentifierLike($afterConst) && $secondSig !== null && $secondSig->text === '=') {
            $this->scanConstTail();

            return;
        }

        $constType = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, isProperty: true);
        $stream->skipTrivia();
        $nameTok = $stream->current();

        if ($constType !== null && $nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
            if (TphpSyntax::isGenericOpenToken($stream->peekSignificant(1))) {
                $stream->advance();
                $stream->skipTrivia();
                $this->throwForbiddenGenericSpan(
                    'invalid_generic_constant',
                    'Constants cannot declare generic type parameters',
                );
            }

            $this->assertNotReturnOnlyType($constType, 'a constant type');

            $resolvedConstDoc = $this->resolvePhpDocForCurrentScope($constType->phpDocType, $constType->startLine);
            $varTag = new DocblockTag('@var ' . $resolvedConstDoc, [[
                'srcStart' => $constType->startOffset,
                'srcEnd' => $constType->endOffset,
                'tagRelStart' => 5,
                'tagRelEnd' => 5 + \strlen($resolvedConstDoc),
            ]]);

            if (! $isClassConst) {
                $this->replacePreservingLines($constType->startOffset, $nameTok->pos, '');
                $this->addDocblock($declStartOffset, $existingDoc, [$varTag]);
            } elseif ($constType->isRich) {
                if ($constType->nativePhpType !== $constType->phpDocType) {
                    $this->replacePreservingLines($constType->startOffset, $constType->endOffset, $constType->nativePhpType);
                }
                $this->addDocblock($declStartOffset, $existingDoc, [$varTag]);
            }
        } else {
            $stream->rollback($cp);
        }

        $this->scanConstTail();
    }

    private function scanConstTail(): void
    {
        $stream = $this->stream;
        $expectConstName = false;
        $parenDepth = 0;
        $bracketDepth = 0;
        $braceDepth = 0;
        $pendingAttrStartIdx = null;
        $pendingAttrStartOffset = null;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return;
            }

            if ($parenDepth === 0 && $bracketDepth === 0 && $braceDepth === 0) {
                if ($tok->text === ';') {
                    $stream->advance();

                    return;
                }

                if ($tok->text === ',') {
                    $expectConstName = true;
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $stream->advance();

                    continue;
                }
            }

            if ($expectConstName) {
                $expectConstName = false;
                if (TokenStream::isIdentifierLike($tok) && TphpSyntax::isGenericOpenToken($stream->peekSignificant(1))) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $this->throwForbiddenGenericSpan(
                        'invalid_generic_constant',
                        'Constants cannot declare generic type parameters',
                    );
                }
            }

            if ($tok->id === \T_ATTRIBUTE) {
                if ($pendingAttrStartIdx === null) {
                    $pendingAttrStartIdx = $stream->index();
                    $pendingAttrStartOffset = $tok->pos;
                }
                $stream->skipAttributeGroups();

                continue;
            }

            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $stream->advance();

                continue;
            }

            if ($tok->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $this->processAnonymousClass();

                continue;
            }

            if (
                $tok->text === '<'
                && $this->canStartShorthandGenericArrow($pendingAttrStartIdx ?? $stream->index())
                && $this->tryProcessShorthandGenericArrow(
                    null,
                    null,
                    $pendingAttrStartIdx,
                    $pendingAttrStartOffset,
                    $this->hasThisScope,
                )
            ) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                continue;
            }

            if (
                $tok->id === \T_STATIC
                && ! TphpSyntax::startsHyphenatedType($stream)
                && $stream->peekSignificant(1)?->text === '<'
                && $this->canStartShorthandGenericArrow($pendingAttrStartIdx ?? $stream->index())
            ) {
                $staticTok = $tok;
                $staticIdx = $stream->index();
                $cp = $stream->checkpoint();
                $stream->advance();
                $stream->skipTrivia();
                if ($this->tryProcessShorthandGenericArrow(
                    $staticTok,
                    $staticIdx,
                    $pendingAttrStartIdx,
                    $pendingAttrStartOffset,
                    false,
                )) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;

                    continue;
                }
                $stream->rollback($cp);
            }

            if (
                ($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC)
                && ! TphpSyntax::startsHyphenatedType($stream)
            ) {
                $attrIdx = $pendingAttrStartIdx;
                $attrOffset = $pendingAttrStartOffset;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                if ($this->tryProcessDeclaration($attrIdx, $attrOffset)) {
                    continue;
                }
            }

            if ($this->tryProcessExpressionToken()) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                continue;
            }

            $pendingAttrStartIdx = null;
            $pendingAttrStartOffset = null;

            if ($tok->text === '(') {
                $parenDepth++;
            } elseif ($tok->text === ')' && $parenDepth > 0) {
                $parenDepth--;
            } elseif ($tok->text === '[') {
                $bracketDepth++;
            } elseif ($tok->text === ']' && $bracketDepth > 0) {
                $bracketDepth--;
            } elseif (TokenStream::isOpenBrace($tok)) {
                $braceDepth++;
            } elseif (TokenStream::isCloseBrace($tok) && $braceDepth > 0) {
                $braceDepth--;
            }

            $stream->advance();
        }
    }

    /**
     * Handles statement-level `$b = new Box<int>(1);` -> `/** @var Box<int> * / = new Box(1);`.
     * Only lifts when the `new` expression is unchained (followed directly by `;`) and no `@var` docblock
     * already annotates the assignment.
     */
    private function tryProcessStatementVarNew(): bool
    {
        $stream = $this->stream;
        $varTok = $stream->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE || $varTok->text === '$this' || isset($this->typedVars[$varTok->text])) {
            return false;
        }

        $eqTok = $stream->peekSignificant(1);
        $newTok = $stream->peekSignificant(2);
        if ($eqTok === null || $eqTok->text !== '=' || $newTok === null || $newTok->id !== \T_NEW) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $varIdx = $stream->index();
        $existingDoc = $stream->findPrecedingDocblock($varIdx);
        if ($existingDoc !== null && str_contains($existingDoc->text, '@var')) {
            return false;
        }

        $stream->advance();
        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        $classTok = $stream->current();
        if ($classTok === null || (! TokenStream::isNameToken($classTok) && $classTok->id !== \T_STATIC)) {
            $stream->rollback($startCp);

            return false;
        }

        if (! TphpSyntax::isGenericOpenToken($stream->rawPeek(1))) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $genStart = $stream->currentOffset();
        $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $this->aliasNativeTypes, allowVariance: false);
        $afterGenCp = $stream->checkpoint();

        $stream->skipTrivia();
        if ($stream->currentText() === '(' && ! $stream->skipBalanced('(', ')')) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== ';') {
            $stream->rollback($startCp);

            return false;
        }

        $argsDoc = $this->resolvePhpDocForCurrentScope(implode(', ', $gen['phpDocArgs']), $classTok->line);
        $genericTypeDoc = $classTok->text . '<' . $argsDoc . '>';
        $varTag = new DocblockTag('@var ' . $genericTypeDoc . ' ' . $varTok->text, [[
            'srcStart' => $genStart,
            'srcEnd' => $gen['endOffset'],
            'tagRelStart' => 5 + \strlen($classTok->text),
            'tagRelEnd' => 5 + \strlen($genericTypeDoc),
        ]]);
        $this->addDocblock($varTok->pos, $existingDoc, [$varTag]);
        $this->replacePreservingLines($genStart, $gen['endOffset'], '');

        $stream->rollback($afterGenCp);

        return true;
    }

    /**
     * Handles statement-level typed local declarations (`positive-int $x = 1;`, `Box<Dog> $b = emptyBox<Dog>();`).
     */
    private function tryProcessTypedLocal(): bool
    {
        $stream = $this->stream;
        $firstTok = $stream->current();
        if ($firstTok === null || ! TphpSyntax::canStartTypedLocal($stream)) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $startIdx = $stream->index();
        $startOffset = $firstTok->pos;

        $unknownTypeError = null;

        try {
            $localType = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, false, false, true, $unknownTypeError);
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        if ($localType === null) {
            $stream->rollback($startCp);

            return false;
        }

        if (
            TphpSyntax::isCastToken($firstTok->id)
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
        $varEndOffset = $varTok->pos + \strlen($varTok->text);
        $stream->skipTrivia();

        $nextText = $stream->currentText();

        if ($nextText === ';' || $nextText === ',') {
            /** @var list<string> $varNames */
            $varNames = [$varTok->text];

            while ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();
                $extraVar = $stream->current();
                if ($extraVar === null || $extraVar->id !== \T_VARIABLE || $extraVar->text === '$this') {
                    $stream->rollback($startCp);

                    return false;
                }
                $varNames[] = $extraVar->text;
                $varEndOffset = $extraVar->pos + \strlen($extraVar->text);
                $stream->advance();
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== ';') {
                $stream->rollback($startCp);

                return false;
            }

            if ($unknownTypeError !== null) {
                throw $unknownTypeError;
            }
            $this->assertNotReturnOnlyType($localType, 'a local variable type');

            $existingDoc = $stream->findPrecedingDocblock($startIdx);
            $resolvedLocalDoc = $this->resolvePhpDocForCurrentScope($localType->phpDocType, $localType->startLine);
            /** @var list<DocblockTag> $tags */
            $tags = [];
            foreach ($varNames as $vName) {
                $tags[] = new DocblockTag('@var ' . $resolvedLocalDoc . ' ' . $vName, [[
                    'srcStart' => $localType->startOffset,
                    'srcEnd' => $localType->endOffset,
                    'tagRelStart' => 5,
                    'tagRelEnd' => 5 + \strlen($resolvedLocalDoc),
                ]]);
                $this->typedVars[$vName] = true;
            }

            $this->addDocblock($startOffset, $existingDoc, $tags);
            $this->replacePreservingLines($startOffset, $varEndOffset, 'null');

            return true;
        }

        if ($nextText !== '=') {
            $stream->rollback($startCp);

            return false;
        }

        if ($unknownTypeError !== null) {
            throw $unknownTypeError;
        }
        $this->assertNotReturnOnlyType($localType, 'a local variable type');
        $this->typedVars[$varTok->text] = true;

        $stream->advance();
        $stream->skipTrivia();

        $existingDoc = $stream->findPrecedingDocblock($startIdx);
        $this->replacePreservingLines($startOffset, $varTok->pos, '');

        $resolvedLocalDoc = $this->resolvePhpDocForCurrentScope($localType->phpDocType, $localType->startLine);

        /** @var list<DocblockTag> $tags */
        $tags = [
            new DocblockTag('@var ' . $resolvedLocalDoc . ' ' . $varTok->text, [[
                'srcStart' => $localType->startOffset,
                'srcEnd' => $localType->endOffset,
                'tagRelStart' => 5,
                'tagRelEnd' => 5 + \strlen($resolvedLocalDoc),
            ]]),
        ];

        $rhsCp = $stream->checkpoint();
        $rhsTok = $stream->current();
        if (
            $rhsTok !== null
            && (TokenStream::isNameToken($rhsTok) || $rhsTok->id === \T_VARIABLE)
            && ! ($rhsTok->id === \T_STRING && \in_array(strtolower($rhsTok->text), ['true', 'false', 'null'], true))
            && TphpSyntax::isGenericOpenToken($stream->rawPeek(1))
        ) {
            $afterRhs = $stream->rawPeek(1);
            $stream->advance();

            if ($afterRhs !== null && $afterRhs->id === \T_IS_NOT_EQUAL) {
                if ($this->isEmptyGenericCallArgs($rhsTok)) {
                    throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $afterRhs->line);
                }
                $stream->rollback($rhsCp);
            } else {
                $genStart = $stream->currentOffset();
                $gen = null;

                try {
                    $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $this->aliasNativeTypes, allowVariance: false);
                } catch (TranspileError) {
                    $gen = null;
                }

                if ($gen !== null) {
                    $afterGenCp = $stream->checkpoint();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(' && ! $this->isFirstClassCallableParens() && $stream->skipBalanced('(', ')')) {
                        $stream->skipTrivia();
                        if ($stream->currentText() === ';') {
                            $this->replacePreservingLines($genStart, $gen['endOffset'], '');
                            $resolvedRhsArgs = $this->resolvePhpDocForCurrentScope(implode(', ', $gen['phpDocArgs']), $rhsTok->line);
                            $argsSpan = '<' . $resolvedRhsArgs . '>';
                            $tags[] = new DocblockTag('@template-bind ' . $argsSpan, [[
                                'srcStart' => $genStart,
                                'srcEnd' => $gen['endOffset'],
                                'tagRelStart' => 15,
                                'tagRelEnd' => 15 + \strlen($argsSpan),
                            ]]);
                            $stream->rollback($afterGenCp);
                        } else {
                            $stream->rollback($rhsCp);
                        }
                    } else {
                        $stream->rollback($rhsCp);
                    }
                } else {
                    $stream->rollback($rhsCp);
                }
            }
        }

        $this->addDocblock($startOffset, $existingDoc, $tags);

        return true;
    }

    /**
     * Dispatches expression-level generic `new`, member/static call-site `<T>`, direct/variable call-site `<T>`,
     * and forbidden turbofish `::<...>`.
     */
    private function tryProcessExpressionToken(): bool
    {
        $tok = $this->stream->current();
        if ($tok === null) {
            return false;
        }

        if ($tok->id === \T_NEW) {
            return $this->tryProcessGenericNew();
        }

        if ($tok->id === \T_INSTANCEOF) {
            return $this->tryProcessInstanceofGeneric();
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

    /**
     * Handles `new Box<int>(1)` and `new Box<int>` -> `/** @var Box<int> * / new Box(1)`.
     */
    private function tryProcessGenericNew(): bool
    {
        $stream = $this->stream;
        $newTok = $stream->current();
        if ($newTok === null || $newTok->id !== \T_NEW) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $newIdx = $stream->index();

        $stream->advance();
        $stream->skipTrivia();

        $classTok = $stream->current();
        if ($classTok === null || (! TokenStream::isNameToken($classTok) && $classTok->id !== \T_STATIC)) {
            $stream->rollback($startCp);

            return false;
        }

        if (! TphpSyntax::isGenericOpenToken($stream->rawPeek(1))) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $genStart = $stream->currentOffset();
        $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $this->aliasNativeTypes, allowVariance: false);

        $afterGenCp = $stream->checkpoint();
        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            $stream->skipBalanced('(', ')');
            $afterArgsOffset = $stream->currentOffset();
        } else {
            $afterArgsOffset = $gen['endOffset'];
        }
        $stream->skipTrivia();
        $nextSigText = $stream->currentText();
        $nextSigId = $stream->currentId();
        $alreadyWrapped = TphpSyntax::previousSignificantToken($stream, $newIdx)?->text === '(' && $nextSigText === ')';
        $isDereferenced = ! $alreadyWrapped && (
            $nextSigId === \T_OBJECT_OPERATOR
            || $nextSigId === \T_NULLSAFE_OBJECT_OPERATOR
            || $nextSigId === \T_DOUBLE_COLON
            || $nextSigText === '['
            || $nextSigText === '('
            || $this->isPipeAhead()
        );
        $stream->rollback($afterGenCp);

        $existingDoc = $stream->findPrecedingDocblock($newIdx);
        $argsDoc = $this->resolvePhpDocForCurrentScope(implode(', ', $gen['phpDocArgs']), $classTok->line);
        $genericTypeDoc = $classTok->text . '<' . $argsDoc . '>';

        if ($isDereferenced) {
            $prefix = '(/** @var ' . $classTok->text;
            $argsSpan = '<' . $argsDoc . '>';
            $this->patches->add($newTok->pos, $newTok->pos, $prefix . $argsSpan . ' */ ', [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'relGenStart' => \strlen($prefix),
                'relGenEnd' => \strlen($prefix) + \strlen($argsSpan),
            ]]);
            $this->replacePreservingLines($genStart, $gen['endOffset'], '');
            $this->patches->add($afterArgsOffset, $afterArgsOffset, ')');
        } else {
            $varTag = new DocblockTag('@var ' . $genericTypeDoc, [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'tagRelStart' => 5 + \strlen($classTok->text),
                'tagRelEnd' => 5 + \strlen($genericTypeDoc),
            ]]);
            $this->addDocblock($newTok->pos, $existingDoc, [$varTag]);
            $this->replacePreservingLines($genStart, $gen['endOffset'], '');
        }

        return true;
    }

    /**
     * Rejects generic type arguments on `instanceof` (e.g. `$box instanceof Box<Dog>`)
     * instead of letting invalid PHP syntax fall through to Zend's parser.
     *
     * @throws TranspileError
     */
    private function tryProcessInstanceofGeneric(): bool
    {
        $stream = $this->stream;
        $instanceofTok = $stream->current();
        if ($instanceofTok === null || $instanceofTok->id !== \T_INSTANCEOF) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $stream->advance();
        $stream->skipTrivia();

        $classTok = $stream->current();
        if (
            $classTok === null
            || (! TokenStream::isNameToken($classTok) && $classTok->id !== \T_STATIC)
        ) {
            $stream->rollback($startCp);

            return false;
        }

        $afterClass = $stream->rawPeek(1);
        if (! TphpSyntax::isGenericOpenToken($afterClass)) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();

        if ($afterClass !== null && $afterClass->id === \T_IS_NOT_EQUAL) {
            $stream->rollback($startCp);

            throw new TranspileError(
                'Generic type arguments are not supported on `instanceof`; check the base class name instead',
                $stream->sourceFile(),
                $afterClass->line,
            );
        }

        try {
            TypeParser::parseGenericArgumentList(
                $stream,
                $this->templates,
                $this->aliasNativeTypes,
                allowVariance: false,
                deferUnknownError: true,
            );
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        throw new TranspileError(
            "Generic type arguments are not supported on `instanceof`; use `instanceof {$classTok->text}` and inspect generic type arguments with `TypePHP::getGenericType()`",
            $stream->sourceFile(),
            $instanceofTok->line,
        );
    }

    /**
     * Detects unambiguously malformed unclosed generic calls such as `foo<string([1])`,
     * `$obj->map<string($fn)`, or `foo<int, string([1])` without misclassifying PHP comparisons
     * like `$a<B && $c>D`, `$a<getItems([1])`, `bar($a<int, $b)`, or `$a < string([1])`.
     *
     * @param array{0: int, 1: int} $genStartCp
     */
    private function looksLikeBrokenGenericCall(array $genStartCp, PhpToken $targetTok): bool
    {
        $stream = $this->stream;
        $curCp = $stream->checkpoint();

        try {
            $stream->rollback($genStartCp);
            $openTok = $stream->current();
            if (
                $openTok === null
                || $openTok->text !== '<'
                || $targetTok->pos + \strlen($targetTok->text) !== $openTok->pos
            ) {
                return false;
            }

            $stream->advance();
            $stream->skipTrivia();

            $firstType = $this->readGluedTypeAtomName();
            if ($firstType === null || ! self::isUnambiguousGenericTypeName($firstType)) {
                return false;
            }

            $stream->skipTrivia();
            $next = $stream->current();

            while ($next !== null && $next->text === ',') {
                $stream->advance();
                $stream->skipTrivia();
                $nextType = $this->readGluedTypeAtomName();
                if ($nextType === null || ! self::isUnambiguousGenericTypeName($nextType)) {
                    return false;
                }
                $stream->skipTrivia();
                $next = $stream->current();
            }

            if ($next === null) {
                return false;
            }

            if ($next->text === '(') {
                return true;
            }

            if ($next->id === \T_CLOSE_TAG) {
                $afterClose = $stream->rawPeek(1);

                return $afterClose !== null
                    && $afterClose->id === \T_INLINE_HTML
                    && str_starts_with(ltrim($afterClose->text, " \t"), '(');
            }

            return false;
        } finally {
            $stream->rollback($curCp);
        }
    }

    private function readGluedTypeAtomName(): ?string
    {
        $stream = $this->stream;
        $first = $stream->current();
        if ($first === null || (! TokenStream::isNameToken($first) && ! TokenStream::isIdentifierLike($first))) {
            return null;
        }

        $name = $first->text;
        $stream->advance();

        if (TokenStream::isIdentifierLike($first)) {
            while ($stream->peekText() === '-' && TokenStream::isIdentifierLike($stream->rawPeek(1))) {
                $stream->advance();
                /** @var PhpToken $part */
                $part = $stream->advance();
                $name .= '-' . $part->text;
            }
        }

        return $name;
    }

    private static function isUnambiguousGenericTypeName(string $name): bool
    {
        $lower = strtolower($name);

        return isset(self::UNAMBIGUOUS_CALL_TYPE_NAMES[$lower])
            || (str_contains($lower, '-') && NativeTypeLowerer::isKnownHyphenatedType($lower));
    }

    /**
     * Handles `$obj->m<T>(...)`, `$obj?->m<T>(...)`, `Cls::m<T>(...)`, and rejects turbofish `::<...>`.
     */
    private function tryProcessMemberCallGeneric(): bool
    {
        $stream = $this->stream;
        $opTok = $stream->current();
        if ($opTok === null) {
            return false;
        }
        $opIdx = $stream->index();

        $startCp = $stream->checkpoint();
        $opEndOffset = $opTok->pos + \strlen($opTok->text);

        $stream->advance();
        $stream->skipTrivia();

        if ($opTok->id === \T_DOUBLE_COLON && TphpSyntax::isGenericOpenToken($stream->current())) {
            throw new TranspileError(
                'Turbofish syntax `::<...>` is not supported; use direct `<...>` brackets instead',
                $stream->sourceFile(),
                $opTok->line,
            );
        }

        $methodTok = $stream->current();
        if ($methodTok === null || ! TokenStream::isIdentifierLike($methodTok)) {
            $stream->rollback($startCp);

            return false;
        }

        $afterMethod = $stream->rawPeek(1);
        if (! TphpSyntax::isGenericOpenToken($afterMethod)) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();

        if ($afterMethod !== null && $afterMethod->id === \T_IS_NOT_EQUAL) {
            if ($this->isEmptyGenericCallArgs($methodTok, isMemberCall: true)) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $afterMethod->line);
            }
            $stream->rollback($startCp);

            return false;
        }

        $genStartCp = $stream->checkpoint();
        $genStart = $stream->currentOffset();
        $unknownTypeError = null;

        try {
            $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $this->aliasNativeTypes, false, true, $unknownTypeError);
        } catch (TranspileError $e) {
            if ($this->looksLikeBrokenGenericCall($genStartCp, $methodTok)) {
                throw $e;
            }
            $stream->rollback($startCp);

            return false;
        }

        $afterGenCp = $stream->checkpoint();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $stream->rollback($startCp);

            return false;
        }

        if ($unknownTypeError !== null) {
            throw $unknownTypeError;
        }

        $fnKeyword = $this->hasThisScope ? 'fn' : 'static fn';
        $argsDoc = $this->resolvePhpDocForCurrentScope(implode(', ', $gen['phpDocArgs']), $stream->currentLine());
        $argsSpan = '<' . $argsDoc . '>';
        $patches = $this->patches;

        if ($this->isFirstClassCallableParens()) {
            if ($opTok->id === \T_NULLSAFE_OBJECT_OPERATOR) {
                throw new TranspileError(
                    'Nullsafe operator `?->` cannot be used with first-class callable syntax `(...)`',
                    $stream->sourceFile(),
                    $opTok->line,
                );
            }

            $fccParenStart = $stream->currentOffset();
            $stream->skipBalanced('(', ')');
            $fccCloseOffset = $stream->currentOffset();

            $simpleRecvPos = $this->findSimpleFccReceiverPos($opIdx);
            if ($simpleRecvPos !== null) {
                $patches->prepend($simpleRecvPos, $simpleRecvPos, '(' . $fnKeyword . ' (mixed ...$__tphpArgs): mixed => ');
                $leadingSpace = $methodTok->pos === $opEndOffset ? ' ' : '';
                $prefix = $leadingSpace . '/** @template-bind ';
                $patches->add(
                    $methodTok->pos,
                    $methodTok->pos,
                    $prefix . $argsSpan . ' */ ',
                    [[
                        'srcStart' => $genStart,
                        'srcEnd' => $gen['endOffset'],
                        'relGenStart' => \strlen($prefix),
                        'relGenEnd' => \strlen($prefix) + \strlen($argsSpan),
                    ]],
                );
                $this->replacePreservingLines($genStart, $gen['endOffset'], '');
                $this->replacePreservingLines($fccParenStart, $fccCloseOffset, '(...$__tphpArgs))');

                return true;
            }

            $recvStartOffset = $this->findReceiverStartOffset($opIdx);
            $opSymbol = $opTok->id === \T_DOUBLE_COLON ? '::' : '->';
            $recvPrefix = '(' . $fnKeyword . ' (mixed $__tphpRecv): \Closure => ' . $fnKeyword . ' (mixed ...$__tphpArgs): mixed => $__tphpRecv'
                . $opSymbol
                . ' /** @template-bind ';
            $patches->prepend(
                $recvStartOffset,
                $recvStartOffset,
                $recvPrefix . $argsSpan . ' */ ' . $methodTok->text . '(...$__tphpArgs))(',
                [[
                    'srcStart' => $genStart,
                    'srcEnd' => $gen['endOffset'],
                    'relGenStart' => \strlen($recvPrefix),
                    'relGenEnd' => \strlen($recvPrefix) + \strlen($argsSpan),
                ]],
            );
            $this->replacePreservingLines($opTok->pos, $fccCloseOffset, ')');

            return true;
        }

        $leadingSpace = $methodTok->pos === $opEndOffset ? ' ' : '';
        $prefix = $leadingSpace . '/** @template-bind ';
        $patches->add(
            $methodTok->pos,
            $methodTok->pos,
            $prefix . $argsSpan . ' */ ',
            [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'relGenStart' => \strlen($prefix),
                'relGenEnd' => \strlen($prefix) + \strlen($argsSpan),
            ]],
        );
        $this->replacePreservingLines($genStart, $gen['endOffset'], '');
        $stream->rollback($afterGenCp);

        return true;
    }

    /**
     * Handles direct function calls `emptyBox<Dog>()` and closure calls `$closure<string>('a')`.
     */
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

        $afterTarget = $stream->rawPeek(1);
        if (! TphpSyntax::isGenericOpenToken($afterTarget)) {
            return false;
        }

        $callIdx = $stream->index();
        $prevSig = TphpSyntax::previousSignificantToken($stream, $callIdx);
        if (
            $prevSig !== null
            && (
                $prevSig->id === \T_OBJECT_OPERATOR
                || $prevSig->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $prevSig->id === \T_DOUBLE_COLON
                || $prevSig->id === \T_NEW
                || $prevSig->id === \T_FUNCTION
                || isset(TphpSyntax::CLASSLIKE_TOKENS[$prevSig->id])
            )
        ) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $stream->advance();

        if ($afterTarget !== null && $afterTarget->id === \T_IS_NOT_EQUAL) {
            if ($this->isEmptyGenericCallArgs($tok)) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $afterTarget->line);
            }
            $stream->rollback($startCp);

            return false;
        }

        $genStartCp = $stream->checkpoint();
        $genStart = $stream->currentOffset();
        $unknownTypeError = null;

        try {
            $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $this->aliasNativeTypes, false, true, $unknownTypeError);
        } catch (TranspileError $e) {
            if ($this->looksLikeBrokenGenericCall($genStartCp, $tok)) {
                throw $e;
            }
            $stream->rollback($startCp);

            return false;
        }

        $afterGenCp = $stream->checkpoint();
        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $stream->rollback($startCp);

            return false;
        }

        if ($unknownTypeError !== null) {
            throw $unknownTypeError;
        }

        $fnKeyword = $this->hasThisScope ? 'fn' : 'static fn';
        $argsDoc = $this->resolvePhpDocForCurrentScope(implode(', ', $gen['phpDocArgs']), $stream->currentLine());
        $argsSpan = '<' . $argsDoc . '>';
        $patches = $this->patches;

        if ($this->isFirstClassCallableParens()) {
            $fccParenStart = $stream->currentOffset();
            $stream->skipBalanced('(', ')');
            $fccCloseOffset = $stream->currentOffset();

            $prefix = '(' . $fnKeyword . ' (mixed ...$__tphpArgs): mixed => /** @template-bind ';
            $patches->prepend(
                $tok->pos,
                $tok->pos,
                $prefix . $argsSpan . ' */ ',
                [[
                    'srcStart' => $genStart,
                    'srcEnd' => $gen['endOffset'],
                    'relGenStart' => \strlen($prefix),
                    'relGenEnd' => \strlen($prefix) + \strlen($argsSpan),
                ]],
            );
            $this->replacePreservingLines($genStart, $gen['endOffset'], '');
            $this->replacePreservingLines($fccParenStart, $fccCloseOffset, '(...$__tphpArgs))');

            return true;
        }

        $stream->skipBalanced('(', ')');
        $afterArgsOffset = $stream->currentOffset();
        $stream->skipTrivia();
        $nextSigText = $stream->currentText();
        $nextSigId = $stream->currentId();
        $alreadyWrapped = TphpSyntax::previousSignificantToken($stream, $callIdx)?->text === '(' && $nextSigText === ')';
        $isDereferenced = ! $alreadyWrapped && (
            $nextSigId === \T_OBJECT_OPERATOR
            || $nextSigId === \T_NULLSAFE_OBJECT_OPERATOR
            || $nextSigId === \T_DOUBLE_COLON
            || $nextSigText === '['
            || $nextSigText === '('
            || $this->isPipeAhead()
        );

        if ($isDereferenced) {
            $prefix = '(/** @template-bind ';
            $patches->add($tok->pos, $tok->pos, $prefix . $argsSpan . ' */ ', [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'relGenStart' => \strlen($prefix),
                'relGenEnd' => \strlen($prefix) + \strlen($argsSpan),
            ]]);
            $this->replacePreservingLines($genStart, $gen['endOffset'], '');
            $patches->add($afterArgsOffset, $afterArgsOffset, ')');
        } else {
            $existingDoc = $stream->findPrecedingDocblock($callIdx);
            $bindTag = new DocblockTag('@template-bind ' . $argsSpan, [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'tagRelStart' => 15,
                'tagRelEnd' => 15 + \strlen($argsSpan),
            ]]);
            $this->addDocblock($tok->pos, $existingDoc, [$bindTag]);
            $this->replacePreservingLines($genStart, $gen['endOffset'], '');
        }

        $stream->rollback($afterGenCp);

        return true;
    }

    /**
     * Distinguishes empty generic calls `fn<>()` / `fn<>('a')` / `fn<>(1, 2)` / `fn<>(x: 1)` / `fn<>(...)`
     * from PHP's legacy `<>` inequality operator `$a<>($b)` / `CONST<>($b)`.
     * Expects the stream to be positioned on `<>` (`T_IS_NOT_EQUAL`).
     */
    private function isEmptyGenericCallArgs(?PhpToken $targetTok = null, bool $isMemberCall = false): bool
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            $neqTok = $stream->advance();
            $immediatelyFollowedByParen = $neqTok !== null && $stream->rawPeek()?->text === '(';
            $stream->skipTrivia();
            if ($stream->currentText() !== '(') {
                return false;
            }
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentText() === ')') {
                return true;
            }

            if ($stream->currentId() === \T_ELLIPSIS) {
                return true;
            }

            $firstArg = $stream->current();
            if ($firstArg !== null && TokenStream::isIdentifierLike($firstArg) && $stream->peekSignificant(1)?->text === ':') {
                return true;
            }

            $depth = 0;
            while (! $stream->eof()) {
                $t = $stream->current();
                if ($t === null) {
                    return false;
                }
                if ($t->text === '(' || $t->text === '[' || TokenStream::isOpenBrace($t)) {
                    $depth++;
                } elseif ($t->text === ')' || $t->text === ']' || TokenStream::isCloseBrace($t)) {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                } elseif ($t->text === ',' && $depth === 0) {
                    return true;
                }
                $stream->advance();
            }

            if ($immediatelyFollowedByParen && $targetTok !== null && ($isMemberCall || TokenStream::isNameToken($targetTok))) {
                $text = $targetTok->text;
                $short = TphpSyntax::shortName($text);
                $isAllCapsConstant = strtoupper($short) === $short && strtolower($short) !== $short;

                if (! $isAllCapsConstant) {
                    return true;
                }
            }

            return false;
        } finally {
            $stream->rollback($cp);
        }
    }

    private function prescanFileNamespaceAliases(bool $stopAtCloseBrace): void
    {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            /** @var list<array{name: string, nameStart: int, nameEnd: int, isGeneric: bool, templateSuffix: string, templates: array<string, true>, rhsCheckpoint: array{0: int, 1: int}}> $deferredTypes */
            $deferredTypes = [];
            $depth = 0;
            $atStmtStart = true;

            while (! $stream->eof()) {
                $stream->skipTrivia();
                $tok = $stream->current();
                if ($tok === null) {
                    break;
                }

                if ($depth === 0 && $tok->id === \T_NAMESPACE) {
                    $nsCheckCp = $stream->checkpoint();
                    $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                    $stream->rollback($nsCheckCp);
                    if ($parsedNs !== null) {
                        break;
                    }
                }

                if (TokenStream::isOpenBrace($tok)) {
                    $depth++;
                    $stream->advance();
                    $atStmtStart = true;

                    continue;
                }

                if (TokenStream::isCloseBrace($tok)) {
                    if ($depth === 0) {
                        if ($stopAtCloseBrace) {
                            break;
                        }
                        $stream->advance();
                        $atStmtStart = true;

                        continue;
                    }
                    $depth--;
                    $stream->advance();
                    $atStmtStart = true;

                    continue;
                }

                if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                    $stream->advance();
                    $atStmtStart = true;

                    continue;
                }

                if ($depth === 0 && $atStmtStart && $tok->id === \T_STRING) {
                    $lower = strtolower($tok->text);
                    if ($lower === 'type' && TphpSyntax::isTypeAliasDeclarationStart($stream)) {
                        $stream->advance();
                        $stream->skipTrivia();
                        $nameTok = $stream->current();
                        if ($nameTok !== null && $nameTok->id === \T_STRING && ! isset(self::RESERVED_TYPE_NAMES[strtolower($nameTok->text)])) {
                            $aliasName = $nameTok->text;
                            $aliasStart = $nameTok->pos;
                            $aliasEnd = $nameTok->pos + \strlen($aliasName);
                            $stream->advance();
                            $stream->skipTrivia();

                            $isGeneric = false;
                            $templateSuffix = '';
                            /** @var array<string, true> $aliasTemplates */
                            $aliasTemplates = [];

                            if (TphpSyntax::isGenericOpenToken($stream->current())) {
                                $isGeneric = true;

                                try {
                                    $tplItems = $this->parseAliasTemplateHeader($aliasTemplates, checkDuplicates: false);
                                    $templateSuffix = '<' . implode(', ', $tplItems) . '>';
                                } catch (TranspileError) {
                                    $this->skipPrescanStatementRest();
                                    $atStmtStart = false;

                                    continue;
                                }
                                $stream->skipTrivia();
                            }

                            if ($stream->currentText() === '=') {
                                $stream->advance();
                                $stream->skipTrivia();
                                $this->aliasNativeTypes[$aliasName] = 'mixed';
                                if (! isset($this->fileAliases[$aliasName])) {
                                    $this->fileAliases[$aliasName] = [
                                        'kind' => 'type',
                                        'tag' => new DocblockTag('@phpstan-type ' . $aliasName . $templateSuffix . ' mixed'),
                                        'phpDocRhs' => 'mixed',
                                        'nativeType' => 'mixed',
                                        'isGeneric' => $isGeneric,
                                        'deps' => [],
                                    ];
                                    $deferredTypes[] = [
                                        'name' => $aliasName,
                                        'nameStart' => $aliasStart,
                                        'nameEnd' => $aliasEnd,
                                        'isGeneric' => $isGeneric,
                                        'templateSuffix' => $templateSuffix,
                                        'templates' => $aliasTemplates,
                                        'rhsCheckpoint' => $stream->checkpoint(),
                                    ];
                                }
                            }
                        }

                        $this->skipPrescanStatementRest();
                        $atStmtStart = false;

                        continue;
                    }

                    if ($lower === 'import' && TphpSyntax::isImportTypeStart($stream)) {
                        $this->prescanSingleFileImportType();
                        $atStmtStart = false;

                        continue;
                    }
                }

                $stream->advance();
                $atStmtStart = false;
            }

            $maxPasses = max(1, \count($deferredTypes));
            for ($pass = 0; $pass < $maxPasses; $pass++) {
                $changed = false;
                foreach ($deferredTypes as $entry) {
                    $stream->rollback($entry['rhsCheckpoint']);

                    try {
                        $rhs = TypeParser::parse($stream, $entry['templates'], $this->aliasNativeTypes);
                    } catch (TranspileError) {
                        $rhs = null;
                    }

                    if ($rhs === null) {
                        continue;
                    }

                    $resolvedNative = $entry['isGeneric'] ? 'mixed' : $rhs->nativePhpType;
                    if (($this->aliasNativeTypes[$entry['name']] ?? null) !== $resolvedNative) {
                        $this->aliasNativeTypes[$entry['name']] = $resolvedNative;
                        $changed = true;
                    }

                    $tagPrefix = '@phpstan-type ';
                    $rhsPrefix = $tagPrefix . $entry['name'] . $entry['templateSuffix'] . ' ';
                    $tag = new DocblockTag($rhsPrefix . $rhs->phpDocType, [
                        [
                            'srcStart' => $entry['nameStart'],
                            'srcEnd' => $entry['nameEnd'],
                            'tagRelStart' => \strlen($tagPrefix),
                            'tagRelEnd' => \strlen($tagPrefix) + \strlen($entry['name']),
                        ],
                        [
                            'srcStart' => $rhs->startOffset,
                            'srcEnd' => $rhs->endOffset,
                            'tagRelStart' => \strlen($rhsPrefix),
                            'tagRelEnd' => \strlen($rhsPrefix) + \strlen($rhs->phpDocType),
                        ],
                    ]);

                    $this->fileAliases[$entry['name']] = [
                        'kind' => 'type',
                        'tag' => $tag,
                        'phpDocRhs' => $rhs->phpDocType,
                        'nativeType' => $resolvedNative,
                        'isGeneric' => $entry['isGeneric'],
                        'deps' => TphpSyntax::extractPhpDocTypeIdentifiers($rhs->phpDocType, $entry['templates']),
                    ];
                }

                if (! $changed) {
                    break;
                }
            }
        } finally {
            $stream->rollback($cp);
        }
    }

    private function prescanSingleFileImportType(): void
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<array{imported: string, importedId: int, importedStart: int, importedEnd: int, as: ?string, asId: ?int, asStart: ?int, asEnd: ?int}> $entries */
        $entries = [];

        if ($stream->currentText() === '{') {
            $stream->advance();
            while (! $stream->eof() && $stream->currentText() !== '}') {
                $stream->skipTrivia();
                $t = $stream->current();
                if ($t === null || $t->text === '}') {
                    break;
                }
                if (TokenStream::isIdentifierLike($t)) {
                    $imported = $t->text;
                    $impStart = $t->pos;
                    $impEnd = $t->pos + \strlen($imported);
                    $stream->advance();
                    $stream->skipTrivia();

                    $asName = null;
                    $asId = null;
                    $asStart = null;
                    $asEnd = null;
                    if ($stream->currentId() === \T_AS) {
                        $stream->advance();
                        $stream->skipTrivia();
                        $asTok = $stream->current();
                        if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                            $asName = $asTok->text;
                            $asId = $asTok->id;
                            $asStart = $asTok->pos;
                            $asEnd = $asTok->pos + \strlen($asName);
                            $stream->advance();
                        }
                    }

                    $entries[] = [
                        'imported' => $imported,
                        'importedId' => $t->id,
                        'importedStart' => $impStart,
                        'importedEnd' => $impEnd,
                        'as' => $asName,
                        'asId' => $asId,
                        'asStart' => $asStart,
                        'asEnd' => $asEnd,
                    ];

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
                $imported = $t->text;
                $impStart = $t->pos;
                $impEnd = $t->pos + \strlen($imported);
                $stream->advance();
                $stream->skipTrivia();

                $asName = null;
                $asId = null;
                $asStart = null;
                $asEnd = null;
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $asTok = $stream->current();
                    if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                        $asName = $asTok->text;
                        $asId = $asTok->id;
                        $asStart = $asTok->pos;
                        $asEnd = $asTok->pos + \strlen($asName);
                        $stream->advance();
                    }
                }

                $entries[] = [
                    'imported' => $imported,
                    'importedId' => $t->id,
                    'importedStart' => $impStart,
                    'importedEnd' => $impEnd,
                    'as' => $asName,
                    'asId' => $asId,
                    'asStart' => $asStart,
                    'asEnd' => $asEnd,
                ];
            }
        }

        $stream->skipTrivia();
        $fromTok = $stream->current();
        if ($fromTok === null || strtolower($fromTok->text) !== 'from') {
            $this->skipPrescanStatementRest();

            return;
        }
        $stream->advance();
        $stream->skipTrivia();

        $sourceExpr = '';
        $sourceStart = $stream->currentOffset();
        $sourceEnd = $sourceStart;

        if ($stream->currentId() === \T_FUNCTION) {
            $stream->advance();
            $stream->skipTrivia();
            $fnTok = $stream->current();
            if ($fnTok !== null && TokenStream::isNameToken($fnTok)) {
                $sourceExpr = 'function ' . $fnTok->text;
                $sourceEnd = $fnTok->pos + \strlen($fnTok->text);
                $stream->advance();
            }
        } else {
            $targetTok = $stream->current();
            if ($targetTok !== null && (TokenStream::isNameToken($targetTok) || TokenStream::isIdentifierLike($targetTok))) {
                $sourceExpr = $targetTok->text;
                $sourceStart = $targetTok->pos;
                $sourceEnd = $targetTok->pos + \strlen($targetTok->text);
                $stream->advance();
                if ($stream->peekId() === \T_DOUBLE_COLON) {
                    $stream->advance();
                    $mTok = $stream->current();
                    if ($mTok !== null && TokenStream::isIdentifierLike($mTok)) {
                        $sourceExpr .= '::' . $mTok->text;
                        $sourceEnd = $mTok->pos + \strlen($mTok->text);
                        $stream->advance();
                    }
                }
            }
        }

        $this->skipPrescanStatementRest();

        if ($sourceExpr === '') {
            return;
        }

        foreach ($entries as $entry) {
            $localName = $entry['as'] ?? $entry['imported'];
            $localId = $entry['asId'] ?? $entry['importedId'];
            if ($localId !== \T_STRING || isset(self::RESERVED_TYPE_NAMES[strtolower($localName)])) {
                continue;
            }
            $this->aliasNativeTypes[$localName] = 'mixed';

            $prefix = '@phpstan-import-type ';
            $rels = [[
                'srcStart' => $entry['importedStart'],
                'srcEnd' => $entry['importedEnd'],
                'tagRelStart' => \strlen($prefix),
                'tagRelEnd' => \strlen($prefix) + \strlen($entry['imported']),
            ]];
            $tag = $prefix . $entry['imported'] . ' from ';
            $rels[] = [
                'srcStart' => $sourceStart,
                'srcEnd' => $sourceEnd,
                'tagRelStart' => \strlen($tag),
                'tagRelEnd' => \strlen($tag) + \strlen($sourceExpr),
            ];
            $tag .= $sourceExpr;

            if ($entry['as'] !== null && $entry['asStart'] !== null && $entry['asEnd'] !== null) {
                $tag .= ' as ';
                $rels[] = [
                    'srcStart' => $entry['asStart'],
                    'srcEnd' => $entry['asEnd'],
                    'tagRelStart' => \strlen($tag),
                    'tagRelEnd' => \strlen($tag) + \strlen($entry['as']),
                ];
                $tag .= $entry['as'];
            }

            if (! isset($this->fileAliases[$localName])) {
                $this->fileAliases[$localName] = [
                    'kind' => 'import',
                    'tag' => new DocblockTag($tag, $rels),
                    'phpDocRhs' => null,
                    'nativeType' => 'mixed',
                    'isGeneric' => false,
                    'deps' => [],
                ];
            }
        }
    }

    /**
     * Records referenced file-level aliases when inside a class/callable/hook, or expands
     * non-recursive local file aliases inline when at bare top-level script scope.
     */
    private function resolvePhpDocForCurrentScope(string $phpDoc, int $line): string
    {
        if ($this->fileAliases === []) {
            return $phpDoc;
        }

        if ($this->scopeKind === 'file') {
            return $this->expandFileAliasesForTopLevel($phpDoc, $line, []);
        }

        $this->recordUsedFileAliases($phpDoc);

        return $phpDoc;
    }

    /**
     * @param array<string, true> $extraExclude
     */
    private function recordUsedFileAliases(string $phpDoc, array $extraExclude = []): void
    {
        if ($this->fileAliases === []) {
            return;
        }

        $excluded = $this->templates + $this->localDeclaredAliases + $extraExclude;
        foreach (TphpSyntax::extractPhpDocTypeIdentifiers($phpDoc, $excluded) as $ident) {
            if (isset($this->fileAliases[$ident])) {
                $this->referencedFileAliases[$ident] = true;
            }
        }
    }

    /**
     * Computes transitive closure of referenced file-level aliases and appends them to `$tags`.
     *
     * @param list<string|DocblockTag> $tags
     */
    private function appendHoistedFileAliases(array &$tags): void
    {
        if ($this->referencedFileAliases === [] || $this->fileAliases === []) {
            return;
        }

        /** @var array<string, true> $needed */
        $needed = [];
        $queue = array_keys($this->referencedFileAliases);
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $name = $queue[$qIdx++];
            if (isset($needed[$name]) || isset($this->localDeclaredAliases[$name]) || ! isset($this->fileAliases[$name])) {
                continue;
            }
            $needed[$name] = true;

            foreach ($this->fileAliases[$name]['deps'] as $dep) {
                if (isset($this->fileAliases[$dep]) && ! isset($needed[$dep]) && ! isset($this->localDeclaredAliases[$dep])) {
                    $queue[] = $dep;
                }
            }
        }

        foreach ($this->fileAliases as $name => $entry) {
            if (! isset($needed[$name])) {
                continue;
            }

            if (! isset($this->emittedFileAliasRelocations[$name])) {
                $this->emittedFileAliasRelocations[$name] = true;
                $tags[] = $entry['tag'];
            } else {
                $tags[] = new DocblockTag($entry['tag']->text);
            }
        }
    }

    /**
     * Expands non-recursive, non-generic local file-level aliases inline for bare top-level script statements.
     *
     * @param array<string, true> $expandingStack
     * @param array<string, true> $excluded
     *
     * @throws TranspileError
     */
    private function expandFileAliasesForTopLevel(string $phpDoc, int $line, array $expandingStack, array $excluded = []): string
    {
        $len = \strlen($phpDoc);
        $out = '';
        $inQuote = null;
        /** @var list<string> $delimStack */
        $delimStack = [];
        $i = 0;

        while ($i < $len) {
            $ch = $phpDoc[$i];

            if ($inQuote !== null) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    $out .= $phpDoc[$i];
                } elseif ($ch === $inQuote) {
                    $inQuote = null;
                }
                $i++;

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
                $out .= $ch;
                $i++;

                continue;
            }

            if ($ch === '{' || $ch === '(' || $ch === '<' || $ch === '[') {
                $delimStack[] = $ch;
                $out .= $ch;
                $i++;

                continue;
            }

            if ($ch === '}' || $ch === ')' || $ch === '>' || $ch === ']') {
                if ($delimStack !== []) {
                    array_pop($delimStack);
                }
                $out .= $ch;
                $i++;

                continue;
            }

            if ($ch === '$') {
                $end = $i + 1;
                while ($end < $len && (ctype_alnum($phpDoc[$end]) || $phpDoc[$end] === '_' || \ord($phpDoc[$end]) >= 128)) {
                    $end++;
                }
                $out .= substr($phpDoc, $i, $end - $i);
                $i = $end;

                continue;
            }

            if (ctype_alpha($ch) || $ch === '_' || \ord($ch) >= 128) {
                $start = $i;
                $i++;
                while ($i < $len) {
                    $c = $phpDoc[$i];
                    if (ctype_alnum($c) || $c === '_' || \ord($c) >= 128) {
                        $i++;

                        continue;
                    }
                    if ($c === '-' && $i + 1 < $len && (ctype_alpha($phpDoc[$i + 1]) || $phpDoc[$i + 1] === '_')) {
                        $i++;

                        continue;
                    }

                    break;
                }

                $ident = substr($phpDoc, $start, $i - $start);
                $prevChar = $start > 0 ? $phpDoc[$start - 1] : '';
                $prevTwo = $start > 1 ? substr($phpDoc, $start - 2, 2) : '';
                $nextChar = $i < $len ? $phpDoc[$i] : '';

                $inShapeBrace = $delimStack !== [] && $delimStack[\count($delimStack) - 1] === '{';
                $isShapeKey = $inShapeBrace && TphpSyntax::isFollowedByShapeColon($phpDoc, $i, $len);

                if (isset(TphpSyntax::CALLABLE_KEYWORDS[strtolower($ident)])) {
                    $genCallable = $this->tryExpandGenericCallableAtTopLevel($phpDoc, $ident, $i, $line, $expandingStack, $excluded);
                    if ($genCallable !== null) {
                        $out .= $genCallable['text'];
                        $i = $genCallable['nextPos'];

                        continue;
                    }
                }

                if (
                    $prevChar !== '\\'
                    && $nextChar !== '\\'
                    && $prevTwo !== '::'
                    && ! $isShapeKey
                    && ! isset($excluded[$ident])
                    && isset($this->fileAliases[$ident])
                ) {
                    $entry = $this->fileAliases[$ident];
                    if ($entry['kind'] === 'import') {
                        throw new TranspileError(
                            "Imported top-level type alias '{$ident}' cannot be used in a bare top-level statement; use it inside a class, function, or closure",
                            $this->stream->sourceFile(),
                            $line,
                        );
                    }
                    if ($entry['isGeneric']) {
                        throw new TranspileError(
                            "Generic top-level type alias '{$ident}' cannot be used in a bare top-level statement; use it inside a class, function, or closure",
                            $this->stream->sourceFile(),
                            $line,
                        );
                    }
                    if (isset($expandingStack[$ident])) {
                        throw new TranspileError(
                            "Recursive top-level type alias '{$ident}' cannot be used in a bare top-level statement; use it inside a class, function, or closure",
                            $this->stream->sourceFile(),
                            $line,
                        );
                    }

                    $nextStack = $expandingStack;
                    $nextStack[$ident] = true;
                    $expanded = $this->expandFileAliasesForTopLevel((string) $entry['phpDocRhs'], $line, $nextStack, $excluded);

                    $needsParens = self::hasTopLevelUnionOrIntersection($expanded)
                        && ($prevChar === '?' || $prevChar === '&' || $nextChar === '&' || $nextChar === '[');

                    $out .= $needsParens ? ('(' . $expanded . ')') : $expanded;

                    continue;
                }

                $out .= $ident;

                continue;
            }

            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /**
     * Expands file-level aliases inside a generic callable type (`Closure<T of Bound>(...): R`)
     * while shielding the callable's own template parameter names from top-level alias expansion.
     *
     * @param array<string, true> $expandingStack
     * @param array<string, true> $excluded
     *
     * @return array{text: string, nextPos: int}|null
     */
    private function tryExpandGenericCallableAtTopLevel(
        string $phpDoc,
        string $callableIdent,
        int $afterIdentPos,
        int $line,
        array $expandingStack,
        array $excluded,
    ): ?array {
        $len = \strlen($phpDoc);
        $openAngle = $afterIdentPos;
        while ($openAngle < $len && ($phpDoc[$openAngle] === ' ' || $phpDoc[$openAngle] === "\t")) {
            $openAngle++;
        }
        if ($openAngle >= $len || $phpDoc[$openAngle] !== '<') {
            return null;
        }

        $closeAngle = self::findMatchingTopLevelDelimiter($phpDoc, $openAngle, '<', '>');
        if ($closeAngle === null) {
            return null;
        }

        $openParen = $closeAngle + 1;
        while ($openParen < $len && ($phpDoc[$openParen] === ' ' || $phpDoc[$openParen] === "\t")) {
            $openParen++;
        }
        if ($openParen >= $len || $phpDoc[$openParen] !== '(') {
            return null;
        }

        $closeParen = self::findMatchingTopLevelDelimiter($phpDoc, $openParen, '(', ')');
        if ($closeParen === null) {
            return null;
        }

        $tplRaw = substr($phpDoc, $openAngle + 1, $closeAngle - $openAngle - 1);
        $tplEntries = self::splitTopLevelList($tplRaw, ',');
        $innerExcluded = $excluded;
        /** @var list<array{head: string, rest: string}> $parsedTplEntries */
        $parsedTplEntries = [];

        foreach ($tplEntries as $entry) {
            $leadLen = \strlen($entry) - \strlen(ltrim($entry, " \t"));
            $lead = substr($entry, 0, $leadLen);
            $body = substr($entry, $leadLen);
            $nameEnd = 0;
            $bodyLen = \strlen($body);
            while ($nameEnd < $bodyLen && (ctype_alnum($body[$nameEnd]) || $body[$nameEnd] === '_' || \ord($body[$nameEnd]) >= 128)) {
                $nameEnd++;
            }
            $tName = substr($body, 0, $nameEnd);
            if ($tName !== '') {
                $innerExcluded[$tName] = true;
            }
            $parsedTplEntries[] = [
                'head' => $lead . $tName,
                'rest' => substr($body, $nameEnd),
            ];
        }

        $expandedTplParts = [];
        foreach ($parsedTplEntries as $parsedEntry) {
            $expandedRest = $parsedEntry['rest'] !== ''
                ? $this->expandFileAliasesForTopLevel($parsedEntry['rest'], $line, $expandingStack, $innerExcluded)
                : '';
            $expandedTplParts[] = $parsedEntry['head'] . $expandedRest;
        }

        $between = substr($phpDoc, $closeAngle + 1, $openParen - $closeAngle - 1);
        $paramsInner = substr($phpDoc, $openParen + 1, $closeParen - $openParen - 1);
        $expandedParams = $this->expandFileAliasesForTopLevel($paramsInner, $line, $expandingStack, $innerExcluded);

        $text = $callableIdent
            . substr($phpDoc, $afterIdentPos, $openAngle - $afterIdentPos)
            . '<' . implode(',', $expandedTplParts) . '>'
            . $between
            . '(' . $expandedParams . ')';

        $nextPos = $closeParen + 1;
        $colonPos = $nextPos;
        while ($colonPos < $len && ($phpDoc[$colonPos] === ' ' || $phpDoc[$colonPos] === "\t")) {
            $colonPos++;
        }

        if ($colonPos < $len && $phpDoc[$colonPos] === ':') {
            $retStart = $colonPos + 1;
            while ($retStart < $len && ($phpDoc[$retStart] === ' ' || $phpDoc[$retStart] === "\t")) {
                $retStart++;
            }
            $retEnd = self::findCallableReturnTypeEnd($phpDoc, $retStart);
            $retSlice = substr($phpDoc, $retStart, $retEnd - $retStart);
            $expandedRet = $this->expandFileAliasesForTopLevel($retSlice, $line, $expandingStack, $innerExcluded);
            $text .= substr($phpDoc, $nextPos, $retStart - $nextPos) . $expandedRet;
            $nextPos = $retEnd;
        }

        return ['text' => $text, 'nextPos' => $nextPos];
    }

    private static function findMatchingTopLevelDelimiter(string $text, int $openPos, string $openChar, string $closeChar): ?int
    {
        $len = \strlen($text);
        $depth = 0;
        $inQuote = null;

        for ($i = $openPos; $i < $len; $i++) {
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
            } elseif ($ch === $openChar) {
                $depth++;
            } elseif ($ch === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevelList(string $text, string $sep): array
    {
        $len = \strlen($text);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;
        $start = 0;
        /** @var list<string> $parts */
        $parts = [];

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
            } elseif ($ch === $sep && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                $parts[] = substr($text, $start, $i - $start);
                $start = $i + 1;
            }
        }

        $parts[] = substr($text, $start);

        return $parts;
    }

    private static function findCallableReturnTypeEnd(string $text, int $start): int
    {
        $len = \strlen($text);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = $start; $i < $len; $i++) {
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
            } elseif ($ch === ')') {
                if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                    return $i;
                }
                if ($paren > 0) {
                    $paren--;
                }
            } elseif ($ch === '{') {
                $brace++;
            } elseif ($ch === '}') {
                if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                    return $i;
                }
                if ($brace > 0) {
                    $brace--;
                }
            } elseif ($ch === '[') {
                $bracket++;
            } elseif ($ch === ']') {
                if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                    return $i;
                }
                if ($bracket > 0) {
                    $bracket--;
                }
            } elseif ($ch === '<') {
                $angle++;
            } elseif ($ch === '>') {
                if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                    return $i;
                }
                if ($angle > 0) {
                    $angle--;
                }
            } elseif (($ch === '|' || $ch === '&' || $ch === ',') && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                return $i;
            }
        }

        return $len;
    }

    private static function hasTopLevelUnionOrIntersection(string $phpDoc): bool
    {
        $len = \strlen($phpDoc);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $phpDoc[$i];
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
            } elseif (($ch === '|' || $ch === '&') && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parses `type Name[<T of Bound = Default>] = TypeExpr;` inside a class or callable scope,
     * hoisting `@phpstan-type` onto the enclosing header and leaving blank lines in place.
     *
     * @throws TranspileError
     */
    private function processTypeAlias(): void
    {
        $stream = $this->stream;
        /** @var PhpToken $kwTok */
        $kwTok = $stream->advance();
        $startOffset = $kwTok->pos;
        $startLine = $kwTok->line;

        if ($this->scopeKind === 'hook') {
            throw new TranspileError(
                'Type alias declarations (`type`) are not allowed inside property hooks; declare them on the enclosing class',
                $stream->sourceFile(),
                $startLine,
            );
        }

        $stream->skipTrivia();
        $nameTok = $stream->current();
        if ($nameTok === null || $nameTok->id !== \T_STRING || isset(self::RESERVED_TYPE_NAMES[strtolower($nameTok->text)])) {
            throw new TranspileError(
                $nameTok !== null && TokenStream::isIdentifierLike($nameTok)
                    ? "Invalid type alias name '{$nameTok->text}': cannot shadow a PHP keyword or built-in type"
                    : 'Expected alias name after `type`',
                $stream->sourceFile(),
                $nameTok !== null ? $nameTok->line : $startLine,
            );
        }
        $aliasName = $nameTok->text;
        $aliasStart = $nameTok->pos;
        $aliasEnd = $nameTok->pos + \strlen($aliasName);
        $stream->advance();
        $stream->skipTrivia();

        $localTemplates = $this->templates;
        $templateSuffix = '';
        $isGenericAlias = false;

        if (TphpSyntax::isGenericOpenToken($stream->current())) {
            $isGenericAlias = true;
            $tpl = $this->parseAliasTemplateHeader($localTemplates);
            $templateSuffix = '<' . implode(', ', $tpl) . '>';
            $stream->skipTrivia();
        }

        if ($stream->currentText() !== '=') {
            throw new TranspileError("Expected `=` in `type {$aliasName}` declaration", $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance();
        $stream->skipTrivia();

        $localAliases = $this->aliasNativeTypes;
        $localAliases[$aliasName] = 'mixed';

        $rhs = TypeParser::parse($stream, $localTemplates, $localAliases);
        if ($rhs === null) {
            throw new TranspileError("Expected type expression after `type {$aliasName} =`", $stream->sourceFile(), $stream->currentLine());
        }

        if (trim($rhs->phpDocType, " \t()") === '*') {
            throw new TranspileError(
                "Wildcard '*' is only valid inside generic type arguments (e.g. Map<string, *>)",
                $stream->sourceFile(),
                $rhs->startLine,
            );
        }

        if (
            $this->scopeKind !== 'classlike'
            && ! $this->hasThisScope
            && self::containsThisType($rhs->phpDocType)
        ) {
            throw new TranspileError(
                "'\$this' cannot be used in a type alias outside a class or instance method scope",
                $stream->sourceFile(),
                $rhs->startLine,
            );
        }

        $stream->skipTrivia();
        $semiTok = $stream->current();
        if ($semiTok === null || $semiTok->text !== ';') {
            throw new TranspileError("Expected `;` at end of `type {$aliasName}` declaration", $stream->sourceFile(), $stream->currentLine());
        }
        $endOffset = $semiTok->pos + 1;
        $stream->advance();

        $this->replacePreservingLines($startOffset, $endOffset, '');

        if (isset($this->declaredScopeAliases[$aliasName])) {
            $this->reportOrThrow(new TranspileError(
                "Duplicate type alias '{$aliasName}' in the same scope",
                $stream->sourceFile(),
                $nameTok->line,
                'duplicate_type_alias',
                $aliasStart,
                $aliasEnd,
            ));

            return;
        }

        $this->declaredScopeAliases[$aliasName] = [
            'line' => $nameTok->line,
            'start' => $aliasStart,
            'end' => $aliasEnd,
        ];
        $this->scopeAliasUnguardedDeps[$aliasName] = self::extractUnguardedTypeRefs($rhs->phpDocType);

        $native = $isGenericAlias ? 'mixed' : $rhs->nativePhpType;
        $this->aliasNativeTypes[$aliasName] = $native;

        $tagPrefix = '@phpstan-type ';
        $rhsPrefix = $tagPrefix . $aliasName . $templateSuffix . ' ';
        $tag = new DocblockTag($rhsPrefix . $rhs->phpDocType, [
            [
                'srcStart' => $aliasStart,
                'srcEnd' => $aliasEnd,
                'tagRelStart' => \strlen($tagPrefix),
                'tagRelEnd' => \strlen($tagPrefix) + \strlen($aliasName),
            ],
            [
                'srcStart' => $rhs->startOffset,
                'srcEnd' => $rhs->endOffset,
                'tagRelStart' => \strlen($rhsPrefix),
                'tagRelEnd' => \strlen($rhsPrefix) + \strlen($rhs->phpDocType),
            ],
        ]);

        if ($this->scopeKind === 'file') {
            $this->fileAliases[$aliasName] = [
                'kind' => 'type',
                'tag' => $tag,
                'phpDocRhs' => $rhs->phpDocType,
                'nativeType' => $native,
                'isGeneric' => $isGenericAlias,
                'deps' => TphpSyntax::extractPhpDocTypeIdentifiers($rhs->phpDocType, $localTemplates),
            ];

            return;
        }

        $this->localDeclaredAliases[$aliasName] = true;
        $this->recordUsedFileAliases($rhs->phpDocType, $localTemplates);
        $this->headerTags[] = $tag;
    }

    private static function containsThisType(string $phpDoc): bool
    {
        if (! str_contains($phpDoc, '$this')) {
            return false;
        }

        $len = \strlen($phpDoc);
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $phpDoc[$i];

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

            if ($ch === '$' && substr($phpDoc, $i, 5) === '$this') {
                $after = $i + 5 < $len ? $phpDoc[$i + 5] : '';
                if ($after === '' || (! ctype_alnum($after) && $after !== '_' && \ord($after) < 128)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Parses `import type ... from Source;` inside a class or callable scope,
     * hoisting `@phpstan-import-type` onto the enclosing header and leaving blank lines in place.
     *
     * @throws TranspileError
     */
    private function processImportType(): void
    {
        $stream = $this->stream;
        /** @var PhpToken $importTok */
        $importTok = $stream->advance();
        $startOffset = $importTok->pos;
        $startLine = $importTok->line;

        if ($this->scopeKind === 'hook') {
            throw new TranspileError(
                'Type alias imports (`import type`) are not allowed inside property hooks; declare them on the enclosing class',
                $stream->sourceFile(),
                $startLine,
            );
        }

        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<array{imported: string, importedId: int, importedStart: int, importedEnd: int, importedLine: int, as: ?string, asId: ?int, asStart: ?int, asEnd: ?int, asLine: ?int}> $entries */
        $entries = [];

        if ($stream->currentText() === '{') {
            /** @var PhpToken $openBraceTok */
            $openBraceTok = $stream->advance();
            while (! $stream->eof()) {
                $stream->skipTrivia();
                if ($stream->currentText() === '}') {
                    break;
                }
                $aTok = $stream->current();
                if ($aTok === null || ! TokenStream::isIdentifierLike($aTok)) {
                    throw new TranspileError('Expected alias name inside `import type { ... }`', $stream->sourceFile(), $stream->currentLine());
                }
                $importedName = $aTok->text;
                $importedStart = $aTok->pos;
                $importedEnd = $aTok->pos + \strlen($importedName);
                $stream->advance();
                $stream->skipTrivia();

                $asName = null;
                $asStart = null;
                $asEnd = null;
                $asTok = null;
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $asTok = $stream->current();
                    if ($asTok === null || ! TokenStream::isIdentifierLike($asTok)) {
                        throw new TranspileError('Expected alias name after `as`', $stream->sourceFile(), $stream->currentLine());
                    }
                    $asName = $asTok->text;
                    $asStart = $asTok->pos;
                    $asEnd = $asTok->pos + \strlen($asName);
                    $stream->advance();
                    $stream->skipTrivia();
                }

                $entries[] = [
                    'imported' => $importedName,
                    'importedId' => $aTok->id,
                    'importedStart' => $importedStart,
                    'importedEnd' => $importedEnd,
                    'importedLine' => $aTok->line,
                    'as' => $asName,
                    'asId' => $asTok?->id,
                    'asStart' => $asStart,
                    'asEnd' => $asEnd,
                    'asLine' => $asTok?->line,
                ];

                if ($stream->currentText() === ',') {
                    $stream->advance();

                    continue;
                }

                break;
            }

            $closeBraceTok = $stream->current();
            if ($closeBraceTok === null || $closeBraceTok->text !== '}') {
                throw new TranspileError('Unclosed `{` in `import type`', $stream->sourceFile(), $startLine);
            }
            $stream->advance();

            if ($entries === []) {
                throw new TranspileError(
                    'Empty `import type {}` declaration must list at least one type alias',
                    $stream->sourceFile(),
                    $openBraceTok->line,
                    'empty_import_type',
                    $openBraceTok->pos,
                    $closeBraceTok->pos + 1,
                );
            }
        } else {
            $aTok = $stream->current();
            if ($aTok === null || ! TokenStream::isIdentifierLike($aTok)) {
                throw new TranspileError('Expected alias name after `import type`', $stream->sourceFile(), $stream->currentLine());
            }
            $importedName = $aTok->text;
            $importedStart = $aTok->pos;
            $importedEnd = $aTok->pos + \strlen($importedName);
            $stream->advance();
            $stream->skipTrivia();

            $asName = null;
            $asStart = null;
            $asEnd = null;
            $asTok = null;
            if ($stream->currentId() === \T_AS) {
                $stream->advance();
                $stream->skipTrivia();
                $asTok = $stream->current();
                if ($asTok === null || ! TokenStream::isIdentifierLike($asTok)) {
                    throw new TranspileError('Expected alias name after `as`', $stream->sourceFile(), $stream->currentLine());
                }
                $asName = $asTok->text;
                $asStart = $asTok->pos;
                $asEnd = $asTok->pos + \strlen($asName);
                $stream->advance();
            }

            $entries[] = [
                'imported' => $importedName,
                'importedId' => $aTok->id,
                'importedStart' => $importedStart,
                'importedEnd' => $importedEnd,
                'importedLine' => $aTok->line,
                'as' => $asName,
                'asId' => $asTok?->id,
                'asStart' => $asStart,
                'asEnd' => $asEnd,
                'asLine' => $asTok?->line,
            ];
        }

        $stream->skipTrivia();
        $fromTok = $stream->current();
        if ($fromTok === null || strtolower($fromTok->text) !== 'from') {
            throw new TranspileError('Expected `from` in `import type` declaration', $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance();
        $stream->skipTrivia();

        $sourceExpr = '';
        $sourceStart = $stream->currentOffset();
        $sourceEnd = $sourceStart;

        if ($stream->currentId() === \T_FUNCTION) {
            $stream->advance();
            $stream->skipTrivia();
            $fnTok = $stream->current();
            if ($fnTok === null || ! TokenStream::isNameToken($fnTok)) {
                throw new TranspileError('Expected function name after `from function`', $stream->sourceFile(), $stream->currentLine());
            }
            $sourceExpr = 'function ' . $fnTok->text;
            $sourceEnd = $fnTok->pos + \strlen($fnTok->text);
            $stream->advance();
        } else {
            $targetTok = $stream->current();
            if ($targetTok === null || (! TokenStream::isNameToken($targetTok) && ! TokenStream::isIdentifierLike($targetTok))) {
                throw new TranspileError('Expected class or method name after `from`', $stream->sourceFile(), $stream->currentLine());
            }
            $sourceExpr = $targetTok->text;
            $sourceStart = $targetTok->pos;
            $sourceEnd = $targetTok->pos + \strlen($targetTok->text);
            $stream->advance();

            if ($stream->peekId() === \T_DOUBLE_COLON) {
                $stream->advance();
                $methodTok = $stream->current();
                if ($methodTok === null || ! TokenStream::isIdentifierLike($methodTok)) {
                    throw new TranspileError("Expected method name after `{$sourceExpr}::`", $stream->sourceFile(), $stream->currentLine());
                }
                $sourceExpr .= '::' . $methodTok->text;
                $sourceEnd = $methodTok->pos + \strlen($methodTok->text);
                $stream->advance();
            }
        }

        $stream->skipTrivia();
        $semiTok = $stream->current();
        if ($semiTok === null || $semiTok->text !== ';') {
            throw new TranspileError('Expected `;` at end of `import type` declaration', $stream->sourceFile(), $stream->currentLine());
        }
        $endOffset = $semiTok->pos + 1;
        $stream->advance();

        $this->replacePreservingLines($startOffset, $endOffset, '');

        foreach ($entries as $entry) {
            $localName = $entry['as'] ?? $entry['imported'];
            $localStart = $entry['asStart'] ?? $entry['importedStart'];
            $localEnd = $entry['asEnd'] ?? $entry['importedEnd'];
            $localLine = $entry['asLine'] ?? $entry['importedLine'];

            $localId = $entry['asId'] ?? $entry['importedId'];
            if ($localId !== \T_STRING || isset(self::RESERVED_TYPE_NAMES[strtolower($localName)])) {
                $this->reportOrThrow(new TranspileError(
                    "Invalid type alias name '{$localName}': cannot shadow a PHP keyword or built-in type",
                    $stream->sourceFile(),
                    $localLine,
                    'invalid_type_alias_name',
                    $localStart,
                    $localEnd,
                ));

                continue;
            }

            if (isset($this->declaredScopeAliases[$localName])) {
                $this->reportOrThrow(new TranspileError(
                    "Duplicate type alias '{$localName}' in the same scope",
                    $stream->sourceFile(),
                    $localLine,
                    'duplicate_type_alias',
                    $localStart,
                    $localEnd,
                ));

                continue;
            }

            $this->declaredScopeAliases[$localName] = [
                'line' => $localLine,
                'start' => $localStart,
                'end' => $localEnd,
            ];

            $this->aliasNativeTypes[$localName] = 'mixed';

            $prefix = '@phpstan-import-type ';
            $rels = [[
                'srcStart' => $entry['importedStart'],
                'srcEnd' => $entry['importedEnd'],
                'tagRelStart' => \strlen($prefix),
                'tagRelEnd' => \strlen($prefix) + \strlen($entry['imported']),
            ]];

            $tag = $prefix . $entry['imported'] . ' from ';
            $rels[] = [
                'srcStart' => $sourceStart,
                'srcEnd' => $sourceEnd,
                'tagRelStart' => \strlen($tag),
                'tagRelEnd' => \strlen($tag) + \strlen($sourceExpr),
            ];
            $tag .= $sourceExpr;

            if ($entry['as'] !== null && $entry['asStart'] !== null && $entry['asEnd'] !== null) {
                $tag .= ' as ';
                $rels[] = [
                    'srcStart' => $entry['asStart'],
                    'srcEnd' => $entry['asEnd'],
                    'tagRelStart' => \strlen($tag),
                    'tagRelEnd' => \strlen($tag) + \strlen($entry['as']),
                ];
                $tag .= $entry['as'];
            }

            $docTag = new DocblockTag($tag, $rels);

            if ($this->scopeKind === 'file') {
                $this->fileAliases[$localName] = [
                    'kind' => 'import',
                    'tag' => $docTag,
                    'phpDocRhs' => null,
                    'nativeType' => 'mixed',
                    'isGeneric' => false,
                    'deps' => [],
                ];

                continue;
            }

            $this->localDeclaredAliases[$localName] = true;
            $this->headerTags[] = $docTag;
        }
    }

    /**
     * Throws immediately in strict runtime/AOT mode, or records the diagnostic and continues
     * transpiling in tolerant LSP mode so IDE features stay responsive inside the declaration.
     *
     * @throws TranspileError
     */
    private function reportOrThrow(TranspileError $error): void
    {
        if (! $this->tolerant) {
            throw $error;
        }

        $this->diagnostics[] = $error;
    }

    /**
     * Rejects degenerate unguarded type alias cycles (`type Loop = Loop;`, `type A = B; type B = A;`)
     * while allowing productive recursive aliases (`type JsonValue = int|array<array-key, JsonValue>;`,
     * `type Node = array{next: ?Node};`, `type TreeNode<T> = array{value: T, children: list<TreeNode<T>>};`).
     *
     * @throws TranspileError
     */
    private function checkCurrentScopeAliasCycles(): void
    {
        $depsMap = $this->scopeAliasUnguardedDeps;
        if ($depsMap === []) {
            return;
        }

        foreach ($depsMap as $origin => $directDeps) {
            if ($directDeps === []) {
                continue;
            }

            /** @var array<string, true> $visited */
            $visited = [];
            $queue = $directDeps;
            $qIdx = 0;

            while (isset($queue[$qIdx])) {
                $curr = $queue[$qIdx++];
                if ($curr === $origin) {
                    $span = $this->declaredScopeAliases[$origin] ?? null;
                    if ($span !== null) {
                        $this->reportOrThrow(new TranspileError(
                            "Cyclic type alias '{$origin}' references itself without a wrapping type constructor",
                            $this->stream->sourceFile(),
                            $span['line'],
                            'cyclic_type_alias',
                            $span['start'],
                            $span['end'],
                        ));
                    }

                    break;
                }

                if (isset($visited[$curr])) {
                    continue;
                }
                $visited[$curr] = true;

                foreach ($depsMap[$curr] ?? [] as $next) {
                    $queue[] = $next;
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function extractUnguardedTypeRefs(string $phpDocType): array
    {
        /** @var array<string, true> $refs */
        $refs = [];
        self::collectUnguardedRefs($phpDocType, $refs, 0);

        return array_keys($refs);
    }

    /**
     * @param array<string, true> $refs
     */
    private static function collectUnguardedRefs(string $type, array &$refs, int $depth): void
    {
        if ($depth > 16) {
            return;
        }

        $trimmed = TphpSyntax::unwrapOuterParens(trim($type));
        if ($trimmed === '') {
            return;
        }

        $parts = self::splitTopLevelUnionOrIntersection($trimmed);
        if (\count($parts) > 1) {
            foreach ($parts as $part) {
                self::collectUnguardedRefs($part, $refs, $depth + 1);
            }

            return;
        }

        if (str_starts_with($trimmed, '?')) {
            self::collectUnguardedRefs(substr($trimmed, 1), $refs, $depth + 1);

            return;
        }

        if (self::containsTopLevelArrowOrColon($trimmed)) {
            return;
        }

        $last = $trimmed[\strlen($trimmed) - 1];
        if ($last === '}' || $last === ']') {
            return;
        }

        if ($last === '>') {
            $anglePos = strpos($trimmed, '<');
            if ($anglePos !== false && $anglePos > 0) {
                $base = trim(substr($trimmed, 0, $anglePos));
                if (self::isBareSimpleIdentifier($base)) {
                    $refs[$base] = true;
                }
            }

            return;
        }

        if (self::isBareSimpleIdentifier($trimmed)) {
            $refs[$trimmed] = true;
        }
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevelUnionOrIntersection(string $type): array
    {
        /** @var list<string> $parts */
        $parts = [];
        $len = \strlen($type);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;
        $start = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $type[$i];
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
            } elseif (($ch === '|' || $ch === '&') && $paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                $part = trim(substr($type, $start, $i - $start));
                if ($part !== '') {
                    $parts[] = $part;
                }
                $start = $i + 1;
            }
        }

        $tail = trim(substr($type, $start));
        if ($tail !== '') {
            $parts[] = $tail;
        }

        return $parts;
    }

    private static function containsTopLevelArrowOrColon(string $type): bool
    {
        $len = \strlen($type);
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $type[$i];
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
            } elseif ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                if ($ch === ':' || ($ch === '=' && $i + 1 < $len && $type[$i + 1] === '>')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isBareSimpleIdentifier(string $text): bool
    {
        $len = \strlen($text);
        if ($len === 0) {
            return false;
        }
        $first = \ord($text[0]);
        if (! (($first >= 65 && $first <= 90) || ($first >= 97 && $first <= 122) || $first === 95 || $first >= 128)) {
            return false;
        }
        for ($i = 1; $i < $len; $i++) {
            $b = \ord($text[$i]);
            if (! (($b >= 65 && $b <= 90) || ($b >= 97 && $b <= 122) || ($b >= 48 && $b <= 57) || $b === 95 || $b >= 128)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Parses `<T of Bound = Default>` on a generic type alias without emitting template removal patches.
     *
     * @param array<string, true> $templates
     *
     * @return list<string>
     */
    private function parseAliasTemplateHeader(array &$templates, bool $checkDuplicates = true): array
    {
        $stream = $this->stream;
        $openTok = $stream->current();
        if ($openTok !== null && $openTok->id === \T_IS_NOT_EQUAL && $openTok->text === '<>') {
            throw new TranspileError('Generic alias template list `<>` cannot be empty', $stream->sourceFile(), $openTok->line);
        }

        $openLine = $stream->currentLine();
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->isClosingAngle()) {
            throw new TranspileError('Generic alias template list `<>` cannot be empty', $stream->sourceFile(), $openLine);
        }

        $items = [];
        /** @var array<string, true> $seenInList */
        $seenInList = [];
        while (true) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok !== null) {
                $lowerAliasTpl = strtolower($tok->text);
                if ($tok->text === '+' || $tok->text === '-') {
                    $nextSig = $stream->peekSignificant(1);
                    if (
                        $nextSig !== null
                        && $nextSig->id === \T_STRING
                        && strtolower($nextSig->text) !== 'of'
                        && ! isset(self::RESERVED_TYPE_NAMES[strtolower($nextSig->text)])
                    ) {
                        throw new TranspileError(
                            "Invalid variance syntax `{$tok->text}` in `<...>`; declaration-site variance is not allowed on generic `type` aliases",
                            $stream->sourceFile(),
                            $tok->line,
                            'invalid_template_variance',
                            $tok->pos,
                            $tok->pos + 1,
                        );
                    }
                }
                if ($lowerAliasTpl === 'out') {
                    throw new TranspileError(
                        'Invalid variance keyword `out` in `<...>`; declaration-site variance is not allowed on generic `type` aliases',
                        $stream->sourceFile(),
                        $tok->line,
                        'invalid_template_variance',
                        $tok->pos,
                        $tok->pos + \strlen($tok->text),
                    );
                }
                if ($lowerAliasTpl === 'in') {
                    $nextSig = $stream->peekSignificant(1);
                    if (
                        $nextSig !== null
                        && $nextSig->id === \T_STRING
                        && strtolower($nextSig->text) !== 'of'
                        && ! isset(self::RESERVED_TYPE_NAMES[strtolower($nextSig->text)])
                    ) {
                        throw new TranspileError(
                            'Invalid variance keyword `in` in `<...>`; declaration-site variance is not allowed on generic `type` aliases',
                            $stream->sourceFile(),
                            $tok->line,
                            'invalid_template_variance',
                            $tok->pos,
                            $tok->pos + \strlen($tok->text),
                        );
                    }
                }
                if ($lowerAliasTpl === 'covariant' || $lowerAliasTpl === 'contravariant') {
                    throw new TranspileError(
                        "Declaration-site variance `{$lowerAliasTpl}` is not allowed on generic `type` aliases",
                        $stream->sourceFile(),
                        $tok->line,
                        'invalid_template_variance',
                        $tok->pos,
                        $tok->pos + \strlen($tok->text),
                    );
                }
            }

            if ($tok === null || $tok->id !== \T_STRING || isset(self::RESERVED_TYPE_NAMES[strtolower($tok->text)])) {
                throw new TranspileError(
                    $tok !== null && TokenStream::isIdentifierLike($tok)
                        ? "Invalid template parameter name '{$tok->text}': cannot shadow a PHP keyword or built-in type"
                        : 'Expected template parameter name in generic `type` alias',
                    $stream->sourceFile(),
                    $tok !== null ? $tok->line : $stream->currentLine(),
                );
            }

            $tName = $tok->text;
            $isDuplicate = isset($seenInList[$tName]);
            if ($isDuplicate) {
                if ($checkDuplicates) {
                    $this->reportOrThrow(new TranspileError(
                        "Duplicate generic type parameter '{$tName}'",
                        $stream->sourceFile(),
                        $tok->line,
                        'duplicate_template_parameter',
                        $tok->pos,
                        $tok->pos + \strlen($tName),
                    ));
                }
            } else {
                $seenInList[$tName] = true;
            }
            $templates[$tName] = true;
            $stream->advance();
            $stream->skipTrivia();

            $boundOpTok = $stream->current();
            if ($boundOpTok !== null && $boundOpTok->text === ':') {
                throw new TranspileError(
                    "Use `{$tName} of Bound` instead of `{$tName}: Bound` for template upper bounds",
                    $stream->sourceFile(),
                    $boundOpTok->line,
                    'invalid_template_bound',
                    $boundOpTok->pos,
                    $boundOpTok->pos + \strlen($boundOpTok->text),
                );
            }

            if ($boundOpTok !== null && $boundOpTok->id === \T_EXTENDS) {
                throw new TranspileError(
                    "Use `{$tName} of Bound` instead of `{$tName} extends Bound` for template upper bounds",
                    $stream->sourceFile(),
                    $boundOpTok->line,
                    'invalid_template_bound',
                    $boundOpTok->pos,
                    $boundOpTok->pos + \strlen($boundOpTok->text),
                );
            }

            if ($boundOpTok !== null && $boundOpTok->id === \T_AS) {
                throw new TranspileError(
                    "Use `{$tName} of Bound` instead of `{$tName} as Bound` for template upper bounds",
                    $stream->sourceFile(),
                    $boundOpTok->line,
                    'invalid_template_bound',
                    $boundOpTok->pos,
                    $boundOpTok->pos + \strlen($boundOpTok->text),
                );
            }

            $item = $tName;
            $currText = $stream->currentText();
            if ($currText !== null && strtolower($currText) === 'of') {
                $stream->advance();
                $stream->skipTrivia();
                $boundExpr = TypeParser::parse($stream, $templates, $this->aliasNativeTypes);
                if ($boundExpr === null) {
                    throw new TranspileError("Expected bound type after `{$tName} of`", $stream->sourceFile(), $stream->currentLine());
                }
                $item .= ' of ' . $boundExpr->phpDocType;
                $stream->skipTrivia();
            }

            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();
                $defaultExpr = TypeParser::parse($stream, $templates, $this->aliasNativeTypes);
                if ($defaultExpr === null) {
                    throw new TranspileError("Expected default type after `{$tName} =`", $stream->sourceFile(), $stream->currentLine());
                }
                $item .= ' = ' . $defaultExpr->phpDocType;
                $stream->skipTrivia();
            }

            if (! $isDuplicate) {
                $items[] = $item;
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

            throw new TranspileError('Expected `,` or `>` in generic `type` alias', $stream->sourceFile(), $openLine);
        }

        if ($stream->consumeClosingAngle() === null) {
            throw new TranspileError('Unclosed `<...>` in generic `type` alias', $stream->sourceFile(), $openLine);
        }

        return $items;
    }

    /**
     * Looks ahead from a function/method/closure parameter list to its `{ ... }` body and
     * pre-scans any direct `type` / `import type` aliases so the callable's own signature can lower them.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $baseAliases
     * @param array<string, true> $declaredNames
     *
     * @return array<string, string>
     */
    private function prescanCallableBodyAliases(array $templates, array $baseAliases, array &$declaredNames = []): array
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
                    TypeParser::parse($stream, $templates, $baseAliases, isProperty: false, isReturn: true);
                } catch (TranspileError) {
                    return $baseAliases;
                }
            }

            $stream->skipTrivia();
            $mutatesTok = $stream->current();
            if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
                $stream->advance();
                $stream->skipTrivia();

                try {
                    if (TphpSyntax::isGenericOpenToken($stream->current())) {
                        TypeParser::parseGenericArgumentList($stream, $templates, $baseAliases, allowVariance: false);
                    } else {
                        TypeParser::parse($stream, $templates, $baseAliases, isProperty: false, isReturn: true);
                    }
                } catch (TranspileError) {
                    return $baseAliases;
                }
            }

            $stream->skipTrivia();
            $openBrace = $stream->current();
            if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                return $this->prescanScopeAliasNatives($templates, $baseAliases, $declaredNames);
            }

            return $baseAliases;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Quick pre-scan of direct `type` / `import type` statements at brace depth 1 of a class or callable
     * body with fixed-point resolution for forward-chained aliases.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $baseAliases
     * @param array<string, true> $declaredNames
     *
     * @return array<string, string>
     */
    private function prescanScopeAliasNatives(array $templates, array $baseAliases, array &$declaredNames = []): array
    {
        $stream = $this->stream;
        $aliases = $baseAliases;
        /** @var list<array{name: string, rhsCheckpoint: array{0: int, 1: int}}> $deferredAliases */
        $deferredAliases = [];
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
                    if ($nameTok !== null && $nameTok->id === \T_STRING && ! isset(self::RESERVED_TYPE_NAMES[strtolower($nameTok->text)])) {
                        $aliasName = $nameTok->text;
                        $stream->advance();
                        $stream->skipTrivia();

                        $isGeneric = false;
                        if (TphpSyntax::isGenericOpenToken($stream->current())) {
                            $isGeneric = true;
                            if ($stream->current()?->id === \T_IS_NOT_EQUAL) {
                                $stream->advance();
                            } else {
                                $stream->advance();
                                $angleDepth = 1;
                                while (! $stream->eof() && $angleDepth > 0) {
                                    $t = $stream->current();
                                    if ($t === null || $t->text === ';') {
                                        break;
                                    }
                                    if ($t->text === '<') {
                                        $angleDepth++;
                                        $stream->advance();

                                        continue;
                                    }
                                    if ($stream->isClosingAngle()) {
                                        $stream->consumeClosingAngle();
                                        $angleDepth--;

                                        continue;
                                    }
                                    $stream->advance();
                                }
                            }
                            $stream->skipTrivia();
                        }

                        if ($stream->currentText() === '=') {
                            $stream->advance();
                            $stream->skipTrivia();
                            $aliases[$aliasName] = 'mixed';
                            $declaredNames[$aliasName] = true;
                            if (! $isGeneric) {
                                $deferredAliases[] = [
                                    'name' => $aliasName,
                                    'rhsCheckpoint' => $stream->checkpoint(),
                                ];
                            }
                        }
                    }

                    $this->skipPrescanStatementRest();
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
                                $effectiveTok = $t;
                                $stream->advance();
                                $stream->skipTrivia();
                                if ($stream->currentId() === \T_AS) {
                                    $stream->advance();
                                    $stream->skipTrivia();
                                    $as = $stream->current();
                                    if ($as !== null && TokenStream::isIdentifierLike($as)) {
                                        $name = $as->text;
                                        $effectiveTok = $as;
                                        $stream->advance();
                                    }
                                }
                                if ($effectiveTok->id === \T_STRING && ! isset(self::RESERVED_TYPE_NAMES[strtolower($name)])) {
                                    $aliases[$name] = 'mixed';
                                    $declaredNames[$name] = true;
                                }

                                continue;
                            }
                            $stream->advance();
                        }
                    } else {
                        $t = $stream->current();
                        if ($t !== null && TokenStream::isIdentifierLike($t)) {
                            $name = $t->text;
                            $effectiveTok = $t;
                            $stream->advance();
                            $stream->skipTrivia();
                            if ($stream->currentId() === \T_AS) {
                                $stream->advance();
                                $stream->skipTrivia();
                                $as = $stream->current();
                                if ($as !== null && TokenStream::isIdentifierLike($as)) {
                                    $name = $as->text;
                                    $effectiveTok = $as;
                                    $stream->advance();
                                }
                            }
                            if ($effectiveTok->id === \T_STRING && ! isset(self::RESERVED_TYPE_NAMES[strtolower($name)])) {
                                $aliases[$name] = 'mixed';
                                $declaredNames[$name] = true;
                            }
                        }
                    }

                    $this->skipPrescanStatementRest();
                    $atStmtStart = false;

                    continue;
                }
            }

            $stream->advance();
            $atStmtStart = false;
        }

        $maxPasses = \count($deferredAliases);
        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $changed = false;
            foreach ($deferredAliases as $entry) {
                $stream->rollback($entry['rhsCheckpoint']);

                try {
                    $rhs = TypeParser::parse($stream, $templates, $aliases);
                    $resolved = $rhs !== null ? $rhs->nativePhpType : 'mixed';
                } catch (TranspileError) {
                    $resolved = 'mixed';
                }

                if ($aliases[$entry['name']] !== $resolved) {
                    $aliases[$entry['name']] = $resolved;
                    $changed = true;
                }
            }

            if (! $changed) {
                break;
            }
        }

        return $aliases;
    }

    private function skipPrescanStatementRest(): void
    {
        $stream = $this->stream;
        $braceDepth = 0;
        $parenDepth = 0;
        $bracketDepth = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }

            if (TokenStream::isOpenBrace($t)) {
                $braceDepth++;
                $stream->advance();

                continue;
            }

            if (TokenStream::isCloseBrace($t)) {
                if ($braceDepth === 0) {
                    return;
                }
                $braceDepth--;
                $stream->advance();

                continue;
            }

            if ($t->text === '(') {
                $parenDepth++;
                $stream->advance();

                continue;
            }

            if ($t->text === ')') {
                if ($parenDepth > 0) {
                    $parenDepth--;
                }
                $stream->advance();

                continue;
            }

            if ($t->text === '[') {
                $bracketDepth++;
                $stream->advance();

                continue;
            }

            if ($t->text === ']') {
                if ($bracketDepth > 0) {
                    $bracketDepth--;
                }
                $stream->advance();

                continue;
            }

            if ($t->text === ';' && $braceDepth === 0 && $parenDepth === 0 && $bracketDepth === 0) {
                return;
            }

            $stream->advance();
        }
    }

    private function replacePreservingLines(int $startOffset, int $endOffset, string $replacement): void
    {
        $lineCount = substr_count($this->stream->slice($startOffset, $endOffset), "\n");
        if ($replacement === '' && $lineCount === 0 && $this->needsBoundarySpace($startOffset, $endOffset)) {
            $replacement = ' ';
        }
        $this->patches->add(
            $startOffset,
            $endOffset,
            $replacement . ($lineCount > 0 ? str_repeat($this->nl, $lineCount) : ''),
        );
    }

    private function needsBoundarySpace(int $startOffset, int $endOffset): bool
    {
        if ($startOffset <= 0 || $endOffset >= \strlen($this->source)) {
            return false;
        }

        return self::isIdentByte($this->source[$startOffset - 1])
            && self::isIdentByte($this->source[$endOffset]);
    }

    private static function isIdentByte(string $ch): bool
    {
        $b = \ord($ch);

        return ($b >= 65 && $b <= 90)
            || ($b >= 97 && $b <= 122)
            || ($b >= 48 && $b <= 57)
            || $b === 95
            || $b >= 128;
    }

    /**
     * Measures a `<...>` or `<>` angle list starting at the current stream position
     * without moving the caller's stream cursor.
     *
     * @return array{start: int, end: int, line: int, afterCheckpoint: array{0: int, 1: int}}|null
     */
    private function measureGenericAngleSpan(TokenStream $stream): ?array
    {
        $openTok = $stream->current();
        if (! TphpSyntax::isGenericOpenToken($openTok)) {
            return null;
        }
        /** @var PhpToken $openTok */
        $cp = $stream->checkpoint();

        try {
            $start = $openTok->pos;
            $line = $openTok->line;

            if ($openTok->id === \T_IS_NOT_EQUAL && $openTok->text === '<>') {
                $stream->advance();

                return [
                    'start' => $start,
                    'end' => $start + 2,
                    'line' => $line,
                    'afterCheckpoint' => $stream->checkpoint(),
                ];
            }

            $stream->advance();
            $depth = 1;

            while (! $stream->eof() && $depth > 0) {
                $tok = $stream->current();
                if ($tok === null || $tok->text === ';' || TokenStream::isOpenBrace($tok) || TokenStream::isCloseBrace($tok)) {
                    return null;
                }
                if ($tok->text === '<') {
                    $depth++;
                    $stream->advance();
                } elseif ($stream->isClosingAngle()) {
                    $close = $stream->consumeClosingAngle();
                    $depth--;
                    if ($depth === 0 && $close !== null) {
                        return [
                            'start' => $start,
                            'end' => $close->pos + 1,
                            'line' => $line,
                            'afterCheckpoint' => $stream->checkpoint(),
                        ];
                    }
                } else {
                    $stream->advance();
                }
            }

            return null;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * @throws TranspileError
     */
    private function assertNotReturnOnlyType(TypeExpression $type, string $slotLabel): void
    {
        if (! TypeParser::isReturnOnlyType($type->phpDocType, $this->templates, $this->aliasNativeTypes)) {
            return;
        }

        $name = TphpSyntax::unwrapOuterParens(trim($type->phpDocType));

        throw new TranspileError(
            "Type '{$name}' can only be used as a return type and cannot be used as {$slotLabel}",
            $this->stream->sourceFile(),
            $type->startLine,
            'invalid_return_only_type',
            $type->startOffset,
            $type->endOffset,
        );
    }

    /**
     * Throws a `TranspileError` for a forbidden `<...>` / `<>` generic template declaration
     * positioned at the current stream cursor.
     *
     * @throws TranspileError
     */
    private function throwForbiddenGenericSpan(string $errorCode, string $message): never
    {
        $stream = $this->stream;
        $tok = $stream->current();
        $span = $this->measureGenericAngleSpan($stream);
        $start = $span !== null ? $span['start'] : ($tok !== null ? $tok->pos : $stream->currentOffset());
        $end = $span !== null ? $span['end'] : ($tok !== null ? $tok->pos + \strlen($tok->text) : $start);
        $line = $span !== null ? $span['line'] : ($tok !== null ? $tok->line : $stream->currentLine());

        throw new TranspileError($message, $stream->sourceFile(), $line, $errorCode, $start, $end);
    }

    private static function mayContainClassLike(string $source): bool
    {
        return stripos($source, 'class') !== false
            || stripos($source, 'interface') !== false
            || stripos($source, 'trait') !== false
            || stripos($source, 'enum') !== false;
    }

    private function canStartShorthandGenericArrow(int $beforeIndex): bool
    {
        $prev = TphpSyntax::previousSignificantToken($this->stream, $beforeIndex);
        if ($prev === null) {
            return true;
        }

        if (
            $prev->id === \T_VARIABLE
            || $prev->id === \T_LNUMBER
            || $prev->id === \T_DNUMBER
            || $prev->id === \T_CONSTANT_ENCAPSED_STRING
            || $prev->id === \T_STRING
            || $prev->text === ')'
            || $prev->text === ']'
            || $prev->text === '}'
        ) {
            return false;
        }

        return true;
    }

    private function skipToParamEnd(
        bool $isPromoted = false,
        ?string $promotedRichDocType = null,
        bool $forceEraseSetToMixed = false,
        bool &$hasPromotedHooks = false,
        bool &$hasPromotedSetHook = false,
    ): void {
        $stream = $this->stream;
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $prevHasThis = $this->hasThisScope;
        $this->hasThisScope = false;

        try {
            while (! $stream->eof()) {
                $t = $stream->current();
                if ($t === null) {
                    return;
                }

                if ($t->id === \T_NEW && TphpSyntax::isAnonymousClassAfterNew($stream)) {
                    $this->processAnonymousClass();

                    continue;
                }

                if (
                    $t->id === \T_FUNCTION
                    || $t->id === \T_FN
                    || ($t->id === \T_STATIC && ! TphpSyntax::startsHyphenatedType($stream))
                ) {
                    $prevScope = $this->scopeKind;
                    $prevTags = $this->headerTags;
                    $this->scopeKind = 'callable';
                    $this->headerTags = [];

                    try {
                        if ($this->tryProcessDeclaration()) {
                            continue;
                        }
                    } finally {
                        $this->scopeKind = $prevScope;
                        $this->headerTags = $prevTags;
                    }
                }

                if (
                    $isPromoted
                    && $paren === 0
                    && $bracket === 0
                    && $brace === 0
                    && $t->id === \ord('{')
                ) {
                    $hasPromotedHooks = true;
                    $this->processPropertyHooks($forceEraseSetToMixed, $hasPromotedSetHook, $promotedRichDocType);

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
        } finally {
            $this->hasThisScope = $prevHasThis;
        }
    }

    private function isPipeAhead(): bool
    {
        $text = $this->stream->currentText();
        if ($text === '|>') {
            return true;
        }

        return $text === '|' && $this->stream->rawPeek(1)?->text === '>';
    }

    private function isFirstClassCallableParens(): bool
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '(') {
            return false;
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $stream->skipTrivia();
            if ($stream->currentId() !== \T_ELLIPSIS) {
                return false;
            }
            $stream->advance();
            $stream->skipTrivia();

            return $stream->currentText() === ')';
        } finally {
            $stream->rollback($cp);
        }
    }

    private function findSimpleFccReceiverPos(int $opIdx): ?int
    {
        $stream = $this->stream;
        $prevIdx = TphpSyntax::previousSignificantIndex($stream, $opIdx);
        if ($prevIdx === null) {
            return null;
        }

        $prevTok = $stream->tokenAt($prevIdx);
        if (
            $prevTok === null
            || (
                $prevTok->id !== \T_VARIABLE
                && ! TokenStream::isNameToken($prevTok)
                && $prevTok->id !== \T_STATIC
            )
        ) {
            return null;
        }

        $beforeIdx = TphpSyntax::previousSignificantIndex($stream, $prevIdx);
        $beforeTok = $beforeIdx !== null ? $stream->tokenAt($beforeIdx) : null;
        if (
            $beforeTok !== null
            && (
                $beforeTok->id === \T_OBJECT_OPERATOR
                || $beforeTok->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $beforeTok->id === \T_DOUBLE_COLON
                || $beforeTok->id === \T_NEW
                || $beforeTok->text === ')'
                || $beforeTok->text === ']'
                || $beforeTok->text === '$'
            )
        ) {
            return null;
        }

        return $prevTok->pos;
    }

    private function findReceiverStartOffset(int $opIdx): int
    {
        $stream = $this->stream;
        $i = $opIdx - 1;
        $opTokAt = $stream->tokenAt($opIdx);
        $startPos = $opTokAt !== null ? $opTokAt->pos : 0;

        while ($i >= 0) {
            $tok = $stream->tokenAt($i);
            if ($tok === null) {
                break;
            }
            if (TokenStream::isTrivia($tok)) {
                $i--;

                continue;
            }

            if ($tok->text === ')' || $tok->text === ']') {
                $openChar = $tok->text === ')' ? '(' : '[';
                $closeChar = $tok->text;
                $depth = 1;
                $j = $i - 1;
                while ($j >= 0 && $depth > 0) {
                    $inner = $stream->tokenAt($j);
                    if ($inner !== null) {
                        if ($inner->text === $closeChar) {
                            $depth++;
                        } elseif ($inner->text === $openChar) {
                            $depth--;
                        }
                    }
                    $j--;
                }

                $openIdx = $j + 1;
                $openTok = $stream->tokenAt($openIdx);
                if ($openTok !== null) {
                    $startPos = $openTok->pos;
                }

                $prevIdx = TphpSyntax::previousSignificantIndex($stream, $openIdx);
                $prevTok = $prevIdx !== null ? $stream->tokenAt($prevIdx) : null;
                if ($prevIdx !== null && $prevTok !== null) {
                    $prevBeforeIdx = TphpSyntax::previousSignificantIndex($stream, $prevIdx);
                    $prevBeforeTok = $prevBeforeIdx !== null ? $stream->tokenAt($prevBeforeIdx) : null;
                    $isMemberName = $prevBeforeTok !== null && (
                        $prevBeforeTok->id === \T_OBJECT_OPERATOR
                        || $prevBeforeTok->id === \T_NULLSAFE_OBJECT_OPERATOR
                        || $prevBeforeTok->id === \T_DOUBLE_COLON
                    );

                    if (
                        $prevTok->text === ')'
                        || $prevTok->text === ']'
                        || $prevTok->text === '>'
                        || $prevTok->id === \T_SR
                        || $prevTok->id === \T_VARIABLE
                        || TokenStream::isNameToken($prevTok)
                        || $prevTok->id === \T_STATIC
                        || ($isMemberName && TokenStream::isIdentifierLike($prevTok))
                    ) {
                        $i = $prevIdx;

                        continue;
                    }
                }

                break;
            }

            if ($tok->text === '>' || $tok->id === \T_SR) {
                $depth = $tok->id === \T_SR ? 2 : 1;
                $j = $i - 1;
                while ($j >= 0 && $depth > 0) {
                    $inner = $stream->tokenAt($j);
                    if ($inner !== null) {
                        if ($inner->id === \T_SR) {
                            $depth += 2;
                        } elseif ($inner->text === '>') {
                            $depth++;
                        } elseif ($inner->text === '<') {
                            $depth--;
                        }
                    }
                    $j--;
                }
                $openAngleIdx = $j + 1;
                $openAngleTok = $stream->tokenAt($openAngleIdx);
                if ($openAngleTok !== null) {
                    $startPos = $openAngleTok->pos;
                }
                $i = $openAngleIdx - 1;

                continue;
            }

            if ($tok->id === \T_VARIABLE || TokenStream::isNameToken($tok) || TokenStream::isIdentifierLike($tok)) {
                $startPos = $tok->pos;
                $curIdx = $i;
                if ($tok->id === \T_VARIABLE) {
                    while (true) {
                        $dollarIdx = TphpSyntax::previousSignificantIndex($stream, $curIdx);
                        $dollarTok = $dollarIdx !== null ? $stream->tokenAt($dollarIdx) : null;
                        if ($dollarIdx !== null && $dollarTok !== null && $dollarTok->text === '$') {
                            $startPos = $dollarTok->pos;
                            $curIdx = $dollarIdx;

                            continue;
                        }

                        break;
                    }
                }

                $prevIdx = TphpSyntax::previousSignificantIndex($stream, $curIdx);
                $prevTok = $prevIdx !== null ? $stream->tokenAt($prevIdx) : null;
                if ($prevIdx !== null && $prevTok !== null) {
                    if ($prevTok->id === \T_NEW) {
                        $startPos = $prevTok->pos;

                        break;
                    }
                    if (
                        $prevTok->id === \T_OBJECT_OPERATOR
                        || $prevTok->id === \T_NULLSAFE_OBJECT_OPERATOR
                        || $prevTok->id === \T_DOUBLE_COLON
                    ) {
                        $i = $prevIdx - 1;

                        continue;
                    }
                }

                break;
            }

            break;
        }

        return $startPos;
    }

    private function recoverFromError(int $stmtStartIdx): void
    {
        $stream = $this->stream;
        $parenDepth = 0;
        $bracketDepth = 0;
        $braceDepth = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }

            if ($t->text === '(') {
                $parenDepth++;
                $stream->advance();

                continue;
            }

            if ($t->text === ')') {
                if ($parenDepth > 0) {
                    $parenDepth--;
                }
                $stream->advance();

                continue;
            }

            if ($t->text === '[') {
                $bracketDepth++;
                $stream->advance();

                continue;
            }

            if ($t->text === ']') {
                if ($bracketDepth > 0) {
                    $bracketDepth--;
                }
                $stream->advance();

                continue;
            }

            if (TokenStream::isOpenBrace($t)) {
                $braceDepth++;
                $stream->advance();

                continue;
            }

            if (TokenStream::isCloseBrace($t)) {
                if ($braceDepth === 0) {
                    if ($stream->index() <= $stmtStartIdx) {
                        $stream->advance();
                    }

                    return;
                }

                $braceDepth--;
                $stream->advance();
                if ($braceDepth === 0 && $parenDepth === 0 && $bracketDepth === 0) {
                    return;
                }

                continue;
            }

            if ($t->text === ';' && $braceDepth === 0 && $parenDepth === 0 && $bracketDepth === 0) {
                $stream->advance();

                return;
            }

            $stream->advance();
        }
    }

    private function recordByRefAliasIfTyped(PhpToken $varTok): void
    {
        if ($varTok->text === '$this' || $this->typedVars === []) {
            return;
        }

        $stream = $this->stream;
        if ($stream->peekSignificant(1)?->text !== '=' || $stream->peekSignificant(2)?->text !== '&') {
            return;
        }

        $rhsVar = $stream->peekSignificant(3);
        if (
            $rhsVar !== null
            && $rhsVar->id === \T_VARIABLE
            && isset($this->typedVars[$rhsVar->text])
            && $stream->peekSignificant(4)?->text === ';'
        ) {
            $this->typedVars[$varTok->text] = true;
        }
    }

    /**
     * @param array<string, true> $outerTypedVars
     */
    private function consumeClosureUseAndInheritTypedVars(array $outerTypedVars): void
    {
        $stream = $this->stream;
        if ($stream->currentText() !== '(') {
            return;
        }

        if ($outerTypedVars === []) {
            $stream->skipBalanced('(', ')');

            return;
        }

        $stream->advance();
        $depth = 1;
        $sawAmp = false;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }

            if ($t->text === '(') {
                $depth++;
            } elseif ($t->text === ')') {
                $depth--;
                if ($depth === 0) {
                    $stream->advance();

                    break;
                }
            } elseif ($depth === 1 && ! TokenStream::isTrivia($t)) {
                if ($t->text === ',') {
                    $sawAmp = false;
                } elseif ($t->text === '&') {
                    $sawAmp = true;
                } elseif ($t->id === \T_VARIABLE) {
                    if ($sawAmp && isset($outerTypedVars[$t->text])) {
                        $this->typedVars[$t->text] = true;
                    }
                    $sawAmp = false;
                }
            }

            $stream->advance();
        }
    }

    /**
     * Pre-scans `extends`/`implements` parents, `extends Parent(...)` forwarding presence,
     * class-body `type`/`import type` aliases, and duplicate explicit `__construct()` declarations
     * before rolling the stream back to `(` of a primary constructor.
     *
     * @param array<string, string> $baseAliases
     *
     * @return array{
     *     hasExtendsOrImplements: bool,
     *     hasParentCtorArgs: bool,
     *     parents: list<string>,
     *     aliases: array<string, string>,
     *     declaredAliases: array<string, true>,
     *     duplicateCtorTok: ?PhpToken,
     *     initBlocks: list<array{initTok: PhpToken, braceCheckpoint: array{0: int, 1: int}}>
     * }
     *
     * @throws TranspileError
     */
    private function prescanPrimaryConstructorContext(
        string $className,
        PhpToken $openParenTok,
        array $baseAliases,
    ): array {
        $stream = $this->stream;
        $cp = $stream->checkpoint();

        try {
            if (! $stream->skipBalanced('(', ')')) {
                throw new TranspileError(
                    'Unclosed `(` in primary constructor',
                    $stream->sourceFile(),
                    $openParenTok->line,
                    'unclosed_primary_constructor',
                    $openParenTok->pos,
                    $openParenTok->pos + 1,
                );
            }

            $stream->skipTrivia();
            $afterParen = $stream->current();
            if ($afterParen !== null && TphpSyntax::isGenericOpenToken($afterParen)) {
                throw new TranspileError(
                    "Generic type parameters `<...>` must be declared before primary constructor `(...)` (use `class {$className}<...>(...)`)",
                    $stream->sourceFile(),
                    $afterParen->line,
                    'invalid_primary_constructor_order',
                    $afterParen->pos,
                    $afterParen->pos + \strlen($afterParen->text),
                );
            }

            $hasExtendsOrImplements = false;
            $hasParentCtorArgs = false;
            /** @var list<string> $parents */
            $parents = [];

            while (! $stream->eof()) {
                $stream->skipTrivia();
                $curr = $stream->current();
                if ($curr === null || TokenStream::isOpenBrace($curr) || $curr->text === ';') {
                    break;
                }

                if ($curr->id === \T_EXTENDS || $curr->id === \T_IMPLEMENTS) {
                    $isExtends = $curr->id === \T_EXTENDS;
                    $hasExtendsOrImplements = true;
                    $stream->advance();

                    while (! $stream->eof()) {
                        $stream->skipTrivia();
                        $pTok = $stream->current();
                        if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                            break;
                        }
                        $parentName = $pTok->text;
                        $parents[] = HierarchySymbolScanner::resolveName($parentName, $this->namespace, $this->useImports);
                        $stream->advance();

                        if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                            TphpSyntax::skipAngles($stream);
                        }

                        $stream->skipTrivia();
                        if ($stream->currentText() === '(') {
                            /** @var PhpToken $argOpen */
                            $argOpen = $stream->current();
                            if (! $isExtends) {
                                throw new TranspileError(
                                    "Interface '{$parentName}' cannot receive constructor arguments in `implements`",
                                    $stream->sourceFile(),
                                    $argOpen->line,
                                    'invalid_implements_constructor_args',
                                    $argOpen->pos,
                                    $argOpen->pos + 1,
                                );
                            }
                            $hasParentCtorArgs = true;
                            if (! $stream->skipBalanced('(', ')')) {
                                throw new TranspileError(
                                    "Unclosed `(` in parent constructor arguments for `extends {$parentName}(...)`",
                                    $stream->sourceFile(),
                                    $argOpen->line,
                                    'unclosed_parent_constructor_args',
                                    $argOpen->pos,
                                    $argOpen->pos + 1,
                                );
                            }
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

                break;
            }

            $stream->skipTrivia();
            $bodyTok = $stream->current();
            if ($bodyTok !== null && $bodyTok->text === ';') {
                throw new TranspileError(
                    'Primary constructor class declarations require a `{}` body (use `{}`, not `;`)',
                    $stream->sourceFile(),
                    $bodyTok->line,
                    'missing_class_body',
                    $bodyTok->pos,
                    $bodyTok->pos + 1,
                );
            }
            if ($bodyTok === null || ! TokenStream::isOpenBrace($bodyTok)) {
                $errTok = $bodyTok ?? $openParenTok;

                throw new TranspileError(
                    "Expected `{` to open body of class '{$className}'",
                    $stream->sourceFile(),
                    $errTok->line,
                    'missing_class_body',
                    $errTok->pos,
                    $errTok->pos + \strlen($errTok->text),
                );
            }

            $bodyCp = $stream->checkpoint();
            /** @var array<string, true> $declaredAliases */
            $declaredAliases = [];
            $aliases = $this->prescanScopeAliasNatives($this->templates, $baseAliases, $declaredAliases);
            $stream->rollback($bodyCp);
            $duplicateCtorTok = self::findDirectConstructorToken($stream);
            $stream->rollback($bodyCp);
            $initBlocks = self::findDirectInitBlocks($stream);

            return [
                'hasExtendsOrImplements' => $hasExtendsOrImplements,
                'hasParentCtorArgs' => $hasParentCtorArgs,
                'parents' => $parents,
                'aliases' => $aliases,
                'declaredAliases' => $declaredAliases,
                'duplicateCtorTok' => $duplicateCtorTok,
                'initBlocks' => $initBlocks,
            ];
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Scans depth-1 declarations of a class body starting at `{` for an explicit `function __construct`.
     */
    private static function findDirectConstructorToken(TokenStream $stream): ?PhpToken
    {
        if ($stream->current() === null || ! TokenStream::isOpenBrace($stream->current())) {
            return null;
        }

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

            if ($depth === 1 && $tok->id === \T_FUNCTION) {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                $nameTok = $stream->current();
                if ($nameTok !== null && TokenStream::isIdentifierLike($nameTok) && strtolower($nameTok->text) === '__construct') {
                    return $nameTok;
                }

                continue;
            }

            $stream->advance();
        }

        return null;
    }

    /**
     * Emits primary constructor patches either in-place (Case A: exact 1:1 line numbers)
     * or relocated immediately after `{` (Case B: with `extends`/`implements` & optional `parent::__construct(...)`).
     *
     * @param list<DocblockTag> $ctorTags
     * @param array{code: string, relocations: list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}>}|null $relocatedParams
     * @param array{code: string, relocations: list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}>}|null $relocatedParentArgs
     */
    private function emitPrimaryConstructorPatches(
        int $declStartOffset,
        bool $relocated,
        int $ctorOpenPos,
        int $ctorClosePos,
        int $ctorEnd,
        bool $hasSpaceBeforeParen,
        int $bodyOpenPos,
        array $ctorTags,
        ?array $relocatedParams,
        ?array $relocatedParentArgs,
        ?int $parentArgsStart,
        ?int $parentArgsEnd,
    ): void {
        $classIndent = $this->lspMode ? TphpSyntax::extractLineIndent($this->source, $declStartOffset) : '';
        $memberIndent = $this->lspMode ? ($classIndent . '    ') : '';
        $doc = $this->buildSynthesizedDocblock($ctorTags, $memberIndent);

        if (! $relocated) {
            if ($this->lspMode) {
                $prefix = $this->nl . $classIndent . '{' . $this->nl . $memberIndent;
                $docOffset = \strlen($prefix);
                $replacement = $prefix . $doc['text'] . 'public function __construct(';
            } else {
                $prefix = ($hasSpaceBeforeParen ? '{ ' : ' { ');
                $docOffset = \strlen($prefix);
                $replacement = $prefix . $doc['text'] . 'public function __construct(';
            }

            /** @var list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}> $openRels */
            $openRels = [];
            foreach ($doc['relocations'] as $rel) {
                $openRels[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $docOffset + $rel['relGenStart'],
                    'relGenEnd' => $docOffset + $rel['relGenEnd'],
                ];
            }

            $this->patches->add($ctorOpenPos, $ctorOpenPos + 1, $replacement, $openRels);
            $this->patches->add($ctorClosePos, $ctorClosePos + 1, ') {}');
            $nextAfterBrace = $this->source[$bodyOpenPos + 1] ?? '';
            $braceReplacement = ($ctorClosePos + 1 === $bodyOpenPos && $nextAfterBrace === '}') ? ' ' : '';
            $this->patches->add($bodyOpenPos, $bodyOpenPos + 1, $braceReplacement);

            return;
        }

        $paramsCode = $relocatedParams !== null ? $relocatedParams['code'] : '()';
        $parentArgsCode = $relocatedParentArgs !== null ? $relocatedParentArgs['code'] : null;

        if (! $this->lspMode) {
            $squishedParams = self::collapsePhpSliceToSingleLine($paramsCode);
            $squishedParentArgs = $parentArgsCode !== null
                ? self::collapsePhpSliceToSingleLine($parentArgsCode)
                : null;

            $ctorBody = $squishedParentArgs !== null
                ? (' { parent::__construct' . $squishedParentArgs . '; }')
                : ' {}';
            $nextAfterBrace = $this->source[$bodyOpenPos + 1] ?? '';
            $trailingSpace = ($nextAfterBrace !== '' && $nextAfterBrace !== ' ' && $nextAfterBrace !== "\t" && $nextAfterBrace !== "\n" && $nextAfterBrace !== "\r")
                ? ' '
                : '';
            $insertion = ' ' . $doc['text'] . 'public function __construct' . $squishedParams . $ctorBody . $trailingSpace;

            $ctorOrigNewlines = substr_count($this->stream->slice($ctorOpenPos, $ctorEnd), "\n");
            $parentOrigNewlines = ($parentArgsStart !== null && $parentArgsEnd !== null)
                ? substr_count($this->stream->slice($parentArgsStart, $parentArgsEnd), "\n")
                : 0;
            $remainingBudget = substr_count($insertion, "\n");

            $ctorKeepNewlines = max(0, $ctorOrigNewlines - $remainingBudget);
            $remainingBudget = max(0, $remainingBudget - ($ctorOrigNewlines - $ctorKeepNewlines));
            $parentKeepNewlines = max(0, $parentOrigNewlines - $remainingBudget);

            $this->patches->add(
                $ctorOpenPos,
                $ctorEnd,
                $ctorKeepNewlines > 0
                    ? str_repeat($this->nl, $ctorKeepNewlines)
                    : ($this->needsBoundarySpace($ctorOpenPos, $ctorEnd) ? ' ' : ''),
            );

            if ($parentArgsStart !== null && $parentArgsEnd !== null) {
                $this->patches->add(
                    $parentArgsStart,
                    $parentArgsEnd,
                    $parentKeepNewlines > 0
                        ? str_repeat($this->nl, $parentKeepNewlines)
                        : ($this->needsBoundarySpace($parentArgsStart, $parentArgsEnd) ? ' ' : ''),
                );
            }

            $this->patches->add($bodyOpenPos + 1, $bodyOpenPos + 1, $insertion);

            return;
        }

        $this->replacePreservingLines($ctorOpenPos, $ctorEnd, '');
        if ($parentArgsStart !== null && $parentArgsEnd !== null) {
            $this->replacePreservingLines($parentArgsStart, $parentArgsEnd, '');
        }

        /** @var list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}> $relocations */
        $relocations = [];
        $buf = $this->nl . $memberIndent;

        $docOffset = \strlen($buf);
        $buf .= $doc['text'];
        foreach ($doc['relocations'] as $rel) {
            $relocations[] = [
                'srcStart' => $rel['srcStart'],
                'srcEnd' => $rel['srcEnd'],
                'relGenStart' => $docOffset + $rel['relGenStart'],
                'relGenEnd' => $docOffset + $rel['relGenEnd'],
            ];
        }

        $buf .= 'public function __construct';
        $paramsOffset = \strlen($buf);
        $buf .= $paramsCode;
        if ($relocatedParams !== null) {
            foreach ($relocatedParams['relocations'] as $rel) {
                $relocations[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $paramsOffset + $rel['relGenStart'],
                    'relGenEnd' => $paramsOffset + $rel['relGenEnd'],
                ];
            }
        }

        if ($relocatedParentArgs !== null) {
            $buf .= ' { parent::__construct';
            $argsOffset = \strlen($buf);
            $buf .= $relocatedParentArgs['code'];
            foreach ($relocatedParentArgs['relocations'] as $rel) {
                $relocations[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $argsOffset + $rel['relGenStart'],
                    'relGenEnd' => $argsOffset + $rel['relGenEnd'],
                ];
            }
            $buf .= '; }';
        } else {
            $buf .= ' {}';
        }

        $this->patches->add($bodyOpenPos + 1, $bodyOpenPos + 1, $buf, $relocations);
    }

    /**
     * @param list<DocblockTag> $tags
     *
     * @return array{
     *     text: string,
     *     relocations: list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}>
     * }
     */
    private function buildSynthesizedDocblock(array $tags, string $memberIndent): array
    {
        if ($tags === []) {
            return ['text' => '', 'relocations' => []];
        }

        $tmpPatches = new PatchSet();
        DocblockMerger::addDocblockPatch(
            $tmpPatches,
            0,
            null,
            $tags,
            expandMultiline: $this->lspMode,
            lineIndent: $memberIndent,
            nl: $this->nl,
        );

        $applied = $tmpPatches->applyWithSegments('');
        $text = $applied['code'];

        /** @var list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}> $relocations */
        $relocations = [];
        foreach ($applied['relocations'] as $rel) {
            $relocations[] = [
                'srcStart' => $rel['srcStart'],
                'srcEnd' => $rel['srcEnd'],
                'relGenStart' => $rel['genStart'],
                'relGenEnd' => $rel['genEnd'],
            ];
        }

        if ($this->lspMode && \count($tags) === 1 && str_ends_with($text, ' */ ')) {
            $text = substr($text, 0, -1) . $this->nl . $memberIndent;
        }

        return ['text' => $text, 'relocations' => $relocations];
    }

    /**
     * Applies a local PatchSet (with absolute offsets inside [$sliceStart, $sliceEnd))
     * to the slice and returns the transformed string plus exact relocation spans.
     *
     * @return array{
     *     code: string,
     *     relocations: list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}>
     * }
     */
    private function applySubPatchesToSlice(PatchSet $subPatches, int $sliceStart, int $sliceEnd): array
    {
        $slice = $this->stream->slice($sliceStart, $sliceEnd);
        $shifted = new PatchSet();

        foreach ($subPatches->all() as $patch) {
            $relStart = $patch->startOffset - $sliceStart;
            $relEnd = $patch->endOffset - $sliceStart;
            if ($relStart < 0 || $relEnd > \strlen($slice)) {
                continue;
            }
            if ($patch->priority < 0) {
                $shifted->prepend($relStart, $relEnd, $patch->replacement, $patch->relocations);
            } else {
                $shifted->add($relStart, $relEnd, $patch->replacement, $patch->relocations);
            }
        }

        $applied = $shifted->applyWithSegments($slice);
        /** @var list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}> $relocations */
        $relocations = [];

        $srcCursor = 0;
        $genCursor = 0;
        foreach ($applied['segments'] as $seg) {
            if ($seg['srcStart'] > $srcCursor) {
                $unchangedLen = $seg['srcStart'] - $srcCursor;
                $relocations[] = [
                    'srcStart' => $sliceStart + $srcCursor,
                    'srcEnd' => $sliceStart + $seg['srcStart'],
                    'relGenStart' => $genCursor,
                    'relGenEnd' => $genCursor + $unchangedLen,
                ];
            }
            $srcCursor = $seg['srcEnd'];
            $genCursor = $seg['genEnd'];
        }

        $sliceLen = \strlen($slice);
        if ($srcCursor < $sliceLen) {
            $tailLen = $sliceLen - $srcCursor;
            $relocations[] = [
                'srcStart' => $sliceStart + $srcCursor,
                'srcEnd' => $sliceStart + $sliceLen,
                'relGenStart' => $genCursor,
                'relGenEnd' => $genCursor + $tailLen,
            ];
        }

        foreach ($applied['relocations'] as $subRel) {
            $relocations[] = [
                'srcStart' => $subRel['srcStart'],
                'srcEnd' => $subRel['srcEnd'],
                'relGenStart' => $subRel['genStart'],
                'relGenEnd' => $subRel['genEnd'],
            ];
        }

        return [
            'code' => $applied['code'],
            'relocations' => $relocations,
        ];
    }

    /**
     * Collapses newlines in a transpiled PHP slice safely using Zend tokens (100% regex-free),
     * converting `//` and `#` comments to `/* ... * /` and preserving string literals and heredocs verbatim.
     */
    private static function collapsePhpSliceToSingleLine(string $phpSlice): string
    {
        if (! str_contains($phpSlice, "\n") && ! str_contains($phpSlice, "\r")) {
            return $phpSlice;
        }

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize('<?php ' . $phpSlice);
        $count = \count($tokens);
        $out = '';
        $inHeredoc = false;
        $afterLineComment = false;

        for ($i = 1; $i < $count; $i++) {
            $tok = $tokens[$i];

            if ($tok->id === \T_START_HEREDOC) {
                $inHeredoc = true;
                $afterLineComment = false;
                $out .= $tok->text;

                continue;
            }

            if ($tok->id === \T_END_HEREDOC) {
                $inHeredoc = false;
                $out .= $tok->text;

                continue;
            }

            if ($inHeredoc) {
                $out .= $tok->text;

                continue;
            }

            if ($tok->id === \T_WHITESPACE) {
                if ($afterLineComment || str_contains($tok->text, "\n") || str_contains($tok->text, "\r")) {
                    $out .= ' ';
                    $afterLineComment = false;
                } else {
                    $out .= $tok->text;
                }

                continue;
            }

            if ($afterLineComment) {
                $out .= ' ';
                $afterLineComment = false;
            }

            if ($tok->id === \T_COMMENT) {
                if (str_starts_with($tok->text, '//')) {
                    $body = trim(str_replace('*/', '* /', substr($tok->text, 2)));
                    if ($body !== '') {
                        $out .= '/* ' . $body . ' */';
                    }
                    $afterLineComment = true;
                } elseif (str_starts_with($tok->text, '#') && ! str_starts_with($tok->text, '#[')) {
                    $body = trim(str_replace('*/', '* /', substr($tok->text, 1)));
                    if ($body !== '') {
                        $out .= '/* ' . $body . ' */';
                    }
                    $afterLineComment = true;
                } else {
                    $out .= str_replace(["\r\n", "\r", "\n"], ' ', $tok->text);
                }

                continue;
            }

            if ($tok->id === \T_DOC_COMMENT) {
                $out .= str_replace(["\r\n", "\r", "\n"], ' ', $tok->text);

                continue;
            }

            $out .= $tok->text;
        }

        return $out;
    }

    /**
     * Scans depth-1 declarations of a class body starting at `{` for `init { ... }` blocks.
     *
     * @return list<array{initTok: PhpToken, braceCheckpoint: array{0: int, 1: int}}>
     */
    private static function findDirectInitBlocks(TokenStream $stream): array
    {
        if ($stream->current() === null || ! TokenStream::isOpenBrace($stream->current())) {
            return [];
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $depth = 1;
            $atStmtStart = true;
            /** @var list<array{initTok: PhpToken, braceCheckpoint: array{0: int, 1: int}}> $found */
            $found = [];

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

                if ($depth === 1 && $atStmtStart && $tok->id === \T_STRING && strtolower($tok->text) === 'init') {
                    $afterInitCp = $stream->checkpoint();
                    $stream->advance();
                    $stream->skipTrivia();
                    $braceTok = $stream->current();
                    if ($braceTok !== null && $braceTok->id === \ord('{')) {
                        $found[] = [
                            'initTok' => $tok,
                            'braceCheckpoint' => $stream->checkpoint(),
                        ];
                        $stream->skipBalanced('{', '}');
                        $atStmtStart = true;

                        continue;
                    }
                    $stream->rollback($afterInitCp);
                }

                $stream->advance();
                $atStmtStart = false;
            }

            return $found;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Strips primary constructor `(...)` and optional `extends Parent(...)` from the class header
     * while preserving exact line counts when lowering into an `init { ... }` block.
     */
    private function stripPrimaryHeaderForInit(
        int $ctorOpenPos,
        int $ctorEnd,
        string $paramsCode,
        ?string $parentArgsCode,
        ?int $parentArgsStart,
        ?int $parentArgsEnd,
    ): void {
        if ($this->lspMode) {
            $this->replacePreservingLines($ctorOpenPos, $ctorEnd, '');
            if ($parentArgsStart !== null && $parentArgsEnd !== null) {
                $this->replacePreservingLines($parentArgsStart, $parentArgsEnd, '');
            }

            return;
        }

        $squishedParams = self::collapsePhpSliceToSingleLine($paramsCode);
        $squishedParentArgs = $parentArgsCode !== null
            ? self::collapsePhpSliceToSingleLine($parentArgsCode)
            : null;

        $ctorOrigNewlines = substr_count($this->stream->slice($ctorOpenPos, $ctorEnd), "\n");
        $parentOrigNewlines = ($parentArgsStart !== null && $parentArgsEnd !== null)
            ? substr_count($this->stream->slice($parentArgsStart, $parentArgsEnd), "\n")
            : 0;
        $remainingBudget = substr_count($squishedParams, "\n")
            + ($squishedParentArgs !== null ? substr_count($squishedParentArgs, "\n") : 0);

        $ctorKeepNewlines = max(0, $ctorOrigNewlines - $remainingBudget);
        $remainingBudget = max(0, $remainingBudget - ($ctorOrigNewlines - $ctorKeepNewlines));
        $parentKeepNewlines = max(0, $parentOrigNewlines - $remainingBudget);

        $this->patches->add(
            $ctorOpenPos,
            $ctorEnd,
            $ctorKeepNewlines > 0
                ? str_repeat($this->nl, $ctorKeepNewlines)
                : ($this->needsBoundarySpace($ctorOpenPos, $ctorEnd) ? ' ' : ''),
        );

        if ($parentArgsStart !== null && $parentArgsEnd !== null) {
            $this->patches->add(
                $parentArgsStart,
                $parentArgsEnd,
                $parentKeepNewlines > 0
                    ? str_repeat($this->nl, $parentKeepNewlines)
                    : ($this->needsBoundarySpace($parentArgsStart, $parentArgsEnd) ? ' ' : ''),
            );
        }
    }

    /**
     * Processes a depth-1 `init { ... }` block inside a classlike body, lowering it in-place
     * into `public function __construct(...) { [parent::__construct(...);] ... }`.
     *
     * @throws TranspileError
     */
    private function processInitBlock(
        ?int $pendingAttrStartIdx,
        ?int $pendingAttrStartOffset,
    ): void {
        $stream = $this->stream;
        $initIdx = $stream->index();
        /** @var PhpToken $initTok */
        $initTok = $stream->advance();
        $initStart = $initTok->pos;
        $initEnd = $initStart + \strlen($initTok->text);

        $stream->skipTrivia();
        $openBrace = $stream->current();
        if ($openBrace === null || ! TokenStream::isOpenBrace($openBrace)) {
            return;
        }

        if ($this->inAnonymousClass) {
            $this->reportOrThrow(new TranspileError(
                'Initialization block `init {}` is only allowed in named classes with a primary constructor',
                $stream->sourceFile(),
                $initTok->line,
                'init_not_allowed_in_anonymous_class',
                $initStart,
                $initEnd,
            ));
            $stream->skipBalanced('{', '}');

            return;
        }

        if ($this->pendingPrimaryInit === null) {
            $this->reportOrThrow(new TranspileError(
                'Initialization block `init {}` is only allowed in a class with a primary constructor',
                $stream->sourceFile(),
                $initTok->line,
                'init_without_primary_constructor',
                $initStart,
                $initEnd,
            ));
            $stream->skipBalanced('{', '}');

            return;
        }

        if ($this->pendingPrimaryInit['emitted']) {
            $this->reportOrThrow(new TranspileError(
                'A class can declare at most one `init {}` block',
                $stream->sourceFile(),
                $initTok->line,
                'duplicate_init_block',
                $initStart,
                $initEnd,
            ));
            $stream->skipBalanced('{', '}');

            return;
        }

        $pending = $this->pendingPrimaryInit;
        $this->pendingPrimaryInit['emitted'] = true;

        if ($pending['relocatedParentArgs'] !== null) {
            foreach (self::findManualParentConstructorCalls($stream) as $manualCall) {
                $this->reportOrThrow(new TranspileError(
                    'Cannot call `parent::__construct()` inside `init {}` when `extends Parent(...)` already forwards parent constructor arguments',
                    $stream->sourceFile(),
                    $manualCall['line'],
                    'duplicate_parent_constructor_call',
                    $manualCall['startOffset'],
                    $manualCall['endOffset'],
                ));
            }
        }

        $docSearchIdx = $pendingAttrStartIdx ?? $initIdx;
        $declStartOffset = $pendingAttrStartOffset ?? $initStart;
        $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);

        $needsSpaceBeforeBrace = $initEnd === $openBrace->pos;
        $ctorPrefix = 'public function __construct';

        if ($this->lspMode) {
            $paramsCode = $pending['relocatedParams']['code'];
            $ctorNameOffset = \strlen('public function ');
            /** @var list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}> $paramRels */
            $paramRels = [[
                'srcStart' => $initStart,
                'srcEnd' => $initEnd,
                'relGenStart' => $ctorNameOffset,
                'relGenEnd' => $ctorNameOffset + \strlen('__construct'),
            ]];
            $prefixLen = \strlen($ctorPrefix);
            foreach ($pending['relocatedParams']['relocations'] as $rel) {
                $paramRels[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $prefixLen + $rel['relGenStart'],
                    'relGenEnd' => $prefixLen + $rel['relGenEnd'],
                ];
            }
            $this->patches->add($initStart, $initEnd, $ctorPrefix . $paramsCode . ($needsSpaceBeforeBrace ? ' ' : ''), $paramRels);

            if ($pending['relocatedParentArgs'] !== null) {
                $parentPrefix = ' parent::__construct';
                $parentPrefixLen = \strlen($parentPrefix);
                /** @var list<array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}> $parentRels */
                $parentRels = [];
                foreach ($pending['relocatedParentArgs']['relocations'] as $rel) {
                    $parentRels[] = [
                        'srcStart' => $rel['srcStart'],
                        'srcEnd' => $rel['srcEnd'],
                        'relGenStart' => $parentPrefixLen + $rel['relGenStart'],
                        'relGenEnd' => $parentPrefixLen + $rel['relGenEnd'],
                    ];
                }
                $nextAfterBrace = $this->source[$openBrace->pos + 1] ?? '';
                $trailingSpace = ($nextAfterBrace !== '' && $nextAfterBrace !== ' ' && $nextAfterBrace !== "\t" && $nextAfterBrace !== "\n" && $nextAfterBrace !== "\r") ? ' ' : '';
                $this->patches->add(
                    $openBrace->pos + 1,
                    $openBrace->pos + 1,
                    $parentPrefix . $pending['relocatedParentArgs']['code'] . ';' . $trailingSpace,
                    $parentRels,
                );
            }
        } else {
            $squishedParams = self::collapsePhpSliceToSingleLine($pending['relocatedParams']['code']);
            $this->patches->add($initStart, $initEnd, $ctorPrefix . $squishedParams . ($needsSpaceBeforeBrace ? ' ' : ''));

            if ($pending['relocatedParentArgs'] !== null) {
                $squishedParentArgs = self::collapsePhpSliceToSingleLine($pending['relocatedParentArgs']['code']);
                $nextAfterBrace = $this->source[$openBrace->pos + 1] ?? '';
                $trailingSpace = ($nextAfterBrace !== '' && $nextAfterBrace !== ' ' && $nextAfterBrace !== "\t" && $nextAfterBrace !== "\n" && $nextAfterBrace !== "\r") ? ' ' : '';
                $this->patches->add(
                    $openBrace->pos + 1,
                    $openBrace->pos + 1,
                    ' parent::__construct' . $squishedParentArgs . ';' . $trailingSpace,
                );
            }
        }

        $prevScopeKind = $this->scopeKind;
        $prevAliases = $this->aliasNativeTypes;
        $prevHeaderTags = $this->headerTags;
        $prevHasThis = $this->hasThisScope;
        $prevLocalDeclared = $this->localDeclaredAliases;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
        $prevTypedVars = $this->typedVars;
        $prevDeclaredScopeAliases = $this->declaredScopeAliases;
        $prevScopeAliasUnguardedDeps = $this->scopeAliasUnguardedDeps;

        $this->scopeKind = 'callable';
        $this->headerTags = [];
        $this->hasThisScope = true;
        $this->typedVars = $pending['ctorTypedVars'];
        $this->declaredScopeAliases = [];
        $this->scopeAliasUnguardedDeps = [];

        try {
            $bodyCp = $stream->checkpoint();
            /** @var array<string, true> $declaredInInit */
            $declaredInInit = [];
            $this->aliasNativeTypes = $this->prescanScopeAliasNatives($this->templates, $prevAliases, $declaredInInit);
            $this->localDeclaredAliases = [...$prevLocalDeclared, ...$declaredInInit];
            $stream->rollback($bodyCp);

            $this->enclosingScopeStartIdx = $stream->index() + 1;
            $this->inheritedOuterVars = array_fill_keys($pending['ctorParamNames'], true);

            $stream->advance();
            $this->scanBlock(stopAtCloseBrace: true);

            $allInitTags = [...$pending['ctorTags'], ...$this->headerTags];
            $this->addDocblock($declStartOffset, $existingDoc, $allInitTags);
            $this->checkCurrentScopeAliasCycles();
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            $this->typedVars = $prevTypedVars;
            $this->declaredScopeAliases = $prevDeclaredScopeAliases;
            $this->scopeAliasUnguardedDeps = $prevScopeAliasUnguardedDeps;
        }
    }

    /**
     * Scans an `init { ... }` body starting at `{` for direct `parent::__construct(...)` calls,
     * skipping nested classlike bodies where `parent::` binds to the inner class.
     *
     * @return list<array{line: int, startOffset: int, endOffset: int}>
     */
    private static function findManualParentConstructorCalls(TokenStream $stream): array
    {
        if ($stream->current() === null || ! TokenStream::isOpenBrace($stream->current())) {
            return [];
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $depth = 1;
            /** @var list<array{line: int, startOffset: int, endOffset: int}> $calls */
            $calls = [];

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

                if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                    $stream->advance();
                    if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                        $stream->skipBalanced('{', '}');
                    }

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

                if (
                    $tok->id === \T_STRING
                    && strtolower($tok->text) === 'parent'
                    && $stream->peekSignificant(1)?->id === \T_DOUBLE_COLON
                ) {
                    $methodTok = $stream->peekSignificant(2);
                    $parenTok = $stream->peekSignificant(3);
                    if (
                        $methodTok !== null
                        && TokenStream::isIdentifierLike($methodTok)
                        && strtolower($methodTok->text) === '__construct'
                        && $parenTok !== null
                        && $parenTok->text === '('
                    ) {
                        $calls[] = [
                            'line' => $tok->line,
                            'startOffset' => $tok->pos,
                            'endOffset' => $methodTok->pos + \strlen($methodTok->text),
                        ];
                    }
                }

                $stream->advance();
            }

            return $calls;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Rejects non-promoted primary constructor parameters that are never referenced in
     * `extends Parent(...)` or `init { ... }` (skipping when dynamic var access is present).
     *
     * @param list<array{name: string, line: int, startOffset: int, endOffset: int}> $unpromotedPrimaryParams
     * @param array<string, true> $referencedInParentArgs
     * @param array{0: int, 1: int}|null $firstInitBraceCp
     *
     * @throws TranspileError
     */
    private function assertUnpromotedPrimaryParamsUsed(
        array $unpromotedPrimaryParams,
        ?string $parentName,
        bool $parentArgsDynamic,
        array $referencedInParentArgs,
        ?array $firstInitBraceCp,
    ): void {
        if ($parentArgsDynamic) {
            return;
        }

        /** @var array<string, true> $available */
        $available = [];
        foreach ($unpromotedPrimaryParams as $param) {
            $available[$param['name']] = true;
        }

        $referenced = $referencedInParentArgs;

        if ($firstInitBraceCp !== null) {
            $cp = $this->stream->checkpoint();

            try {
                $this->stream->rollback($firstInitBraceCp);
                if (ClosureCaptureScanner::hasDynamicVarAccessInBraceBody($this->stream)) {
                    return;
                }
                foreach (ClosureCaptureScanner::findReferencedVarsInBraceBody($this->stream, $available) as $varName => $_) {
                    $referenced[$varName] = true;
                }
            } finally {
                $this->stream->rollback($cp);
            }
        }

        $hasInit = $firstInitBraceCp !== null;

        foreach ($unpromotedPrimaryParams as $param) {
            if (isset($referenced[$param['name']])) {
                continue;
            }

            if ($parentName !== null && ! $hasInit) {
                $message = "Primary constructor parameter '{$param['name']}' is not promoted and is not forwarded to `extends {$parentName}(...)`; add a visibility modifier (e.g. `public`) or pass it to `{$parentName}(...)`";
            } elseif ($parentName !== null) {
                $message = "Primary constructor parameter '{$param['name']}' is not promoted and is not used in `extends {$parentName}(...)` or `init {}`; add a visibility modifier (e.g. `public`) or use it in `{$parentName}(...)` or `init {}`";
            } else {
                $message = "Primary constructor parameter '{$param['name']}' is not promoted and is not used in `init {}`; add a visibility modifier (e.g. `public`) or use it in `init {}`";
            }

            $this->reportOrThrow(new TranspileError(
                $message,
                $this->stream->sourceFile(),
                $param['line'],
                'unused_primary_constructor_param',
                $param['startOffset'],
                $param['endOffset'],
            ));
        }
    }

    /**
     * In `lspMode`, hoists `@var \Closure<...>(...): ... $var` onto statement-level closure/arrow
     * assignments that declare templates or rich `.tphp` types and have no existing `@var` tag.
     */
    private function tryProcessAssignedClosure(): bool
    {
        $stream = $this->stream;
        $varTok = $stream->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE || $varTok->text === '$this' || isset($this->typedVars[$varTok->text])) {
            return false;
        }

        $eqTok = $stream->peekSignificant(1);
        $rhsTok = $stream->peekSignificant(2);
        if ($eqTok === null || $eqTok->text !== '=' || $rhsTok === null) {
            return false;
        }

        $isPossibleClosure = $rhsTok->id === \T_FUNCTION
            || $rhsTok->id === \T_FN
            || $rhsTok->id === \T_STATIC
            || $rhsTok->text === '<';
        if (! $isPossibleClosure) {
            return false;
        }

        $varIdx = $stream->index();
        $existingDoc = $stream->findPrecedingDocblock($varIdx);
        if (
            $existingDoc !== null
            && (
                str_contains($existingDoc->text, '@var')
                || str_contains($existingDoc->text, '@phpstan-var')
                || str_contains($existingDoc->text, '@psalm-var')
            )
        ) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $stream->advance();
        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        $isStatic = false;
        $staticTok = null;
        $staticIdx = null;

        if ($stream->currentId() === \T_STATIC && ! TphpSyntax::startsHyphenatedType($stream)) {
            $afterStatic = $stream->peekSignificant(1);
            if (
                $afterStatic === null
                || (
                    $afterStatic->id !== \T_FUNCTION
                    && $afterStatic->id !== \T_FN
                    && $afterStatic->text !== '<'
                )
            ) {
                $stream->rollback($startCp);

                return false;
            }

            $isStatic = true;
            $staticTok = $stream->current();
            $staticIdx = $stream->index();
            $stream->advance();
            $stream->skipTrivia();
        }

        $curr = $stream->current();
        if ($curr === null) {
            $stream->rollback($startCp);

            return false;
        }

        $declIdx = $staticIdx ?? $stream->index();
        $declOffset = $staticTok !== null ? $staticTok->pos : $curr->pos;
        $innerDoc = $stream->findPrecedingDocblock($declIdx);
        /** @var DocblockTag|null $hoistedTag */
        $hoistedTag = null;
        $hoistedTrackVarLine = false;

        if ($curr->id === \T_FUNCTION) {
            $this->processClosure($declOffset, $innerDoc, $isStatic, $varTok->text, $hoistedTag, $hoistedTrackVarLine);
        } elseif ($curr->id === \T_FN) {
            $this->processArrowFunction($declOffset, $innerDoc, $isStatic, $varTok->text, $hoistedTag, $hoistedTrackVarLine);
        } elseif (
            $curr->text === '<'
            && $this->canStartShorthandGenericArrow($stream->index())
        ) {
            if (! $this->tryProcessShorthandGenericArrow($staticTok, $staticIdx, null, null, ! $isStatic && $this->hasThisScope, $varTok->text, $hoistedTag, $hoistedTrackVarLine)) {
                $stream->rollback($startCp);

                return false;
            }
        } else {
            $stream->rollback($startCp);

            return false;
        }

        if ($hoistedTag !== null) {
            $stream->skipTrivia();
            if ($stream->currentText() === ';') {
                $this->addDocblock($varTok->pos, $existingDoc, [$hoistedTag]);
                if ($hoistedTrackVarLine) {
                    $this->syntheticClosureVarOffsets[] = $varTok->pos;
                }
            }
        }

        return true;
    }

    /**
     * Synthesizes `@var \Closure<...>(...): ... $var` when a closure/arrow declares templates
     * or rich `.tphp` types; returns `null` for plain PHP signatures or unsupported forms.
     *
     * @param list<array{name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int, line: int}> $templateParts
     * @param list<array{type: ?string, isRich: bool, isByRef: bool, isOut: bool, isVariadic: bool, hasDefault: bool, startOffset: ?int, endOffset: ?int, line: int}> $paramDocs
     * @param array<string, true> $closureLocalAliases
     */
    private function buildClosureVarSignature(
        string $varName,
        array $templateParts,
        array $paramDocs,
        ?TypeExpression $parsedReturnType,
        bool $isOuterFileScope,
        array $closureLocalAliases = [],
        bool &$trackVarLine = false,
    ): ?DocblockTag {
        $trackVarLine = false;
        $hasNarrowedParam = false;
        $hasTemplates = $templateParts !== [];
        $hasRich = $parsedReturnType !== null && $parsedReturnType->isRich;

        foreach ($paramDocs as $param) {
            if ($param['isOut'] || $param['isByRef']) {
                return null;
            }
            if ($param['isRich']) {
                $hasNarrowedParam = true;
                $hasRich = true;
            }
        }

        if (! $hasTemplates && ! $hasRich) {
            return null;
        }

        $excluded = $this->templates + $this->localDeclaredAliases;
        $resolveType = function (string $phpDoc, int $line) use ($excluded, $isOuterFileScope, $closureLocalAliases): ?string {
            if ($closureLocalAliases !== []) {
                foreach (TphpSyntax::extractPhpDocTypeIdentifiers($phpDoc, $this->templates) as $ident) {
                    if (isset($closureLocalAliases[$ident])) {
                        return null;
                    }
                }
            }

            if (! $isOuterFileScope || $this->fileAliases === []) {
                return $phpDoc;
            }

            try {
                return $this->expandFileAliasesForTopLevel($phpDoc, $line, [], $excluded);
            } catch (TranspileError) {
                return null;
            }
        };

        $buf = '@var \Closure';
        /** @var list<array{srcStart: int, srcEnd: int, tagRelStart: int, tagRelEnd: int}> $rels */
        $rels = [];

        if ($templateParts !== []) {
            $buf .= '<';
            foreach ($templateParts as $idx => $tpl) {
                if ($idx > 0) {
                    $buf .= ', ';
                }
                $nameStart = \strlen($buf);
                $buf .= $tpl['name'];
                $rels[] = [
                    'srcStart' => $tpl['nameStart'],
                    'srcEnd' => $tpl['nameEnd'],
                    'tagRelStart' => $nameStart,
                    'tagRelEnd' => $nameStart + \strlen($tpl['name']),
                ];

                if ($tpl['bound'] !== null && $tpl['boundStart'] !== null && $tpl['boundEnd'] !== null) {
                    $resolvedBound = $resolveType($tpl['bound'], $tpl['line']);
                    if ($resolvedBound === null) {
                        return null;
                    }
                    $buf .= ' of ';
                    $boundStart = \strlen($buf);
                    $buf .= $resolvedBound;
                    $rels[] = [
                        'srcStart' => $tpl['boundStart'],
                        'srcEnd' => $tpl['boundEnd'],
                        'tagRelStart' => $boundStart,
                        'tagRelEnd' => $boundStart + \strlen($resolvedBound),
                    ];
                }

                if ($tpl['default'] !== null && $tpl['defaultStart'] !== null && $tpl['defaultEnd'] !== null) {
                    $resolvedDefault = $resolveType($tpl['default'], $tpl['line']);
                    if ($resolvedDefault === null) {
                        return null;
                    }
                    $buf .= ' = ';
                    $defaultStart = \strlen($buf);
                    $buf .= $resolvedDefault;
                    $rels[] = [
                        'srcStart' => $tpl['defaultStart'],
                        'srcEnd' => $tpl['defaultEnd'],
                        'tagRelStart' => $defaultStart,
                        'tagRelEnd' => $defaultStart + \strlen($resolvedDefault),
                    ];
                }
            }
            $buf .= '>';
        }

        $buf .= '(';
        foreach ($paramDocs as $idx => $param) {
            if ($idx > 0) {
                $buf .= ', ';
            }
            if ($param['type'] !== null && $param['startOffset'] !== null && $param['endOffset'] !== null) {
                $resolvedParam = $resolveType($param['type'], $param['line']);
                if ($resolvedParam === null) {
                    return null;
                }
                $paramStart = \strlen($buf);
                $buf .= $resolvedParam;
                $rels[] = [
                    'srcStart' => $param['startOffset'],
                    'srcEnd' => $param['endOffset'],
                    'tagRelStart' => $paramStart,
                    'tagRelEnd' => $paramStart + \strlen($resolvedParam),
                ];
            } else {
                $buf .= 'mixed';
            }

            if ($param['isVariadic']) {
                $buf .= '...';
            } elseif ($param['hasDefault']) {
                $buf .= '=';
            }
        }

        $buf .= '): ';
        if ($parsedReturnType !== null) {
            $resolvedRet = $resolveType($parsedReturnType->phpDocType, $parsedReturnType->startLine);
            if ($resolvedRet === null) {
                return null;
            }
            $wrapRet = TphpSyntax::shouldWrapCallableReturnType($resolvedRet);
            if ($wrapRet) {
                $buf .= '(';
            }
            $retStart = \strlen($buf);
            $buf .= $resolvedRet;
            $rels[] = [
                'srcStart' => $parsedReturnType->startOffset,
                'srcEnd' => $parsedReturnType->endOffset,
                'tagRelStart' => $retStart,
                'tagRelEnd' => $retStart + \strlen($resolvedRet),
            ];
            if ($wrapRet) {
                $buf .= ')';
            }
        } else {
            $buf .= 'mixed';
        }

        $buf .= ' ' . $varName;
        $trackVarLine = $hasNarrowedParam;

        return new DocblockTag($buf, $rels);
    }

    /**
     * @param list<string|DocblockTag> $tags
     */
    private function addDocblock(
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $tags,
    ): void {
        if ($tags === []) {
            return;
        }

        $lineIndent = '';
        if ($this->lspMode) {
            $targetOffset = $existingDoc !== null ? $existingDoc->pos : $declStartOffset;
            $lineIndent = TphpSyntax::extractLineIndent($this->source, $targetOffset);
        }

        DocblockMerger::addDocblockPatch(
            $this->patches,
            $declStartOffset,
            $existingDoc,
            $tags,
            expandMultiline: $this->lspMode,
            lineIndent: $lineIndent,
            nl: $this->nl,
        );
    }
}
