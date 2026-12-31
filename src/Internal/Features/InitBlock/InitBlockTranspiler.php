<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\InitBlock;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Features\PrimaryConstructor\PrimaryConstructorFeature;
use TypePHP\Lang\Internal\Features\PrimaryConstructor\PrimaryConstructorState;
use TypePHP\Lang\Internal\Language\StatementFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Transpiles depth-1 `init { ... }` blocks inside named classes with primary constructors
 * into `public function __construct(...) { [parent::__construct(...);] ... }`.
 *
 * @phpstan-import-type RelativeRelocation from TranspilerContext
 *
 * @internal
 */
final class InitBlockTranspiler implements StatementFeatureHandler
{
    public static function tokenIds(): array
    {
        return [\T_STRING];
    }

    public static function keywords(): array
    {
        return ['init'];
    }

    public static function scopes(): array
    {
        return ['file', 'classlike', 'callable', 'hook'];
    }

    public function handleStatement(
        TranspilerContext $ctx,
        ?int $pendingAttrStartIdx,
        ?int $pendingAttrStartOffset,
    ): bool {
        $stream = $ctx->stream();
        $tok = $stream->current();
        if ($tok === null || $tok->id !== \T_STRING || strtolower($tok->text) !== 'init') {
            return false;
        }

        $nextAfterInit = $stream->peekSignificant(1);
        if ($nextAfterInit !== null && $nextAfterInit->id === \ord('{')) {
            if ($ctx->scopeKind() === 'classlike') {
                $this->lowerInitBlock($ctx, $pendingAttrStartIdx, $pendingAttrStartOffset);
            } else {
                $ctx->reportOrThrow(new TranspileError(
                    'Initialization block `init {}` is only allowed in a named class with a primary constructor',
                    $stream->sourceFile(),
                    $tok->line,
                    'invalid_init_block',
                    $tok->pos,
                    $tok->pos + \strlen($tok->text),
                ));
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->current()?->id === \ord('{')) {
                    $stream->skipBalanced('{', '}');
                }
            }

            return true;
        }

        if ($ctx->scopeKind() === 'classlike' && $nextAfterInit !== null && $nextAfterInit->text === '(') {
            throw new TranspileError(
                'Use `init { ... }` without parentheses for primary constructor initialization blocks',
                $stream->sourceFile(),
                $tok->line,
                'invalid_init_block',
                $tok->pos,
                $tok->pos + \strlen($tok->text),
            );
        }

