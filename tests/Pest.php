<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;
use TypePHP\Lang\Tests\Support\FixtureLoader;

/*
|--------------------------------------------------------------------------
| Pest Groups (auto-applied centrally by path)
|--------------------------------------------------------------------------
*/
uses()->group('live-phpstan')->in('Feature/Check/CheckClosureVarHoistingLiveTest.php');
uses()->group('live-psalm')->in('Feature/Check/CheckPsalmLiveTest.php');
uses()->group('live-lsp')->in('Feature/Lsp/PhpantomLspLiveTest.php');

if (! \function_exists('fixturePath')) {
    function fixturePath(string $relative = ''): string
    {
        return FixtureLoader::path($relative);
    }
}

if (! \function_exists('parseType')) {
    /**
     * @param array<string, true> $templates
     * @param array<string, string> $aliasNativeTypes
     */
    function parseType(
        string $typeSource,
        array $templates = [],
        array $aliasNativeTypes = [],
        bool $isProperty = false,
        bool $isReturn = false,
    ): TypeExpression {
        $stream = TokenStream::fromSource('<?php ' . $typeSource, 'type.tphp');
        $stream->advance();

        $expr = TypeParser::parse($stream, $templates, $aliasNativeTypes, $isProperty, $isReturn);
        expect($expr)->not()->toBeNull();

        /** @var TypeExpression $expr */
        return $expr;
    }
}

if (! \function_exists('formatTphp')) {
    function formatTphp(string $source, ?FormatOptions $options = null): string
    {
        return Formatter::format($source, $options ?? new FormatOptions());
    }
}
