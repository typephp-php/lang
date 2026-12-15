<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\SourceMap;
use TypePHP\Lang\TranspileResult;

/**
 * Structural Phase 1 transpiler converting .tphp source into valid PHP 8.2+ with squished PHPDocs
 * and exact 1-to-1 line preservation.
 *
 * @phpstan-type FileClassMap array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}>
 *
 * @internal
 */
final class Transpiler
{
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

    public static function transpile(string $source, string $filePath = ''): string
    {
        if ($source === '') {
            return '';
        }

        $stream = TokenStream::fromSource($source, $filePath);
        $patches = new PatchSet();

        StrictTypesEnforcer::process($stream, $patches);

        /** @var list<string|DocblockTag> $fileHeaderTags */
        $fileHeaderTags = [];
        $namespace = '';
        /** @var array<string, string> $useImports */
        $useImports = [];
        /** @var array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}> $fileClasses */
        $fileClasses = HierarchySymbolScanner::extractClassesFromStream($stream);

        self::scanBlock(
            stream: $stream,
            patches: $patches,
            scopeKind: 'file',
            templates: [],
            aliasNativeTypes: [],
            enclosingHeaderTags: $fileHeaderTags,
            stopAtCloseBrace: false,
            namespace: $namespace,
            useImports: $useImports,
            fileClasses: $fileClasses,
        );

        return $patches->apply($source);
    }

    /**
     * Active diagnostic collector during tolerant transpilation (`null` in strict mode).
     *
     * @var list<TranspileError>|null
     */
    private static ?array $activeDiagnostics = null;

    private static bool $lspMode = false;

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
        $prevDiagnostics = self::$activeDiagnostics;
        $prevLspMode = self::$lspMode;
        self::$activeDiagnostics = $tolerant ? [] : null;
        self::$lspMode = $lspMode;

