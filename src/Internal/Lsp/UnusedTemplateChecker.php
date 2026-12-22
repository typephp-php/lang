<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;

/**
 * 100% regex-free LSP linter warning when a declared `.tphp` generic template parameter (`<T>`)
 * on a function, method, closure, arrow, non-empty classlike, or generic `type` alias is never used.
 *
 * Respects inner template shadowing, cross-template bounds/defaults, PHPDoc tag usages
 * (`@param`, `@var`, `@property`, `@method`, etc.), typestate `mutates` / `@self-out`,
 * and empty phantom/marker classes (`class Marker<T> {}`).
 *
 * @phpstan-type TemplateDecl array{
 *     name: string,
 *     startOffset: int,
 *     endOffset: int,
 *     used: bool
 * }
 * @phpstan-type TemplateScope array{
 *     kind: 'classlike'|'callable'|'alias',
 *     isNonEmpty: bool,
 *     params: list<TemplateDecl>
 * }
 *
 * @internal
 */
final class UnusedTemplateChecker extends TphpWalker
{
    /**
     * @var list<TemplateScope>
     */
    private array $templateScopes = [];

    /**
     * Tracks whether the active classlike / callable / alias frame pushed a template scope.
     *
     * @var list<bool>
     */
    private array $pushedScopeFlags = [];

    private function __construct(string $source)
    {
        parent::__construct($source);
    }

    /**
     * Scans `$source` and returns yellow warning diagnostics for unused `.tphp` `<T>` template parameters.
     *
     * @return list<array<string, mixed>>
     */
    public static function check(string $source): array
    {
        if ($source === '' || ! str_contains($source, '<')) {
            return [];
        }

        $checker = new self($source);
        $checker->scanBlock(stopAtCloseBrace: false);

        usort($checker->diagnostics, static function (array $a, array $b): int {
            /** @var array{start: array{line: int, character: int}} $ra */
            $ra = $a['range'];
            /** @var array{start: array{line: int, character: int}} $rb */
            $rb = $b['range'];

            if ($ra['start']['line'] !== $rb['start']['line']) {
                return $ra['start']['line'] <=> $rb['start']['line'];
            }

            return $ra['start']['character'] <=> $rb['start']['character'];
        });

        return $checker->diagnostics;
    }

