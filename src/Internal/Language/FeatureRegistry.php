<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use TypePHP\Lang\Internal\Features\ImportType\ImportTypeFeature;
use TypePHP\Lang\Internal\Features\InitBlock\InitBlockFeature;
use TypePHP\Lang\Internal\Features\MutatesClause\MutatesClauseFeature;
use TypePHP\Lang\Internal\Features\OutParam\OutParamFeature;
use TypePHP\Lang\Internal\Features\PrimaryConstructor\PrimaryConstructorFeature;
use TypePHP\Lang\Internal\Features\ShortClosure\ShortClosureFeature;
use TypePHP\Lang\Internal\Features\ShortFunction\ShortFunctionFeature;
use TypePHP\Lang\Internal\Features\ShorthandGenericArrow\ShorthandGenericArrowFeature;
use TypePHP\Lang\Internal\Features\TypeAlias\TypeAliasFeature;
use TypePHP\Lang\Internal\Features\TypedLocal\TypedLocalFeature;

/**
 * Central, explicitly ordered registry of modular `.tphp` language features.
 *
 * Builds lazy per-layer dispatch tables once per process so runtime JIT transpilation
 * never autoloads Formatter or LSP handler classes and non-matching tokens pay only a
 * single O(1) hash lookup.
 *
 * @internal
 */
final class FeatureRegistry
{
    /**
     * Ordered feature descriptors. Earlier entries take precedence when sharing a trigger.
     *
     * @var list<class-string<LanguageFeature>>
     */
    private const array FEATURES = [
        PrimaryConstructorFeature::class,
        InitBlockFeature::class,
        TypeAliasFeature::class,
        ImportTypeFeature::class,
        ShortFunctionFeature::class,
        ShortClosureFeature::class,
        ShorthandGenericArrowFeature::class,
        MutatesClauseFeature::class,
        OutParamFeature::class,
        TypedLocalFeature::class,
    ];

    /**
     * @var list<LanguageFeature>|null
     */
    private static ?array $features = null;

    /**
     * @var array<string, list<StatementFeatureHandler>>|null
     */
    private static ?array $statementByKeyword = null;

    /**
     * @var array<'file'|'classlike'|'callable'|'hook', array<string, list<StatementFeatureHandler>>>|null
     */
    private static ?array $statementByScopeAndKeyword = null;

    /**
     * @var array<int, list<StatementFeatureHandler>>|null
     */
    private static ?array $statementByToken = null;

    /**
     * @var array<'file'|'classlike'|'callable'|'hook', array<int, list<StatementFeatureHandler>>>|null
     */
    private static ?array $statementByScopeAndToken = null;

    /**
     * @var list<StatementFeatureHandler>|null
     */
    private static ?array $fallbackStatementHandlers = null;

    /**
     * @var array<'file'|'classlike'|'callable'|'hook', list<StatementFeatureHandler>>|null
     */
    private static ?array $fallbackStatementByScope = null;

    /**
     * @var array<int, list<CallableBodyFeatureHandler>>|null
     */
    private static ?array $callableBodyByToken = null;

    /**
     * @var list<ClassHeaderFeatureHandler>|null
     */
    private static ?array $classHeaderHandlers = null;

    /**
     * @var list<ShorthandArrowFeatureHandler>|null
     */
    private static ?array $shorthandArrowHandlers = null;

    /**
     * @var array<string, list<ReturnClauseFeatureHandler>>|null
     */
    private static ?array $returnClauseByKeyword = null;

    /**
     * @var array<string, list<ParamModifierFeatureHandler>>|null
     */
    private static ?array $paramModifierByKeyword = null;

    /**
     * @var list<HierarchyFeatureHandler>|null
     */
    private static ?array $hierarchyHandlers = null;

    /**
     * @var list<FormatterFeatureHandler>|null
     */
    private static ?array $formatterHandlers = null;

    /**
     * @var array<string, list<LspWalkerFeatureHandler>>|null
     */
    private static ?array $walkerByKeyword = null;

    /**
     * @var array<'file'|'classlike'|'callable'|'hook', array<string, list<LspWalkerFeatureHandler>>>|null
     */
    private static ?array $walkerByScopeAndKeyword = null;

