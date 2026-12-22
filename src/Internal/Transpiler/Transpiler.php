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
    public const CACHE_VERSION = '1';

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

    private const CLASSLIKE_TOKENS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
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

    private const CONTROL_PAREN_TOKENS = [
        \T_IF => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_FOR => true,
        \T_FOREACH => true,
    ];

    private const RESERVED_TYPE_NAMES = [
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

    private const UNAMBIGUOUS_CALL_TYPE_NAMES = [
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

    private bool $hasThisScope = false;

    private int $enclosingScopeStartIdx = 0;

    /**
     * @var array<string, true>
     */
    private array $inheritedOuterVars = [];

    private function __construct(
        private readonly TokenStream $stream,
        private readonly PatchSet $patches,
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

        $applied = $patches->applyWithSegments($source);
        $sourceMap = SourceMap::fromSegments($source, $applied['code'], $applied['segments'], $applied['relocations']);

        return new TranspileResult(
            code: $applied['code'],
            sourceMap: $sourceMap,
            diagnostics: $transpiler->diagnostics,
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
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $this->namespace = $parsedNs;
                    $this->useImports = [];
                    $this->fileAliases = [];
                    $this->aliasNativeTypes = [];
                    $this->emittedFileAliasRelocations = [];
                    $atStatementStart = true;

                    $stream->skipTrivia();
                    $afterNs = $stream->current();
                    if ($afterNs !== null && TokenStream::isOpenBrace($afterNs)) {
                        $stream->advance();
                        $this->prescanFileNamespaceAliases(stopAtCloseBrace: true);
                        $this->scanBlock(stopAtCloseBrace: true);
                        $this->fileAliases = [];
                        $this->aliasNativeTypes = [];
                        $this->emittedFileAliasRelocations = [];
                    } else {
                        $this->prescanFileNamespaceAliases(stopAtCloseBrace: false);
                    }

                    continue;
                }
            }

            if ($this->scopeKind === 'file' && $tok->id === \T_USE) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                HierarchySymbolScanner::consumeFileUseImports($stream, $this->useImports);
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
                    if ($lower === 'type' && $this->isTypeAliasDeclarationStart()) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        $this->processTypeAlias();
                        $atStatementStart = true;

                        continue;
                    }

                    if ($lower === 'import' && $this->isImportTypeStart()) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        $this->processImportType();
                        $atStatementStart = true;

                        continue;
                    }
                }

                if ($atStatementStart && $this->scopeKind === 'classlike' && $tok->id === \T_USE) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $this->processTraitUse();
                    $atStatementStart = true;

                    continue;
                }

                if ($tok->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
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
                    && ! $this->startsHyphenatedType()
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
                    ! $this->startsHyphenatedType()
                    && (self::isModifierToken($tok) || isset(self::CLASSLIKE_TOKENS[$tok->id]) || $tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_CONST)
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
                    && $this->tryProcessStatementVarNew()
                ) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $atStatementStart = false;

                    continue;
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
        $ternaryDepth = 0;
        $pendingAttrStartIdx = null;
        $pendingAttrStartOffset = null;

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

                continue;
            }

            if ($tok->text === '(') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $parenDepth++;
                $stream->advance();

                continue;
            }

            if ($tok->text === ')') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $parenDepth--;
                $stream->advance();

                continue;
            }

            if ($tok->text === '[') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $bracketDepth++;
                $stream->advance();

                continue;
            }

            if ($tok->text === ']') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $bracketDepth--;
                $stream->advance();

                continue;
            }

            if ($parenDepth === 0 && $bracketDepth === 0 && $tok->text === '?') {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $ternaryDepth++;
                $stream->advance();

                continue;
            }

            if ($parenDepth === 0 && $bracketDepth === 0 && $tok->text === ':' && $ternaryDepth > 0) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $ternaryDepth--;
                $stream->advance();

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

                continue;
            }

            if ($tok->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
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
                && ! $this->startsHyphenatedType()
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

            if (($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC) && ! $this->startsHyphenatedType()) {
                $attrIdx = $pendingAttrStartIdx;
                $attrOffset = $pendingAttrStartOffset;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                $prevScope = $this->scopeKind;
                $this->scopeKind = 'callable';

                try {
                    if ($this->tryProcessDeclaration($attrIdx, $attrOffset)) {
                        continue;
                    }
                } finally {
                    $this->scopeKind = $prevScope;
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

        $docSearchIdx = $pendingAttrStartIdx ?? $firstTokenIdx;
        $declStartOffset = $pendingAttrStartOffset ?? $firstTok->pos;

        if (isset(self::CLASSLIKE_TOKENS[$targetTok->id]) && ! $this->startsHyphenatedType()) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            $this->processClassLike($declStartOffset, $existingDoc);

            return true;
        }

        if ($targetTok->id === \T_FUNCTION) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            $nextSig = $stream->peekSignificant(1);
            $afterAmp = ($nextSig !== null && $nextSig->text === '&') ? $stream->peekSignificant(2) : $nextSig;
            $isClosure = $afterAmp !== null && ($afterAmp->text === '(' || self::isGenericOpenToken($afterAmp));

            if ($isClosure) {
                $this->processClosure($declStartOffset, $existingDoc, $isStatic);
            } else {
                $this->processFunctionOrMethod(
                    $declStartOffset,
                    $existingDoc,
                    $this->scopeKind === 'classlike',
                    $isStatic,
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
        $prevHasThis = $this->hasThisScope;
        $prevReferenced = $this->referencedFileAliases;
        $prevLocalDeclared = $this->localDeclaredAliases;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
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
        $this->hasThisScope = false;

        try {
            $openTok = $stream->rawPeek();
            if ($openTok !== null && self::isGenericOpenToken($openTok)) {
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
            }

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

                        if (self::isGenericOpenToken($stream->rawPeek())) {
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
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->inheritedGenericArgTypes = $prevInheritedArgs;
            $this->classParents = $prevClassParents;
            $this->classMethodMap = $prevClassMethods;
            $this->classPropMap = $prevClassProps;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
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

        if ($stream->currentText() === '(') {
            $this->scanAnonymousClassCtorArgs();
        }

        $prevScopeKind = $this->scopeKind;
        $prevAliases = $this->aliasNativeTypes;
        $prevHeaderTags = $this->headerTags;
        $prevInheritedArgs = $this->inheritedGenericArgTypes;
        $prevClassParents = $this->classParents;
        $prevClassMethods = $this->classMethodMap;
        $prevClassProps = $this->classPropMap;
        $prevHasThis = $this->hasThisScope;
        $prevReferenced = $this->referencedFileAliases;
        $prevLocalDeclared = $this->localDeclaredAliases;
        $prevScopeStartIdx = $this->enclosingScopeStartIdx;
        $prevInheritedOuterVars = $this->inheritedOuterVars;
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
        $this->hasThisScope = false;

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

                        if (self::isGenericOpenToken($stream->rawPeek())) {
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
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->inheritedGenericArgTypes = $prevInheritedArgs;
            $this->classParents = $prevClassParents;
            $this->classMethodMap = $prevClassMethods;
            $this->classPropMap = $prevClassProps;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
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

            if ($tok->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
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
                && ! $this->startsHyphenatedType()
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

            if (($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC) && ! $this->startsHyphenatedType()) {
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

            if (self::isGenericOpenToken($stream->rawPeek())) {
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
    ): void {
        $stream = $this->stream;
        $fnIdx = $stream->index();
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
        $isTopLevelDecl = ($prevScopeKind === 'file');
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }

        $this->scopeKind = 'callable';
        $this->headerTags = [];
        $this->hasThisScope = $isMethod && ! $isStatic;

        try {
            if (self::isGenericOpenToken($stream->rawPeek())) {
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

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $this->processReturnType();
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
            }

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($this->headerTags);
            }
            $this->addDocblock($declStartOffset, $existingDoc, $this->headerTags);
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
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
            $shortPos = strrpos($baseName, '\\');
            if ($shortPos !== false) {
                $this->inheritedGenericArgTypes[substr($baseName, $shortPos + 1)] = true;
            }

            [$loweredNative] = NativeTypeLowerer::lowerIdentifier($baseName);
            if ($loweredNative !== 'mixed' && ! str_contains($loweredNative, '|') && ! str_contains($loweredNative, '&')) {
                $this->inheritedGenericArgTypes[$loweredNative] = true;
            }
        }
    }

    private function processClosure(int $declStartOffset, ?PhpToken $existingDoc, bool $isStatic): void
    {
        $stream = $this->stream;
        $fnIdx = $stream->index();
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
        $isTopLevelDecl = ($prevScopeKind === 'file');
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }

        $this->scopeKind = 'callable';
        $this->headerTags = [];
        $this->hasThisScope = $isStatic ? false : $prevHasThis;

        try {
            if (self::isGenericOpenToken($stream->current())) {
                $tpl = $this->parseTemplateDeclarationList(allowVariance: false);
                foreach ($tpl['tags'] as $tag) {
                    $this->headerTags[] = $tag;
                }
            }

            /** @var array<string, true> $declaredInClosure */
            $declaredInClosure = [];
            $this->aliasNativeTypes = $this->prescanCallableBodyAliases($this->templates, $prevAliases, $declaredInClosure);
            $this->localDeclaredAliases = [...$prevLocalDeclared, ...$declaredInClosure];

            $stream->skipTrivia();
            $this->enclosingScopeStartIdx = $stream->index();
            $this->inheritedOuterVars = [];
            if ($stream->currentText() === '(') {
                foreach ($this->processParameterList() as $tag) {
                    $this->headerTags[] = $tag;
                }
            }

            $stream->skipTrivia();
            if ($stream->currentId() === \T_USE) {
                $stream->advance();
                $stream->skipTrivia();
                $stream->skipBalanced('(', ')');
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $this->processReturnType();
                if ($retTag !== null) {
                    $this->headerTags[] = $retTag;
                }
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
            }

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($this->headerTags);
            }
            $this->addDocblock($declStartOffset, $existingDoc, $this->headerTags);
        } finally {
            $this->scopeKind = $prevScopeKind;
            $this->templates = $prevTemplates;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->hasThisScope = $prevHasThis;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
        }
    }

    private function processArrowFunction(int $declStartOffset, ?PhpToken $existingDoc, bool $isStatic): void
    {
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
        $isTopLevelDecl = ($prevScopeKind === 'file');
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }
        $this->scopeKind = 'callable';
        $this->headerTags = [];

        if ($isStatic) {
            $this->hasThisScope = false;
        }

        try {
            if (TphpSyntax::isGenericOpenToken($stream->current())) {
                $tpl = $this->parseTemplateDeclarationList(allowVariance: false);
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
            $afterCloseParenOffset = $stream->currentOffset();

            $stream->skipTrivia();
            if ($stream->currentText() === '(') {
                foreach ($this->processParameterList([], $paramMixedFlags, null, $paramNames) as $tag) {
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

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $this->processReturnType();
                if ($retTag !== null) {
                    $this->headerTags[] = $retTag;
                }
            }

            $stream->skipTrivia();
            $mutatesTok = $stream->current();
            if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
                throw new TranspileError('`mutates` is only allowed on non-static instance methods', $stream->sourceFile(), $mutatesTok->line);
            }

            $bodyStart = $stream->current();
            if ($bodyStart !== null && TokenStream::isOpenBrace($bodyStart)) {
                $outerScanEnd = $fnIdx;
                $eqIdx = TphpSyntax::previousSignificantIndex($stream, $fnIdx);
                if ($eqIdx !== null && $stream->tokenAt($eqIdx)?->text === '=') {
                    $lhsIdx = TphpSyntax::previousSignificantIndex($stream, $eqIdx);
                    if ($lhsIdx !== null && $stream->tokenAt($lhsIdx)?->id === \T_VARIABLE) {
                        $outerScanEnd = $lhsIdx;
                    }
                }

                $outerVars = ClosureCaptureScanner::collectOuterVars(
                    $stream,
                    $prevScopeStartIdx,
                    $outerScanEnd,
                    $prevInheritedOuterVars,
                );
                $captures = ClosureCaptureScanner::findCaptures($stream, $paramNames, $outerVars);

                $this->patches->add($fnTok->pos, $fnTok->pos + \strlen($fnTok->text), 'function');
                if ($captures !== []) {
                    $this->patches->add($afterCloseParenOffset, $afterCloseParenOffset, ' use (' . implode(', ', $captures) . ')');
                }

                $innerInherited = $outerVars;
                foreach ($paramNames as $pName) {
                    $innerInherited[$pName] = true;
                }
                $this->enclosingScopeStartIdx = $stream->index() + 1;
                $this->inheritedOuterVars = $innerInherited;

                $stream->advance();
                $this->scanBlock(stopAtCloseBrace: true);
            } else {
                $this->scanArrowBody();
            }

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($this->headerTags);
            }
            $this->addDocblock($declStartOffset, $existingDoc, $this->headerTags);
        } finally {
            $this->templates = $prevTemplates;
            $this->aliasNativeTypes = $prevAliases;
            $this->headerTags = $prevHeaderTags;
            $this->hasThisScope = $prevHasThis;
            $this->scopeKind = $prevScopeKind;
            $this->localDeclaredAliases = $prevLocalDeclared;
            $this->enclosingScopeStartIdx = $prevScopeStartIdx;
            $this->inheritedOuterVars = $prevInheritedOuterVars;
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
        $isTopLevelDecl = ($prevScopeKind === 'file');

        try {
            $tpl = $this->parseTemplateDeclarationList(allowVariance: false, emitPatch: false);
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
                $retTest = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, false, true);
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

        $this->hasThisScope = $arrowHasThisScope;
        $this->scopeKind = 'callable';
        if ($isTopLevelDecl) {
            $this->referencedFileAliases = [];
        }

        try {
            $stream->rollback($paramStartCp);

            $arrowTags = $tpl['tags'];
            foreach ($this->processParameterList() as $tag) {
                $arrowTags[] = $tag;
            }

            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $this->processReturnType();
                if ($retTag !== null) {
                    $arrowTags[] = $retTag;
                }
            }

            $docSearchIdx = $pendingAttrStartIdx ?? ($staticIdx ?? $openIdx);
            $declOffset = $pendingAttrStartOffset ?? ($staticTok !== null ? $staticTok->pos : $openTok->pos);
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);

            $this->scanArrowBody();

            if ($isTopLevelDecl) {
                $this->appendHoistedFileAliases($arrowTags);
            }
            $this->addDocblock($declOffset, $existingDoc, $arrowTags);
            $fnReplacement = ($staticTok !== null && $staticTok->pos + \strlen($staticTok->text) === $openTok->pos)
                ? ' fn '
                : 'fn ';
            $this->replacePreservingLines($openTok->pos, $tpl['endOffset'], $fnReplacement);

            return true;
        } finally {
            $this->templates = $prevTemplates;
            $this->hasThisScope = $prevHasThis;
            $this->scopeKind = $prevScopeKind;
            if ($isTopLevelDecl) {
                $this->referencedFileAliases = $prevReferenced;
            }
        }
    }

    /**
     * Parses `<[covariant|contravariant] T [of Bound] [= Default], ...>`, patches `<...>` away
     * (unless `$emitPatch` is false for speculative lookahead), and registers template names in `$this->templates`.
     *
     * @return array{tags: list<DocblockTag>, endOffset: int}
     *
     * @throws TranspileError
     */
    private function parseTemplateDeclarationList(bool $allowVariance = true, bool $emitPatch = true): array
    {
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

        /** @var list<array{tagName: string, name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int}> $parsedEntries */
        $parsedEntries = [];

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
            if ($lowerTok === 'out') {
                throw new TranspileError(
                    'Invalid variance keyword `out` in `<...>`; use `covariant` (`out` is reserved for @param-out)',
                    $stream->sourceFile(),
                    $tok->line,
                );
            }

            if ($lowerTok === 'covariant' || $lowerTok === 'contravariant') {
                if (! $allowVariance) {
                    throw new TranspileError(
                        "Declaration-site variance `{$lowerTok}` is not allowed on function/method templates",
                        $stream->sourceFile(),
                        $tok->line,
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
            $this->templates[$tName] = true;
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentText() === ':') {
                throw new TranspileError(
                    "Use `{$tName} of Bound` instead of `{$tName}: Bound` for template upper bounds",
                    $stream->sourceFile(),
                    $stream->currentLine(),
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
            ];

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
        }

        return [
            'tags' => $tags,
            'endOffset' => $endOffset,
        ];
    }

    /**
     * Parses `(...)` parameter list, patching rich types and `out` parameters into valid PHP hints
     * and returning generated `@param` / `@param-out` tags.
     *
     * @param array<int, true> $erasedParamIndices
     * @param list<bool> $paramMixedFlags
     * @param list<string> $paramNames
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

            $isOut = false;
            $outTok = $stream->current();
            if ($outTok !== null && TokenStream::isIdentifierLike($outTok) && strtolower($outTok->text) === 'out') {
                $afterOut = $stream->peekSignificant(1);
                if ($afterOut !== null && $afterOut->id !== \T_VARIABLE && $afterOut->text !== '=') {
                    if ($isPromoted) {
                        throw new TranspileError('Promoted constructor properties cannot use `out`', $stream->sourceFile(), $outTok->line);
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
            if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                $paramType = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, isProperty: $isPromoted, isReturn: false);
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
            if ($stream->currentId() === \T_ELLIPSIS) {
                $isVariadic = true;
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

            $promotedPropName = ($isPromoted && $varName !== null) ? ltrim($varName, '$') : null;
            $promotedInvariance = ($promotedPropName !== null && $this->classParents !== [])
                ? HierarchySymbolScanner::resolvePropertyInvariance($this->classParents, $promotedPropName, $this->fileClasses)
                : null;

            $forceEraseToMixed = isset($erasedParamIndices[$paramIndex]) || $promotedInvariance === 'mixed';
            $emittedNative = '';

            if ($paramType !== null) {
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
     */
    private function processReturnType(): ?DocblockTag
    {
        $stream = $this->stream;
        $stream->advance();
        $stream->skipTrivia();

        $retType = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes, isProperty: false, isReturn: true);
        if ($retType === null) {
            throw new TranspileError('Expected return type after `:`', $stream->sourceFile(), $stream->currentLine());
        }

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
     * Parses `mutates <...>` or `mutates TypeExpr`, strips it, and returns the `@self-out` tag.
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

        if (self::isGenericOpenToken($stream->current())) {
            $genStart = $stream->currentOffset();
            $gen = TypeParser::parseGenericArgumentList($stream, $this->templates, $this->aliasNativeTypes, allowVariance: false);
            $this->recordUsedFileAliases(implode(', ', $gen['phpDocArgs']));
            $this->replacePreservingLines($stripStart, $gen['endOffset'], '');
            $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
            $prefix = '@self-out self';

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

        return new DocblockTag('@self-out ' . $expr->phpDocType, [[
            'srcStart' => $expr->startOffset,
            'srcEnd' => $expr->endOffset,
            'tagRelStart' => 10,
            'tagRelEnd' => 10 + \strlen($expr->phpDocType),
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
                }

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $hasSetHook = false;
                $this->processPropertyHooks(false, $hasSetHook, null);

                break;
            }
            if ($seenEquals) {
                if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                    $this->processAnonymousClass();

                    continue;
                }
                if ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! $this->startsHyphenatedType())) {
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

        $this->recordUsedFileAliases($propType->phpDocType);
        $propertyRichDocType = $propType->isRich ? $propType->phpDocType : null;

        $stream->skipTrivia();
        $firstVarTok = $stream->current();
        if ($firstVarTok === null || $firstVarTok->id !== \T_VARIABLE) {
            return false;
        }

        /** @var list<string> $propNames */
        $propNames = [ltrim($firstVarTok->text, '$')];

        $propInvariance = $this->classParents !== []
            ? HierarchySymbolScanner::resolvePropertyInvariance($this->classParents, $propNames[0], $this->fileClasses)
            : null;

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
                }

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals && $parenDepth === 0 && $bracketDepth === 0) {
                $hasHooks = true;
                $this->processPropertyHooks($forceEraseSetToMixed, $hasSetHook, $propertyRichDocType);

                break;
            }
            if ($seenEquals) {
                if ($t->id === \T_NEW && $this->isAnonymousClassAfterNew()) {
                    $this->processAnonymousClass();

                    continue;
                }
                if ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! $this->startsHyphenatedType())) {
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

        $this->scopeKind = 'hook';
        $this->headerTags = [];
        $this->hasThisScope = true;
        $this->enclosingScopeStartIdx = $stream->index();
        $this->inheritedOuterVars = [];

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
        }
    }

    private function processConst(int $declStartOffset, ?PhpToken $existingDoc, bool $isClassConst): void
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

        $constType = TypeParser::parse($stream, $this->templates, $this->aliasNativeTypes);
        $stream->skipTrivia();
        $nameTok = $stream->current();

        if ($constType !== null && $nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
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

    /**
     * Handles statement-level `$b = new Box<int>(1);` -> `/** @var Box<int> * / = new Box(1);`.
     * Only lifts when the `new` expression is unchained (followed directly by `;`) and no `@var` docblock
     * already annotates the assignment.
     */
    private function tryProcessStatementVarNew(): bool
    {
        $stream = $this->stream;
        $varTok = $stream->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE || $varTok->text === '$this') {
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

        if (! self::isGenericOpenToken($stream->rawPeek(1))) {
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
            && self::isGenericOpenToken($stream->rawPeek(1))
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

        if (! self::isGenericOpenToken($stream->rawPeek(1))) {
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
        $alreadyWrapped = $this->previousSignificantToken($newIdx)?->text === '(' && $nextSigText === ')';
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
     * @param array{0: int, 1: bool} $genStartCp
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

            return $next !== null && $next->text === '(';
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

        if ($opTok->id === \T_DOUBLE_COLON && self::isGenericOpenToken($stream->current())) {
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
        if (! self::isGenericOpenToken($afterMethod)) {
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
        if (! self::isGenericOpenToken($afterTarget)) {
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
        $alreadyWrapped = $this->previousSignificantToken($callIdx)?->text === '(' && $nextSigText === ')';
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
                $pos = strrpos($text, '\\');
                $short = $pos !== false ? substr($text, $pos + 1) : $text;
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
            /** @var list<array{name: string, nameStart: int, nameEnd: int, isGeneric: bool, templateSuffix: string, templates: array<string, true>, rhsCheckpoint: array{0: int, 1: bool}}> $deferredTypes */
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
                    if ($lower === 'type' && $this->isTypeAliasDeclarationStart()) {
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

                            if (self::isGenericOpenToken($stream->current())) {
                                $isGeneric = true;

                                try {
                                    $tplItems = $this->parseAliasTemplateHeader($aliasTemplates);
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

                        $this->skipPrescanStatementRest();
                        $atStmtStart = false;

                        continue;
                    }

                    if ($lower === 'import' && $this->isImportTypeStart()) {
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
                        'deps' => self::extractTypeIdentifierDeps($rhs->phpDocType, $entry['templates']),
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

        /** @var list<array{imported: string, importedStart: int, importedEnd: int, as: ?string, asStart: ?int, asEnd: ?int}> $entries */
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
                    $asStart = null;
                    $asEnd = null;
                    if ($stream->currentId() === \T_AS) {
                        $stream->advance();
                        $stream->skipTrivia();
                        $asTok = $stream->current();
                        if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                            $asName = $asTok->text;
                            $asStart = $asTok->pos;
                            $asEnd = $asTok->pos + \strlen($asName);
                            $stream->advance();
                        }
                    }

                    $entries[] = [
                        'imported' => $imported,
                        'importedStart' => $impStart,
                        'importedEnd' => $impEnd,
                        'as' => $asName,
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
                $asStart = null;
                $asEnd = null;
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $asTok = $stream->current();
                    if ($asTok !== null && TokenStream::isIdentifierLike($asTok)) {
                        $asName = $asTok->text;
                        $asStart = $asTok->pos;
                        $asEnd = $asTok->pos + \strlen($asName);
                        $stream->advance();
                    }
                }

                $entries[] = [
                    'imported' => $imported,
                    'importedStart' => $impStart,
                    'importedEnd' => $impEnd,
                    'as' => $asName,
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
        foreach (self::extractTypeIdentifierDeps($phpDoc, $excluded) as $ident) {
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
     *
     * @throws TranspileError
     */
    private function expandFileAliasesForTopLevel(string $phpDoc, int $line, array $expandingStack): string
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
                $isShapeKey = $inShapeBrace && self::isFollowedByShapeColon($phpDoc, $i, $len);

                if (
                    $prevChar !== '\\'
                    && $nextChar !== '\\'
                    && $prevTwo !== '::'
                    && ! $isShapeKey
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
                    $expanded = $this->expandFileAliasesForTopLevel((string) $entry['phpDocRhs'], $line, $nextStack);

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
     * Extracts bare type identifiers referenced in a PHPDoc type string (ignoring quotes, shape keys,
     * `$vars`, `::CONST`, and qualified `\Names`).
     *
     * @param array<string, true> $excluded
     *
     * @return list<string>
     */
    private static function extractTypeIdentifierDeps(string $phpDoc, array $excluded = []): array
    {
        $len = \strlen($phpDoc);
        $inQuote = null;
        /** @var list<string> $delimStack */
        $delimStack = [];
        /** @var array<string, true> $found */
        $found = [];
        $i = 0;

        while ($i < $len) {
            $ch = $phpDoc[$i];

            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i += 2;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                $i++;

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
                $i++;

                continue;
            }

            if ($ch === '{' || $ch === '(' || $ch === '<' || $ch === '[') {
                $delimStack[] = $ch;
                $i++;

                continue;
            }

            if ($ch === '}' || $ch === ')' || $ch === '>' || $ch === ']') {
                if ($delimStack !== []) {
                    array_pop($delimStack);
                }
                $i++;

                continue;
            }

            if ($ch === '$') {
                $i++;
                while ($i < $len && (ctype_alnum($phpDoc[$i]) || $phpDoc[$i] === '_' || \ord($phpDoc[$i]) >= 128)) {
                    $i++;
                }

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
                if (isset($excluded[$ident]) || str_contains($ident, '-')) {
                    continue;
                }

                $prevChar = $start > 0 ? $phpDoc[$start - 1] : '';
                $prevTwo = $start > 1 ? substr($phpDoc, $start - 2, 2) : '';
                $nextChar = $i < $len ? $phpDoc[$i] : '';

                $inShapeBrace = $delimStack !== [] && $delimStack[\count($delimStack) - 1] === '{';
                $isShapeKey = $inShapeBrace && self::isFollowedByShapeColon($phpDoc, $i, $len);

                if ($prevChar !== '\\' && $nextChar !== '\\' && $prevTwo !== '::' && ! $isShapeKey) {
                    $found[$ident] = true;
                }

                continue;
            }

            $i++;
        }

        return array_keys($found);
    }

    private static function isFollowedByShapeColon(string $text, int $from, int $len): bool
    {
        $j = $from;
        while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t")) {
            $j++;
        }
        if ($j < $len && $text[$j] === '?') {
            $j++;
            while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t")) {
                $j++;
            }
        }

        return $j < $len && $text[$j] === ':' && ($j + 1 >= $len || $text[$j + 1] !== ':');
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

        if (self::isGenericOpenToken($stream->current())) {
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
                'deps' => self::extractTypeIdentifierDeps($rhs->phpDocType, $localTemplates),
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

        /** @var list<array{imported: string, importedStart: int, importedEnd: int, as: ?string, asStart: ?int, asEnd: ?int}> $entries */
        $entries = [];

        if ($stream->currentText() === '{') {
            $stream->advance();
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

                break;
            }

            if ($stream->currentText() !== '}') {
                throw new TranspileError('Unclosed `{` in `import type`', $stream->sourceFile(), $startLine);
            }
            $stream->advance();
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
                'importedStart' => $importedStart,
                'importedEnd' => $importedEnd,
                'as' => $asName,
                'asStart' => $asStart,
                'asEnd' => $asEnd,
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
     * Parses `<T of Bound = Default>` on a generic type alias without emitting template removal patches.
     *
     * @param array<string, true> $templates
     *
     * @return list<string>
     */
    private function parseAliasTemplateHeader(array &$templates): array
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
        while (true) {
            $stream->skipTrivia();
            $tok = $stream->current();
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
            $templates[$tName] = true;
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentText() === ':') {
                throw new TranspileError(
                    "Use `{$tName} of Bound` instead of `{$tName}: Bound` for template upper bounds",
                    $stream->sourceFile(),
                    $stream->currentLine(),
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

            $items[] = $item;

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
                    if (self::isGenericOpenToken($stream->current())) {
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
        /** @var list<array{name: string, rhsCheckpoint: array{0: int, 1: bool}}> $deferredAliases */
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
                if ($lower === 'type' && $this->isTypeAliasDeclarationStart()) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $nameTok = $stream->current();
                    if ($nameTok !== null && $nameTok->id === \T_STRING && ! isset(self::RESERVED_TYPE_NAMES[strtolower($nameTok->text)])) {
                        $aliasName = $nameTok->text;
                        $stream->advance();
                        $stream->skipTrivia();

                        $isGeneric = false;
                        if ($stream->currentText() === '<') {
                            $isGeneric = true;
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
                                $aliases[$name] = 'mixed';
                                $declaredNames[$name] = true;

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
                            $aliases[$name] = 'mixed';
                            $declaredNames[$name] = true;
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
        $this->patches->add(
            $startOffset,
            $endOffset,
            $replacement . ($lineCount > 0 ? str_repeat($this->nl, $lineCount) : ''),
        );
    }

    private function startsHyphenatedType(): bool
    {
        return $this->stream->rawPeek(1)?->text === '-'
            && TokenStream::isIdentifierLike($this->stream->rawPeek(2));
    }

    private static function mayContainClassLike(string $source): bool
    {
        return stripos($source, 'class') !== false
            || stripos($source, 'interface') !== false
            || stripos($source, 'trait') !== false
            || stripos($source, 'enum') !== false;
    }

    private static function isGenericOpenToken(?PhpToken $tok): bool
    {
        return $tok !== null
            && ($tok->text === '<' || ($tok->id === \T_IS_NOT_EQUAL && $tok->text === '<>'));
    }

    private function canStartShorthandGenericArrow(int $beforeIndex): bool
    {
        $prev = $this->previousSignificantToken($beforeIndex);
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

    private function isTypeAliasDeclarationStart(): bool
    {
        $second = $this->stream->peekSignificant(1);
        if ($second === null || ! TokenStream::isIdentifierLike($second)) {
            return false;
        }

        $third = $this->stream->peekSignificant(2);
        if ($third === null) {
            return false;
        }

        return $third->text === '=' || self::isGenericOpenToken($third);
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

    private static function isModifierToken(PhpToken $tok): bool
    {
        if (isset(self::MODIFIER_TOKENS[$tok->id])) {
            return true;
        }

        return (\defined('T_PUBLIC_SET') && $tok->id === \constant('T_PUBLIC_SET'))
            || (\defined('T_PROTECTED_SET') && $tok->id === \constant('T_PROTECTED_SET'))
            || (\defined('T_PRIVATE_SET') && $tok->id === \constant('T_PRIVATE_SET'));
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
        $prevIdx = $this->previousSignificantIndex($opIdx);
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

        $beforeIdx = $this->previousSignificantIndex($prevIdx);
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

                $prevIdx = $this->previousSignificantIndex($openIdx);
                $prevTok = $prevIdx !== null ? $stream->tokenAt($prevIdx) : null;
                if ($prevIdx !== null && $prevTok !== null) {
                    $prevBeforeIdx = $this->previousSignificantIndex($prevIdx);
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
                $prevIdx = $this->previousSignificantIndex($i);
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

    private function previousSignificantIndex(int $beforeIndex): ?int
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $this->stream->tokenAt($i);
            if ($tok !== null && ! TokenStream::isTrivia($tok)) {
                return $i;
            }
        }

        return null;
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
            $lineIndent = $this->extractLineIndent($targetOffset);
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

    private function extractLineIndent(int $offset): string
    {
        if ($offset <= 0) {
            return '';
        }

        $lineStart = $offset;
        while ($lineStart > 0 && $this->source[$lineStart - 1] !== "\n") {
            $lineStart--;
        }

        $indentEnd = $lineStart;
        while ($indentEnd < $offset && ($this->source[$indentEnd] === ' ' || $this->source[$indentEnd] === "\t")) {
            $indentEnd++;
        }

        return $indentEnd > $lineStart ? substr($this->source, $lineStart, $indentEnd - $lineStart) : '';
    }
}