        return false;
    }

    /**
     * @throws TranspileError
     */
    private function lowerInitBlock(
        TranspilerContext $ctx,
        ?int $pendingAttrStartIdx,
        ?int $pendingAttrStartOffset,
    ): void {
        $stream = $ctx->stream();
        $patches = $ctx->patches();
        $source = $ctx->source();

        $initIdx = $stream->index();
        /** @var PhpToken $initTok */
        $initTok = $stream->advance();
        $initStart = $initTok->pos;
        $initEnd = $initStart + \strlen($initTok->text);

        $stream->skipTrivia();
        $openBrace = $stream->current();
        if ($openBrace === null || ! TokenStream::isOpenBrace($openBrace)) {
            return;
        }

        if ($ctx->isInAnonymousClass()) {
            $ctx->reportOrThrow(new TranspileError(
                'Initialization block `init {}` is only allowed in named classes with a primary constructor',
                $stream->sourceFile(),
                $initTok->line,
                'init_not_allowed_in_anonymous_class',
                $initStart,
                $initEnd,
            ));
            $stream->skipBalanced('{', '}');

            return;
        }

        $pending = $ctx->getFeatureState(PrimaryConstructorFeature::STATE_KEY);
        if (! $pending instanceof PrimaryConstructorState) {
            $ctx->reportOrThrow(new TranspileError(
                'Initialization block `init {}` is only allowed in a class with a primary constructor',
                $stream->sourceFile(),
                $initTok->line,
                'init_without_primary_constructor',
                $initStart,
                $initEnd,
            ));
            $stream->skipBalanced('{', '}');

            return;
        }

        if ($pending->emitted) {
            $ctx->reportOrThrow(new TranspileError(
                'A class can declare at most one `init {}` block',
                $stream->sourceFile(),
                $initTok->line,
                'duplicate_init_block',
                $initStart,
                $initEnd,
            ));
            $stream->skipBalanced('{', '}');

            return;
        }

        $pending->emitted = true;

        if ($pending->relocatedParentArgs !== null) {
            foreach (InitBlockSyntax::findManualParentConstructorCalls($stream) as $manualCall) {
                $ctx->reportOrThrow(new TranspileError(
                    'Cannot call `parent::__construct()` inside `init {}` when `extends Parent(...)` already forwards parent constructor arguments',
                    $stream->sourceFile(),
                    $manualCall['line'],
                    'duplicate_parent_constructor_call',
                    $manualCall['startOffset'],
                    $manualCall['endOffset'],
                ));
            }
        }

        $docSearchIdx = $pendingAttrStartIdx ?? $initIdx;
        $declStartOffset = $pendingAttrStartOffset ?? $initStart;
        $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);

        $needsSpaceBeforeBrace = $initEnd === $openBrace->pos;
        $ctorPrefix = 'public function __construct';

        if ($ctx->isLspMode()) {
            $paramsCode = $pending->relocatedParams['code'];
            $ctorNameOffset = \strlen('public function ');
            /** @var list<RelativeRelocation> $paramRels */
            $paramRels = [[
                'srcStart' => $initStart,
                'srcEnd' => $initEnd,
                'relGenStart' => $ctorNameOffset,
                'relGenEnd' => $ctorNameOffset + \strlen('__construct'),
            ]];
            $prefixLen = \strlen($ctorPrefix);
            foreach ($pending->relocatedParams['relocations'] as $rel) {
                $paramRels[] = [
                    'srcStart' => $rel['srcStart'],
                    'srcEnd' => $rel['srcEnd'],
                    'relGenStart' => $prefixLen + $rel['relGenStart'],
                    'relGenEnd' => $prefixLen + $rel['relGenEnd'],
                ];
            }
            $patches->add($initStart, $initEnd, $ctorPrefix . $paramsCode . ($needsSpaceBeforeBrace ? ' ' : ''), $paramRels);

            if ($pending->relocatedParentArgs !== null) {
                $parentPrefix = ' parent::__construct';
                $parentPrefixLen = \strlen($parentPrefix);
                /** @var list<RelativeRelocation> $parentRels */
                $parentRels = [];
                foreach ($pending->relocatedParentArgs['relocations'] as $rel) {
                    $parentRels[] = [
                        'srcStart' => $rel['srcStart'],
                        'srcEnd' => $rel['srcEnd'],
                        'relGenStart' => $parentPrefixLen + $rel['relGenStart'],
                        'relGenEnd' => $parentPrefixLen + $rel['relGenEnd'],
                    ];
                }
                $nextAfterBrace = $source[$openBrace->pos + 1] ?? '';
                $trailingSpace = ($nextAfterBrace !== '' && $nextAfterBrace !== ' ' && $nextAfterBrace !== "\t" && $nextAfterBrace !== "\n" && $nextAfterBrace !== "\r") ? ' ' : '';
                $patches->add(
                    $openBrace->pos + 1,
                    $openBrace->pos + 1,
                    $parentPrefix . $pending->relocatedParentArgs['code'] . ';' . $trailingSpace,
                    $parentRels,
                );
            }
        } else {
            $squishedParams = $ctx->collapsePhpSliceToSingleLine($pending->relocatedParams['code']);
            $patches->add($initStart, $initEnd, $ctorPrefix . $squishedParams . ($needsSpaceBeforeBrace ? ' ' : ''));

            if ($pending->relocatedParentArgs !== null) {
                $squishedParentArgs = $ctx->collapsePhpSliceToSingleLine($pending->relocatedParentArgs['code']);
                $nextAfterBrace = $source[$openBrace->pos + 1] ?? '';
                $trailingSpace = ($nextAfterBrace !== '' && $nextAfterBrace !== ' ' && $nextAfterBrace !== "\t" && $nextAfterBrace !== "\n" && $nextAfterBrace !== "\r") ? ' ' : '';
                $patches->add(
                    $openBrace->pos + 1,
                    $openBrace->pos + 1,
                    ' parent::__construct' . $squishedParentArgs . ';' . $trailingSpace,
                );
            }
        }

        $ctx->runInInitBlockScope(
            $declStartOffset,
            $existingDoc,
            $pending->ctorParamNames,
            $pending->ctorTypedVars,
            $pending->ctorTags,
        );
    }
}