    /**
     * @var array<int, list<LspWalkerFeatureHandler>>|null
     */
    private static ?array $walkerByToken = null;

    /**
     * @var list<LspWalkerFeatureHandler>|null
     */
    private static ?array $fallbackWalkerHandlers = null;

    /**
     * @var array<'file'|'classlike'|'callable'|'hook', list<LspWalkerFeatureHandler>>|null
     */
    private static ?array $fallbackWalkerByScope = null;

    /**
     * @var list<HoverFeatureHandler>|null
     */
    private static ?array $hoverHandlers = null;

    /**
     * @var list<CompletionFeatureHandler>|null
     */
    private static ?array $completionHandlers = null;

    /**
     * @return list<LanguageFeature>
     */
    public static function features(): array
    {
        if (self::$features === null) {
            /** @var list<LanguageFeature> $instances */
            $instances = [];
            foreach (self::FEATURES as $featureClass) {
                $instances[] = new $featureClass();
            }
            self::$features = $instances;
        }

        return self::$features;
    }

    /**
     * @return array<string, list<StatementFeatureHandler>>
     */
    public static function statementHandlersByKeyword(): array
    {
        if (self::$statementByKeyword === null) {
            self::buildTranspilerTables();
        }

        /** @var array<string, list<StatementFeatureHandler>> */
        return self::$statementByKeyword;
    }

    /**
     * @return array<'file'|'classlike'|'callable'|'hook', array<string, list<StatementFeatureHandler>>>
     */
    public static function statementHandlersByScopeAndKeyword(): array
    {
        if (self::$statementByScopeAndKeyword === null) {
            self::buildTranspilerTables();
        }

        /** @var array<'file'|'classlike'|'callable'|'hook', array<string, list<StatementFeatureHandler>>> */
        return self::$statementByScopeAndKeyword;
    }

    /**
     * @return array<'file'|'classlike'|'callable'|'hook', array<int, list<StatementFeatureHandler>>>
     */
    public static function statementHandlersByScopeAndToken(): array
    {
        if (self::$statementByScopeAndToken === null) {
            self::buildTranspilerTables();
        }

        /** @var array<'file'|'classlike'|'callable'|'hook', array<int, list<StatementFeatureHandler>>> */
        return self::$statementByScopeAndToken;
    }

    /**
     * @return array<'file'|'classlike'|'callable'|'hook', list<StatementFeatureHandler>>
     */
    public static function fallbackStatementHandlersByScope(): array
    {
        if (self::$fallbackStatementByScope === null) {
            self::buildTranspilerTables();
        }

        /** @var array<'file'|'classlike'|'callable'|'hook', list<StatementFeatureHandler>> */
        return self::$fallbackStatementByScope;
    }

    /**
     * @return array<int, list<StatementFeatureHandler>>
     */
    public static function statementHandlersByToken(): array
    {
        if (self::$statementByToken === null) {
            self::buildTranspilerTables();
        }

        /** @var array<int, list<StatementFeatureHandler>> */
        return self::$statementByToken;
    }

    /**
     * @return list<StatementFeatureHandler>
     */
    public static function fallbackStatementHandlers(): array
    {
        if (self::$fallbackStatementHandlers === null) {
            self::buildTranspilerTables();
        }

        /** @var list<StatementFeatureHandler> */
        return self::$fallbackStatementHandlers;
    }

    /**
     * @return array<int, list<CallableBodyFeatureHandler>>
     */
    public static function callableBodyHandlersByToken(): array
    {
        if (self::$callableBodyByToken === null) {
            self::buildTranspilerTables();
        }

        /** @var array<int, list<CallableBodyFeatureHandler>> */
        return self::$callableBodyByToken;
    }

    /**
     * @return list<ClassHeaderFeatureHandler>
     */
    public static function classHeaderHandlers(): array
    {
        if (self::$classHeaderHandlers === null) {
            self::buildTranspilerTables();
        }

        /** @var list<ClassHeaderFeatureHandler> */
        return self::$classHeaderHandlers;
    }