    protected function skipTrivia(): void
    {
        $stream = $this->stream;
        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null || ! TokenStream::isTrivia($tok)) {
                return;
            }
            if ($tok->id === \T_DOC_COMMENT && $this->templateScopes !== []) {
                $this->markUsedInDocblock($tok->text);
            }
            $stream->advance();
        }
    }

    protected function onEnterClassLike(string $name, ?PhpToken $precedingDoc): void
    {
        $this->pushedScopeFlags[] = false;
    }

    protected function onAfterClassLikeTemplates(?PhpToken $precedingDoc): void
    {
        if ($precedingDoc !== null) {
            $this->markUsedInDocblock($precedingDoc->text);
        }
    }

    protected function onClassLikeBodyOpened(bool $isNonEmpty): void
    {
        if ($this->pushedScopeFlags !== [] && $this->pushedScopeFlags[\count($this->pushedScopeFlags) - 1] && $this->templateScopes !== []) {
            $topIdx = \count($this->templateScopes) - 1;
            $topScope = $this->templateScopes[$topIdx];
            $topScope['isNonEmpty'] = $isNonEmpty;
            $this->templateScopes[$topIdx] = $topScope;
        }
    }

    protected function onExitClassLike(): void
    {
        if (array_pop($this->pushedScopeFlags) === true) {
            $this->popAndReportTemplateScope();
        }
    }

    protected function onEnterCallable(bool $isStatic, ?PhpToken $precedingDoc): void
    {
        $this->pushedScopeFlags[] = false;
    }

    protected function onAfterCallableTemplates(?PhpToken $precedingDoc): void
    {
        if ($precedingDoc !== null) {
            $this->markUsedInDocblock($precedingDoc->text);
        }
    }

    protected function onExitCallable(): void
    {
        if (array_pop($this->pushedScopeFlags) === true) {
            $this->popAndReportTemplateScope();
        }
    }

    protected function onTemplateEntriesCommitted(string $ownerKind, array $entries): void
    {
        $this->pushParsedTemplateEntries($ownerKind, $entries);
        if ($this->pushedScopeFlags !== []) {
            array_pop($this->pushedScopeFlags);
            $this->pushedScopeFlags[] = true;
        }
    }

    protected function onEnterTypeAlias(string $aliasName, array $entries): void
    {
        if ($entries !== []) {
            $this->pushParsedTemplateEntries('alias', $entries);
            $this->pushedScopeFlags[] = true;
        } else {
            $this->pushedScopeFlags[] = false;
        }
    }

    protected function onExitTypeAlias(): void
    {
        if (array_pop($this->pushedScopeFlags) === true) {
            $this->popAndReportTemplateScope();
        }
    }

    protected function onTypeExpression(TypeExpression $expr): void
    {
        $this->markUsedInPhpDoc($expr->phpDocType);
    }

    protected function onGenericArgs(
        string $context,
        ?string $rawTarget,
        ?string $memberName,
        array $phpDocArgs,
        int $genStart,
        int $genEnd,
    ): void {
        $this->markUsedInPhpDoc(implode(', ', $phpDocArgs));
    }

    protected function onMutatesGenericArgs(bool $isStatic, array $phpDocArgs, int $genStart, int $genEnd): void
    {
        $this->markUsedInPhpDoc(implode(', ', $phpDocArgs));
        $this->markEnclosingClassTypestateSlots(\count($phpDocArgs));
    }

    protected function onMutatesType(?TypeExpression $expr): void
    {
        $this->markEnclosingClassTypestateSlots(null);
    }

    /**
     * @param 'classlike'|'callable'|'alias' $kind
     * @param list<array{name: string, startOffset: int, endOffset: int, bound: ?TypeExpression, default: ?TypeExpression}> $entries
     */
    private function pushParsedTemplateEntries(string $kind, array $entries): void
    {
        /** @var list<TemplateDecl> $params */
        $params = [];
        foreach ($entries as $entry) {
            $params[] = [
                'name' => $entry['name'],
                'startOffset' => $entry['startOffset'],
                'endOffset' => $entry['endOffset'],
                'used' => false,
            ];
        }

        $this->templateScopes[] = [
            'kind' => $kind,
            'isNonEmpty' => $kind !== 'classlike',
            'params' => $params,
        ];

        foreach ($entries as $entry) {
            if ($entry['bound'] !== null) {
                $this->markUsedInPhpDoc($entry['bound']->phpDocType, excludeSelf: $entry['name']);
            }
            if ($entry['default'] !== null) {
                $this->markUsedInPhpDoc($entry['default']->phpDocType, excludeSelf: $entry['name']);
            }
        }
    }

    private function popAndReportTemplateScope(): void
    {
        $scope = array_pop($this->templateScopes);
        if ($scope === null) {
            return;
        }

        if ($scope['kind'] === 'classlike' && ! $scope['isNonEmpty']) {
            return;
        }

        foreach ($scope['params'] as $param) {
            if ($param['used']) {
                continue;
            }

            $startPos = $this->offsetToUtf16Position($param['startOffset']);
            $endPos = $this->offsetToUtf16Position($param['endOffset']);

            $this->diagnostics[] = [
                'range' => [
                    'start' => ['line' => $startPos['line'], 'character' => $startPos['column']],
                    'end' => ['line' => $endPos['line'], 'character' => $endPos['column']],
                ],
                'severity' => 2,
                'source' => 'tphp',
                'code' => 'unused_template_parameter',
                'message' => "Generic type parameter '{$param['name']}' is declared but never used",
            ];
        }
    }

    private function markEnclosingClassTypestateSlots(?int $argCount): void
    {
        for ($i = \count($this->templateScopes) - 1; $i >= 0; $i--) {
            if ($this->templateScopes[$i]['kind'] !== 'classlike') {
                continue;
            }

            $scope = $this->templateScopes[$i];
            /** @var list<TemplateDecl> $updatedParams */
            $updatedParams = [];
            foreach ($scope['params'] as $pIdx => $param) {
                if ($argCount === null || $pIdx < $argCount) {
                    $param['used'] = true;
                }
                $updatedParams[] = $param;
            }
            $scope['params'] = $updatedParams;
            $this->templateScopes[$i] = $scope;

            return;
        }
    }

    private function markTemplateNameUsed(string $name): void
    {
        for ($i = \count($this->templateScopes) - 1; $i >= 0; $i--) {
            $scope = $this->templateScopes[$i];
            $matched = false;
            foreach ($scope['params'] as $pIdx => $param) {
                if ($param['name'] === $name) {
                    $scope['params'][$pIdx]['used'] = true;
                    $matched = true;
                }
            }
            if ($matched) {
                $this->templateScopes[$i] = $scope;

                return;
            }
        }
    }

    private function markUsedInPhpDoc(string $phpDoc, ?string $excludeSelf = null): void
    {
        if ($this->templateScopes === [] || $phpDoc === '') {
            return;
        }

        $len = \strlen($phpDoc);
        $inQuote = null;
        /** @var list<string> $delimStack */
        $delimStack = [];
        $i = 0;

        while ($i < $len) {
            $ch = $phpDoc[$i];

            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i += 2;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                $i++;

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
                $i++;

                continue;
            }

            if ($ch === '{' || $ch === '(' || $ch === '<' || $ch === '[') {
                $delimStack[] = $ch;
                $i++;

                continue;
            }

            if ($ch === '}' || $ch === ')' || $ch === '>' || $ch === ']') {
                if ($delimStack !== []) {
                    array_pop($delimStack);
                }
                $i++;

                continue;
            }

            if ($ch === '$') {
                $i++;
                while ($i < $len && (ctype_alnum($phpDoc[$i]) || $phpDoc[$i] === '_' || \ord($phpDoc[$i]) >= 128)) {
                    $i++;
                }

                continue;
            }

            if (ctype_alpha($ch) || $ch === '_' || \ord($ch) >= 128) {
                $start = $i;
                $i++;
                while ($i < $len) {
                    $c = $phpDoc[$i];
                    if (ctype_alnum($c) || $c === '_' || \ord($c) >= 128) {
                        $i++;

                        continue;
                    }
                    if ($c === '-' && $i + 1 < $len && (ctype_alpha($phpDoc[$i + 1]) || $phpDoc[$i + 1] === '_')) {
                        $i++;

                        continue;
                    }

                    break;
                }

                $ident = substr($phpDoc, $start, $i - $start);
                if (str_contains($ident, '-') || ($excludeSelf !== null && $ident === $excludeSelf)) {
                    continue;
                }

                $prevChar = $start > 0 ? $phpDoc[$start - 1] : '';
                $prevTwo = $start > 1 ? substr($phpDoc, $start - 2, 2) : '';
                $nextChar = $i < $len ? $phpDoc[$i] : '';

                $inShapeBrace = $delimStack !== [] && $delimStack[\count($delimStack) - 1] === '{';
                $isShapeKey = $inShapeBrace && self::isFollowedByShapeColon($phpDoc, $i, $len);

                if ($prevChar !== '\\' && $nextChar !== '\\' && $prevTwo !== '::' && ! $isShapeKey) {
                    $this->markTemplateNameUsed($ident);
                }

                continue;
            }

            $i++;
        }
    }

    private function markUsedInDocblock(string $docText): void
    {
        if ($this->templateScopes === [] || ! str_contains($docText, '@')) {
            return;
        }

        foreach (TphpSyntax::extractNormalizedDocTags($docText) as $entry) {
            $tagName = $entry['tag'];
            if (
                $tagName === '@template'
                || $tagName === '@template-covariant'
                || $tagName === '@template-contravariant'
            ) {
                continue;
            }

            if ($tagName === '@self-out' || $tagName === '@this-out') {
                $this->markEnclosingClassTypestateSlots(null);
            }

            if ($entry['body'] !== '') {
                $this->markUsedInPhpDoc($entry['body']);
            }
        }
    }

    private static function isFollowedByShapeColon(string $text, int $from, int $len): bool
    {
        $j = $from;
        while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t")) {
            $j++;
        }
        if ($j < $len && $text[$j] === '?') {
            $j++;
            while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t")) {
                $j++;
            }
        }

        return $j < $len && $text[$j] === ':' && ($j + 1 >= $len || $text[$j + 1] !== ':');
    }
}
