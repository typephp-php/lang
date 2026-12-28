<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use Composer\Autoload\ClassLoader;
use ReflectionClass;
use ReflectionNamedType;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;

/**
 * Resolves ancestor class/interface/trait method parameters and invariant property types across
 * same-file declarations, loaded Reflection symbols, and disk `.tphp`/`.php` files (without autoloading)
 * so multi-level overrides stay compatible with PHP 8.3–8.4+ variance rules.
 *
 * @phpstan-type ClassMeta array{
 *     parents: list<string>,
 *     methods: array<string, list<bool>>,
 *     invariantProps: array<string, 'untyped'|'mixed'>,
 *     inheritedGenericArgs: array<string, true>
 * }
 * @phpstan-type FileClassMap array<string, ClassMeta>
 *
 * @internal
 */
final class HierarchySymbolScanner
{
    /**
     * @var array<string, array{mtime: int, classes: FileClassMap}>
     */
    private static array $diskFileCache = [];

    /**
     * Temporary lowercased FQCN => canonical `.tphp` source path overrides used during `Builder::build()`
     * so child files always read authoritative `.tphp` parents even before parents are emitted side-by-side.
     *
     * @var array<string, string>
     */
    private static array $sourceOverrides = [];

    public static function reset(): void
    {
        self::$diskFileCache = [];
    }

    /**
     * @param array<string, string> $overrides Lowercased FQCN => canonical source file path
     */
    public static function setSourceOverrides(array $overrides): void
    {
        self::$sourceOverrides = $overrides;
    }

    public static function locateClassFile(string $fqcn): ?string
    {
        return self::findClassFileNoAutoload($fqcn);
    }

    /**
     * Walks the ancestor hierarchy of `$directParents` and returns parameter indices of `$methodLower`
     * that are `mixed` or untyped in any ancestor, along with any unresolved inherited generic arg types.
     *
     * @param list<string> $directParents
     * @param FileClassMap $fileClasses
     *
     * @return array{erasedIndices: array<int, true>, hasUnresolvedAncestor: bool, fallbackGenericArgs: array<string, true>}
     */
    public static function resolveMethodOverrides(
        array $directParents,
        string $methodLower,
        array $fileClasses,
    ): array {
        /** @var array<int, true> $erasedIndices */
        $erasedIndices = [];
        $hasUnresolvedAncestor = false;
        /** @var array<string, true> $fallbackGenericArgs */
        $fallbackGenericArgs = [];

        /** @var array<string, true> $visited */
        $visited = [];
        $queue = $directParents;
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $parentFqcn = ltrim($queue[$qIdx++], '\\');
            $lowerParent = strtolower($parentFqcn);
            if ($lowerParent === '' || isset($visited[$lowerParent])) {
                continue;
            }
            $visited[$lowerParent] = true;

            $meta = self::resolveClassMeta($parentFqcn, $fileClasses);
            if ($meta === null) {
                $hasUnresolvedAncestor = true;

                continue;
            }

            foreach ($meta['inheritedGenericArgs'] as $argName => $_) {
                $fallbackGenericArgs[$argName] = true;
            }

            if (isset($meta['methods'][$methodLower])) {
                foreach ($meta['methods'][$methodLower] as $paramIdx => $isMixedOrUntyped) {
                    if ($isMixedOrUntyped) {
                        $erasedIndices[$paramIdx] = true;
                    }
                }
            }

            foreach ($meta['parents'] as $grandParent) {
                $queue[] = $grandParent;
            }
        }

