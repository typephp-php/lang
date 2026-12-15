<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

use Composer\Autoload\ClassLoader;
use ReflectionClass;
use ReflectionNamedType;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;

/**
 * Resolves ancestor class/interface/trait method parameter native types across same-file declarations,
 * loaded Reflection symbols, and disk `.tphp`/`.php` files (without triggering autoloading)
 * so multi-level generic overrides stay compatible with PHP's parameter contravariance rule.
 *
 * @internal
 */
final class HierarchySymbolScanner
{
    private const CLASSLIKE_IDS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
    ];

    /**
     * @var array<string, array{mtime: int, classes: array<string, array{parents: list<string>, methods: array<string, list<bool>>, inheritedGenericArgs: array<string, true>}>}>
     */
    private static array $diskFileCache = [];

    public static function reset(): void
    {
        self::$diskFileCache = [];
    }

    /**
     * Walks the ancestor hierarchy of `$directParents` and returns parameter indices of `$methodLower`
     * that are `mixed` or untyped in any ancestor, along with any unresolved inherited generic arg types.
     *
     * @param list<string> $directParents
     * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>, inheritedGenericArgs: array<string, true>}> $fileClasses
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
        $nextSig = $stream->peekSignificant(1);
        if ($nextSig !== null && $nextSig->text === '(') {
            // Closure `use ($var)`
            $stream->advance();

            return;
        }

        $stream->advance(); // `use`
        $stream->skipTrivia();

        $first = $stream->current();
        if ($first !== null && ($first->id === \T_FUNCTION || $first->id === \T_CONST)) {
            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }

            return;
        }

        $buffer = '';
        $isGroup = false;

        while (! $stream->eof()) {
            $t = $stream->current();
            if ($t === null || $t->text === ';') {
                if ($t !== null) {
                    $stream->advance();
                }

                break;
            }

            if ($t->text === '{') {
                $isGroup = true;
                $prefix = rtrim(trim($buffer), '\\');
                $stream->advance(); // `{`

                $groupBuf = '';
                while (true) {
                    $g = $stream->current();
                    if ($g === null || $g->text === '}') {
                        break;
                    }
                    $stream->advance();
                    if (! TokenStream::isTrivia($g)) {
                        $groupBuf .= $g->text . ($g->id === \T_AS ? ' ' : '');
                    } elseif ($g->id === \T_WHITESPACE) {
                        $groupBuf .= ' ';
                    }
                }
                if ($stream->currentText() === '}') {
                    $stream->advance();
                }

                foreach (explode(',', $groupBuf) as $entry) {
                    self::registerSingleUseEntry($prefix !== '' ? ($prefix . '\\' . ltrim(trim($entry))) : trim($entry), $useImports);
                }

                while (true) {
                    $endTok = $stream->current();
                    if ($endTok === null || $endTok->text === ';') {
                        if ($endTok !== null) {
                            $stream->advance();
                        }

                        break;
                    }
                    $stream->advance();
                }

                break;
            }

            if (! TokenStream::isTrivia($t)) {
                $buffer .= $t->text;
            } elseif ($t->id === \T_WHITESPACE) {
                $buffer .= ' ';
            }

            $stream->advance();
        }

        if (! $isGroup && trim($buffer) !== '') {
            foreach (explode(',', $buffer) as $entry) {
                self::registerSingleUseEntry(trim($entry), $useImports);
            }
        }
    }

    /**
     * @param array<string, string> $useImports
     */
    private static function registerSingleUseEntry(string $entry, array &$useImports): void
    {
        if ($entry === '' || preg_match('/^(?:function|const)\s+/i', $entry) === 1) {
            return;
        }

        if (preg_match('/^([a-zA-Z0-9_\\\\]+)(?:\s+as\s+([a-zA-Z0-9_]+))?$/i', $entry, $m) === 1) {
            $fqcn = ltrim(trim($m[1]), '\\');
            $alias = $m[2] ?? self::shortName($fqcn);
            if ($alias !== '') {
                $useImports[$alias] = $fqcn;
            }
        }
    }

    private static function shortName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');

        return $pos !== false ? substr($fqcn, $pos + 1) : $fqcn;
    }

    /**
     * @param array<string, array{parents: list<string>, methods: array<string, list<bool>>, inheritedGenericArgs: array<string, true>}> $fileClasses
     *
     * @return array{parents: list<string>, methods: array<string, list<bool>>, inheritedGenericArgs: array<string, true>}|null
     */
    private static function resolveClassMeta(string $fqcn, array $fileClasses): ?array
    {
        $lowerFqcn = strtolower(ltrim($fqcn, '\\'));

        if (isset($fileClasses[$lowerFqcn])) {
            return $fileClasses[$lowerFqcn];
        }

        if (class_exists($fqcn, false) || interface_exists($fqcn, false) || trait_exists($fqcn, false)) {
            return self::inspectLoadedReflection($fqcn);
        }

        $diskPath = self::findClassFileNoAutoload($fqcn);
        if ($diskPath === null) {
            return null;
        }

        $scanned = self::scanDiskFile($diskPath);

        return $scanned[$lowerFqcn] ?? null;
    }

    /**
     * @return array{parents: list<string>, methods: array<string, list<bool>>, inheritedGenericArgs: array<string, true>}|null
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

        return [
            'parents' => $parents,
            'methods' => $methods,
            'inheritedGenericArgs' => [],
        ];
    }

    private static function findClassFileNoAutoload(string $fqcn): ?string
    {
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
     * @return array<string, array{parents: list<string>, methods: array<string, list<bool>>, inheritedGenericArgs: array<string, true>}>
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

        $classes = self::extractClassesFromSource($source, $normPath);
        self::$diskFileCache[$normPath] = [
            'mtime' => $mtimeInt,
            'classes' => $classes,
        ];

        return $classes;
    }

    /**
     * Lightweight token scan of an external `.tphp`/`.php` file extracting class/interface/trait
     * inheritance links and method parameter `mixed`/untyped flags.
     *
     * @return array<string, array{parents: list<string>, methods: array<string, list<bool>>, inheritedGenericArgs: array<string, true>}>
     */
    private static function extractClassesFromSource(string $source, string $filePath): array
    {
        $stream = TokenStream::fromSource($source, $filePath);
        /** @var array<string, array{parents: list<string>, methods: array<string, list<bool>>, inheritedGenericArgs: array<string, true>}> $classes */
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
                $nextSig = $stream->peekSignificant(1);
                if ($nextSig !== null && $nextSig->text !== '\\') {
                    $stream->advance();
                    $stream->skipTrivia();
                    $nsParts = [];
                    while (! $stream->eof()) {
                        $t = $stream->current();
                        if ($t === null || $t->text === ';' || TokenStream::isOpenBrace($t)) {
                            if ($t !== null && $t->text === ';') {
                                $stream->advance();
                            }

                            break;
                        }
                        if (TokenStream::isNameToken($t) || $t->id === \T_NS_SEPARATOR) {
                            $nsParts[] = $t->text;
                        }
                        $stream->advance();
                    }
                    $namespace = trim(implode('', $nsParts), '\\');
                    $useImports = [];

                    continue;
                }
            }

            if ($tok->id === \T_USE) {
                self::consumeFileUseImports($stream, $useImports);

                continue;
            }

            if (isset(self::CLASSLIKE_IDS[$tok->id]) && $stream->rawPeek(1)?->text !== '-') {
                $prevIdx = $stream->index() - 1;
                $isClassConst = false;
                while ($prevIdx >= 0) {
                    $pt = $stream->tokenAt($prevIdx);
                    if ($pt === null || TokenStream::isTrivia($pt)) {
                        $prevIdx--;

                        continue;
                    }
                    $isClassConst = $pt->id === \T_DOUBLE_COLON;

                    break;
                }
                if ($isClassConst) {
                    $stream->advance();

                    continue;
                }

                $stream->advance(); // keyword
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
                                    self::skipAngles($stream);
                                }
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

                /** @var array<string, list<bool>> $methods */
                $methods = [];
                $openBrace = $stream->current();
                if ($openBrace !== null && TokenStream::isOpenBrace($openBrace)) {
                    self::scanClassBodySignatures($stream, $namespace, $useImports, $classTemplates, $parents, $methods);
                }

                $classes[$lowerFqcn] = [
                    'parents' => $parents,
                    'methods' => $methods,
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
     */
    private static function scanClassBodySignatures(
        TokenStream $stream,
        string $namespace,
        array $useImports,
        array $classTemplates,
        array &$parents,
        array &$methods,
    ): void {
        $stream->advance(); // `{`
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

            if ($depth === 1 && $tok->id === \T_FUNCTION) {
                $stream->advance(); // `function`
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }

                $nameTok = $stream->current();
                if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
                    continue;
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

                continue;
            }

            $stream->advance();
        }
    }

    /**
     * @param array<string, true> $templates
     *
     * @return list<bool>
     */
    private static function extractParamMixedFlags(TokenStream $stream, array $templates): array
    {
        $stream->advance(); // `(`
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
                if (
                    $curr !== null
                    && \in_array($curr->id, [\T_PUBLIC, \T_PROTECTED, \T_PRIVATE, \T_STATIC, \T_FINAL, \T_ABSTRACT, \T_READONLY, \T_VAR], true)
                    && $stream->rawPeek(1)?->text !== '-'
                ) {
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
                    $flags[] = true; // `out` lowers to `mixed`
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
        $stream->advance(); // `<`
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
}