    /**
     * @return list<ShorthandArrowFeatureHandler>
     */
    public static function shorthandArrowHandlers(): array
    {
        if (self::$shorthandArrowHandlers === null) {
            self::buildTranspilerTables();
        }

        /** @var list<ShorthandArrowFeatureHandler> */
        return self::$shorthandArrowHandlers;
    }

    /**
     * @return array<string, list<ReturnClauseFeatureHandler>>
     */
    public static function returnClauseHandlersByKeyword(): array
    {
        if (self::$returnClauseByKeyword === null) {
            self::buildTranspilerTables();
        }

        /** @var array<string, list<ReturnClauseFeatureHandler>> */
        return self::$returnClauseByKeyword;
    }

    /**
     * @return array<string, list<ParamModifierFeatureHandler>>
     */
    public static function paramModifierHandlersByKeyword(): array
    {
        if (self::$paramModifierByKeyword === null) {
            self::buildTranspilerTables();
        }

        /** @var array<string, list<ParamModifierFeatureHandler>> */
        return self::$paramModifierByKeyword;
    }

    /**
     * @return list<HierarchyFeatureHandler>
     */
    public static function hierarchyHandlers(): array
    {
        if (self::$hierarchyHandlers === null) {
            /** @var list<HierarchyFeatureHandler> $list */
            $list = [];
            foreach (self::features() as $feature) {
                $class = $feature->hierarchyHandler();
                if ($class !== null) {
                    $list[] = new $class();
                }
            }
            self::$hierarchyHandlers = $list;
        }

        return self::$hierarchyHandlers;
    }

    /**
     * @return list<FormatterFeatureHandler>
     */
    public static function formatterHandlers(): array
    {
        if (self::$formatterHandlers === null) {
            /** @var list<FormatterFeatureHandler> $list */
            $list = [];
            foreach (self::features() as $feature) {
                $class = $feature->formatterHandler();
                if ($class !== null) {
                    $list[] = new $class();
                }
            }
            self::$formatterHandlers = $list;
        }

        return self::$formatterHandlers;
    }

    /**
     * @return array<string, list<LspWalkerFeatureHandler>>
     */
    public static function walkerHandlersByKeyword(): array
    {
        if (self::$walkerByKeyword === null) {
            self::buildWalkerTables();
        }

        /** @var array<string, list<LspWalkerFeatureHandler>> */
        return self::$walkerByKeyword;
    }

    /**
     * @return array<'file'|'classlike'|'callable'|'hook', array<string, list<LspWalkerFeatureHandler>>>
     */
    public static function walkerHandlersByScopeAndKeyword(): array
    {
        if (self::$walkerByScopeAndKeyword === null) {
            self::buildWalkerTables();
        }

        /** @var array<'file'|'classlike'|'callable'|'hook', array<string, list<LspWalkerFeatureHandler>>> */
        return self::$walkerByScopeAndKeyword;
    }

    /**
     * @return array<'file'|'classlike'|'callable'|'hook', list<LspWalkerFeatureHandler>>
     */
    public static function fallbackWalkerHandlersByScope(): array
    {
        if (self::$fallbackWalkerByScope === null) {
            self::buildWalkerTables();
        }

        /** @var array<'file'|'classlike'|'callable'|'hook', list<LspWalkerFeatureHandler>> */
        return self::$fallbackWalkerByScope;
    }

    /**
     * @return array<int, list<LspWalkerFeatureHandler>>
     */
    public static function walkerHandlersByToken(): array
    {
        if (self::$walkerByToken === null) {
            self::buildWalkerTables();
        }

        /** @var array<int, list<LspWalkerFeatureHandler>> */
        return self::$walkerByToken;
    }

    /**
     * @return list<LspWalkerFeatureHandler>
     */
    public static function fallbackWalkerHandlers(): array
    {
        if (self::$fallbackWalkerHandlers === null) {
            self::buildWalkerTables();
        }

        /** @var list<LspWalkerFeatureHandler> */
        return self::$fallbackWalkerHandlers;
    }