        return [
            'erasedIndices' => $erasedIndices,
            'hasUnresolvedAncestor' => $hasUnresolvedAncestor,
            'fallbackGenericArgs' => $fallbackGenericArgs,
        ];
    }

    /**
     * Returns `'untyped'` if any ancestor declares `$propName` without a native type,
     * `'mixed'` if any ancestor declares `$propName` as an invariant `mixed`/template property
     * (static, unhooked instance, or PHP 8.4 hooked with `set`), or `null` otherwise.
     *
     * @param list<string> $directParents
     * @param FileClassMap $fileClasses
     *
     * @return 'untyped'|'mixed'|null
     */
    public static function resolvePropertyInvariance(
        array $directParents,
        string $propName,
        array $fileClasses,
    ): ?string {
        if ($directParents === []) {
            return null;
        }

        $foundMixed = false;
        /** @var array<string, true> $visited */
        $visited = [];
        $queue = $directParents;
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $parentFqcn = ltrim($queue[$qIdx++], '\\');
            $lowerParent = strtolower($parentFqcn);
            if ($lowerParent === '' || isset($visited[$lowerParent])) {
                continue;
            }
            $visited[$lowerParent] = true;

            $meta = self::resolveClassMeta($parentFqcn, $fileClasses);
            if ($meta === null) {
                continue;
            }

            $propKind = $meta['invariantProps'][$propName] ?? null;
            if ($propKind === 'untyped') {
                return 'untyped';
            }
            if ($propKind === 'mixed') {
                $foundMixed = true;
            }

            foreach ($meta['parents'] as $grandParent) {
                $queue[] = $grandParent;
            }
        }

        return $foundMixed ? 'mixed' : null;
    }

    /**
     * Pre-scans all classlike declarations in an already-tokenized stream without mutating
     * the stream position (enables same-file forward-declared inheritance resolution).
     *
     * @return FileClassMap
     */
    public static function extractClassesFromStream(TokenStream $stream): array
    {
        $cp = $stream->checkpoint();

        try {
            return self::scanClassesFromStream($stream);
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Parses a PHP 8.2+ `namespace` declaration (`namespace Foo;`, `namespace Foo\Bar {`, `namespace {`)
     * starting at `T_NAMESPACE`, returning the normalized namespace name (`''` for global braced)
     * or `null` when `T_NAMESPACE` is a relative call (`namespace \foo()`) or semi-reserved member name.
     */
    public static function tryConsumeNamespaceDeclaration(TokenStream $stream): ?string
    {
        $tok = $stream->current();
        if ($tok === null || $tok->id !== \T_NAMESPACE) {
            return null;
        }

        for ($i = $stream->index() - 1; $i >= 0; $i--) {
            $prev = $stream->tokenAt($i);
            if ($prev === null || TokenStream::isTrivia($prev)) {
                continue;
            }
            if (
                $prev->id === \T_DOUBLE_COLON
                || $prev->id === \T_OBJECT_OPERATOR
                || $prev->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $prev->id === \T_FUNCTION
                || $prev->id === \T_CONST
            ) {
                return null;
            }

            break;
        }

        $nextSig = $stream->peekSignificant(1);
        if ($nextSig === null) {
            return null;
        }

        if (TokenStream::isOpenBrace($nextSig)) {
            $stream->advance();
            $stream->skipTrivia();

            return '';
        }

        if ($nextSig->id !== \T_STRING && $nextSig->id !== \T_NAME_QUALIFIED) {
            return null;
        }

        $afterName = $stream->peekSignificant(2);
        if ($afterName === null || ($afterName->text !== ';' && ! TokenStream::isOpenBrace($afterName))) {
            return null;
        }

        $stream->advance();
        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();
        if ($stream->currentText() === ';') {
            $stream->advance();
        }

        return trim($nextSig->text, '\\');
    }

    /**
     * Resolves classlike symbol name against current namespace and `use` imports.
     *
     * @param array<string, string> $useImports
     */
    public static function resolveName(string $rawName, string $namespace, array $useImports): string
    {
        if (str_starts_with($rawName, '\\')) {
            return ltrim($rawName, '\\');
        }

        if (str_contains($rawName, '\\')) {
            [$first, $rest] = explode('\\', $rawName, 2);
            if (isset($useImports[$first])) {
                return $useImports[$first] . '\\' . $rest;
            }

            return $namespace !== '' ? $namespace . '\\' . $rawName : $rawName;
        }

        if (isset($useImports[$rawName])) {
            return $useImports[$rawName];
        }

        return $namespace !== '' ? $namespace . '\\' . $rawName : $rawName;
    }

    /**
     * Parses a namespace-level `use` statement and updates `$useImports`.
     *
     * @param array<string, string> $useImports
     */
    public static function consumeFileUseImports(TokenStream $stream, array &$useImports): void
    {
        TphpSyntax::consumeFileUseImports($stream, $useImports);
    }

    /**
     * @param FileClassMap $fileClasses
     *
     * @return ClassMeta|null
     */
    private static function resolveClassMeta(string $fqcn, array $fileClasses): ?array
    {
        $lowerFqcn = strtolower(ltrim($fqcn, '\\'));

        if (isset($fileClasses[$lowerFqcn])) {
            return $fileClasses[$lowerFqcn];
        }

        if (isset(self::$sourceOverrides[$lowerFqcn])) {
            $scanned = self::scanDiskFile(self::$sourceOverrides[$lowerFqcn]);
            if (isset($scanned[$lowerFqcn])) {
                return $scanned[$lowerFqcn];
            }
        }

        if (class_exists($fqcn, false) || interface_exists($fqcn, false) || trait_exists($fqcn, false)) {
            return self::inspectLoadedReflection($fqcn);
        }

        $diskPath = self::findClassFileNoAutoload($fqcn);
        if ($diskPath === null) {
            foreach (self::$diskFileCache as $cachedEntry) {
                if (isset($cachedEntry['classes'][$lowerFqcn])) {
                    return $cachedEntry['classes'][$lowerFqcn];
                }
            }

            return null;
        }

        $scanned = self::scanDiskFile($diskPath);

        return $scanned[$lowerFqcn] ?? null;
    }

    /**
     * Extracts all named classlike FQCNs declared in `$source` and all resolved parent FQCNs
     * referenced via `extends`, `implements`, or class-body trait `use` (including anonymous classes).
     *
     * @return array{declared: list<string>, parents: list<string>}
     */
    public static function extractFileRelations(string $source): array
    {
        if (
            $source === ''
            || (
                stripos($source, 'class') === false
                && stripos($source, 'interface') === false
                && stripos($source, 'trait') === false
                && stripos($source, 'enum') === false
            )
        ) {
            return ['declared' => [], 'parents' => []];
        }

        $stream = TokenStream::fromSource($source);
        $namespace = '';
        /** @var array<string, string> $useImports */
        $useImports = [];
        /** @var array<string, true> $declared */
        $declared = [];
        /** @var array<string, true> $parents */
        $parents = [];

        $braceDepth = 0;
        $inBracedNamespace = false;
        /** @var list<int> $classBodyDepths */
        $classBodyDepths = [];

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

            if ($braceDepth === 0 && $tok->id === \T_NAMESPACE) {
                $parsedNs = self::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;
                    $useImports = [];
                    $stream->skipTrivia();
                    $afterNs = $stream->current();
                    if ($afterNs !== null && TokenStream::isOpenBrace($afterNs)) {
                        $inBracedNamespace = true;
                        $braceDepth++;
                        $stream->advance();
                    }

                    continue;
                }
            }

            if ($classBodyDepths === [] && $tok->id === \T_USE) {
                TphpSyntax::consumeFileUseImports($stream, $useImports);

                continue;
            }

            if (
                $classBodyDepths !== []
                && $braceDepth === $classBodyDepths[\count($classBodyDepths) - 1]
                && $tok->id === \T_USE
            ) {
                $stream->advance();
                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $tTok = $stream->current();
                    if ($tTok === null || ! TokenStream::isNameToken($tTok)) {
                        break;
                    }
                    $parents[self::resolveName($tTok->text, $namespace, $useImports)] = true;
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
                $stream->skipTrivia();
                $afterUse = $stream->current();
                if ($afterUse !== null && TokenStream::isOpenBrace($afterUse)) {
                    $stream->skipBalanced('{', '}');
                } elseif ($stream->currentText() === ';') {
                    $stream->advance();
                }

                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $isClassKeyword = $tok->id === \T_CLASS;
                $stream->advance();
                $stream->skipTrivia();

                if ($isClassKeyword && $stream->currentText() === '(') {
                    $stream->skipBalanced('(', ')');
                    $stream->skipTrivia();
                }

                $nameTok = $stream->current();
                if (
                    $nameTok !== null
                    && TokenStream::isIdentifierLike($nameTok)
                    && $nameTok->id !== \T_EXTENDS
                    && $nameTok->id !== \T_IMPLEMENTS
                ) {
                    $fqcn = $namespace !== '' ? ($namespace . '\\' . $nameTok->text) : $nameTok->text;
                    $declared[$fqcn] = true;
                    $stream->advance();
                }

                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $c = $stream->current();
                    if ($c === null) {
                        break;
                    }
                    if (TokenStream::isOpenBrace($c)) {
                        $braceDepth++;
                        $classBodyDepths[] = $braceDepth;
                        $stream->advance();

                        break;
                    }
                    if ($c->text === '<') {
                        TphpSyntax::skipAngles($stream);

                        continue;
                    }
                    if ($c->text === '(') {
                        $stream->skipBalanced('(', ')');

                        continue;
                    }
                    if ($c->id === \T_EXTENDS || $c->id === \T_IMPLEMENTS) {
                        $stream->advance();
                        while (! $stream->eof()) {
                            $stream->skipTrivia();
                            $pTok = $stream->current();
                            if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                                break;
                            }
                            $parents[self::resolveName($pTok->text, $namespace, $useImports)] = true;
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

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                $braceDepth++;
                $stream->advance();

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                if ($classBodyDepths !== [] && $braceDepth === $classBodyDepths[\count($classBodyDepths) - 1]) {
                    array_pop($classBodyDepths);
                }
                if ($braceDepth > 0) {
                    $braceDepth--;
                }
                if ($inBracedNamespace && $braceDepth === 0) {
                    $inBracedNamespace = false;
                    $namespace = '';
                    $useImports = [];
                }
                $stream->advance();

                continue;
            }

            $stream->advance();
        }

        return [
            'declared' => array_keys($declared),
            'parents' => array_keys($parents),
        ];
    }

    /**
     * @return ClassMeta|null
     */
    private static function inspectLoadedReflection(string $fqcn): ?array
    {
        if (! class_exists($fqcn, false) && ! interface_exists($fqcn, false) && ! trait_exists($fqcn, false)) {
            return null;
        }

        /** @var class-string $fqcn */
        $ref = new ReflectionClass($fqcn);
        /** @var list<string> $parents */
        $parents = [];

        $parentClass = $ref->getParentClass();
        if ($parentClass !== false) {
            $parents[] = $parentClass->getName();
        }
        foreach ($ref->getInterfaceNames() as $iface) {
            $parents[] = $iface;
        }
        foreach ($ref->getTraitNames() as $trait) {
            $parents[] = $trait;
        }

        /** @var array<string, list<bool>> $methods */
        $methods = [];
        foreach ($ref->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $ref->getName()) {
                continue;
            }
            $paramFlags = [];
            foreach ($method->getParameters() as $param) {
                $rType = $param->getType();
                $paramFlags[] = $rType === null
                    || ($rType instanceof ReflectionNamedType && $rType->getName() === 'mixed');
            }
            $methods[strtolower($method->getName())] = $paramFlags;
        }

        /** @var array<string, 'untyped'|'mixed'> $invariantProps */
        $invariantProps = [];
        foreach ($ref->getProperties() as $prop) {
            if ($prop->getDeclaringClass()->getName() !== $ref->getName()) {
                continue;
            }
            $pType = $prop->getType();
            if ($pType === null) {
                $invariantProps[$prop->getName()] = 'untyped';

                continue;
            }
            if (! ($pType instanceof ReflectionNamedType && $pType->getName() === 'mixed')) {
                continue;
            }

            $isGetOnly = false;
            if (! $prop->isStatic() && \PHP_VERSION_ID >= 80400 && method_exists($prop, 'getHooks')) {
                /** @var array<string, mixed> $hooks */
                $hooks = $prop->getHooks();
                $isGetOnly = $hooks !== [] && ! isset($hooks['set']);
            }

            if (! $isGetOnly) {
                $invariantProps[$prop->getName()] = 'mixed';
            }
        }

        return [
            'parents' => $parents,
            'methods' => $methods,
            'invariantProps' => $invariantProps,
            'inheritedGenericArgs' => [],
        ];
    }

    private static function findClassFileNoAutoload(string $fqcn): ?string
    {
        $tphpFile = TphpAutoloader::findFile($fqcn);
        if ($tphpFile !== null && is_file($tphpFile)) {
            return $tphpFile;
        }

        /** @var list<ClassLoader> $loaders */
        $loaders = [];
        if (class_exists(ClassLoader::class, false)) {
            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                $loaders[] = $loader;
            }
        }

        foreach (spl_autoload_functions() as $autoloader) {
            if (\is_array($autoloader) && $autoloader[0] instanceof ClassLoader && ! \in_array($autoloader[0], $loaders, true)) {
                $loaders[] = $autoloader[0];
            }
        }

        foreach ($loaders as $loader) {
            $phpFile = $loader->findFile($fqcn);
            if (\is_string($phpFile) && $phpFile !== '' && is_file($phpFile)) {
                return $phpFile;
            }
        }

        return null;
    }

    /**
     * @return FileClassMap
     */
    private static function scanDiskFile(string $filePath): array
    {
        $real = realpath($filePath);
        $normPath = str_replace('\\', '/', $real !== false ? $real : $filePath);

        clearstatcache(true, $normPath);
        $mtime = @filemtime($normPath);
        $mtimeInt = $mtime !== false ? $mtime : 0;

        if (isset(self::$diskFileCache[$normPath]) && self::$diskFileCache[$normPath]['mtime'] === $mtimeInt) {
            return self::$diskFileCache[$normPath]['classes'];
        }

        $source = @file_get_contents($normPath);
        if ($source === false || $source === '') {
            self::$diskFileCache[$normPath] = ['mtime' => $mtimeInt, 'classes' => []];

            return [];
        }

        $classes = self::scanClassesFromStream(TokenStream::fromSource($source, $normPath));
        self::$diskFileCache[$normPath] = [
            'mtime' => $mtimeInt,
            'classes' => $classes,
        ];

        return $classes;
    }

    /**
     * Lightweight token scan extracting class/interface/trait/enum inheritance links,
     * method parameter `mixed`/untyped flags, and invariant `untyped`/`mixed` properties.
     *
     * @return FileClassMap
     */
    private static function scanClassesFromStream(TokenStream $stream): array
    {
        /** @var FileClassMap $classes */
        $classes = [];

        $namespace = '';
        /** @var array<string, string> $useImports */
        $useImports = [];

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_NAMESPACE) {
                $parsedNs = self::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    $namespace = $parsedNs;
                    $useImports = [];

                    continue;
                }
            }

            if ($tok->id === \T_USE) {
                self::consumeFileUseImports($stream, $useImports);

                continue;
            }

            if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                $stream->advance();
                $stream->skipTrivia();
                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    continue;
                }

                $fqcn = $namespace !== '' ? $namespace . '\\' . $nameTok->text : $nameTok->text;
                $lowerFqcn = strtolower($fqcn);
                $stream->advance();
                $stream->skipTrivia();

                /** @var array<string, true> $classTemplates */
                $classTemplates = [];
                if ($stream->currentText() === '<') {
                    self::collectTemplateNames($stream, $classTemplates);
                }

                /** @var array<string, 'untyped'|'mixed'> $invariantProps */
                $invariantProps = [];
                $stream->skipTrivia();
                if ($tok->id === \T_CLASS && $stream->currentText() === '(') {
                    self::parsePrimaryConstructorPropsIntoMap($stream, $classTemplates, $invariantProps);
                }

                /** @var list<string> $parents */
                $parents = [];
                /** @var array<string, true> $inheritedGenericArgs */
                $inheritedGenericArgs = [];

                while (! $stream->eof()) {
                    $stream->skipTrivia();
                    $c = $stream->current();
                    if ($c === null || TokenStream::isOpenBrace($c)) {
                        break;
                    }

                    if ($c->id === \T_EXTENDS || $c->id === \T_IMPLEMENTS) {
                        $stream->advance();
                        while (! $stream->eof()) {
                            $stream->skipTrivia();
                            $pTok = $stream->current();
                            if ($pTok === null || ! TokenStream::isNameToken($pTok)) {
                                break;
                            }
                            $parents[] = self::resolveName($pTok->text, $namespace, $useImports);
                            $stream->advance();

                            if ($stream->rawPeek()?->text === '<') {
                                try {
                                    $gen = TypeParser::parseGenericArgumentList($stream, $classTemplates, [], allowVariance: false, deferUnknownError: true);
                                    foreach ($gen['phpDocArgs'] as $arg) {
                                        $trimmed = ltrim($arg, "? \t");
                                        $base = substr($trimmed, 0, strcspn($trimmed, "<{[|& \t"));
                                        if ($base !== '' && $base !== '*') {
                                            $inheritedGenericArgs[$base] = true;
                                        }
                                    }
                                } catch (TranspileError) {
                                    TphpSyntax::skipAngles($stream);
                                }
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

                /** @var array<string, list<bool>> $methods */
                $methods = [];
                $openBrace = $stream->current();
                if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                    self::scanClassBodySignatures($stream, $namespace, $useImports, $classTemplates, $parents, $methods, $invariantProps);
                }

                $classes[$lowerFqcn] = [
                    'parents' => $parents,
                    'methods' => $methods,
                    'invariantProps' => $invariantProps,
                    'inheritedGenericArgs' => $inheritedGenericArgs,
                ];

                continue;
            }

            $stream->advance();
        }

        return $classes;
    }

    /**
     * @param array<string, string> $useImports
     * @param array<string, true> $classTemplates
     * @param list<string> $parents
     * @param array<string, list<bool>> $methods
     * @param array<string, 'untyped'|'mixed'> $invariantProps
     */
    private static function scanClassBodySignatures(
        TokenStream $stream,
        string $namespace,
        array $useImports,
        array $classTemplates,
        array &$parents,
        array &$methods,
        array &$invariantProps,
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
                        $parents[] = self::resolveName($tTok->text, $namespace, $useImports);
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
                while (true) {
                    $mTok = $stream->current();
                    if ($mTok === null || ! TphpSyntax::isModifierToken($mTok) || $stream->rawPeek(1)?->text === '-') {
                        break;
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
                    $beforeIdx = $stream->index();
                    self::parseMethodSignatureIntoMap($stream, $classTemplates, $methods);
                    if ($stream->index() === $beforeIdx) {
                        $stream->advance();
                    }

                    continue;
                }

                if ($afterMods->id === \T_CONST) {
                    while (! $stream->eof() && $stream->currentText() !== ';') {
                        $stream->advance();
                    }
                    if ($stream->currentText() === ';') {
                        $stream->advance();
                    }

                    continue;
                }

                if (! isset(TphpSyntax::CLASSLIKE_TOKENS[$afterMods->id])) {
                    $beforeIdx = $stream->index();
                    self::parsePropertySignatureIntoMap($stream, $classTemplates, $invariantProps);
                    if ($stream->index() === $beforeIdx) {
                        $stream->advance();
                    }

                    continue;
                }

                continue;
            }

            if ($depth === 1 && $tok->id === \T_FUNCTION) {
                $beforeIdx = $stream->index();
                self::parseMethodSignatureIntoMap($stream, $classTemplates, $methods);
                if ($stream->index() === $beforeIdx) {
                    $stream->advance();
                }

                continue;
            }

            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $classTemplates
     * @param array<string, list<bool>> $methods
     */
    private static function parseMethodSignatureIntoMap(
        TokenStream $stream,
        array $classTemplates,
        array &$methods,
    ): void {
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
        $stream->advance();

        $methodTemplates = $classTemplates;
        if ($stream->rawPeek()?->text === '<') {
            self::collectTemplateNames($stream, $methodTemplates);
        }

        $stream->skipTrivia();
        if ($stream->currentText() === '(') {
            $methods[$methodLower] = self::extractParamMixedFlags($stream, $methodTemplates);
        }
    }

    /**
     * Scans promoted properties declared inside a primary constructor `class Foo(...)`
     * into `$invariantProps` (handling untyped, `mixed`/template, and PHP 8.4 hooks).
     *
     * @param array<string, true> $classTemplates
     * @param array<string, 'untyped'|'mixed'> $invariantProps
     */
    private static function parsePrimaryConstructorPropsIntoMap(
        TokenStream $stream,
        array $classTemplates,
        array &$invariantProps,
    ): void {
        if ($stream->currentText() !== '(') {
            return;
        }

        $stream->advance();

        while (! $stream->eof()) {
            $stream->skipAttributeGroups();
            $stream->skipTrivia();
            if ($stream->currentText() === ')') {
                $stream->advance();

                return;
            }

            $hasVisibility = false;
            while (true) {
                $curr = $stream->current();
                if ($curr !== null && TphpSyntax::isModifierToken($curr) && $stream->rawPeek(1)?->text !== '-') {
                    if (TphpSyntax::isVisibilityToken($curr)) {
                        $hasVisibility = true;
                    }
                    $stream->advance();
                    $stream->skipTrivia();
                    TphpSyntax::skipAsymmetricVisibilityParens($stream);

                    continue;
                }

                break;
            }

            $propType = null;
            $propName = null;

            if ($hasVisibility) {
                $curr = $stream->current();
                if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                    try {
                        $propType = TypeParser::parse($stream, $classTemplates, [], isProperty: true, isReturn: false, deferUnknownError: true);
                    } catch (TranspileError) {
                        $propType = null;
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
                    $propName = ltrim($varTok->text, '$');
                    $stream->advance();
                }
            }

            $hasHooks = false;
            $hasSet = false;
            $paren = 0;
            $bracket = 0;
            $brace = 0;

            while (! $stream->eof()) {
                $t = $stream->current();
                if ($t === null) {
                    return;
                }
                if ($hasVisibility && $paren === 0 && $bracket === 0 && $brace === 0 && $t->id === \ord('{')) {
                    $hasHooks = true;
                    $hasSet = self::scanHookBlockHasSet($stream);

                    continue;
                }
                if ($t->text === '(') {
                    $paren++;
                } elseif ($t->text === ')') {
                    if ($paren === 0 && $bracket === 0 && $brace === 0) {
                        break;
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
                    break;
                }
                $stream->advance();
            }

            if ($propName !== null) {
                if ($propType === null) {
                    $invariantProps[$propName] = 'untyped';
                } elseif ($propType->nativePhpType === 'mixed' && (! $hasHooks || $hasSet)) {
                    $invariantProps[$propName] = 'mixed';
                }
            }

            if ($stream->currentText() === ',') {
                $stream->advance();

                continue;
            }
            if ($stream->currentText() === ')') {
                $stream->advance();

                return;
            }
        }
    }

    /**
     * @param array<string, true> $classTemplates
     * @param array<string, 'untyped'|'mixed'> $invariantProps
     */
    private static function parsePropertySignatureIntoMap(
        TokenStream $stream,
        array $classTemplates,
        array &$invariantProps,
    ): void {
        $propType = null;
        $curr = $stream->current();
        if ($curr !== null && $curr->id !== \T_VARIABLE) {
            try {
                $propType = TypeParser::parse($stream, $classTemplates, [], isProperty: true, isReturn: false, deferUnknownError: true);
            } catch (TranspileError) {
                $propType = null;
            }
            $stream->skipTrivia();
        }

        /** @var list<string> $propNames */
        $propNames = [];
        $varTok = $stream->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE) {
            return;
        }
        $propNames[] = ltrim($varTok->text, '$');
        $stream->advance();

        $hasHooks = false;
        $hasSet = false;
        $seenEquals = false;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null) {
                break;
            }
            if ($t->text === ';') {
                $stream->advance();

                break;
            }
            if ($t->text === '=') {
                $seenEquals = true;
                $stream->advance();

                continue;
            }
            if ($t->text === ',' && $stream->peekSignificant(1)?->id === \T_VARIABLE) {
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
            if (! $seenEquals && $t->id === \ord('{')) {
                $hasHooks = true;
                $hasSet = self::scanHookBlockHasSet($stream);

                break;
            }
            if ($t->text === '(') {
                $stream->skipBalanced('(', ')');

                continue;
            }
            if ($t->text === '[') {
                $stream->skipBalanced('[', ']');

                continue;
            }
            if (TokenStream::isOpenBrace($t)) {
                $stream->skipBalanced('{', '}');

                continue;
            }
            $stream->advance();
        }

        if ($propType === null) {
            foreach ($propNames as $pName) {
                $invariantProps[$pName] = 'untyped';
            }
        } elseif ($propType->nativePhpType === 'mixed' && (! $hasHooks || $hasSet)) {
            foreach ($propNames as $pName) {
                $invariantProps[$pName] = 'mixed';
            }
        }
    }

    private static function scanHookBlockHasSet(TokenStream $stream): bool
    {
        $stream->advance();
        $hasSet = false;

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return $hasSet;
            }

            if (TokenStream::isCloseBrace($tok)) {
                $stream->advance();

                return $hasSet;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if (TokenStream::isIdentifierLike($tok) && strtolower($tok->text) === 'set') {
                $hasSet = true;
            }

            if ($tok->text === '(') {
                $stream->skipBalanced('(', ')');

                continue;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $stream->skipBalanced('{', '}');

                continue;
            }

            $stream->advance();
        }

        return $hasSet;
    }

    /**
     * @param array<string, true> $templates
     *
     * @return list<bool>
     */
    private static function extractParamMixedFlags(TokenStream $stream, array $templates): array
    {
        $stream->advance();
        /** @var list<bool> $flags */
        $flags = [];

        while (! $stream->eof()) {
            $stream->skipAttributeGroups();
            $stream->skipTrivia();
            if ($stream->currentText() === ')') {
                $stream->advance();

                break;
            }

            while (true) {
                $curr = $stream->current();
                if ($curr !== null && TphpSyntax::isModifierToken($curr) && $stream->rawPeek(1)?->text !== '-') {
                    $stream->advance();
                    $stream->skipTrivia();
                    TphpSyntax::skipAsymmetricVisibilityParens($stream);

                    continue;
                }

                break;
            }

            $outTok = $stream->current();
            if ($outTok !== null && TokenStream::isIdentifierLike($outTok) && strtolower($outTok->text) === 'out') {
                $afterOut = $stream->peekSignificant(1);
                if ($afterOut !== null && $afterOut->id !== \T_VARIABLE && $afterOut->text !== '=') {
                    $flags[] = true;
                    while (! $stream->eof() && $stream->currentText() !== ',' && $stream->currentText() !== ')') {
                        if ($stream->currentText() === '(') {
                            $stream->skipBalanced('(', ')');

                            continue;
                        }
                        if ($stream->currentText() === '[') {
                            $stream->skipBalanced('[', ']');

                            continue;
                        }
                        $stream->advance();
                    }
                    if ($stream->currentText() === ',') {
                        $stream->advance();

                        continue;
                    }

                    continue;
                }
            }

            $paramType = null;
            $curr = $stream->current();
            if ($curr !== null && $curr->id !== \T_VARIABLE && $curr->text !== '&' && $curr->id !== \T_ELLIPSIS) {
                try {
                    $paramType = TypeParser::parse($stream, $templates, [], false, false, true);
                } catch (TranspileError) {
                    $paramType = null;
                }
                $stream->skipTrivia();
            }

            $flags[] = $paramType === null || $paramType->nativePhpType === 'mixed';

            $paren = 0;
            $bracket = 0;
            $brace = 0;
            while (! $stream->eof()) {
                $t = $stream->current();
                if ($t === null) {
                    break;
                }
                if ($t->text === '(') {
                    $paren++;
                } elseif ($t->text === ')') {
                    if ($paren === 0 && $bracket === 0 && $brace === 0) {
                        break;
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
                    $stream->advance();

                    break;
                }
                $stream->advance();
            }
        }

        return $flags;
    }

    /**
     * @param array<string, true> $templates
     */
    private static function collectTemplateNames(TokenStream $stream, array &$templates): void
    {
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
}
