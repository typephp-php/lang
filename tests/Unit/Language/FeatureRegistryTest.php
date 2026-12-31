<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Language\CallableBodyFeatureHandler;
use TypePHP\Lang\Internal\Language\ClassHeaderFeatureHandler;
use TypePHP\Lang\Internal\Language\CompletionFeatureHandler;
use TypePHP\Lang\Internal\Language\FeatureRegistry;
use TypePHP\Lang\Internal\Language\FormatterFeatureHandler;
use TypePHP\Lang\Internal\Language\HierarchyFeatureHandler;
use TypePHP\Lang\Internal\Language\HoverFeatureHandler;
use TypePHP\Lang\Internal\Language\LanguageFeature;
use TypePHP\Lang\Internal\Language\LspWalkerFeatureHandler;
use TypePHP\Lang\Internal\Language\StatementFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerFeatureHandler;
use TypePHP\Lang\Tests\Support\PhpSubprocess;

afterEach(function (): void {
    FeatureRegistry::reset();
});

it('registers features with unique names and valid capability interfaces', function (): void {
    $features = FeatureRegistry::features();
    expect($features)->not()->toBeEmpty();

    $names = [];
    foreach ($features as $feature) {
        expect($feature)->toBeInstanceOf(LanguageFeature::class);
        $name = $feature->name();
        expect($name)->not()->toBe('');
        expect($names)->not()->toContain($name);
        $names[] = $name;

        foreach ($feature->transpilerHandlers() as $handlerClass) {
            expect(class_exists($handlerClass))->toBeTrue();
            $handler = new $handlerClass();
            expect($handler)->toBeInstanceOf(TranspilerFeatureHandler::class);
            expect(
                $handler instanceof StatementFeatureHandler
                || $handler instanceof CallableBodyFeatureHandler
                || $handler instanceof ClassHeaderFeatureHandler,
            )->toBeTrue();
        }

        if ($feature->hierarchyHandler() !== null) {
            expect(is_subclass_of($feature->hierarchyHandler(), HierarchyFeatureHandler::class))->toBeTrue();
        }
        if ($feature->formatterHandler() !== null) {
            expect(is_subclass_of($feature->formatterHandler(), FormatterFeatureHandler::class))->toBeTrue();
        }
        if ($feature->walkerHandler() !== null) {
            expect(is_subclass_of($feature->walkerHandler(), LspWalkerFeatureHandler::class))->toBeTrue();
        }
        if ($feature->hoverHandler() !== null) {
            expect(is_subclass_of($feature->hoverHandler(), HoverFeatureHandler::class))->toBeTrue();
        }
        if ($feature->completionHandler() !== null) {
            expect(is_subclass_of($feature->completionHandler(), CompletionFeatureHandler::class))->toBeTrue();
        }
    }

    expect($names)->toContain('primary-constructor', 'init-block', 'short-function');
});

it('builds deterministic indexed dispatch tables and clears cleanly on reset', function (): void {
    $statementByKeyword = FeatureRegistry::statementHandlersByKeyword();
    expect($statementByKeyword)->toHaveKey('init');
    expect($statementByKeyword['init'])->toHaveCount(1);

    $bodyByToken = FeatureRegistry::callableBodyHandlersByToken();
    expect($bodyByToken)->toHaveKey(\T_DOUBLE_ARROW);
    expect($bodyByToken[\T_DOUBLE_ARROW])->toHaveCount(1);

    expect(FeatureRegistry::classHeaderHandlers())->toHaveCount(1);
    expect(FeatureRegistry::hierarchyHandlers())->toHaveCount(1);

    $walkerByKeyword = FeatureRegistry::walkerHandlersByKeyword();
    expect($walkerByKeyword)->toHaveKey('init');

    FeatureRegistry::reset();

    expect(FeatureRegistry::statementHandlersByKeyword())->toHaveKey('init');
    expect(FeatureRegistry::callableBodyHandlersByToken())->toHaveKey(\T_DOUBLE_ARROW);
});

it('never autoloads Formatter or LSP feature handlers during runtime transpilation', function (): void {
    $autoload = var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true);
    $code = <<<PHP
        require {$autoload};

        use TypePHP\\Lang\\Internal\\Language\\FeatureRegistry;
        use TypePHP\\Lang\\Lang;

        \$source = <<<'TPHP'
        <?php
        class User(public string \$name) {
            init {
                \$this->name = trim(\$name);
            }
            public function greet(): string => "hi {\$this->name}";
        }
        TPHP;

        \$out = Lang::transpile(\$source, 'User.tphp');
        if (! str_contains(\$out, 'public function __construct')) {
            fwrite(\\STDERR, "Unexpected transpile output\\n");
            exit(2);
        }

        \$leaked = [];
        foreach (FeatureRegistry::features() as \$feature) {
            foreach ([
                \$feature->formatterHandler(),
                \$feature->walkerHandler(),
                \$feature->hoverHandler(),
                \$feature->completionHandler(),
            ] as \$cls) {
                if (\$cls !== null && class_exists(\$cls, autoload: false)) {
                    \$leaked[] = \$cls;
                }
            }
        }

        echo json_encode(array_values(array_unique(\$leaked)), \\JSON_THROW_ON_ERROR);
        PHP;

    $result = PhpSubprocess::run($code);
    expect($result['exitCode'])->toBe(0, $result['stderr']);
    expect(json_decode($result['stdout'], true, 512, \JSON_THROW_ON_ERROR))->toBe([]);
});
