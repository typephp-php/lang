<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use TypePHP\Lang\Internal\Features\InitBlock\InitBlockFeature;
use TypePHP\Lang\Internal\Features\PrimaryConstructor\PrimaryConstructorFeature;
use TypePHP\Lang\Internal\Features\ShortFunction\ShortFunctionFeature;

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
        ShortFunctionFeature::class,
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
     * @var array<int, list<StatementFeatureHandler>>|null
     */
    private static ?array $statementByToken = null;

    /**
     * @var array<int, list<CallableBodyFeatureHandler>>|null
     */
    private static ?array $callableBodyByToken = null;

    /**
     * @var list<ClassHeaderFeatureHandler>|null
     */
    private static ?array $classHeaderHandlers = null;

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
     * @var array<int, list<LspWalkerFeatureHandler>>|null
     */
    private static ?array $walkerByToken = null;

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
        self::$statementByToken = null;
        self::$callableBodyByToken = null;
        self::$classHeaderHandlers = null;
        self::$hierarchyHandlers = null;
        self::$formatterHandlers = null;
        self::$walkerByKeyword = null;
        self::$walkerByToken = null;
        self::$hoverHandlers = null;
        self::$completionHandlers = null;
    }

    private static function buildTranspilerTables(): void
    {
        /** @var array<string, list<StatementFeatureHandler>> $byKeyword */
        $byKeyword = [];
        /** @var array<int, list<StatementFeatureHandler>> $byToken */
        $byToken = [];
        /** @var array<int, list<CallableBodyFeatureHandler>> $bodyByToken */
        $bodyByToken = [];
        /** @var list<ClassHeaderFeatureHandler> $classHeaders */
        $classHeaders = [];

        foreach (self::features() as $feature) {
            foreach ($feature->transpilerHandlers() as $handlerClass) {
                $handler = new $handlerClass();

                if ($handler instanceof StatementFeatureHandler) {
                    $keywords = $handler::keywords();
                    if ($keywords !== []) {
                        foreach ($keywords as $kw) {
                            $byKeyword[strtolower($kw)][] = $handler;
                        }
                    } else {
                        foreach ($handler::tokenIds() as $tokenId) {
                            $byToken[$tokenId][] = $handler;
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
            }
        }

        self::$statementByKeyword = $byKeyword;
        self::$statementByToken = $byToken;
        self::$callableBodyByToken = $bodyByToken;
        self::$classHeaderHandlers = $classHeaders;
    }

    private static function buildWalkerTables(): void
    {
        /** @var array<string, list<LspWalkerFeatureHandler>> $byKeyword */
        $byKeyword = [];
        /** @var array<int, list<LspWalkerFeatureHandler>> $byToken */
        $byToken = [];

        foreach (self::features() as $feature) {
            $handlerClass = $feature->walkerHandler();
            if ($handlerClass === null) {
                continue;
            }

            $handler = new $handlerClass();
            $keywords = $handler::keywords();
            if ($keywords !== []) {
                foreach ($keywords as $kw) {
                    $byKeyword[strtolower($kw)][] = $handler;
                }
            } else {
                foreach ($handler::tokenIds() as $tokenId) {
                    $byToken[$tokenId][] = $handler;
                }
            }
        }

        self::$walkerByKeyword = $byKeyword;
        self::$walkerByToken = $byToken;
    }
}