    /**
     * @return list<HoverFeatureHandler>
     */
    public static function hoverHandlers(): array
    {
        if (self::$hoverHandlers === null) {
            /** @var list<HoverFeatureHandler> $list */
            $list = [];
            foreach (self::features() as $feature) {
                $class = $feature->hoverHandler();
                if ($class !== null) {
                    $list[] = new $class();
                }
            }
            self::$hoverHandlers = $list;
        }

        return self::$hoverHandlers;
    }

    /**
     * @return list<CompletionFeatureHandler>
     */
    public static function completionHandlers(): array
    {
        if (self::$completionHandlers === null) {
            /** @var list<CompletionFeatureHandler> $list */
            $list = [];
            foreach (self::features() as $feature) {
                $class = $feature->completionHandler();
                if ($class !== null) {
                    $list[] = new $class();
                }
            }
            self::$completionHandlers = $list;
        }

        return self::$completionHandlers;
    }

    public static function reset(): void
    {
        self::$features = null;
        self::$statementByKeyword = null;
        self::$statementByScopeAndKeyword = null;
        self::$statementByToken = null;
        self::$statementByScopeAndToken = null;
        self::$fallbackStatementHandlers = null;
        self::$fallbackStatementByScope = null;
        self::$callableBodyByToken = null;
        self::$classHeaderHandlers = null;
        self::$shorthandArrowHandlers = null;
        self::$returnClauseByKeyword = null;
        self::$paramModifierByKeyword = null;
        self::$hierarchyHandlers = null;
        self::$formatterHandlers = null;
        self::$walkerByKeyword = null;
        self::$walkerByScopeAndKeyword = null;
        self::$walkerByToken = null;
        self::$fallbackWalkerHandlers = null;
        self::$fallbackWalkerByScope = null;
        self::$hoverHandlers = null;
        self::$completionHandlers = null;
    }

    private static function buildTranspilerTables(): void
    {
        /** @var array<string, list<StatementFeatureHandler>> $byKeyword */
        $byKeyword = [];
        /** @var array<'file'|'classlike'|'callable'|'hook', array<string, list<StatementFeatureHandler>>> $byScopeAndKeyword */
        $byScopeAndKeyword = ['file' => [], 'classlike' => [], 'callable' => [], 'hook' => []];
        /** @var array<int, list<StatementFeatureHandler>> $byToken */
        $byToken = [];
        /** @var array<'file'|'classlike'|'callable'|'hook', array<int, list<StatementFeatureHandler>>> $byScopeAndToken */
        $byScopeAndToken = ['file' => [], 'classlike' => [], 'callable' => [], 'hook' => []];
        /** @var list<StatementFeatureHandler> $fallbackStatements */
        $fallbackStatements = [];
        /** @var array<'file'|'classlike'|'callable'|'hook', list<StatementFeatureHandler>> $fallbackByScope */
        $fallbackByScope = ['file' => [], 'classlike' => [], 'callable' => [], 'hook' => []];
        /** @var array<int, list<CallableBodyFeatureHandler>> $bodyByToken */
        $bodyByToken = [];
        /** @var list<ClassHeaderFeatureHandler> $classHeaders */
        $classHeaders = [];
        /** @var list<ShorthandArrowFeatureHandler> $shorthandArrows */
        $shorthandArrows = [];
        /** @var array<string, list<ReturnClauseFeatureHandler>> $returnClauseByKeyword */
        $returnClauseByKeyword = [];
        /** @var array<string, list<ParamModifierFeatureHandler>> $paramModifierByKeyword */
        $paramModifierByKeyword = [];

        foreach (self::features() as $feature) {
            foreach ($feature->transpilerHandlers() as $handlerClass) {
                $handler = new $handlerClass();

                if ($handler instanceof StatementFeatureHandler) {
                    $keywords = $handler::keywords();
                    $tokenIds = $handler::tokenIds();
                    $scopes = $handler::scopes();
                    if ($keywords !== []) {
                        foreach ($keywords as $kw) {
                            $lowerKw = strtolower($kw);
                            $byKeyword[$lowerKw][] = $handler;
                            foreach ($scopes as $scope) {
                                $byScopeAndKeyword[$scope][$lowerKw][] = $handler;
                            }
                        }
                    } elseif ($tokenIds !== []) {
                        foreach ($tokenIds as $tokenId) {
                            $byToken[$tokenId][] = $handler;
                            foreach ($scopes as $scope) {
                                $byScopeAndToken[$scope][$tokenId][] = $handler;
                            }
                        }
                    } else {
                        $fallbackStatements[] = $handler;
                        foreach ($scopes as $scope) {
                            $fallbackByScope[$scope][] = $handler;
                        }
                    }
                }

                if ($handler instanceof CallableBodyFeatureHandler) {
                    foreach ($handler::triggerTokenIds() as $tokenId) {
                        $bodyByToken[$tokenId][] = $handler;
                    }
                }

                if ($handler instanceof ClassHeaderFeatureHandler) {
                    $classHeaders[] = $handler;
                }

                if ($handler instanceof ShorthandArrowFeatureHandler) {
                    $shorthandArrows[] = $handler;
                }

                if ($handler instanceof ReturnClauseFeatureHandler) {
                    foreach ($handler::keywords() as $kw) {
                        $returnClauseByKeyword[strtolower($kw)][] = $handler;
                    }
                }

                if ($handler instanceof ParamModifierFeatureHandler) {
                    foreach ($handler::keywords() as $kw) {
                        $paramModifierByKeyword[strtolower($kw)][] = $handler;
                    }
                }
            }
        }

        self::$statementByKeyword = $byKeyword;
        self::$statementByScopeAndKeyword = $byScopeAndKeyword;
        self::$statementByToken = $byToken;
        self::$statementByScopeAndToken = $byScopeAndToken;
        self::$fallbackStatementHandlers = $fallbackStatements;
        self::$fallbackStatementByScope = $fallbackByScope;
        self::$callableBodyByToken = $bodyByToken;
        self::$classHeaderHandlers = $classHeaders;
        self::$shorthandArrowHandlers = $shorthandArrows;
        self::$returnClauseByKeyword = $returnClauseByKeyword;
        self::$paramModifierByKeyword = $paramModifierByKeyword;
    }

