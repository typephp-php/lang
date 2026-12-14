<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;

/**
 * Structural Phase 1 transpiler converting .tphp source into valid PHP 8.2+ with squished PHPDocs
 * and exact 1-to-1 line preservation.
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

    public static function transpile(string $source, string $filePath = ''): string
    {
        if ($source === '') {
            return '';
        }

        $stream = TokenStream::fromSource($source, $filePath);
        $patches = new PatchSet();

        StrictTypesEnforcer::process($stream, $patches);

        /** @var list<string> $fileHeaderTags */
        $fileHeaderTags = [];

        self::scanBlock(
            stream: $stream,
            patches: $patches,
            scopeKind: 'file',
            templates: [],
            aliasNativeTypes: [],
            enclosingHeaderTags: $fileHeaderTags,
            stopAtCloseBrace: false,
        );

        return $patches->apply($source);
    }

    /**
     * Scans statements and declarations within a file/namespace, classlike, or callable body.
     *
     * @param 'file'|'classlike'|'callable' $scopeKind
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param list<string> $enclosingHeaderTags
     */
    private static function scanBlock(
        TokenStream $stream,
        PatchSet $patches,
        string $scopeKind,
        array $templates,
        array $aliasNativeTypes,
        array &$enclosingHeaderTags,
        bool $stopAtCloseBrace,
    ): void {
        $nl = str_contains($stream->source(), "\r\n") ? "\r\n" : "\n";
        $atStatementStart = true;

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

            // Track nested `{ ... }` (e.g. namespaces, if/while/try blocks, string interpolations)
            if (TokenStream::isOpenBrace($tok)) {
                $stream->advance();
                self::scanBlock($stream, $patches, $scopeKind, $templates, $aliasNativeTypes, $enclosingHeaderTags, true);
                $atStatementStart = true;

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                $stream->advance();
                $atStatementStart = true;

                continue;
            }

            // Check `type Name = ...;` or `import type ...;` at statement start
            if ($atStatementStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type' && self::isTypeAliasDeclarationStart($stream)) {
                    self::processTypeAlias($stream, $patches, $scopeKind, $templates, $aliasNativeTypes, $enclosingHeaderTags, $nl);
                    $atStatementStart = true;

                    continue;
                }

                if ($lower === 'import' && self::isImportTypeStart($stream)) {
                    self::processImportType($stream, $patches, $scopeKind, $aliasNativeTypes, $enclosingHeaderTags, $nl);
                    $atStatementStart = true;

                    continue;
                }
            }

            // Inside class/trait/enum body: check `use TraitName<...>;` (not closure `use`)
            if ($atStatementStart && $scopeKind === 'classlike' && $tok->id === \T_USE) {
                self::processTraitUse($stream, $patches, $templates, $aliasNativeTypes);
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
                    self::processAnonymousClass($stream, $patches, $templates, $aliasNativeTypes);
                    $atStatementStart = false;

                    continue;
                }
            }

            // Generic arrow function shorthand without `fn`: `<T>(T $x): T => $x`
            if ($tok->text === '<' && self::tryProcessShorthandGenericArrow($stream, $patches, $templates, $aliasNativeTypes)) {
                $atStatementStart = false;

                continue;
            }

            // `static <T>(T $x): T => $x`
            if ($tok->id === \T_STATIC && $stream->peekSignificant(1)?->text === '<') {
                $staticTok = $tok;
                $cp = $stream->checkpoint();
                $stream->advance(); // `static`
                $stream->skipTrivia();
                if (self::tryProcessShorthandGenericArrow($stream, $patches, $templates, $aliasNativeTypes, $staticTok)) {
                    $atStatementStart = false;

                    continue;
                }
                $stream->rollback($cp);
            }

            // Check declaration starting with modifiers, classlike, function, const, or fn
            if (self::isModifierToken($tok) || isset(self::CLASSLIKE_TOKENS[$tok->id]) || $tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_CONST) {
                if (self::tryProcessDeclaration($stream, $patches, $scopeKind, $templates, $aliasNativeTypes)) {
                    $atStatementStart = true;

                    continue;
                }
            }

            $stream->advance();
            $atStatementStart = false;
        }
    }

    /**
     * Dispatches modifiers + classlike / function / fn / property / const declarations.
     *
     * @param 'file'|'classlike'|'callable' $scopeKind
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function tryProcessDeclaration(
        TokenStream $stream,
        PatchSet $patches,
        string $scopeKind,
        array $templates,
        array $aliasNativeTypes,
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

            if (self::isModifierToken($curr)) {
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

        // 1. Class / Interface / Trait / Enum
        if (isset(self::CLASSLIKE_TOKENS[$targetTok->id])) {
            $existingDoc = $stream->findPrecedingDocblock($firstTokenIdx);
            self::processClassLike($stream, $patches, $firstTok->pos, $existingDoc, $templates, $aliasNativeTypes);

            return true;
        }

        // 2. Named function, method, or closure (`function ...`)
        if ($targetTok->id === \T_FUNCTION) {
            $existingDoc = $stream->findPrecedingDocblock($firstTokenIdx);
            $nextSig = $stream->peekSignificant(1);
            $afterAmp = ($nextSig !== null && $nextSig->text === '&') ? $stream->peekSignificant(2) : $nextSig;
            $isClosure = $afterAmp !== null && ($afterAmp->text === '(' || $afterAmp->text === '<');

            if ($isClosure) {
                self::processClosure($stream, $patches, $firstTok->pos, $existingDoc, $templates, $aliasNativeTypes);
            } else {
                self::processFunctionOrMethod(
                    $stream,
                    $patches,
                    $firstTok->pos,
                    $existingDoc,
                    $scopeKind === 'classlike',
                    $isStatic,
                    $templates,
                    $aliasNativeTypes,
                );
            }

            return true;
        }

        // 3. Arrow function (`[static] fn ... => ...`)
        if ($targetTok->id === \T_FN) {
            $existingDoc = $stream->findPrecedingDocblock($firstTokenIdx);
            self::processArrowFunction($stream, $patches, $firstTok->pos, $existingDoc, $templates, $aliasNativeTypes);

            return true;
        }

        // 4. Class constant (`[modifiers] const [Type] NAME = ...`)
        if ($targetTok->id === \T_CONST) {
            $existingDoc = $stream->findPrecedingDocblock($firstTokenIdx);
            self::processConst($stream, $patches, $firstTok->pos, $existingDoc, $templates, $aliasNativeTypes);

            return true;
        }

        // 5. Class property (`public|protected|private|var|readonly|static Type $prop ...`)
        if ($hasModifiers && $scopeKind === 'classlike') {
            if ($targetTok->id === \T_VARIABLE) {
                // Untyped property (`public $x`)
                return false;
            }

            // `static::foo()` -> not a property declaration
            if ($isStatic && $targetTok->id === \T_DOUBLE_COLON) {
                $stream->rollback($startCp);

                return false;
            }

            $existingDoc = $stream->findPrecedingDocblock($firstTokenIdx);
            if (self::tryProcessTypedProperty($stream, $patches, $firstTok->pos, $existingDoc, $templates, $aliasNativeTypes)) {
                return true;
            }
        }

        $stream->rollback($startCp);

        return false;
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     */
    private static function processClassLike(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $outerTemplates,
        array $outerAliases,
    ): void {
        $stream->advance(); // `class` / `interface` / `trait` / `enum`
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return;
        }
        $stream->advance(); // class name

        /** @var list<string> $headerTags */
        $headerTags = [];
        $classTemplates = $outerTemplates;

        // Parse optional class template declarations: `<covariant T of Animal = Dog>`
        if ($stream->peekText() === '<') {
            $tpl = self::parseTemplateDeclarationList($stream, $patches, $classTemplates, $outerAliases);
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
                    $stream->advance();

                    if ($stream->peekText() === '<') {
                        $genStart = $stream->currentOffset();
                        $gen = TypeParser::parseGenericArgumentList($stream, $classTemplates, $outerAliases, allowVariance: false);
                        $patches->add($genStart, $gen['endOffset'], '');
                        $headerTags[] = $tagKind . ' ' . $parentName . '<' . implode(', ', $gen['phpDocArgs']) . '>';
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
            );
        }

        DocblockMerger::addDocblockPatch($patches, $declStartOffset, $existingDoc, $headerTags);
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     */
    private static function processAnonymousClass(
        TokenStream $stream,
        PatchSet $patches,
        array $outerTemplates,
        array $outerAliases,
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

        /** @var list<string> $headerTags */
        $headerTags = [];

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
                    $stream->advance();

                    if ($stream->peekText() === '<') {
                        $genStart = $stream->currentOffset();
                        $gen = TypeParser::parseGenericArgumentList($stream, $outerTemplates, $outerAliases, allowVariance: false);
                        $patches->add($genStart, $gen['endOffset'], '');
                        $headerTags[] = $tagKind . ' ' . $parentName . '<' . implode(', ', $gen['phpDocArgs']) . '>';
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
            );
        }

        DocblockMerger::addDocblockPatch($patches, $declOffset, $existingDoc, $headerTags);
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function processTraitUse(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
    ): void {
        $useTok = $stream->current();
        if ($useTok === null) {
            return;
        }

        $useIdx = $stream->index();
        $existingDoc = $stream->findPrecedingDocblock($useIdx);
        $stream->advance(); // `use`

        /** @var list<string> $useTags */
        $useTags = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $traitTok = $stream->current();
            if ($traitTok === null || ! TokenStream::isNameToken($traitTok)) {
                break;
            }

            $traitName = $traitTok->text;
            $stream->advance();

            if ($stream->peekText() === '<') {
                $genStart = $stream->currentOffset();
                $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, allowVariance: false);
                $patches->add($genStart, $gen['endOffset'], '');
                $useTags[] = '@use ' . $traitName . '<' . implode(', ', $gen['phpDocArgs']) . '>';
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

        DocblockMerger::addDocblockPatch($patches, $useTok->pos, $existingDoc, $useTags);
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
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
        $stream->advance(); // function/method name

        /** @var list<string> $headerTags */
        $headerTags = [];
        $fnTemplates = $outerTemplates;

        if ($stream->peekText() === '<') {
            $tpl = self::parseTemplateDeclarationList($stream, $patches, $fnTemplates, $outerAliases, allowVariance: false);
            foreach ($tpl['tags'] as $tag) {
                $headerTags[] = $tag;
            }
        }

        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            $paramTags = self::processParameterList($stream, $patches, $fnTemplates, $outerAliases);
            foreach ($paramTags as $tag) {
                $headerTags[] = $tag;
            }
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $retTag = self::processReturnType($stream, $patches, $fnTemplates, $outerAliases);
            if ($retTag !== null) {
                $headerTags[] = $retTag;
            }
        }

        // Optional `mutates` typestate clause
        $stream->skipTrivia();
        $mutatesTok = $stream->current();
        if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
            $selfOutTag = self::processMutatesClause($stream, $patches, $isMethod && ! $isStatic, $fnTemplates, $outerAliases, $mutatesTok->line);
            $headerTags[] = $selfOutTag;
        }

        $stream->skipTrivia();
        $afterSig = $stream->current();
        if ($afterSig !== null && TokenStream::isOpenBrace($afterSig)) {
            $bodyCp = $stream->checkpoint();
            $fnAliases = self::prescanScopeAliasNatives($stream, $fnTemplates, $outerAliases);
            $stream->rollback($bodyCp);

            $stream->advance(); // `{`
            self::scanBlock(
                stream: $stream,
                patches: $patches,
                scopeKind: 'callable',
                templates: $fnTemplates,
                aliasNativeTypes: $fnAliases,
                enclosingHeaderTags: $headerTags,
                stopAtCloseBrace: true,
            );
        } elseif ($afterSig !== null && $afterSig->text === ';') {
            $stream->advance();
        }

        DocblockMerger::addDocblockPatch($patches, $declStartOffset, $existingDoc, $headerTags);
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     */
    private static function processClosure(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $outerTemplates,
        array $outerAliases,
    ): void {
        $stream->advance(); // `function`
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        /** @var list<string> $headerTags */
        $headerTags = [];
        $fnTemplates = $outerTemplates;

        if ($stream->currentText() === '<') {
            $tpl = self::parseTemplateDeclarationList($stream, $patches, $fnTemplates, $outerAliases, allowVariance: false);
            foreach ($tpl['tags'] as $tag) {
                $headerTags[] = $tag;
            }
        }

        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            foreach (self::processParameterList($stream, $patches, $fnTemplates, $outerAliases) as $tag) {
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
            $retTag = self::processReturnType($stream, $patches, $fnTemplates, $outerAliases);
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
            $bodyCp = $stream->checkpoint();
            $fnAliases = self::prescanScopeAliasNatives($stream, $fnTemplates, $outerAliases);
            $stream->rollback($bodyCp);

            $stream->advance(); // `{`
            self::scanBlock(
                stream: $stream,
                patches: $patches,
                scopeKind: 'callable',
                templates: $fnTemplates,
                aliasNativeTypes: $fnAliases,
                enclosingHeaderTags: $headerTags,
                stopAtCloseBrace: true,
            );
        }

        DocblockMerger::addDocblockPatch($patches, $declStartOffset, $existingDoc, $headerTags);
    }

    /**
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     */
    private static function processArrowFunction(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $outerTemplates,
        array $outerAliases,
    ): void {
        $stream->advance(); // `fn`
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        /** @var list<string> $headerTags */
        $headerTags = [];
        $fnTemplates = $outerTemplates;

        if ($stream->currentText() === '<') {
            $tpl = self::parseTemplateDeclarationList($stream, $patches, $fnTemplates, $outerAliases, allowVariance: false);
            foreach ($tpl['tags'] as $tag) {
                $headerTags[] = $tag;
            }
        }

        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            foreach (self::processParameterList($stream, $patches, $fnTemplates, $outerAliases) as $tag) {
                $headerTags[] = $tag;
            }
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $retTag = self::processReturnType($stream, $patches, $fnTemplates, $outerAliases);
            if ($retTag !== null) {
                $headerTags[] = $retTag;
            }
        }

        $stream->skipTrivia();
        $mutatesTok = $stream->current();
        if ($mutatesTok !== null && TokenStream::isIdentifierLike($mutatesTok) && strtolower($mutatesTok->text) === 'mutates') {
            throw new TranspileError('`mutates` is only allowed on non-static instance methods', $stream->sourceFile(), $mutatesTok->line);
        }

        DocblockMerger::addDocblockPatch($patches, $declStartOffset, $existingDoc, $headerTags);
    }

    /**
     * Parses shorthand `<T>(T $x): T => $x` (with optional preceding `static` token)
     * and emits `/** ... * / fn ... => $x`.
     *
     * @param array<string, true> $outerTemplates
     * @param array<string, string> $outerAliases
     */
    private static function tryProcessShorthandGenericArrow(
        TokenStream $stream,
        PatchSet $patches,
        array $outerTemplates,
        array $outerAliases,
        ?PhpToken $staticTok = null,
    ): bool {
        $cp = $stream->checkpoint();
        $openTok = $stream->current();
        if ($openTok === null || $openTok->text !== '<') {
            return false;
        }

        $fnTemplates = $outerTemplates;
        $tempPatches = new PatchSet();

        try {
            $tpl = self::parseTemplateDeclarationList($stream, $tempPatches, $fnTemplates, $outerAliases, allowVariance: false);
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
            $retTest = TypeParser::parse($stream, $fnTemplates, $outerAliases, false, true);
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
        foreach (self::processParameterList($stream, $patches, $fnTemplates, $outerAliases) as $tag) {
            $headerTags[] = $tag;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $retTag = self::processReturnType($stream, $patches, $fnTemplates, $outerAliases);
            if ($retTag !== null) {
                $headerTags[] = $retTag;
            }
        }

        $declOffset = $staticTok !== null ? $staticTok->pos : $openTok->pos;
        // Replace `<...>` with `fn ` (or insert docblock before `static` and replace `<...>` with `fn `)
        $docPrefix = '/** ' . implode(' ', array_map(DocblockMerger::collapseTagNewlines(...), $headerTags)) . ' */ ';
        if ($staticTok !== null) {
            $patches->add($declOffset, $declOffset, $docPrefix);
            $patches->add($openTok->pos, $tpl['endOffset'], 'fn ');
        } else {
            $patches->add($openTok->pos, $tpl['endOffset'], $docPrefix . 'fn ');
        }

        return true;
    }

    /**
     * Parses `<[covariant|contravariant] T [of Bound] [= Default], ...>`, patches `<...>` away,
     * and populates `$templates` with newly declared template parameter names.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     *
     * @return array{tags: list<string>, endOffset: int}
     *
     * @throws TranspileError
     */
    private static function parseTemplateDeclarationList(
        TokenStream $stream,
        PatchSet $patches,
        array &$templates,
        array $aliasNativeTypes,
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

        /** @var list<array{tagName: string, name: string, bound: ?string, default: ?string}> $parsedEntries */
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
            $currText = $stream->currentText();
            if ($currText !== null && strtolower($currText) === 'of') {
                $stream->advance(); // `of`
                $stream->skipTrivia();
                $boundExpr = TypeParser::parse($stream, $templates, $aliasNativeTypes);
                if ($boundExpr === null) {
                    throw new TranspileError("Expected bound type after `{$tName} of`", $stream->sourceFile(), $stream->currentLine());
                }
                $boundDoc = $boundExpr->phpDocType;
                $stream->skipTrivia();
            }

            $defaultDoc = null;
            if ($stream->currentText() === '=') {
                $stream->advance(); // `=`
                $stream->skipTrivia();
                $defaultExpr = TypeParser::parse($stream, $templates, $aliasNativeTypes);
                if ($defaultExpr === null) {
                    throw new TranspileError("Expected default type after `{$tName} =`", $stream->sourceFile(), $stream->currentLine());
                }
                $defaultDoc = $defaultExpr->phpDocType;
                $stream->skipTrivia();
            }

            $parsedEntries[] = [
                'tagName' => $tagName,
                'name' => $tName,
                'bound' => $boundDoc,
                'default' => $defaultDoc,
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

            throw new TranspileError('Expected `,` or `>` in template declaration', $stream->sourceFile(), $stream->currentLine());
        }

        $closeTok = $stream->consumeClosingAngle();
        if ($closeTok === null) {
            throw new TranspileError('Unclosed generic template declaration `<...>`', $stream->sourceFile(), $openLine);
        }

        $endOffset = $closeTok->pos + 1;
        $patches->add($startOffset, $endOffset, '');

        $tags = [];
        foreach ($parsedEntries as $entry) {
            $tag = $entry['tagName'] . ' ' . $entry['name'];
            if ($entry['bound'] !== null) {
                $tag .= ' of ' . $entry['bound'];
            }
            if ($entry['default'] !== null) {
                $tag .= ' = ' . $entry['default'];
            }
            $tags[] = $tag;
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
     *
     * @return list<string>
     *
     * @throws TranspileError
     */
    private static function processParameterList(
        TokenStream $stream,
        PatchSet $patches,
        array $templates,
        array $aliasNativeTypes,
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
                    $patches->add($outStart, $stream->currentOffset(), '');
                }
            }

            // Parse parameter type if present (next token isn't `&`, `...`, or `$var`)
            $paramType = null;
            $curr = $stream->current();
            if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                $paramType = TypeParser::parse($stream, $templates, $aliasNativeTypes);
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

            if ($paramType !== null) {
                if ($isOut) {
                    if ($paramType->nativePhpType !== 'mixed') {
                        $patches->add($paramType->startOffset, $paramType->endOffset, 'mixed');
                    }
                    if ($varName !== null) {
                        $tags[] = '@param-out ' . $paramType->phpDocType . ' ' . $varName;
                    }
                } elseif ($paramType->isRich) {
                    if ($paramType->nativePhpType !== $paramType->phpDocType) {
                        $patches->add($paramType->startOffset, $paramType->endOffset, $paramType->nativePhpType);
                    }
                    if ($varName !== null) {
                        $prefix = $isVariadic ? '...' : '';
                        $tags[] = '@param ' . $paramType->phpDocType . ' ' . $prefix . $varName;
                    }
                }
            }

            // Skip optional `= default_expr` up to `,` or `)`
            self::skipToParamEnd($stream);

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
    ): ?string {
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
            $patches->add($retType->startOffset, $retType->endOffset, $retType->nativePhpType);
        }

        return '@return ' . $retType->phpDocType;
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
    ): string {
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

        $next = $stream->current();
        if ($next !== null && ($next->text === '<' || ($next->id === \T_IS_NOT_EQUAL && $next->text === '<>'))) {
            $gen = TypeParser::parseGenericArgumentList($stream, $templates, $aliasNativeTypes, allowVariance: false);
            $patches->add($stripStart, $gen['endOffset'], '');

            return '@self-out self<' . implode(', ', $gen['phpDocArgs']) . '>';
        }

        $expr = TypeParser::parse($stream, $templates, $aliasNativeTypes, isProperty: false, isReturn: true);
        if ($expr === null) {
            throw new TranspileError('Expected `<...>` or type expression after `mutates`', $stream->sourceFile(), $mutatesLine);
        }

        $patches->add($stripStart, $expr->endOffset, '');

        return '@self-out ' . $expr->phpDocType;
    }

    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    private static function tryProcessTypedProperty(
        TokenStream $stream,
        PatchSet $patches,
        int $declStartOffset,
        ?PhpToken $existingDoc,
        array $templates,
        array $aliasNativeTypes,
    ): bool {
        $propType = TypeParser::parse($stream, $templates, $aliasNativeTypes, isProperty: true, isReturn: false);
        if ($propType === null) {
            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentId() !== \T_VARIABLE) {
            return false;
        }

        if ($propType->isRich) {
            if ($propType->nativePhpType !== $propType->phpDocType) {
                $patches->add($propType->startOffset, $propType->endOffset, $propType->nativePhpType);
            }
            DocblockMerger::addDocblockPatch($patches, $declStartOffset, $existingDoc, ['@var ' . $propType->phpDocType]);
        }

        // Advance past property name and optional `= default;` or `{ hooks }` without descending into hooks as nested classes
        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }
            if ($t->text === ';') {
                $stream->advance();

                break;
            }
            if (TokenStream::isOpenBrace($t)) {
                $stream->skipBalanced('{', '}');

                break;
            }
            $stream->advance();
        }

        return true;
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
        array $templates,
        array $aliasNativeTypes,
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
            if ($constType->isRich) {
                if ($constType->nativePhpType !== $constType->phpDocType) {
                    $patches->add($constType->startOffset, $constType->endOffset, $constType->nativePhpType);
                }
                DocblockMerger::addDocblockPatch($patches, $declStartOffset, $existingDoc, ['@var ' . $constType->phpDocType]);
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
     * Parses `type Name[<T of Bound = Default>] = TypeExpr;` inside a class or callable scope,
     * hoisting `@phpstan-type` onto the enclosing header and leaving blank lines in place.
     *
     * @param 'file'|'classlike'|'callable' $scopeKind
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     * @param list<string> $enclosingHeaderTags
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

        if ($scopeKind === 'file') {
            throw new TranspileError(
                'Type alias declarations (`type`) are only allowed inside classes, interfaces, traits, enums, functions, or closures',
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

        if ($stream->currentText() === '<') {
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

        $originalSlice = $stream->slice($startOffset, $endOffset);
        $lineCount = substr_count($originalSlice, "\n");
        $patches->add($startOffset, $endOffset, str_repeat($nl, $lineCount));

        $aliasNativeTypes[$aliasName] = $isGenericAlias ? 'mixed' : $rhs->nativePhpType;
        $enclosingHeaderTags[] = '@phpstan-type ' . $aliasName . $templateSuffix . ' ' . $rhs->phpDocType;
    }

    /**
     * Parses `import type ... from Source;` inside a class or callable scope,
     * hoisting `@phpstan-import-type` onto the enclosing header and leaving blank lines in place.
     *
     * @param 'file'|'classlike'|'callable' $scopeKind
     * @param array<string, string> $aliasNativeTypes
     * @param list<string> $enclosingHeaderTags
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

        if ($scopeKind === 'file') {
            throw new TranspileError(
                'Type alias imports (`import type`) are only allowed inside classes, interfaces, traits, enums, functions, or closures',
                $stream->sourceFile(),
                $startLine,
            );
        }

        $stream->skipTrivia();
        $stream->advance(); // `type`
        $stream->skipTrivia();

        /** @var list<array{imported: string, as: ?string}> $entries */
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
                $stream->advance();
                $stream->skipTrivia();

                $asName = null;
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $asTok = $stream->current();
                    if ($asTok === null || ! TokenStream::isIdentifierLike($asTok)) {
                        throw new TranspileError('Expected alias name after `as`', $stream->sourceFile(), $stream->currentLine());
                    }
                    $asName = $asTok->text;
                    $stream->advance();
                    $stream->skipTrivia();
                }

                $entries[] = ['imported' => $importedName, 'as' => $asName];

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
            $stream->advance();
            $stream->skipTrivia();

            $asName = null;
            if ($stream->currentId() === \T_AS) {
                $stream->advance();
                $stream->skipTrivia();
                $asTok = $stream->current();
                if ($asTok === null || ! TokenStream::isIdentifierLike($asTok)) {
                    throw new TranspileError('Expected alias name after `as`', $stream->sourceFile(), $stream->currentLine());
                }
                $asName = $asTok->text;
                $stream->advance();
            }

            $entries[] = ['imported' => $importedName, 'as' => $asName];
        }

        $stream->skipTrivia();
        $fromTok = $stream->current();
        if ($fromTok === null || strtolower($fromTok->text) !== 'from') {
            throw new TranspileError('Expected `from` in `import type` declaration', $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance(); // `from`
        $stream->skipTrivia();

        $sourceExpr = '';
        if ($stream->currentId() === \T_FUNCTION) {
            $stream->advance();
            $stream->skipTrivia();
            $fnTok = $stream->current();
            if ($fnTok === null || ! TokenStream::isNameToken($fnTok)) {
                throw new TranspileError('Expected function name after `from function`', $stream->sourceFile(), $stream->currentLine());
            }
            $sourceExpr = 'function ' . $fnTok->text;
            $stream->advance();
        } else {
            $targetTok = $stream->current();
            if ($targetTok === null || (! TokenStream::isNameToken($targetTok) && ! TokenStream::isIdentifierLike($targetTok))) {
                throw new TranspileError('Expected class or method name after `from`', $stream->sourceFile(), $stream->currentLine());
            }
            $sourceExpr = $targetTok->text;
            $stream->advance();

            if ($stream->peekId() === \T_DOUBLE_COLON) {
                $stream->advance(); // `::`
                $methodTok = $stream->current();
                if ($methodTok === null || ! TokenStream::isIdentifierLike($methodTok)) {
                    throw new TranspileError("Expected method name after `{$sourceExpr}::`", $stream->sourceFile(), $stream->currentLine());
                }
                $sourceExpr .= '::' . $methodTok->text;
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

        $originalSlice = $stream->slice($startOffset, $endOffset);
        $lineCount = substr_count($originalSlice, "\n");
        $patches->add($startOffset, $endOffset, str_repeat($nl, $lineCount));

        foreach ($entries as $entry) {
            $localName = $entry['as'] ?? $entry['imported'];
            $aliasNativeTypes[$localName] = 'mixed';
            $tag = '@phpstan-import-type ' . $entry['imported'] . ' from ' . $sourceExpr;
            if ($entry['as'] !== null) {
                $tag .= ' as ' . $entry['as'];
            }
            $enclosingHeaderTags[] = $tag;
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
     * Quick pre-scan of direct `type` / `import type` statements at brace depth 1 of a class or function
     * body so members/parameters declared before a `type` still lower its native type accurately.
     *
     * @param array<string, true> $templates
     * @param array<string, string> $baseAliases
     *
     * @return array<string, string>
     */
    private static function prescanScopeAliasNatives(TokenStream $stream, array $templates, array $baseAliases): array
    {
        $aliases = $baseAliases;
        $depth = 0;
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
                            $localAliases = $aliases;
                            $localAliases[$aliasName] = 'mixed';
                            $rhs = null;
                            if (! $isGeneric) {
                                try {
                                    $rhs = TypeParser::parse($stream, $templates, $localAliases);
                                } catch (TranspileError) {
                                    $rhs = null;
                                }
                            }
                            $aliases[$aliasName] = $rhs !== null ? $rhs->nativePhpType : 'mixed';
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

        return $third->text === '=' || $third->text === '<';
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

    private static function skipToParamEnd(TokenStream $stream): void
    {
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
}