        try {
            if ($tolerant) {
                $strictPatchCp = $patches->checkpoint();

                try {
                    StrictTypesEnforcer::process($stream, $patches);
                } catch (TranspileError $e) {
                    $patches->rollback($strictPatchCp);
                    self::$activeDiagnostics[] = $e;
                }
            } else {
                StrictTypesEnforcer::process($stream, $patches);
            }

            /** @var list<string|DocblockTag> $fileHeaderTags */
            $fileHeaderTags = [];
            $namespace = '';
            /** @var array<string, string> $useImports */
            $useImports = [];
            /** @var FileClassMap $fileClasses */
            $fileClasses = HierarchySymbolScanner::extractClassesFromStream($stream);

            self::scanBlock(
                stream: $stream,
                patches: $patches,
                scopeKind: 'file',
                templates: [],
                aliasNativeTypes: [],
                enclosingHeaderTags: $fileHeaderTags,
                stopAtCloseBrace: false,
                namespace: $namespace,
                useImports: $useImports,
                fileClasses: $fileClasses,
            );

            $applied = $patches->applyWithSegments($source);
            $sourceMap = SourceMap::fromSegments($source, $applied['code'], $applied['segments'], $applied['relocations']);

            return new TranspileResult(
                code: $applied['code'],
                sourceMap: $sourceMap,
                diagnostics: self::$activeDiagnostics ?? [],
            );
        } finally {
            self::$activeDiagnostics = $prevDiagnostics;
            self::$lspMode = $prevLspMode;
        }
    }

    /**
     * Scans statements and declarations within a file/namespace, classlike, or callable body.
     *
     * @param 'file'|'classlike'|'callable'|'hook' $scopeKind
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param list<string|DocblockTag> $enclosingHeaderTags
     * @param array<string, true> $inheritedGenericArgTypes
     * @param array<string, string> $useImports
     * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}> $fileClasses
     * @param list<string> $classParents
     * @param array<string, list<bool>> $classMethodMap
     * @param array<string, 'untyped'|'mixed'> $classPropMap
     * @param bool $hasThisScope
     */
    private static function scanBlock(
        TokenStream $stream,
        PatchSet $patches,
        string $scopeKind,
        array $templates,
        array $aliasNativeTypes,
        array &$enclosingHeaderTags,
        bool $stopAtCloseBrace,
        array $inheritedGenericArgTypes = [],
        string &$namespace = '',
        array &$useImports = [],
        array &$fileClasses = [],
        array $classParents = [],
        array &$classMethodMap = [],
        array &$classPropMap = [],
        bool $hasThisScope = false,
    ): void {
        $nl = self::detectNewline($stream);
        $atStatementStart = true;
        $expectingCaseColon = false;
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

            if ($scopeKind === 'file' && $tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $namespace = $parsedNs;
                    $useImports = [];
                    $atStatementStart = true;

                    continue;
                }
            }

            if ($scopeKind === 'file' && $tok->id === \T_USE) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                HierarchySymbolScanner::consumeFileUseImports($stream, $useImports);
                $atStatementStart = true;

                continue;
            }

            // Track nested `{ ... }` (e.g. namespaces, if/while/try blocks, string interpolations)
            if (TokenStream::isOpenBrace($tok)) {
                $expectingCaseColon = false;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                self::scanBlock($stream, $patches, $scopeKind, $templates, $aliasNativeTypes, $enclosingHeaderTags, true, $inheritedGenericArgTypes, $namespace, $useImports, $fileClasses, $classParents, $classMethodMap, $classPropMap, $hasThisScope);
                $atStatementStart = true;

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                $expectingCaseColon = false;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                $atStatementStart = true;

                continue;
            }

            if ($tok->id === \T_CASE || $tok->id === \T_DEFAULT) {
                $expectingCaseColon = true;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                $atStatementStart = false;

                continue;
            }

            if ($tok->text === ':' && $expectingCaseColon) {
                $expectingCaseColon = false;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                $atStatementStart = true;

                continue;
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
            $stmtStreamCp = self::$activeDiagnostics !== null ? $stream->checkpoint() : null;
            $stmtPatchCp = self::$activeDiagnostics !== null ? $patches->checkpoint() : null;

            try {
                // Check `type Name = ...;` or `import type ...;` at statement start
                if ($atStatementStart && $tok->id === \T_STRING) {
                    $lower = strtolower($tok->text);
                    if ($lower === 'type' && self::isTypeAliasDeclarationStart($stream)) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        self::processTypeAlias($stream, $patches, $scopeKind, $templates, $aliasNativeTypes, $enclosingHeaderTags, $nl);
                        $atStatementStart = true;

                        continue;
                    }

                    if ($lower === 'import' && self::isImportTypeStart($stream)) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        self::processImportType($stream, $patches, $scopeKind, $aliasNativeTypes, $enclosingHeaderTags, $nl);
                        $atStatementStart = true;

                        continue;
                    }
                }

                // Inside class/trait/enum body: check `use TraitName<...>;` (not closure `use`)
                if ($atStatementStart && $scopeKind === 'classlike' && $tok->id === \T_USE) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    self::processTraitUse($stream, $patches, $templates, $aliasNativeTypes, $nl, $inheritedGenericArgTypes, $namespace, $useImports, $classParents);
                    $atStatementStart = true;

                    continue;
                }

                // Anonymous class (`new [readonly] class ...`)
                if ($tok->id === \T_NEW) {
                    $afterNew = $stream->peekSignificant(1);
                    if (
                        $afterNew !== null
                        && ($afterNew->id === \T_CLASS || ($afterNew->id === \T_READONLY && $stream->peekSignificant(2)?->id === \T_CLASS))
                    ) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        self::processAnonymousClass($stream, $patches, $templates, $aliasNativeTypes, $nl, $namespace, $useImports, $fileClasses);
                        $atStatementStart = false;

                        continue;
                    }
                }

                // Generic arrow function shorthand without `fn`: `<T>(T $x): T => $x`
                if (
                    $tok->text === '<'
                    && self::canStartShorthandGenericArrow($stream, $pendingAttrStartIdx ?? $stream->index())
                    && self::tryProcessShorthandGenericArrow(
                        $stream,
                        $patches,
                        $templates,
                        $aliasNativeTypes,
                        $enclosingHeaderTags,
                        $nl,
                        null,
                        null,
                        $pendingAttrStartIdx,
                        $pendingAttrStartOffset,
                        $hasThisScope,
                        $namespace,
                        $useImports,
                        $fileClasses,
                    )
                ) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $atStatementStart = false;

                    continue;
                }

                // `static <T>(T $x): T => $x`
                if (
                    $tok->id === \T_STATIC
                    && ! self::startsHyphenatedType($stream)
                    && $stream->peekSignificant(1)?->text === '<'
                    && self::canStartShorthandGenericArrow($stream, $pendingAttrStartIdx ?? $stream->index())
                ) {
                    $staticTok = $tok;
                    $staticIdx = $stream->index();
                    $cp = $stream->checkpoint();
                    $stream->advance(); // `static`
                    $stream->skipTrivia();
                    if (self::tryProcessShorthandGenericArrow(
                        $stream,
                        $patches,
                        $templates,
                        $aliasNativeTypes,
                        $enclosingHeaderTags,
                        $nl,
                        $staticTok,
                        $staticIdx,
                        $pendingAttrStartIdx,
                        $pendingAttrStartOffset,
                        false,
                        $namespace,
                        $useImports,
                        $fileClasses,
                    )) {
                        $pendingAttrStartIdx = null;
                        $pendingAttrStartOffset = null;
                        $atStatementStart = false;

                        continue;
                    }
                    $stream->rollback($cp);
                }

                // Check declaration starting with modifiers, classlike, function, const, or fn
                if (
                    ! self::startsHyphenatedType($stream)
                    && (self::isModifierToken($tok) || isset(self::CLASSLIKE_TOKENS[$tok->id]) || $tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_CONST)
                ) {
                    $attrIdx = $pendingAttrStartIdx;
                    $attrOffset = $pendingAttrStartOffset;
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;

                    if (self::tryProcessDeclaration($stream, $patches, $scopeKind, $templates, $aliasNativeTypes, $enclosingHeaderTags, $nl, $attrIdx, $attrOffset, $inheritedGenericArgTypes, $namespace, $useImports, $fileClasses, $classParents, $classMethodMap, $classPropMap, $hasThisScope)) {
                        $atStatementStart = true;

                        continue;
                    }
                }

                // Statement-level `$b = new Box<int>(1);` -> `/** @var Box<int> $b */ $b = new Box(1);`
                if (
                    $atStatementStart
                    && $scopeKind !== 'classlike'
                    && $tok->id === \T_VARIABLE
                    && self::tryProcessStatementVarNew($stream, $patches, $templates, $aliasNativeTypes, $nl)
                ) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $atStatementStart = false;

                    continue;
                }

                // Statement-level typed local declaration (`positive-int $x = 1;`, `Box<Dog> $b = emptyBox<Dog>();`)
                if (
                    $atStatementStart
                    && $scopeKind !== 'classlike'
                    && self::tryProcessTypedLocal($stream, $patches, $templates, $aliasNativeTypes, $nl)
                ) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $atStatementStart = false;

                    continue;
                }

                // Expression-level `new Box<T>(...)`, call-site `fn<T>(...)`, `$obj->m<T>(...)`, `Cls::m<T>(...)`, `$fn<T>(...)`, and turbofish rejection
                if (self::tryProcessExpressionToken($stream, $patches, $templates, $aliasNativeTypes, $nl, $hasThisScope)) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    $atStatementStart = false;

                    continue;
                }
            } catch (TranspileError $e) {
                if (self::$activeDiagnostics === null || $stmtStreamCp === null || $stmtPatchCp === null) {
                    throw $e;
                }

                $patches->rollback($stmtPatchCp);
                self::$activeDiagnostics[] = $e;
                $stream->rollback($stmtStreamCp);
                self::recoverFromError($stream, $stmtStartIdx);
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $expectingControlParen = false;
                $controlParenDepth = 0;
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
     * Scans the expression body of an arrow function (`=> expr`) using the arrow function's
     * template and alias scopes, stopping before any unmatched `,`, `;`, `)`, `]`, or `}`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param list<string|DocblockTag> $enclosingHeaderTags
     * @param array<string, string> $useImports
     * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}> $fileClasses
     */
    private static function scanArrowBody(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        array &$enclosingHeaderTags,
        string $nl,
        bool $hasThisScope = false,
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): void {
        $stream->skipTrivia();
        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            return;
        }
        $stream->advance(); // consume `=>`

        $parenDepth = 0;
        $bracketDepth = 0;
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

            if (TokenStream::isOpenBrace($tok)) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                $stream->advance();
                self::scanBlock($stream, $patches, 'callable', $templates, $aliasNativeTypes, $enclosingHeaderTags, true, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses, hasThisScope: $hasThisScope);

                continue;
            }

            if ($tok->id === \T_NEW) {
                $afterNew = $stream->peekSignificant(1);
                if (
                    $afterNew !== null
                    && ($afterNew->id === \T_CLASS || ($afterNew->id === \T_READONLY && $stream->peekSignificant(2)?->id === \T_CLASS))
                ) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;
                    self::processAnonymousClass($stream, $patches, $templates, $aliasNativeTypes, $nl, $namespace, $useImports, $fileClasses);

                    continue;
                }
            }

            if (
                $tok->text === '<'
                && self::canStartShorthandGenericArrow($stream, $pendingAttrStartIdx ?? $stream->index())
                && self::tryProcessShorthandGenericArrow(
                    $stream,
                    $patches,
                    $templates,
                    $aliasNativeTypes,
                    $enclosingHeaderTags,
                    $nl,
                    null,
                    null,
                    $pendingAttrStartIdx,
                    $pendingAttrStartOffset,
                    $hasThisScope,
                    $namespace,
                    $useImports,
                    $fileClasses,
                )
            ) {
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;

                continue;
            }

            if (
                $tok->id === \T_STATIC
                && ! self::startsHyphenatedType($stream)
                && $stream->peekSignificant(1)?->text === '<'
                && self::canStartShorthandGenericArrow($stream, $pendingAttrStartIdx ?? $stream->index())
            ) {
                $staticTok = $tok;
                $staticIdx = $stream->index();
                $cp = $stream->checkpoint();
                $stream->advance();
                $stream->skipTrivia();
                if (self::tryProcessShorthandGenericArrow(
                    $stream,
                    $patches,
                    $templates,
                    $aliasNativeTypes,
                    $enclosingHeaderTags,
                    $nl,
                    $staticTok,
                    $staticIdx,
                    $pendingAttrStartIdx,
                    $pendingAttrStartOffset,
                    false,
                    $namespace,
                    $useImports,
                    $fileClasses,
                )) {
                    $pendingAttrStartIdx = null;
                    $pendingAttrStartOffset = null;

                    continue;
                }
                $stream->rollback($cp);
            }

            if (($tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_STATIC) && ! self::startsHyphenatedType($stream)) {
                $attrIdx = $pendingAttrStartIdx;
                $attrOffset = $pendingAttrStartOffset;
                $pendingAttrStartIdx = null;
                $pendingAttrStartOffset = null;
                if (self::tryProcessDeclaration($stream, $patches, 'callable', $templates, $aliasNativeTypes, $enclosingHeaderTags, $nl, $attrIdx, $attrOffset, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses, hasThisScope: $hasThisScope)) {
                    continue;
                }
            }

            if (self::tryProcessExpressionToken($stream, $patches, $templates, $aliasNativeTypes, $nl, $hasThisScope)) {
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
     *
     * @param 'file'|'classlike'|'callable'|'hook' $scopeKind
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param list<string|DocblockTag> $enclosingHeaderTags
     * @param array<string, true> $inheritedGenericArgTypes
     * @param array<string, string> $useImports
     * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}> $fileClasses
     * @param list<string> $classParents
     * @param array<string, list<bool>> $classMethodMap
     * @param array<string, 'untyped'|'mixed'> $classPropMap
     * @param bool $hasThisScope
     */
    private static function tryProcessDeclaration(
        TokenStream $stream,
        PatchSet $patches,
        string $scopeKind,
        array $templates,
        array $aliasNativeTypes,
        array &$enclosingHeaderTags,
        string $nl,
        ?int $pendingAttrStartIdx = null,
        ?int $pendingAttrStartOffset = null,
        array $inheritedGenericArgTypes = [],
        string &$namespace = '',
        array &$useImports = [],
        array &$fileClasses = [],
        array $classParents = [],
        array &$classMethodMap = [],
        array &$classPropMap = [],
        bool $hasThisScope = false,
    ): bool {
        $startCp = $stream->checkpoint();
        $firstTokenIdx = $stream->index();
        $firstTok = $stream->current();
        if ($firstTok === null) {
            return false;
        }

        // Ignore `::class` (e.g. `User::class`)
        $prevSig = self::previousSignificantToken($stream, $firstTokenIdx);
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

            if (self::isModifierToken($curr) && ! self::startsHyphenatedType($stream)) {
                $hasModifiers = true;
                if ($curr->id === \T_STATIC) {
                    $isStatic = true;
                }
                $stream->advance();
                $stream->skipTrivia();

                // Handle PHP 8.4 `public(set)` / `protected(set)` / `private(set)`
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

        // 1. Class / Interface / Trait / Enum
        if (isset(self::CLASSLIKE_TOKENS[$targetTok->id]) && ! self::startsHyphenatedType($stream)) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            self::processClassLike($stream, $patches, $declStartOffset, $existingDoc, $templates, $aliasNativeTypes, $nl, $namespace, $useImports, $fileClasses);

            return true;
        }

        // 2. Named function, method, or closure (`function ...`)
        if ($targetTok->id === \T_FUNCTION) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            $nextSig = $stream->peekSignificant(1);
            $afterAmp = ($nextSig !== null && $nextSig->text === '&') ? $stream->peekSignificant(2) : $nextSig;
            $isClosure = $afterAmp !== null && ($afterAmp->text === '(' || self::isGenericOpenToken($afterAmp));

            if ($isClosure) {
                self::processClosure($stream, $patches, $declStartOffset, $existingDoc, $templates, $aliasNativeTypes, $nl, $isStatic ? false : $hasThisScope, $namespace, $useImports, $fileClasses);
            } else {
                self::processFunctionOrMethod(
                    $stream,
                    $patches,
                    $declStartOffset,
                    $existingDoc,
                    $scopeKind === 'classlike',
                    $isStatic,
                    $templates,
                    $aliasNativeTypes,
                    $nl,
                    $inheritedGenericArgTypes,
                    $classParents,
                    $fileClasses,
                    $classMethodMap,
                    $namespace,
                    $useImports,
                );
            }

            return true;
        }

        // 3. Arrow function (`[static] fn ... => ...`)
        if ($targetTok->id === \T_FN) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            self::processArrowFunction($stream, $patches, $declStartOffset, $existingDoc, $templates, $aliasNativeTypes, $enclosingHeaderTags, $nl, $isStatic ? false : $hasThisScope, $namespace, $useImports, $fileClasses);

            return true;
        }

        // 4. Class or global constant (`[modifiers] const [Type] NAME = ...`)
        if ($targetTok->id === \T_CONST) {
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            self::processConst($stream, $patches, $declStartOffset, $existingDoc, $scopeKind === 'classlike', $templates, $aliasNativeTypes, $nl);

            return true;
        }

        // 5. Class property (`public|protected|private|var|readonly|static Type $prop ...`)
        if ($hasModifiers && $scopeKind === 'classlike') {
            if ($targetTok->id === \T_VARIABLE) {
                // Untyped property (`public $x`)
                $classPropMap[ltrim($targetTok->text, '$')] = 'untyped';

                return false;
            }

            // `static::foo()` -> not a property declaration
            if ($isStatic && $targetTok->id === \T_DOUBLE_COLON) {
                $stream->rollback($startCp);

                return false;
            }

            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);
            if (self::tryProcessTypedProperty($stream, $patches, $declStartOffset, $existingDoc, $templates, $aliasNativeTypes, $nl, $classParents, $fileClasses, $classPropMap, $hasThisScope, $namespace, $useImports)) {
                return true;
            }
        }

        $stream->rollback($startCp);

        return false;
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     * @param array<string, string> $useImports
     * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}> $fileClasses
     */
    private static function processClassLike(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $outerTemplates,
        array $outerAliases,
        string $nl,
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): void {
        $stream->advance(); // `class` / `interface` / `trait` / `enum`
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $classFqcn = $namespace !== '' ? $namespace . '\\' . $nameTok->text : $nameTok->text;
        $stream->advance(); // class name

        /** @var list<string|DocblockTag> $headerTags */
        $headerTags = [];
        $classTemplates = $outerTemplates;
        /** @var array<string, true> $inheritedGenericArgTypes */
        $inheritedGenericArgTypes = [];
        /** @var list<string> $classParents */
        $classParents = [];
        /** @var array<string, list<bool>> $classMethods */
        $classMethods = [];
        /** @var array<string, 'untyped'|'mixed'> $classProps */
        $classProps = [];

        // Parse optional class template declarations: `<covariant T of Animal = Dog>`
        if (self::isGenericOpenToken($stream->rawPeek())) {
            $tpl = self::parseTemplateDeclarationList($stream, $patches, $classTemplates, $outerAliases, $nl);
            foreach ($tpl['tags'] as $tag) {
                $headerTags[] = $tag;
            }
        }

        // Parse optional backed enum `: int` / `: string`
        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();
            if ($stream->current() !== null) {
                $stream->advance();
            }
        }

        // Parse optional `extends` and `implements` generic lists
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
                    $classParents[] = HierarchySymbolScanner::resolveName($parentName, $namespace, $useImports);
                    $stream->advance();

                    if (self::isGenericOpenToken($stream->rawPeek())) {
                        $genStart = $stream->currentOffset();
                        $gen = TypeParser::parseGenericArgumentList($stream, $classTemplates, $outerAliases, allowVariance: false);
                        self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
                        $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
                        $tagPrefix = $tagKind . ' ' . $parentName;
                        $headerTags[] = new DocblockTag($tagPrefix . $argsSpan, [[
                            'srcStart' => $genStart,
                            'srcEnd' => $gen['endOffset'],
                            'tagRelStart' => \strlen($tagPrefix),
                            'tagRelEnd' => \strlen($tagPrefix) + \strlen($argsSpan),
                        ]]);
                        self::recordInheritedGenericArgTypes($gen['phpDocArgs'], $inheritedGenericArgTypes);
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

        // Pre-scan direct `type` / `import type` aliases inside the class body so forward-referenced
        // methods/properties still know their lowered native types
        $classAliasNatives = $outerAliases;
        $stream->skipTrivia();
        $openBrace = $stream->current();
        if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
            $bodyCp = $stream->checkpoint();
            $classAliasNatives = self::prescanScopeAliasNatives($stream, $classTemplates, $classAliasNatives);
            $stream->rollback($bodyCp);

            $stream->advance(); // consume `{`
            self::scanBlock(
                stream: $stream,
                patches: $patches,
                scopeKind: 'classlike',
                templates: $classTemplates,
                aliasNativeTypes: $classAliasNatives,
                enclosingHeaderTags: $headerTags,
                stopAtCloseBrace: true,
                inheritedGenericArgTypes: $inheritedGenericArgTypes,
                namespace: $namespace,
                useImports: $useImports,
                fileClasses: $fileClasses,
                classParents: $classParents,
                classMethodMap: $classMethods,
                classPropMap: $classProps,
                hasThisScope: false,
            );
        }

        $lowerFqcn = strtolower($classFqcn);
        $existingMeta = $fileClasses[$lowerFqcn] ?? null;
        $mergedProps = $existingMeta !== null
            ? [...$existingMeta['invariantProps'], ...$classProps]
            : $classProps;

        $fileClasses[$lowerFqcn] = [
            'parents' => $classParents,
            'methods' => $classMethods,
            'invariantProps' => $mergedProps,
            'inheritedGenericArgs' => $inheritedGenericArgTypes,
        ];

        self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, $headerTags, $nl);
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     */
    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     * @param array<string, string> $useImports
     * @param FileClassMap $fileClasses
     */
    private static function processAnonymousClass(
        TokenStream $stream,
        PatchSet $patches,
        array $outerTemplates,
        array $outerAliases,
        string $nl,
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): void {
        $newTok = $stream->current();
        if ($newTok === null) {
            return;
        }

        $declOffset = $newTok->pos;
        $existingDoc = $stream->findPrecedingDocblock($stream->index());

        $stream->advance(); // `new`
        $stream->skipTrivia();

        if ($stream->currentId() === \T_READONLY) {
            $stream->advance();
            $stream->skipTrivia();
        }

        if ($stream->currentId() !== \T_CLASS) {
            return;
        }
        $stream->advance(); // `class`
        $stream->skipTrivia();

        if ($stream->currentText() === '(') {
            $stream->skipBalanced('(', ')');
        }

        /** @var list<string|DocblockTag> $headerTags */
        $headerTags = [];
        /** @var array<string, true> $inheritedGenericArgTypes */
        $inheritedGenericArgTypes = [];
        /** @var list<string> $classParents */
        $classParents = [];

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
                    $classParents[] = HierarchySymbolScanner::resolveName($parentName, $namespace, $useImports);
                    $stream->advance();

                    if (self::isGenericOpenToken($stream->rawPeek())) {
                        $genStart = $stream->currentOffset();
                        $gen = TypeParser::parseGenericArgumentList($stream, $outerTemplates, $outerAliases, allowVariance: false);
                        self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
                        $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
                        $tagPrefix = $tagKind . ' ' . $parentName;
                        $headerTags[] = new DocblockTag($tagPrefix . $argsSpan, [[
                            'srcStart' => $genStart,
                            'srcEnd' => $gen['endOffset'],
                            'tagRelStart' => \strlen($tagPrefix),
                            'tagRelEnd' => \strlen($tagPrefix) + \strlen($argsSpan),
                        ]]);
                        self::recordInheritedGenericArgTypes($gen['phpDocArgs'], $inheritedGenericArgTypes);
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
            $classAliases = self::prescanScopeAliasNatives($stream, $outerTemplates, $outerAliases);
            $stream->rollback($bodyCp);

            $stream->advance(); // `{`
            self::scanBlock(
                stream: $stream,
                patches: $patches,
                scopeKind: 'classlike',
                templates: $outerTemplates,
                aliasNativeTypes: $classAliases,
                enclosingHeaderTags: $headerTags,
                stopAtCloseBrace: true,
                inheritedGenericArgTypes: $inheritedGenericArgTypes,
                namespace: $namespace,
                useImports: $useImports,
                fileClasses: $fileClasses,
                classParents: $classParents,
            );
        }

        self::addDocblock($stream, $patches, $declOffset, $existingDoc, $headerTags, $nl);
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param array<string, true> $inheritedGenericArgTypes
     * @param array<string, string> $useImports
     * @param list<string> $classParents
     */
    private static function processTraitUse(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
        array &$inheritedGenericArgTypes,
        string $namespace = '',
        array $useImports = [],
        array &$classParents = [],
    ): void {
        $useTok = $stream->current();
        if ($useTok === null) {
            return;
        }

        $useIdx = $stream->index();
        $existingDoc = $stream->findPrecedingDocblock($useIdx);
        $stream->advance(); // `use`

        /** @var list<string|DocblockTag> $useTags */
        $useTags = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $traitTok = $stream->current();
            if ($traitTok === null || ! TokenStream::isNameToken($traitTok)) {
                break;
            }

            $traitName = $traitTok->text;
            $classParents[] = HierarchySymbolScanner::resolveName($traitName, $namespace, $useImports);
            $stream->advance();

            if (self::isGenericOpenToken($stream->rawPeek())) {
                $genStart = $stream->currentOffset();
                $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, allowVariance: false);
                self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
                $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
                $tagPrefix = '@use ' . $traitName;
                $useTags[] = new DocblockTag($tagPrefix . $argsSpan, [[
                    'srcStart' => $genStart,
                    'srcEnd' => $gen['endOffset'],
                    'tagRelStart' => \strlen($tagPrefix),
                    'tagRelEnd' => \strlen($tagPrefix) + \strlen($argsSpan),
                ]]);
                self::recordInheritedGenericArgTypes($gen['phpDocArgs'], $inheritedGenericArgTypes);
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

        self::addDocblock($stream, $patches, $useTok->pos, $existingDoc, $useTags, $nl);
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     * @param array<string, string> $useImports
     * @param array<string, true> $inheritedGenericArgTypes
     * @param list<string> $classParents
     * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}> $fileClasses
     * @param array<string, list<bool>> $classMethodMap
     */
    private static function processFunctionOrMethod(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        bool $isMethod,
        bool $isStatic,
        array $outerTemplates,
        array $outerAliases,
        string $nl,
        array $inheritedGenericArgTypes = [],
        array $classParents = [],
        array &$fileClasses = [],
        array &$classMethodMap = [],
        string $namespace = '',
        array $useImports = [],
    ): void {
        $stream->advance(); // `function`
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
        $stream->advance(); // function/method name

        /** @var list<string|DocblockTag> $headerTags */
        $headerTags = [];
        $fnTemplates = $outerTemplates;

        if (self::isGenericOpenToken($stream->rawPeek())) {
            $tpl = self::parseTemplateDeclarationList($stream, $patches, $fnTemplates, $outerAliases, $nl, allowVariance: false);
            foreach ($tpl['tags'] as $tag) {
                $headerTags[] = $tag;
            }
        }

        // Pre-scan aliases declared inside this function/method body so its own params/return can lower them
        $fnAliases = self::prescanCallableBodyAliases($stream, $fnTemplates, $outerAliases);

        /** @var array<int, true> $erasedParamIndices */
        $erasedParamIndices = [];
        $hasUnresolvedAncestor = false;
        /** @var array<string, true> $fallbackGenericArgs */
        $fallbackGenericArgs = $inheritedGenericArgTypes;

        if ($isMethod && strtolower($methodName) !== '__construct' && $classParents !== []) {
            $overrideInfo = HierarchySymbolScanner::resolveMethodOverrides(
                $classParents,
                strtolower($methodName),
                $fileClasses,
            );
            $erasedParamIndices = $overrideInfo['erasedIndices'];
            $hasUnresolvedAncestor = $overrideInfo['hasUnresolvedAncestor'];
            foreach ($overrideInfo['fallbackGenericArgs'] as $argName => $_) {
                $fallbackGenericArgs[$argName] = true;
            }
        }

        // For non-constructor methods on classes with generic `extends`/`implements`, erase specialized
        // parameter types to `mixed` natively (+ `@param` PHPDoc) so PHP's contravariant signature check passes.
        $paramTemplates = ($isMethod && strtolower($methodName) !== '__construct' && $hasUnresolvedAncestor && $fallbackGenericArgs !== [])
            ? [...$fnTemplates, ...$fallbackGenericArgs]
            : $fnTemplates;

        /** @var list<bool> $paramMixedFlags */
        $paramMixedFlags = [];
        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            $paramTags = self::processParameterList($stream, $patches, $paramTemplates, $fnAliases, $nl, $erasedParamIndices, $paramMixedFlags, $namespace, $useImports, $fileClasses);
            foreach ($paramTags as $tag) {
                $headerTags[] = $tag;
            }
        }

        if ($isMethod) {
            $classMethodMap[strtolower($methodName)] = $paramMixedFlags;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $retTag = self::processReturnType($stream, $patches, $fnTemplates, $fnAliases, $nl);
            if ($retTag !== null) {
                $headerTags[] = $retTag;
            }
        }

        // Optional `mutates` typestate clause
        $stream->skipTrivia();
        $mutatesTok = $stream->current();
        if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
            $selfOutTag = self::processMutatesClause($stream, $patches, $isMethod && ! $isStatic, $fnTemplates, $fnAliases, $mutatesTok->line, $nl);
            $headerTags[] = $selfOutTag;
        }

        $stream->skipTrivia();
        $afterSig = $stream->current();
        if ($afterSig !== null && TokenStream::isOpenBrace($afterSig)) {
            $stream->advance(); // `{`
            self::scanBlock(
                stream: $stream,
                patches: $patches,
                scopeKind: 'callable',
                templates: $fnTemplates,
                aliasNativeTypes: $fnAliases,
                enclosingHeaderTags: $headerTags,
                stopAtCloseBrace: true,
                hasThisScope: $isMethod && ! $isStatic,
                namespace: $namespace,
                useImports: $useImports,
                fileClasses: $fileClasses,
            );
        } elseif ($afterSig !== null && $afterSig->text === ';') {
            $stream->advance();
        }

        self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, $headerTags, $nl);
    }

    /**
     * Records type identifiers from `extends`/`implements`/`use` generic arguments so overriding
     * method parameters erase them to `mixed` natively while preserving `@param` contracts.
     *
     * @param list<string> $phpDocArgs
     * @param array<string, true> $inheritedGenericArgTypes
     */
    private static function recordInheritedGenericArgTypes(array $phpDocArgs, array &$inheritedGenericArgTypes): void
    {
        foreach ($phpDocArgs as $arg) {
            $trimmed = ltrim($arg, "? \t");
            $pos = strcspn($trimmed, "<{[|& \t");
            $baseName = substr($trimmed, 0, $pos);
            if ($baseName === '' || $baseName === '*') {
                continue;
            }

            $inheritedGenericArgTypes[$baseName] = true;
            $shortPos = strrpos($baseName, '\\');
            if ($shortPos !== false) {
                $inheritedGenericArgTypes[substr($baseName, $shortPos + 1)] = true;
            }

            [$loweredNative] = NativeTypeLowerer::lowerIdentifier($baseName);
            if ($loweredNative !== 'mixed' && ! str_contains($loweredNative, '|') && ! str_contains($loweredNative, '&')) {
                $inheritedGenericArgTypes[$loweredNative] = true;
            }
        }
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     * @param array<string, string> $useImports
     * @param FileClassMap $fileClasses
     */
    private static function processClosure(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $outerTemplates,
        array $outerAliases,
        string $nl,
        bool $hasThisScope = false,
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): void {
        $stream->advance(); // `function`
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        /** @var list<string|DocblockTag> $headerTags */
        $headerTags = [];
        $fnTemplates = $outerTemplates;

        if (self::isGenericOpenToken($stream->current())) {
            $tpl = self::parseTemplateDeclarationList($stream, $patches, $fnTemplates, $outerAliases, $nl, allowVariance: false);
            foreach ($tpl['tags'] as $tag) {
                $headerTags[] = $tag;
            }
        }

        $fnAliases = self::prescanCallableBodyAliases($stream, $fnTemplates, $outerAliases);

        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            foreach (self::processParameterList($stream, $patches, $fnTemplates, $fnAliases, $nl, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses) as $tag) {
                $headerTags[] = $tag;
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
            $retTag = self::processReturnType($stream, $patches, $fnTemplates, $fnAliases, $nl);
            if ($retTag !== null) {
                $headerTags[] = $retTag;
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
            $stream->advance(); // `{`
            self::scanBlock(
                stream: $stream,
                patches: $patches,
                scopeKind: 'callable',
                templates: $fnTemplates,
                aliasNativeTypes: $fnAliases,
                enclosingHeaderTags: $headerTags,
                stopAtCloseBrace: true,
                hasThisScope: $hasThisScope,
                namespace: $namespace,
                useImports: $useImports,
                fileClasses: $fileClasses,
            );
        }

        self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, $headerTags, $nl);
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     * @param list<string|DocblockTag> $enclosingHeaderTags
     * @param array<string, string> $useImports
     * @param FileClassMap $fileClasses
     */
    private static function processArrowFunction(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $outerTemplates,
        array $outerAliases,
        array &$enclosingHeaderTags,
        string $nl,
        bool $hasThisScope = false,
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): void {
        $stream->advance(); // `fn`
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        /** @var list<string|DocblockTag> $headerTags */
        $headerTags = [];
        $fnTemplates = $outerTemplates;

        if (self::isGenericOpenToken($stream->current())) {
            $tpl = self::parseTemplateDeclarationList($stream, $patches, $fnTemplates, $outerAliases, $nl, allowVariance: false);
            foreach ($tpl['tags'] as $tag) {
                $headerTags[] = $tag;
            }
        }

        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            foreach (self::processParameterList($stream, $patches, $fnTemplates, $outerAliases, $nl, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses) as $tag) {
                $headerTags[] = $tag;
            }
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $retTag = self::processReturnType($stream, $patches, $fnTemplates, $outerAliases, $nl);
            if ($retTag !== null) {
                $headerTags[] = $retTag;
            }
        }

        $stream->skipTrivia();
        $mutatesTok = $stream->current();
        if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
            throw new TranspileError('`mutates` is only allowed on non-static instance methods', $stream->sourceFile(), $mutatesTok->line);
        }

        self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, $headerTags, $nl);

        self::scanArrowBody($stream, $patches, $fnTemplates, $outerAliases, $enclosingHeaderTags, $nl, hasThisScope: $hasThisScope, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses);
    }

    /**
     * Parses shorthand `<T>(T $x): T => $x` (with optional preceding `static` token)
     * and emits `/** ... * / fn ... => $x`.
     *
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     * @param list<string|DocblockTag> $enclosingHeaderTags
     * @param array<string, string> $useImports
     * @param FileClassMap $fileClasses
     */
    private static function tryProcessShorthandGenericArrow(
        TokenStream $stream,
        PatchSet $patches,
        array $outerTemplates,
        array $outerAliases,
        array &$enclosingHeaderTags,
        string $nl,
        ?PhpToken $staticTok = null,
        ?int $staticIdx = null,
        ?int $pendingAttrStartIdx = null,
        ?int $pendingAttrStartOffset = null,
        bool $hasThisScope = false,
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): bool {
        $cp = $stream->checkpoint();
        $openIdx = $stream->index();
        $openTok = $stream->current();
        if ($openTok === null || $openTok->text !== '<') {
            return false;
        }

        $fnTemplates = $outerTemplates;
        $tempPatches = new PatchSet();

        try {
            $tpl = self::parseTemplateDeclarationList($stream, $tempPatches, $fnTemplates, $outerAliases, $nl, allowVariance: false);
        } catch (TranspileError) {
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $stream->rollback($cp);

            return false;
        }

        $paramStartCp = $stream->checkpoint();
        if (! $stream->skipBalanced('(', ')')) {
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();

            try {
                $retTest = TypeParser::parse($stream, $fnTemplates, $outerAliases, false, true);
            } catch (TranspileError) {
                $stream->rollback($cp);

                return false;
            }
            if ($retTest === null) {
                $stream->rollback($cp);

                return false;
            }
            $stream->skipTrivia();
        }

        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            $stream->rollback($cp);

            return false;
        }

        // Committed as shorthand generic arrow function: rewind to `(` and emit cleanly
        $stream->rollback($paramStartCp);

        $headerTags = $tpl['tags'];
        foreach (self::processParameterList($stream, $patches, $fnTemplates, $outerAliases, $nl, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses) as $tag) {
            $headerTags[] = $tag;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $retTag = self::processReturnType($stream, $patches, $fnTemplates, $outerAliases, $nl);
            if ($retTag !== null) {
                $headerTags[] = $retTag;
            }
        }

        $docSearchIdx = $pendingAttrStartIdx ?? ($staticIdx ?? $openIdx);
        $declOffset = $pendingAttrStartOffset ?? ($staticTok !== null ? $staticTok->pos : $openTok->pos);
        $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);

        self::addDocblock($stream, $patches, $declOffset, $existingDoc, $headerTags, $nl);
        self::replacePreservingLines($stream, $patches, $openTok->pos, $tpl['endOffset'], 'fn ', $nl);

        self::scanArrowBody($stream, $patches, $fnTemplates, $outerAliases, $enclosingHeaderTags, $nl, hasThisScope: $hasThisScope, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses);

        return true;
    }

    /**
     * Parses `<[covariant|contravariant] T [of Bound] [= Default], ...>`, patches `<...>` away,
     * and populates `$templates` with newly declared template parameter names.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{tags: list<DocblockTag>, endOffset: int}
     *
     * @throws TranspileError
     */
    private static function parseTemplateDeclarationList(
        TokenStream $stream,
        PatchSet $patches,
        array &$templates,
        array $aliasNativeTypes,
        string $nl,
        bool $allowVariance = true,
    ): array {
        $openTok = $stream->current();
        if ($openTok !== null && $openTok->id === \T_IS_NOT_EQUAL && $openTok->text === '<>') {
            throw new TranspileError('Generic template declaration `<>` cannot be empty', $stream->sourceFile(), $openTok->line);
        }
        if ($openTok === null || $openTok->text !== '<') {
            throw new TranspileError('Expected `<` to start generic template declaration', $stream->sourceFile(), $stream->currentLine());
        }

        $openLine = $openTok->line;
        $startOffset = $openTok->pos;
        $stream->advance(); // `<`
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

            if ($tok === null || ! TokenStream::isIdentifierLike($tok)) {
                throw new TranspileError('Expected template parameter name inside `<...>`', $stream->sourceFile(), $stream->currentLine());
            }

            $tName = $tok->text;
            $nameStart = $tok->pos;
            $nameEnd = $tok->pos + \strlen($tName);
            $templates[$tName] = true;
            $stream->advance();
            $stream->skipTrivia();

            // Check accidental `:` upper bound (`<T: int>`)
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
                $stream->advance(); // `of`
                $stream->skipTrivia();
                $boundExpr = TypeParser::parse($stream, $templates, $aliasNativeTypes);
                if ($boundExpr === null) {
                    throw new TranspileError("Expected bound type after `{$tName} of`", $stream->sourceFile(), $stream->currentLine());
                }
                $boundDoc = $boundExpr->phpDocType;
                $boundStart = $boundExpr->startOffset;
                $boundEnd = $boundExpr->endOffset;
                $stream->skipTrivia();
            }

            $defaultDoc = null;
            $defaultStart = null;
            $defaultEnd = null;
            if ($stream->currentText() === '=') {
                $stream->advance(); // `=`
                $stream->skipTrivia();
                $defaultExpr = TypeParser::parse($stream, $templates, $aliasNativeTypes);
                if ($defaultExpr === null) {
                    throw new TranspileError("Expected default type after `{$tName} =`", $stream->sourceFile(), $stream->currentLine());
                }
                $defaultDoc = $defaultExpr->phpDocType;
                $defaultStart = $defaultExpr->startOffset;
                $defaultEnd = $defaultExpr->endOffset;
                $stream->skipTrivia();
            }

            $parsedEntries[] = [
                'tagName' => $tagName,
                'name' => $tName,
                'nameStart' => $nameStart,
                'nameEnd' => $nameEnd,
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
        self::replacePreservingLines($stream, $patches, $startOffset, $endOffset, '', $nl);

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
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param array<string, string> $useImports
     * @param FileClassMap $fileClasses
     * @param array<int, true> $erasedParamIndices
     * @param list<bool> $paramMixedFlags
     *
     * @return list<string|DocblockTag>
     *
     * @throws TranspileError
     */
    private static function processParameterList(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
        array $erasedParamIndices = [],
        array &$paramMixedFlags = [],
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): array {
        $openLine = $stream->currentLine();
        $stream->advance(); // `(`
        $stream->skipTrivia();

        /** @var list<string> $tags */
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

            // Skip optional promoted property visibility / readonly / final / abstract modifiers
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

            // Optional `out` prefix for `@param-out`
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
                    $stream->advance(); // `out`
                    $stream->skipTrivia();
                    self::replacePreservingLines($stream, $patches, $outStart, $stream->currentOffset(), '', $nl);
                }
            }

            // Parse parameter type if present (next token isn't `&`, `...`, or `$var`)
            $paramType = null;
            $curr = $stream->current();
            if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                $paramType = TypeParser::parse($stream, $templates, $aliasNativeTypes, isProperty: $isPromoted, isReturn: false);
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
                $stream->advance();
            }

            $forceEraseToMixed = isset($erasedParamIndices[$paramIndex]);

            if ($paramType !== null) {
                $emittedNative = $paramType->nativePhpType;
                if ($isOut || $forceEraseToMixed) {
                    $emittedNative = 'mixed';
                    if ($paramType->nativePhpType !== 'mixed') {
                        self::replacePreservingLines($stream, $patches, $paramType->startOffset, $paramType->endOffset, 'mixed', $nl);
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
                        self::replacePreservingLines($stream, $patches, $paramType->startOffset, $paramType->endOffset, $paramType->nativePhpType, $nl);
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
                }
                $paramMixedFlags[] = ($emittedNative === 'mixed');
            } elseif ($varName !== null) {
                $paramMixedFlags[] = true; // untyped parameter
            }
            $paramIndex++;

            // Skip optional `= default_expr` and PHP 8.4 promoted property hooks `{ ... }` up to `,` or `)`
            self::skipToParamEnd($stream, $patches, $templates, $aliasNativeTypes, $nl, $isPromoted, $namespace, $useImports, $fileClasses);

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
        $stream->advance(); // `)`

        return $tags;
    }

    /**
     * Parses `: ReturnType` after a parameter list, lowering rich types to native PHP.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function processReturnType(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
    ): ?DocblockTag {
        $stream->advance(); // `:`
        $stream->skipTrivia();

        $retType = TypeParser::parse($stream, $templates, $aliasNativeTypes, isProperty: false, isReturn: true);
        if ($retType === null) {
            throw new TranspileError('Expected return type after `:`', $stream->sourceFile(), $stream->currentLine());
        }

        if (! $retType->isRich) {
            return null;
        }

        if ($retType->nativePhpType !== $retType->phpDocType) {
            self::replacePreservingLines($stream, $patches, $retType->startOffset, $retType->endOffset, $retType->nativePhpType, $nl);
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
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @throws TranspileError
     */
    private static function processMutatesClause(
        TokenStream $stream,
        PatchSet $patches,
        bool $isAllowed,
        array $templates,
        array $aliasNativeTypes,
        int $mutatesLine,
        string $nl,
    ): DocblockTag {
        if (! $isAllowed) {
            throw new TranspileError('`mutates` is only allowed on non-static instance methods', $stream->sourceFile(), $mutatesLine);
        }

        // Remove preceding horizontal whitespace + `mutates ...` cleanly
        $stripStart = $stream->currentOffset();
        $prevTok = $stream->rawPeek(-1);
        if ($prevTok !== null && $prevTok->id === \T_WHITESPACE && ! str_contains($prevTok->text, "\n")) {
            $stripStart = $prevTok->pos;
        }

        $stream->advance(); // `mutates`
        $stream->skipTrivia();

        if (self::isGenericOpenToken($stream->current())) {
            $genStart = $stream->currentOffset();
            $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, allowVariance: false);
            self::replacePreservingLines($stream, $patches, $stripStart, $gen['endOffset'], '', $nl);

            $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
            $selfPrefix = '@self-out self';

            return new DocblockTag($selfPrefix . $argsSpan, [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'tagRelStart' => \strlen($selfPrefix),
                'tagRelEnd' => \strlen($selfPrefix) + \strlen($argsSpan),
            ]]);
        }

        $expr = TypeParser::parse($stream, $templates, $aliasNativeTypes, isProperty: false, isReturn: true);
        if ($expr === null) {
            throw new TranspileError('Expected `<...>` or type expression after `mutates`', $stream->sourceFile(), $mutatesLine);
        }

        self::replacePreservingLines($stream, $patches, $stripStart, $expr->endOffset, '', $nl);

        return new DocblockTag('@self-out ' . $expr->phpDocType, [[
            'srcStart' => $expr->startOffset,
            'srcEnd' => $expr->endOffset,
            'tagRelStart' => 10,
            'tagRelEnd' => 10 + \strlen($expr->phpDocType),
        ]]);
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param array<string, string> $useImports
     * @param list<string> $classParents
     * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>, invariantProps: array<string, 'untyped'|'mixed'>, inheritedGenericArgs: array<string, true>}> $fileClasses
     * @param array<string, 'untyped'|'mixed'> $classPropMap
     */
    private static function tryProcessTypedProperty(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
        array $classParents = [],
        array &$fileClasses = [],
        array &$classPropMap = [],
        bool $hasThisScope = false,
        string $namespace = '',
        array $useImports = [],
    ): bool {
        $propType = TypeParser::parse($stream, $templates, $aliasNativeTypes, isProperty: true, isReturn: false);
        if ($propType === null) {
            return false;
        }

        $stream->skipTrivia();
        $firstVarTok = $stream->current();
        if ($firstVarTok === null || $firstVarTok->id !== \T_VARIABLE) {
            return false;
        }

        /** @var list<string> $propNames */
        $propNames = [ltrim($firstVarTok->text, '$')];

        $propInvariance = $classParents !== []
            ? HierarchySymbolScanner::resolvePropertyInvariance($classParents, $propNames[0], $fileClasses)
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
            self::replacePreservingLines($stream, $patches, $propType->startOffset, $firstVarTok->pos, '', $nl);
            self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, [$varTag], $nl);
        } elseif ($propInvariance === 'mixed' || $propType->isRich) {
            if ($emittedNative !== $propType->phpDocType) {
                self::replacePreservingLines($stream, $patches, $propType->startOffset, $propType->endOffset, $emittedNative, $nl);
            }
            if ($propInvariance === 'mixed' && $propType->phpDocType !== 'mixed') {
                self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, [$varTag], $nl);
            } elseif ($propType->isRich) {
                self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, [$varTag], $nl);
            }
        }

        $seenEquals = false;
        $hasHooks = false;
        $hasSetHook = false;

        // Advance past property name and optional `, $other` / `= default;` / PHP 8.4 `{ hooks }`
        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }
            if ($t->text === ';') {
                $stream->advance();

                break;
            }
            if ($t->text === '=' && ! $seenEquals) {
                $seenEquals = true;
                $stream->advance();

                continue;
            }
            if (! $seenEquals && $t->text === ',' && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
                $stream->advance(); // `,`
                $stream->skipTrivia();
                $nextVar = $stream->current();
                if ($nextVar !== null && $nextVar->id === \T_VARIABLE) {
                    $propNames[] = ltrim($nextVar->text, '$');
                    $stream->advance();
                }

                continue;
            }
            if ($t->id === \ord('{') && ! $seenEquals) {
                $hasHooks = true;
                self::processPropertyHooks($stream, $patches, $templates, $aliasNativeTypes, $nl, $propInvariance !== null, $hasSetHook, $namespace, $useImports, $fileClasses);

                break;
            }
            if ($seenEquals) {
                if ($t->id === \T_NEW) {
                    $afterNew = $stream->peekSignificant(1);
                    if (
                        $afterNew !== null
                        && ($afterNew->id === \T_CLASS || ($afterNew->id === \T_READONLY && $stream->peekSignificant(2)?->id === \T_CLASS))
                    ) {
                        self::processAnonymousClass($stream, $patches, $templates, $aliasNativeTypes, $nl, $namespace, $useImports, $fileClasses);

                        continue;
                    }
                }
                /** @var list<string> $dummyHookTags */
                $dummyHookTags = [];
                if (
                    ($t->id === \T_FUNCTION || $t->id === \T_FN || ($t->id === \T_STATIC && ! self::startsHyphenatedType($stream)))
                    && self::tryProcessDeclaration($stream, $patches, 'callable', $templates, $aliasNativeTypes, $dummyHookTags, $nl, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses)
                ) {
                    continue;
                }
                if (self::tryProcessExpressionToken($stream, $patches, $templates, $aliasNativeTypes, $nl, $hasThisScope)) {
                    continue;
                }
                if ($t->id === \ord('{')) {
                    $hasHooks = true;
                    self::processPropertyHooks($stream, $patches, $templates, $aliasNativeTypes, $nl, $propInvariance !== null, $hasSetHook, $namespace, $useImports, $fileClasses);

                    break;
                }
                if (TokenStream::isOpenBrace($t)) {
                    $stream->advance();
                    self::scanBlock($stream, $patches, 'callable', $templates, $aliasNativeTypes, $dummyHookTags, true, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses);

                    continue;
                }
            }
            $stream->advance();
        }

        if ($emittedNative === '') {
            foreach ($propNames as $pName) {
                $classPropMap[$pName] = 'untyped';
            }
        } elseif ($emittedNative === 'mixed' && (! $hasHooks || $hasSetHook)) {
            foreach ($propNames as $pName) {
                $classPropMap[$pName] = 'mixed';
            }
        }

        return true;
    }

    /**
     * Scans PHP 8.4 property hooks `{ get { ... } set(Type $v) { ... } }` and interface hooks `{ get; set; }`.
     * Emits `@param` on `set(...)` parameters when lowered or rich, and preserves 1-to-1 line numbers.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param array<string, string> $useImports
     * @param FileClassMap $fileClasses
     */
    private static function processPropertyHooks(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
        bool $forceEraseSetToMixed = false,
        bool &$hasSetHook = false,
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): void {
        $stream->advance(); // consume `{`
        /** @var list<string> $hookTags */
        $hookTags = [];
        $hookStartIdx = null;
        $hookStartOffset = null;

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

                $stream->advance(); // `get` / `set`
                $stream->skipTrivia();

                if ($stream->currentText() === '(') {
                    $erasedIndices = ($isSet && $forceEraseSetToMixed) ? [0 => true] : [];
                    /** @var list<bool> $paramMixedFlags */
                    $paramMixedFlags = [];
                    $paramTags = self::processParameterList(
                        $stream,
                        $patches,
                        $templates,
                        $aliasNativeTypes,
                        $nl,
                        $erasedIndices,
                        $paramMixedFlags,
                        namespace: $namespace,
                        useImports: $useImports,
                        fileClasses: $fileClasses,
                    );
                    if ($paramTags !== []) {
                        $existingDoc = $stream->findPrecedingDocblock($docIdx);
                        self::addDocblock($stream, $patches, $docOffset, $existingDoc, $paramTags, $nl);
                    }
                    $stream->skipTrivia();
                }

                $bodyStart = $stream->current();
                if ($bodyStart === null) {
                    return;
                }

                if ($bodyStart->id === \T_DOUBLE_ARROW) {
                    self::scanArrowBody($stream, $patches, $templates, $aliasNativeTypes, $hookTags, $nl, hasThisScope: true, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses);
                    $stream->skipTrivia();
                    if ($stream->currentText() === ';') {
                        $stream->advance();
                    }

                    continue;
                }

                if (TokenStream::isOpenBrace($bodyStart)) {
                    $stream->advance(); // `{`
                    self::scanBlock($stream, $patches, 'hook', $templates, $aliasNativeTypes, $hookTags, true, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses, hasThisScope: true);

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
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function processConst(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        bool $isClassConst,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
    ): void {
        $stream->advance(); // `const`
        $stream->skipTrivia();

        $cp = $stream->checkpoint();
        $afterConst = $stream->current();
        $secondSig = $stream->peekSignificant(1);

        // Untyped constant (`const NAME = ...`): leave untouched
        if ($afterConst !== null && TokenStream::isIdentifierLike($afterConst) && $secondSig !== null && $secondSig->text === '=') {
            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }

            return;
        }

        $constType = TypeParser::parse($stream, $templates, $aliasNativeTypes);
        $stream->skipTrivia();
        $nameTok = $stream->current();

        if ($constType !== null && $nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
            if (! $isClassConst) {
                // Global/namespace `const` does not support native PHP type hints
                self::replacePreservingLines($stream, $patches, $constType->startOffset, $nameTok->pos, '', $nl);
                self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, [new DocblockTag('@var ' . $constType->phpDocType, [['srcStart' => $constType->startOffset, 'srcEnd' => $constType->endOffset, 'tagRelStart' => 5, 'tagRelEnd' => 5 + \strlen($constType->phpDocType)]])], $nl);
            } elseif ($constType->isRich) {
                if ($constType->nativePhpType !== $constType->phpDocType) {
                    self::replacePreservingLines($stream, $patches, $constType->startOffset, $constType->endOffset, $constType->nativePhpType, $nl);
                }
                self::addDocblock($stream, $patches, $declStartOffset, $existingDoc, [new DocblockTag('@var ' . $constType->phpDocType, [['srcStart' => $constType->startOffset, 'srcEnd' => $constType->endOffset, 'tagRelStart' => 5, 'tagRelEnd' => 5 + \strlen($constType->phpDocType)]])], $nl);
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
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function tryProcessStatementVarNew(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
    ): bool {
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

        $stream->advance(); // `$var`
        $stream->skipTrivia();
        $stream->advance(); // `=`
        $stream->skipTrivia();
        $stream->advance(); // `new`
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

        $stream->advance(); // class name
        $genStart = $stream->currentOffset();
        $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, allowVariance: false);
        $afterGenCp = $stream->checkpoint();

        $stream->skipTrivia();
        if ($stream->currentText() === '(' && ! $stream->skipBalanced('(', ')')) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== ';') {
            // Chained expression like `$x = new Box<int>(1)->get();` — let inline `new` handle it
            $stream->rollback($startCp);

            return false;
        }

        $genericTypeDoc = $classTok->text . '<' . implode(', ', $gen['phpDocArgs']) . '>';
        self::addDocblock($stream, $patches, $varTok->pos, $existingDoc, [new DocblockTag('@var ' . $genericTypeDoc . ' ' . $varTok->text, [[
            'srcStart' => $genStart,
            'srcEnd' => $gen['endOffset'],
            'tagRelStart' => 5 + \strlen($classTok->text),
            'tagRelEnd' => 5 + \strlen($genericTypeDoc),
        ]])], $nl);
        self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);

        // Position right before `(` or `;` so constructor args are scanned for nested generics/calls
        $stream->rollback($afterGenCp);

        return true;
    }

    private static function startsHyphenatedType(TokenStream $stream): bool
    {
        return $stream->rawPeek(1)?->text === '-'
            && TokenStream::isIdentifierLike($stream->rawPeek(2));
    }

    /**
     * Handles statement-level typed local declarations (`positive-int $x = 1;`, `Box<Dog> $b = emptyBox<Dog>();`).
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function tryProcessTypedLocal(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
    ): bool {
        $firstTok = $stream->current();
        if ($firstTok === null || $firstTok->id === \T_VARIABLE) {
            return false;
        }

        if (
            isset(self::DISALLOWED_LOCAL_TYPE_STARTERS[$firstTok->id])
            && ! (isset(self::HYPHENATED_KEYWORD_TYPE_STARTERS[$firstTok->id]) && self::startsHyphenatedType($stream))
        ) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $startIdx = $stream->index();
        $startOffset = $firstTok->pos;

        $unknownTypeError = null;

        try {
            $localType = TypeParser::parse($stream, $templates, $aliasNativeTypes, false, false, true, $unknownTypeError);
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        if ($localType === null) {
            $stream->rollback($startCp);

            return false;
        }

        // Never treat standalone PHP casts (`(int) $x;`, `(int) $x = $raw;`) as typed local declarations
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

        $stream->advance(); // `$var`
        $varEndOffset = $varTok->pos + \strlen($varTok->text);
        $stream->skipTrivia();

        $nextText = $stream->currentText();

        // Uninitialized typed local declaration (`int $number;` or `int $a, $b;`)
        if ($nextText === ';' || $nextText === ',') {
            /** @var list<string> $varNames */
            $varNames = [$varTok->text];

            while ($stream->currentText() === ',') {
                $stream->advance(); // `,`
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
            $tags = [];
            foreach ($varNames as $vName) {
                $tags[] = new DocblockTag('@var ' . $localType->phpDocType . ' ' . $vName, [[
                    'srcStart' => $localType->startOffset,
                    'srcEnd' => $localType->endOffset,
                    'tagRelStart' => 5,
                    'tagRelEnd' => 5 + \strlen($localType->phpDocType),
                ]]);
            }

            self::addDocblock($stream, $patches, $startOffset, $existingDoc, $tags, $nl);
            self::replacePreservingLines($stream, $patches, $startOffset, $varEndOffset, 'null', $nl);

            return true;
        }

        if ($nextText !== '=') {
            $stream->rollback($startCp);

            return false;
        }

        if ($unknownTypeError !== null) {
            throw $unknownTypeError;
        }

        $stream->advance(); // `=`
        $stream->skipTrivia();

        $existingDoc = $stream->findPrecedingDocblock($startIdx);
        self::replacePreservingLines($stream, $patches, $startOffset, $varTok->pos, '', $nl);

        $tags = [new DocblockTag('@var ' . $localType->phpDocType . ' ' . $varTok->text, [[
            'srcStart' => $localType->startOffset,
            'srcEnd' => $localType->endOffset,
            'tagRelStart' => 5,
            'tagRelEnd' => 5 + \strlen($localType->phpDocType),
        ]])];

        // Combine `@template-bind` into the same docblock when RHS is a direct unchained call:
        // `Box<Dog> $b = emptyBox<Dog>();` -> `/** @var Box<Dog> $b @template-bind <Dog> * / $b = emptyBox();`
        $rhsCp = $stream->checkpoint();
        $rhsTok = $stream->current();
        if (
            $rhsTok !== null
            && (TokenStream::isNameToken($rhsTok) || $rhsTok->id === \T_VARIABLE)
            && ! ($rhsTok->id === \T_STRING && \in_array(strtolower($rhsTok->text), ['true', 'false', 'null'], true))
            && self::isGenericOpenToken($stream->rawPeek(1))
        ) {
            $afterRhs = $stream->rawPeek(1);
            $stream->advance(); // function/closure token

            if ($afterRhs !== null && $afterRhs->id === \T_IS_NOT_EQUAL) {
                if (self::isEmptyGenericCallArgs($stream)) {
                    throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $afterRhs->line);
                }
                $stream->rollback($rhsCp);
            } else {
                $genStart = $stream->currentOffset();
                $gen = null;

                try {
                    $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, allowVariance: false);
                } catch (TranspileError) {
                    $gen = null;
                }

                if ($gen !== null) {
                    $afterGenCp = $stream->checkpoint();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(' && ! self::isFirstClassCallableParens($stream) && $stream->skipBalanced('(', ')')) {
                        $stream->skipTrivia();
                        if ($stream->currentText() === ';') {
                            self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
                            $bindArgsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
                            $tags[] = new DocblockTag('@template-bind ' . $bindArgsSpan, [[
                                'srcStart' => $genStart,
                                'srcEnd' => $gen['endOffset'],
                                'tagRelStart' => 15,
                                'tagRelEnd' => 15 + \strlen($bindArgsSpan),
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

        self::addDocblock($stream, $patches, $startOffset, $existingDoc, $tags, $nl);

        return true;
    }

    /**
     * Dispatches expression-level generic `new`, member/static call-site `<T>`, direct/variable call-site `<T>`,
     * and forbidden turbofish `::<...>`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function tryProcessExpressionToken(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
        bool $hasThisScope = false,
    ): bool {
        $tok = $stream->current();
        if ($tok === null) {
            return false;
        }

        if ($tok->id === \T_NEW) {
            return self::tryProcessGenericNew($stream, $patches, $templates, $aliasNativeTypes, $nl);
        }

        if (
            $tok->id === \T_OBJECT_OPERATOR
            || $tok->id === \T_NULLSAFE_OBJECT_OPERATOR
            || $tok->id === \T_DOUBLE_COLON
        ) {
            return self::tryProcessMemberCallGeneric($stream, $patches, $templates, $aliasNativeTypes, $nl, $hasThisScope);
        }

        if (TokenStream::isNameToken($tok) || $tok->id === \T_VARIABLE) {
            return self::tryProcessDirectCallGeneric($stream, $patches, $templates, $aliasNativeTypes, $nl, $hasThisScope);
        }

        return false;
    }

    /**
     * Handles `new Box<int>(1)` and `new Box<int>` -> `/** @var Box<int> * / new Box(1)`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function tryProcessGenericNew(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
    ): bool {
        $newTok = $stream->current();
        if ($newTok === null || $newTok->id !== \T_NEW) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $newIdx = $stream->index();

        $stream->advance(); // `new`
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

        $stream->advance(); // class name
        $genStart = $stream->currentOffset();
        $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, allowVariance: false);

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
        $alreadyWrapped = self::previousSignificantToken($stream, $newIdx)?->text === '(' && $nextSigText === ')';
        $isDereferenced = ! $alreadyWrapped && (
            $nextSigId === \T_OBJECT_OPERATOR
            || $nextSigId === \T_NULLSAFE_OBJECT_OPERATOR
            || $nextSigId === \T_DOUBLE_COLON
            || $nextSigText === '['
            || $nextSigText === '('
            || self::isPipeAhead($stream)
        );
        $stream->rollback($afterGenCp);

        $existingDoc = $stream->findPrecedingDocblock($newIdx);
        $genericTypeDoc = $classTok->text . '<' . implode(', ', $gen['phpDocArgs']) . '>';

        if ($isDereferenced) {
            $patches->add($newTok->pos, $newTok->pos, '(/** @var ' . $genericTypeDoc . ' */ ', [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'relGenStart' => 10 + \strlen($classTok->text),
                'relGenEnd' => 10 + \strlen($genericTypeDoc),
            ]]);
            self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
            $patches->add($afterArgsOffset, $afterArgsOffset, ')');
        } else {
            self::addDocblock($stream, $patches, $newTok->pos, $existingDoc, [new DocblockTag('@var ' . $genericTypeDoc, [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'tagRelStart' => 5 + \strlen($classTok->text),
                'tagRelEnd' => 5 + \strlen($genericTypeDoc),
            ]])], $nl);
            self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
        }

        return true;
    }

    /**
     * Handles `$obj->m<T>(...)`, `$obj?->m<T>(...)`, `Cls::m<T>(...)`, and rejects turbofish `::<...>`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function tryProcessMemberCallGeneric(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
        bool $hasThisScope = false,
    ): bool {
        $opTok = $stream->current();
        if ($opTok === null) {
            return false;
        }
        $opIdx = $stream->index();

        $startCp = $stream->checkpoint();
        $opEndOffset = $opTok->pos + \strlen($opTok->text);

        $stream->advance(); // `->`, `?->`, or `::`
        $stream->skipTrivia();

        // Explicitly forbid Rust-style turbofish `::<...>`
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

        $stream->advance(); // method name

        if ($afterMethod !== null && $afterMethod->id === \T_IS_NOT_EQUAL) {
            if (self::isEmptyGenericCallArgs($stream)) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $afterMethod->line);
            }
            $stream->rollback($startCp);

            return false;
        }

        $genStart = $stream->currentOffset();
        $unknownTypeError = null;

        try {
            $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, false, true, $unknownTypeError);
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

        if ($unknownTypeError !== null) {
            throw $unknownTypeError;
        }

        $fnKeyword = $hasThisScope ? 'fn' : 'static fn';

        if (self::isFirstClassCallableParens($stream)) {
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

            $simpleRecvPos = self::findSimpleFccReceiverPos($stream, $opIdx);
            if ($simpleRecvPos !== null) {
                $patches->prepend($simpleRecvPos, $simpleRecvPos, '(' . $fnKeyword . ' (mixed ...$__tphpArgs): mixed => ');
                $leadingSpace = $methodTok->pos === $opEndOffset ? ' ' : '';
                $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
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
                self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
                self::replacePreservingLines($stream, $patches, $fccParenStart, $fccCloseOffset, '(...$__tphpArgs))', $nl);

                return true;
            }

            $recvStartOffset = self::findReceiverStartOffset($stream, $opIdx);
            $opSymbol = $opTok->id === \T_DOUBLE_COLON ? '::' : '->';
            $recvPrefix = '(' . $fnKeyword . ' (mixed $__tphpRecv): \Closure => ' . $fnKeyword . ' (mixed ...$__tphpArgs): mixed => $__tphpRecv'
                . $opSymbol
                . ' /** @template-bind ';
            $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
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
            self::replacePreservingLines($stream, $patches, $opTok->pos, $fccCloseOffset, ')', $nl);

            return true;
        }

        $leadingSpace = $methodTok->pos === $opEndOffset ? ' ' : '';
        $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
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
        self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
        $stream->rollback($afterGenCp);

        return true;
    }

    /**
     * Handles direct function calls `emptyBox<Dog>()` and closure calls `$closure<string>('a')`.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function tryProcessDirectCallGeneric(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
        bool $hasThisScope = false,
    ): bool {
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
        $prevSig = self::previousSignificantToken($stream, $callIdx);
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
        $stream->advance(); // function name or `$closure`

        if ($afterTarget !== null && $afterTarget->id === \T_IS_NOT_EQUAL) {
            if (self::isEmptyGenericCallArgs($stream)) {
                throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $afterTarget->line);
            }
            $stream->rollback($startCp);

            return false;
        }

        $genStart = $stream->currentOffset();
        $unknownTypeError = null;

        try {
            $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, false, true, $unknownTypeError);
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

        if ($unknownTypeError !== null) {
            throw $unknownTypeError;
        }

        $fnKeyword = $hasThisScope ? 'fn' : 'static fn';

        if (self::isFirstClassCallableParens($stream)) {
            $fccParenStart = $stream->currentOffset();
            $stream->skipBalanced('(', ')');
            $fccCloseOffset = $stream->currentOffset();

            $bindPrefix = '(' . $fnKeyword . ' (mixed ...$__tphpArgs): mixed => /** @template-bind ';
            $bindArgsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
            $patches->prepend(
                $tok->pos,
                $tok->pos,
                $bindPrefix . $bindArgsSpan . ' */ ',
                [[
                    'srcStart' => $genStart,
                    'srcEnd' => $gen['endOffset'],
                    'relGenStart' => \strlen($bindPrefix),
                    'relGenEnd' => \strlen($bindPrefix) + \strlen($bindArgsSpan),
                ]],
            );
            self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
            self::replacePreservingLines($stream, $patches, $fccParenStart, $fccCloseOffset, '(...$__tphpArgs))', $nl);

            return true;
        }

        $stream->skipBalanced('(', ')');
        $afterArgsOffset = $stream->currentOffset();
        $stream->skipTrivia();
        $nextSigText = $stream->currentText();
        $nextSigId = $stream->currentId();
        $alreadyWrapped = self::previousSignificantToken($stream, $callIdx)?->text === '(' && $nextSigText === ')';
        $isDereferenced = ! $alreadyWrapped && (
            $nextSigId === \T_OBJECT_OPERATOR
            || $nextSigId === \T_NULLSAFE_OBJECT_OPERATOR
            || $nextSigId === \T_DOUBLE_COLON
            || $nextSigText === '['
            || $nextSigText === '('
            || self::isPipeAhead($stream)
        );

        if ($isDereferenced) {
            $bindArgsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
            $patches->add($tok->pos, $tok->pos, '(/** @template-bind ' . $bindArgsSpan . ' */ ', [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'relGenStart' => 20,
                'relGenEnd' => 20 + \strlen($bindArgsSpan),
            ]]);
            self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
            $patches->add($afterArgsOffset, $afterArgsOffset, ')');
        } else {
            $existingDoc = $stream->findPrecedingDocblock($callIdx);
            $bindArgsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
            self::addDocblock($stream, $patches, $tok->pos, $existingDoc, [new DocblockTag('@template-bind ' . $bindArgsSpan, [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'tagRelStart' => 15,
                'tagRelEnd' => 15 + \strlen($bindArgsSpan),
            ]])], $nl);
            self::replacePreservingLines($stream, $patches, $genStart, $gen['endOffset'], '', $nl);
        }

        $stream->rollback($afterGenCp);

        return true;
    }

    /**
     * Distinguishes empty generic calls `fn<>()` / `fn<>(1, 2)` from PHP's legacy `<>` inequality operator `$a<>($b)`.
     * Expects the stream to be positioned on `<>` (`T_IS_NOT_EQUAL`).
     */
    private static function isEmptyGenericCallArgs(TokenStream $stream): bool
    {
        $cp = $stream->checkpoint();

        try {
            $stream->advance(); // `<>`
            $stream->skipTrivia();
            if ($stream->currentText() !== '(') {
                return false;
            }
            $stream->advance(); // `(`
            $stream->skipTrivia();

            // `<>()` is never valid PHP `!=`
            if ($stream->currentText() === ')') {
                return true;
            }

            // `<>(a, b)` with a top-level comma is also never valid PHP `!=`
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
                        return false;
                    }
                    $depth--;
                } elseif ($t->text === ',' && $depth === 0) {
                    return true;
                }
                $stream->advance();
            }

            return false;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Parses `type Name[<T of Bound = Default>] = TypeExpr;` inside a class or callable scope,
     * hoisting `@phpstan-type` onto the enclosing header and leaving blank lines in place.
     *
     * @param 'file'|'classlike'|'callable'|'hook' $scopeKind
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param list<string|DocblockTag> $enclosingHeaderTags
     *
     * @throws TranspileError
     */
    private static function processTypeAlias(
        TokenStream $stream,
        PatchSet $patches,
        string $scopeKind,
        array $templates,
        array &$aliasNativeTypes,
        array &$enclosingHeaderTags,
        string $nl,
    ): void {
        /** @var PhpToken $kwTok */
        $kwTok = $stream->advance(); // `type`
        $startOffset = $kwTok->pos;
        $startLine = $kwTok->line;

        if ($scopeKind === 'file' || $scopeKind === 'hook') {
            throw new TranspileError(
                $scopeKind === 'hook'
                    ? 'Type alias declarations (`type`) are not allowed inside property hooks; declare them on the enclosing class'
                    : 'Type alias declarations (`type`) are only allowed inside classes, interfaces, traits, enums, functions, or closures',
                $stream->sourceFile(),
                $startLine,
            );
        }

        $stream->skipTrivia();
        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            throw new TranspileError('Expected alias name after `type`', $stream->sourceFile(), $startLine);
        }
        $aliasName = $nameTok->text;
        $stream->advance();
        $stream->skipTrivia();

        $localTemplates = $templates;
        $templateSuffix = '';
        $isGenericAlias = false;

        if (self::isGenericOpenToken($stream->current())) {
            $isGenericAlias = true;
            $tpl = self::parseAliasTemplateHeader($stream, $localTemplates, $aliasNativeTypes);
            $templateSuffix = '<' . implode(', ', $tpl) . '>';
            $stream->skipTrivia();
        }

        if ($stream->currentText() !== '=') {
            throw new TranspileError("Expected `=` in `type {$aliasName}` declaration", $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance(); // `=`
        $stream->skipTrivia();

        // Allow self-reference inside recursive aliases (`type Tree = int|list<Tree>;`)
        $localAliases = $aliasNativeTypes;
        $localAliases[$aliasName] = 'mixed';

        $rhs = TypeParser::parse($stream, $localTemplates, $localAliases);
        if ($rhs === null) {
            throw new TranspileError("Expected type expression after `type {$aliasName} =`", $stream->sourceFile(), $stream->currentLine());
        }

        $stream->skipTrivia();
        $semiTok = $stream->current();
        if ($semiTok === null || $semiTok->text !== ';') {
            throw new TranspileError("Expected `;` at end of `type {$aliasName}` declaration", $stream->sourceFile(), $stream->currentLine());
        }
        $endOffset = $semiTok->pos + 1;
        $stream->advance();

        self::replacePreservingLines($stream, $patches, $startOffset, $endOffset, '', $nl);

        $aliasNativeTypes[$aliasName] = $isGenericAlias ? 'mixed' : $rhs->nativePhpType;
        $tagPrefix = '@phpstan-type ';
        $rels = [
            [
                'srcStart' => $nameTok->pos,
                'srcEnd' => $nameTok->pos + \strlen($aliasName),
                'tagRelStart' => \strlen($tagPrefix),
                'tagRelEnd' => \strlen($tagPrefix) + \strlen($aliasName),
            ],
        ];
        $rhsPrefix = $tagPrefix . $aliasName . $templateSuffix . ' ';
        $rels[] = [
            'srcStart' => $rhs->startOffset,
            'srcEnd' => $rhs->endOffset,
            'tagRelStart' => \strlen($rhsPrefix),
            'tagRelEnd' => \strlen($rhsPrefix) + \strlen($rhs->phpDocType),
        ];
        $enclosingHeaderTags[] = new DocblockTag($rhsPrefix . $rhs->phpDocType, $rels);
    }

    /**
     * Parses `import type ... from Source;` inside a class or callable scope,
     * hoisting `@phpstan-import-type` onto the enclosing header and leaving blank lines in place.
     *
     * @param 'file'|'classlike'|'callable'|'hook' $scopeKind
     * @param array<string, string> $aliasNativeTypes
     * @param list<string|DocblockTag> $enclosingHeaderTags
     *
     * @throws TranspileError
     */
    private static function processImportType(
        TokenStream $stream,
        PatchSet $patches,
        string $scopeKind,
        array &$aliasNativeTypes,
        array &$enclosingHeaderTags,
        string $nl,
    ): void {
        /** @var PhpToken $importTok */
        $importTok = $stream->advance(); // `import`
        $startOffset = $importTok->pos;
        $startLine = $importTok->line;

        if ($scopeKind === 'file' || $scopeKind === 'hook') {
            throw new TranspileError(
                $scopeKind === 'hook'
                    ? 'Type alias imports (`import type`) are not allowed inside property hooks; declare them on the enclosing class'
                    : 'Type alias imports (`import type`) are only allowed inside classes, interfaces, traits, enums, functions, or closures',
                $stream->sourceFile(),
                $startLine,
            );
        }

        $stream->skipTrivia();
        $stream->advance(); // `type`
        $stream->skipTrivia();

        /** @var list<array{imported: string, importedStart: int, importedEnd: int, as: ?string, asStart: ?int, asEnd: ?int}> $entries */
        $entries = [];

        if ($stream->currentText() === '{') {
            $stream->advance(); // `{`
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

                $entries[] = ['imported' => $importedName, 'importedStart' => $importedStart, 'importedEnd' => $importedEnd, 'as' => $asName, 'asStart' => $asStart, 'asEnd' => $asEnd];

                if ($stream->currentText() === ',') {
                    $stream->advance();

                    continue;
                }

                break;
            }

            if ($stream->currentText() !== '}') {
                throw new TranspileError('Unclosed `{` in `import type`', $stream->sourceFile(), $startLine);
            }
            $stream->advance(); // `}`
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

            $entries[] = ['imported' => $importedName, 'importedStart' => $importedStart, 'importedEnd' => $importedEnd, 'as' => $asName, 'asStart' => $asStart, 'asEnd' => $asEnd];
        }

        $stream->skipTrivia();
        $fromTok = $stream->current();
        if ($fromTok === null || strtolower($fromTok->text) !== 'from') {
            throw new TranspileError('Expected `from` in `import type` declaration', $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance(); // `from`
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
            $sourceEnd = $targetTok->pos + \strlen($targetTok->text);
            $stream->advance();

            if ($stream->peekId() === \T_DOUBLE_COLON) {
                $stream->advance(); // `::`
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

        self::replacePreservingLines($stream, $patches, $startOffset, $endOffset, '', $nl);

        foreach ($entries as $entry) {
            $localName = $entry['as'] ?? $entry['imported'];
            $aliasNativeTypes[$localName] = 'mixed';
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
            $enclosingHeaderTags[] = new DocblockTag($tag, $rels);
        }
    }

    /**
     * Parses `<T of Bound = Default>` on a generic type alias without emitting template removal patches.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return list<string>
     */
    private static function parseAliasTemplateHeader(
        TokenStream $stream,
        array &$templates,
        array $aliasNativeTypes,
    ): array {
        $openTok = $stream->current();
        if ($openTok !== null && $openTok->id === \T_IS_NOT_EQUAL && $openTok->text === '<>') {
            throw new TranspileError('Generic alias template list `<>` cannot be empty', $stream->sourceFile(), $openTok->line);
        }

        $openLine = $stream->currentLine();
        $stream->advance(); // `<`
        $stream->skipTrivia();

        if ($stream->isClosingAngle()) {
            throw new TranspileError('Generic alias template list `<>` cannot be empty', $stream->sourceFile(), $openLine);
        }

        $items = [];
        while (true) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null || ! TokenStream::isIdentifierLike($tok)) {
                throw new TranspileError('Expected template parameter name in generic `type` alias', $stream->sourceFile(), $stream->currentLine());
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
                $boundExpr = TypeParser::parse($stream, $templates, $aliasNativeTypes);
                if ($boundExpr === null) {
                    throw new TranspileError("Expected bound type after `{$tName} of`", $stream->sourceFile(), $stream->currentLine());
                }
                $item .= ' of ' . $boundExpr->phpDocType;
                $stream->skipTrivia();
            }

            if ($stream->currentText() === '=') {
                $stream->advance();
                $stream->skipTrivia();
                $defaultExpr = TypeParser::parse($stream, $templates, $aliasNativeTypes);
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
     *
     * @return array<string, string>
     */
    private static function prescanCallableBodyAliases(
        TokenStream $stream,
        array $templates,
        array $baseAliases,
    ): array {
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
                return self::prescanScopeAliasNatives($stream, $templates, $baseAliases);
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
     *
     * @return array<string, string>
     */
    private static function prescanScopeAliasNatives(TokenStream $stream, array $templates, array $baseAliases): array
    {
        $aliases = $baseAliases;
        /** @var list<array{name: string, rhsCheckpoint: array{0: int, 1: bool}}> $deferredAliases */
        $deferredAliases = [];
        $atStmtStart = true;

        $stream->advance(); // consume `{`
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
                if ($lower === 'type' && self::isTypeAliasDeclarationStart($stream)) {
                    $stream->advance(); // `type`
                    $stream->skipTrivia();
                    $nameTok = $stream->current();
                    if ($nameTok !== null && TokenStream::isIdentifierLike($nameTok)) {
                        $aliasName = $nameTok->text;
                        $stream->advance();
                        $stream->skipTrivia();

                        $isGeneric = false;
                        if ($stream->currentText() === '<') {
                            $isGeneric = true;
                            $stream->advance(); // consume opening `<`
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
                            if (! $isGeneric) {
                                $deferredAliases[] = [
                                    'name' => $aliasName,
                                    'rhsCheckpoint' => $stream->checkpoint(),
                                ];
                            }
                        }
                    }

                    self::skipPrescanStatementRest($stream);
                    $atStmtStart = false;

                    continue;
                }

                if ($lower === 'import' && self::isImportTypeStart($stream)) {
                    $stream->advance(); // `import`
                    $stream->skipTrivia();
                    $stream->advance(); // `type`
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
                        }
                    }

                    self::skipPrescanStatementRest($stream);
                    $atStmtStart = false;

                    continue;
                }
            }

            $stream->advance();
            $atStmtStart = false;
        }

        // Fixed-point pass resolves forward-chained aliases (e.g. `type B = A; type A = positive-int;`)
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

    private static function skipPrescanStatementRest(TokenStream $stream): void
    {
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

    private static function replacePreservingLines(
        TokenStream $stream,
        PatchSet $patches,
        int $startOffset,
        int $endOffset,
        string $replacement,
        string $nl,
    ): void {
        $lineCount = substr_count($stream->slice($startOffset, $endOffset), "\n");
        $patches->add(
            $startOffset,
            $endOffset,
            $replacement . ($lineCount > 0 ? str_repeat($nl, $lineCount) : ''),
        );
    }

    private static function detectNewline(TokenStream $stream): string
    {
        return str_contains($stream->source(), "\r\n") ? "\r\n" : "\n";
    }

    private static function isGenericOpenToken(?PhpToken $tok): bool
    {
        return $tok !== null
            && ($tok->text === '<' || ($tok->id === \T_IS_NOT_EQUAL && $tok->text === '<>'));
    }

    private static function canStartShorthandGenericArrow(TokenStream $stream, int $beforeIndex): bool
    {
        $prev = self::previousSignificantToken($stream, $beforeIndex);
        if ($prev === null) {
            return true;
        }

        // Cannot follow tokens that end a value expression (e.g. `[$a < Foo > ($x) => 1]`)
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

    private static function isTypeAliasDeclarationStart(TokenStream $stream): bool
    {
        $second = $stream->peekSignificant(1);
        if ($second === null || ! TokenStream::isIdentifierLike($second)) {
            return false;
        }

        $third = $stream->peekSignificant(2);
        if ($third === null) {
            return false;
        }

        return $third->text === '=' || self::isGenericOpenToken($third);
    }

    private static function isImportTypeStart(TokenStream $stream): bool
    {
        $second = $stream->peekSignificant(1);
        if ($second === null || strtolower($second->text) !== 'type') {
            return false;
        }

        $third = $stream->peekSignificant(2);

        return $third !== null && (TokenStream::isIdentifierLike($third) || $third->text === '{');
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param array<string, string> $useImports
     * @param FileClassMap $fileClasses
     */
    private static function skipToParamEnd(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
        string $nl,
        bool $isPromoted = false,
        string $namespace = '',
        array $useImports = [],
        array &$fileClasses = [],
    ): void {
        $paren = 0;
        $bracket = 0;
        $brace = 0;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                return;
            }

            if ($t->id === \T_NEW) {
                $afterNew = $stream->peekSignificant(1);
                if (
                    $afterNew !== null
                    && ($afterNew->id === \T_CLASS || ($afterNew->id === \T_READONLY && $stream->peekSignificant(2)?->id === \T_CLASS))
                ) {
                    self::processAnonymousClass($stream, $patches, $templates, $aliasNativeTypes, $nl, $namespace, $useImports, $fileClasses);

                    continue;
                }
            }

            if (
                $t->id === \T_FUNCTION
                || $t->id === \T_FN
                || ($t->id === \T_STATIC && ! self::startsHyphenatedType($stream))
            ) {
                /** @var list<string> $dummyTags */
                $dummyTags = [];
                if (self::tryProcessDeclaration($stream, $patches, 'callable', $templates, $aliasNativeTypes, $dummyTags, $nl, namespace: $namespace, useImports: $useImports, fileClasses: $fileClasses)) {
                    continue;
                }
            }

            if (
                $isPromoted
                && $paren === 0
                && $bracket === 0
                && $brace === 0
                && $t->id === \ord('{')
            ) {
                $hasSetHook = false;
                self::processPropertyHooks($stream, $patches, $templates, $aliasNativeTypes, $nl, false, $hasSetHook, $namespace, $useImports, $fileClasses);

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
            } elseif ($t->id === \T_NEW && self::tryProcessGenericNew($stream, $patches, $templates, $aliasNativeTypes, $nl)) {
                continue;
            }

            $stream->advance();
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

    private static function previousSignificantToken(TokenStream $stream, int $beforeIndex): ?PhpToken
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $stream->tokenAt($i);
            if ($tok !== null && ! TokenStream::isTrivia($tok)) {
                return $tok;
            }
        }

        return null;
    }

    private static function isPipeAhead(TokenStream $stream): bool
    {
        $text = $stream->currentText();
        if ($text === '|>') {
            return true;
        }

        return $text === '|' && $stream->rawPeek(1)?->text === '>';
    }

    private static function isFirstClassCallableParens(TokenStream $stream): bool
    {
        if ($stream->currentText() !== '(') {
            return false;
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance(); // `(`
            $stream->skipTrivia();
            if ($stream->currentId() !== \T_ELLIPSIS) {
                return false;
            }
            $stream->advance(); // `...`
            $stream->skipTrivia();

            return $stream->currentText() === ')';
        } finally {
            $stream->rollback($cp);
        }
    }

    private static function findSimpleFccReceiverPos(TokenStream $stream, int $opIdx): ?int
    {
        $prevIdx = self::previousSignificantIndex($stream, $opIdx);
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

        $beforeIdx = self::previousSignificantIndex($stream, $prevIdx);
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

    private static function findReceiverStartOffset(TokenStream $stream, int $opIdx): int
    {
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

                $prevIdx = self::previousSignificantIndex($stream, $openIdx);
                $prevTok = $prevIdx !== null ? $stream->tokenAt($prevIdx) : null;
                if ($prevIdx !== null && $prevTok !== null) {
                    $prevBeforeIdx = self::previousSignificantIndex($stream, $prevIdx);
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
                $prevIdx = self::previousSignificantIndex($stream, $i);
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

    private static function previousSignificantIndex(TokenStream $stream, int $beforeIndex): ?int
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $stream->tokenAt($i);
            if ($tok !== null && ! TokenStream::isTrivia($tok)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<string|DocblockTag> $tags
     */
    private static function addDocblock(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $tags,
        string $nl = "\n",
    ): void {
        if ($tags === []) {
            return;
        }

        $lineIndent = '';
        if (self::$lspMode) {
            $targetOffset = $existingDoc !== null ? $existingDoc->pos : $declStartOffset;
            $lineIndent = self::extractLineIndent($stream->source(), $targetOffset);
        }

        DocblockMerger::addDocblockPatch(
            $patches,
            $declStartOffset,
            $existingDoc,
            $tags,
            expandMultiline: self::$lspMode,
            lineIndent: $lineIndent,
            nl: $nl,
        );
    }

    private static function extractLineIndent(string $source, int $offset): string
    {
        if ($offset <= 0) {
            return '';
        }

        $prefix = substr($source, 0, $offset);
        $lastNl = strrpos($prefix, "\n");
        $lineStart = $lastNl !== false ? $lastNl + 1 : 0;
        $indent = '';
        $len = \strlen($source);

        for ($i = $lineStart; $i < $offset && $i < $len; $i++) {
            $ch = $source[$i];
            if ($ch === ' ' || $ch === "\t") {
                $indent .= $ch;
            } else {
                break;
            }
        }

        return $indent;
    }

    private static function recoverFromError(TokenStream $stream, int $stmtStartIdx): void
    {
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
}
