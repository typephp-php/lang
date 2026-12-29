<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;
use TypePHP\Lang\Tests\Support\FixtureLoader;

uses()->group('live-phpstan')->in('Feature/Check/CheckClosureVarHoistingLiveTest.php');
uses()->group('live-psalm')->in('Feature/Check/CheckPsalmLiveTest.php');
uses()->group('live-lsp')->in('Feature/Lsp/PhpantomLspLiveTest.php');

function fixturePath(string $relative = ''): string
{
    return FixtureLoader::path($relative);
}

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

    return $expr;
}