    private static function buildWalkerTables(): void
    {
        /** @var array<string, list<LspWalkerFeatureHandler>> $byKeyword */
        $byKeyword = [];
        /** @var array<'file'|'classlike'|'callable'|'hook', array<string, list<LspWalkerFeatureHandler>>> $byScopeAndKeyword */
        $byScopeAndKeyword = ['file' => [], 'classlike' => [], 'callable' => [], 'hook' => []];
        /** @var array<int, list<LspWalkerFeatureHandler>> $byToken */
        $byToken = [];
        /** @var list<LspWalkerFeatureHandler> $fallback */
        $fallback = [];
        /** @var array<'file'|'classlike'|'callable'|'hook', list<LspWalkerFeatureHandler>> $fallbackByScope */
        $fallbackByScope = ['file' => [], 'classlike' => [], 'callable' => [], 'hook' => []];

        foreach (self::features() as $feature) {
            $handlerClass = $feature->walkerHandler();
            if ($handlerClass === null) {
                continue;
            }

            $handler = new $handlerClass();
            $keywords = $handler::keywords();
            $tokenIds = $handler::tokenIds();
            $scopes = $handler::scopes();
            if ($keywords !== []) {
                foreach ($keywords as $kw) {
                    $lowerKw = strtolower($kw);
                    $byKeyword[$lowerKw][] = $handler;
                    foreach ($scopes as $scope) {
                        $byScopeAndKeyword[$scope][$lowerKw][] = $handler;
                    }
                }
            } elseif ($tokenIds !== []) {
                foreach ($tokenIds as $tokenId) {
                    $byToken[$tokenId][] = $handler;
                }
            } else {
                $fallback[] = $handler;
                foreach ($scopes as $scope) {
                    $fallbackByScope[$scope][] = $handler;
                }
            }
        }

        self::$walkerByKeyword = $byKeyword;
        self::$walkerByScopeAndKeyword = $byScopeAndKeyword;
        self::$walkerByToken = $byToken;
        self::$fallbackWalkerHandlers = $fallback;
        self::$fallbackWalkerByScope = $fallbackByScope;
    }
}
