<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;
use TypePHP\Lang\Internal\Lsp\TphpWalker;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;

/**
 * Lightweight per-walk facade exposing `TphpWalker` operations to `LspWalkerFeatureHandler`s.
 *
 * @phpstan-import-type TemplateHeaderEntry from TphpWalker
 *
 * @internal
 */
final readonly class WalkerContext
{
    public function __construct(
        private TphpWalker $walker,
    ) {
    }

    public function stream(): TokenStream
    {
        return $this->walker->internalStream();
    }

    /**
     * @return 'file'|'classlike'|'callable'|'hook'
     */
    public function scopeKind(): string
    {
        return $this->walker->internalScopeKind();
    }

    /**
     * @return array<string, true>
     */
    public function templates(): array
    {
        return $this->walker->internalTemplates();
    }

    /**
     * @param array<string, true> $templates
     */
    public function setTemplates(array $templates): void
    {
        $this->walker->internalSetTemplates($templates);
    }

    /**
     * @return array<string, string>
     */
    public function dummyAliasNatives(): array
    {
        return $this->walker->internalDummyAliasNatives();
    }

    /**
     * @return list<TemplateHeaderEntry>|null
     */
    public function parseTemplateHeaderEntries(): ?array
    {
        return $this->walker->internalParseTemplateHeaderEntries();
    }

    public function parseAndInspectType(bool $isProperty, bool $isReturn, bool $allowBodylessReturn = true): ?TypeExpression
    {
        return $this->walker->internalParseAndInspectType($isProperty, $isReturn, $allowBodylessReturn);
    }

    /**
     * @param list<TemplateHeaderEntry> $entries
     */
    public function enterTypeAlias(string $aliasName, array $entries): void
    {
        $this->walker->internalEnterTypeAlias($aliasName, $entries);
    }

    public function exitTypeAlias(): void
    {
        $this->walker->internalExitTypeAlias();
    }

    /**
     * @param list<string> $localNames
     */
    public function reportImportTypeNames(array $localNames): void
    {
        $this->walker->internalOnImportTypeNames($localNames);
    }

    /**
     * @param list<array{importedName: string, importedStart: int, importedEnd: int, localName: string, localStart: int, localEnd: int}> $entries
     * @param 'class'|'method'|'function'|null $sourceKind
     */
    public function reportImportTypeStatement(
        array $entries,
        ?string $sourceKind,
        ?string $rawTarget,
        ?string $memberName,
        int $sourceStart = 0,
        int $sourceEnd = 0,
    ): void {
        $this->walker->internalOnImportTypeStatement($entries, $sourceKind, $rawTarget, $memberName, $sourceStart, $sourceEnd);
    }

    public function reportTypeExpression(TypeExpression $expr): void
    {
        $this->walker->internalOnTypeExpression($expr);
    }

    /**
     * @param list<string> $varNames
     */
    public function reportTypedLocalDeclared(array $varNames, TypeExpression $type, bool $hasInitializer): void
    {
        $this->walker->internalOnTypedLocalDeclared($varNames, $type, $hasInitializer);
    }

    public function runInInitBlockScope(?PhpToken $precedingDoc): void
    {
        $this->walker->internalRunInInitBlockScope($precedingDoc);
    }
}
