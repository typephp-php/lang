# Contributing a `.tphp` Syntax Feature

TypePHP Lang organizes syntax features as vertical slices under `src/Internal/Features/<FeatureName>/`, backed by narrow `@internal` capability interfaces under `src/Internal/Language/`.

This layout lets you add, read, or modify a feature in **one folder** without hunting across `Transpiler.php`, `Formatter.php`, sorters, and LSP analyzers while keeping runtime JIT transpilation fast (O(1) trigger lookup) and free of Formatter/LSP dependencies.

---

## 1. Feature Folder Layout

Create a directory per syntax feature under `src/Internal/Features/<FeatureName>/`:

```text
src/Internal/Features/<FeatureName>/
├── <FeatureName>Feature.php      # Implements LanguageFeature (descriptor only)
├── <FeatureName>Syntax.php       # Shared token-based recognizer (zero regexes)
├── <FeatureName>Transpiler.php   # Implements one or more Transpiler capability interfaces
├── <FeatureName>Hierarchy.php    # Optional: implements HierarchyFeatureHandler
├── <FeatureName>Formatter.php    # Optional: implements FormatterFeatureHandler
└── <FeatureName>Lsp.php          # Optional: implements Walker / Hover / Completion interfaces
```

Use existing slices as reference examples:
- **Statement-start constructs:** [InitBlock](file:///home/rcalicdan/typephp-lang/src/Internal/Features/InitBlock/) (`init { ... }`), [TypeAlias](file:///home/rcalicdan/typephp-lang/src/Internal/Features/TypeAlias/) (`type Foo = ...;`), [ImportType](file:///home/rcalicdan/typephp-lang/src/Internal/Features/ImportType/) (`import type ... from ...;`)
- **Fallback statement construct:** [TypedLocal](file:///home/rcalicdan/typephp-lang/src/Internal/Features/TypedLocal/) (`positive-int $x = 1;`)
- **Callable body constructs:** [ShortFunction](file:///home/rcalicdan/typephp-lang/src/Internal/Features/ShortFunction/) (`=> expr;` + shared `void`/`never` arrow body lowering), [ShortClosure](file:///home/rcalicdan/typephp-lang/src/Internal/Features/ShortClosure/) (`fn (...) { ... }` & `fn (...): void => ...`)
- **Shorthand arrow expression:** [ShorthandGenericArrow](file:///home/rcalicdan/typephp-lang/src/Internal/Features/ShorthandGenericArrow/) (`[static] <T>(...) => ...`)
- **Return & parameter clauses:** [MutatesClause](file:///home/rcalicdan/typephp-lang/src/Internal/Features/MutatesClause/) (`mutates <...>`), [OutParam](file:///home/rcalicdan/typephp-lang/src/Internal/Features/OutParam/) (`out Type &$x`)
- **Stateful class-header construct:** [PrimaryConstructor](file:///home/rcalicdan/typephp-lang/src/Internal/Features/PrimaryConstructor/) (`class Foo(...) : Parent(...) {}`)

> **Why separate per-layer classes?**
> `LanguageFeature` returns `class-string` references rather than instances. Runtime transpilation (`Lang::transpile()`) only autoloads `*Transpiler` (and `*Syntax`), never `*Formatter` or `*Lsp`.

---

## 2. Capability Interfaces (`src/Internal/Language/`)

Implement **only** the interfaces your feature actually needs:

| Interface | When to use | Key methods |
| --- | --- | --- |
| `LanguageFeature` | Required descriptor for every feature | `name()`, `transpilerHandlers()`, `hierarchyHandler()`, `formatterHandler()`, `walkerHandler()`, `hoverHandler()`, `completionHandler()` |
| `StatementFeatureHandler` | Syntax starts at statement position (return `tokenIds() === [] && keywords() === []` for fallback handlers like `TypedLocal`) | `tokenIds()`, `keywords()`, `scopes()`, `handleStatement(TranspilerContext $ctx, ...)` |
| `CallableBodyFeatureHandler` | Alternative callable body after a signature (e.g. `=> expr;` or `fn (...) { ... }`) | `triggerTokenIds()`, `handleCallableBody(TranspilerContext $ctx, ...)` |
| `ShorthandArrowFeatureHandler` | Shorthand generic arrow expressions (`[static] <T>(...) => ...`) | `tryProcess(TranspilerContext $ctx, ...)` |
| `ReturnClauseFeatureHandler` | Optional clause after return type (e.g. `mutates <...>`) | `keywords()`, `handleReturnClause(TranspilerContext $ctx, ...)` |
| `ParamModifierFeatureHandler` | Optional parameter modifier before type hint (e.g. `out Type &$x`) | `keywords()`, `consumeParamModifier(...)`, `validateAfterByRef(...)` |
| `ClassHeaderFeatureHandler` | Class header syntax (e.g. `class Foo(...)`) | `prescanClassHeader(...)`, `validateUnpromotedParams(...)`, `emitClassHeader(...)` |
| `HierarchyFeatureHandler` | Feature declares class members needed for parent invariance checks | `extractClassMembers(TokenStream $stream, ...)` |
| `FormatterFeatureHandler` | Formatting hints or class-member boundaries for `Formatter` / sorters | `classifyStatementStart(...)`, `isBraceBlockClassMember(...)`, `measureMethodBodyEnd(...)` |
| `LspWalkerFeatureHandler` | Statement-level LSP walk shared by `GenericArityChecker`, `UnusedTemplateChecker`, and `TphpStructureChecker` | `tokenIds()`, `keywords()`, `scopes()`, `handleStatement(WalkerContext $ctx)` |
| `HoverFeatureHandler` | Class-member inspection in `HoverEnricher` | `inspectClassMember(TokenStream $stream, ...)` |
| `CompletionFeatureHandler` | Keyword suggestions and block classification in `CompletionEnricher` | `collectKeywords(...)`, `classifyBlockStart(...)` |

### Passing state between cooperating features

Avoid adding feature-specific properties to `Transpiler`. Use `TranspilerContext::getFeatureState()` / `setFeatureState()` keyed by a `STATE_KEY` constant on the owning `*Feature` class (see `PrimaryConstructorFeature::STATE_KEY` and `PrimaryConstructorState`).

---

## 3. Registering the Feature

Add your descriptor class to `FeatureRegistry::FEATURES` in [FeatureRegistry.php](file:///home/rcalicdan/typephp-lang/src/Internal/Language/FeatureRegistry.php):

```php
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
    MyFeature::class,
];
```

Entries are evaluated in list order when multiple handlers share the same trigger token or keyword. There is no filesystem scanning or reflection discovery.

---

## 4. What Does *Not* Need a Feature Class

- **Static analysis (`src/Internal/Check/`)** and **AOT build (`src/Internal/Build/`)** consume already-transpiled PHP output and do not need feature handlers.
- **Shared core parsing infrastructure** (`TokenStream`, `TypeParser`, `TphpSyntax`, `DocblockMerger`, `ClosureCaptureScanner`, `StrictTypesEnforcer`) stays in `src/Internal/Transpiler/`.
- Keep all syntax recognition 100% **regex-free** using `\PhpToken` / `TokenStream` inside `<FeatureName>Syntax.php`.

---

## 5. Versioning & Cache Invalidation

- If your change alters **emitted PHP output** (or fixes a transpiler bug), bump `Transpiler::CACHE_VERSION` in [Transpiler.php](file:///home/rcalicdan/typephp-lang/src/Internal/Transpiler/Transpiler.php). That automatically invalidates the JIT preprocessor cache, `tphp check` shadow cache, LSP shadow workspace, and `tphp fmt` manifest.
- If your change alters **formatted output only**, bump `FormatOptions::FORMATTER_VERSION` in [FormatOptions.php](file:///home/rcalicdan/typephp-lang/src/Internal/Formatter/FormatOptions.php).

---

## 6. Contributor Test Checklist

For every new or updated syntax feature, add tests under `tests/Unit/Features/<FeatureName>/` covering:

1. **Transpiler & `SourceMap`**: normal mode, `lspMode: true`, tolerant error recovery, 1:1 line preservation, and invalid-syntax diagnostics (`TranspileError`).
2. **Formatter & Sorters**: PER-CS compliance, idempotency (formatting twice produces identical output), and `ClassMethodSorter` / `ClassPropertySorter` interaction.
3. **LSP**: `TphpWalker` checkers (`GenericArityChecker`, `UnusedTemplateChecker`, `TphpStructureChecker`), `HoverEnricher`, and `CompletionEnricher`.
4. **Registry invariants**: `tests/Unit/Language/FeatureRegistryTest.php` automatically verifies interface compliance, unique names, and that runtime transpilation never loads `*Formatter` or `*Lsp` classes.

Other unit tests are grouped by subsystem and concern under `tests/Unit/Transpiler/{Core,Syntax,Hardening}/`, `tests/Unit/Formatter/{Core,Sorting}/`, and `tests/Unit/Lsp/{Transport,Diagnostics,Enrichment}/`.

Before opening a PR, run:

```bash
composer qa
vendor/bin/pest --compact
vendor/bin/psalm --no-progress
```
