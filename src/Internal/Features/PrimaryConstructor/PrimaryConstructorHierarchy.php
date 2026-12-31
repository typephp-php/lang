<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\PrimaryConstructor;

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\HierarchyFeatureHandler;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * Scans promoted properties declared inside a primary constructor `class Foo(...)`
 * into `$invariantProps` (handling untyped, `mixed`/template, and PHP 8.4 hooks).
 *
 * @internal
 */
final class PrimaryConstructorHierarchy implements HierarchyFeatureHandler
{
    public function extractClassMembers(
        TokenStream $stream,
        array $classTemplates,
        array $classAliases,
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
                        $propType = TypeParser::parse($stream, $classTemplates, $classAliases, isProperty: true, isReturn: false, deferUnknownError: true);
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
                    $hasSet = HierarchySymbolScanner::internalScanHookBlockHasSet($stream);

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
}
