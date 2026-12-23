<h1 align="center">TypePHP Lang (<code>.tphp</code>)</h1>

<p align="center">
  <b>No mandatory dev build step. Zero DocBlock boilerplate. 1:1 exact line numbers.<br>
  A typed PHP 8.3+ superset with native PHPDoc interop, PHPStan analysis, and runtime reified generics.</b>
</p>

<p align="center">
	<a href="https://github.com/typephp-php/lang/actions"><img src="https://github.com/typephp-php/lang/actions/workflows/ci.yml/badge.svg" alt="Build Status"></a>
	<a href="https://packagist.org/packages/typephp/lang"><img src="https://img.shields.io/packagist/v/typephp/lang.svg?style=flat&color=blue" alt="Latest Stable Version"></a>
	<a href="https://packagist.org/packages/typephp/lang"><img src="https://img.shields.io/packagist/dt/typephp/lang.svg?style=flat&color=green" alt="Total Downloads"></a>
	<a href="https://choosealicense.com/licenses/mit/"><img src="https://img.shields.io/packagist/l/typephp/lang.svg?style=flat" alt="License"></a>
	<a href="https://packagist.org/packages/typephp/lang"><img src="https://img.shields.io/packagist/php-v/typephp/lang.svg?style=flat" alt="PHP Version"></a>
	<a href="https://phpstan.org/"><img src="https://img.shields.io/badge/PHPStan-Level%20MAX-brightgreen.svg?style=flat" alt="PHPStan Level MAX"></a>
</p>

---

TypePHP Lang (`typephp/lang`) is a structural **`.tphp` → PHP 8.3+ transpiler**, **incremental AOT builder**, **PSR-12 formatter**, **PHPStan bridge (`tphp check`)**, and **stdio LSP proxy (`tphp lsp`)** powered by [`typephp/typephp`](https://github.com/typephp-php/typephp).

Write concise generics (`class Box<T>`), upper bounds (`of`), variance (`covariant` / `contravariant`), array shapes, refined scalars (`positive-int`), arrow callables (`(T) => R`), multi-line auto-capturing short closures (`fn (...) { ... }`), scoped `type` / `import type` aliases, `mutates` typestates, and `out` parameters — then **edit and run immediately via JIT** with zero build step in development.

Unlike transpilers that require `.d.ts`-style declaration overlays or rewrite external libraries, `.tphp` works **bidirectionally on top of standard PHPDoc-annotated `.php` code**, lets you apply `<T>` syntax directly onto existing `@template` / `@phpstan-type` classes and Composer packages, and compiles down to clean, readable PHP 8.3+ with **zero lock-in** (`typephp/lang` can be uninstalled completely in production).

**[Read the TypePHP Lang Documentation »](https://typephp.dev/lang/)** | **[Try It Online in the Playground »](https://typephp.dev/playground)** | **[TypePHP Core »](https://typephp.dev/)**

---

## Try It Online

Test `.tphp` syntax, inspect Phase 1 compiled PHP and Phase 2 transformed ASTs, and execute live PHP 8.5 directly in your browser via the **[Interactive WebAssembly Playground](https://typephp.dev/playground)**.

---

## Installation

Install `typephp/lang` as a development dependency via Composer (PHP 8.3+):

```bash
composer require --dev typephp/lang
```

*(Optional)* Add PHPStan for offline static analysis via `tphp check`:

```bash
composer require --dev phpstan/phpstan
```

`typephp/typephp` is already a required dependency of `typephp/lang` and is installed automatically. Only require it directly if you want to **keep Phase 2 runtime enforcement in production** after `composer install --no-dev` removes `typephp/lang`:

```bash
composer require typephp/typephp
```

*Note: `typephp/lang` boots automatically via Composer's autoloader in 3 modes (`full` for runtime/tests, `preprocessor` for parallel test discovery like `pest --parallel` and `paratest`, and `skip` for tools like PHPStan, Pint, Psalm, and Composer).*

---

## Three Ways to Run `.tphp`

The exact same `.tphp` codebase supports three adoption strategies via `typephp.php` and `composer.json`:

| Mode | Configuration | Runtime Cost | Best For |
| :--- | :--- | :--- | :--- |
| **Static-Only (Erased)** | `'enabled' => false` + `tphp check` in CI (`typephp/lang` in `require-dev`; `typephp/typephp` removed transitively by `--no-dev`) | **Zero** (native PHP 8.3+ hints only) | TypeScript-style workflows relying on PHPStan |
| **Hybrid (Recommended)** | `'enabled' => true` in dev/tests + `tphp check` in CI (`typephp/lang` in `require-dev`, AOT-built for prod) | **Zero in prod** | Catching dynamic JSON/DB/API bugs in dev/tests with zero prod overhead |
| **Full (Static + Runtime)** | `tphp check` in CI + promote `typephp/typephp` to direct `require` | Active `\WeakMap` & PHPDoc guards | Strict live enforcement (`throw` or `report` audit mode) in production |

---

## Quick Start

### 1. Initialize Configuration

Create `typephp.php` (or safely append only the `'lang'` section to an existing one) and auto-scaffold `tphp_autoload.php`:

```bash
vendor/bin/tphp config:init
# alias: vendor/bin/tphp init
```

Run `composer dump-autoload` once if `tphp_autoload.php` was registered in `composer.json`.

### 2. Write a `.tphp` File

No `declare(strict_types=1);` needed — `StrictTypesEnforcer` injects it automatically on line 1 with zero line-drift:

```tphp
<?php

namespace App\Collections;

use TypePHP\TypePHP;

class Box<covariant T>
{
    public list<T> $items = [];

    public function add(T $item): void
    {
        $this->items[] = $item;
    }

    public function map<R>((T) => R $fn): list<R>
    {
        return array_map($fn, $this->items);
    }
}

$users = new Box<User>();
$users->add(new User('Alice'));
echo TypePHP::getGenericType($users); // App\Models\User

$users->add(new Product('SKU-100'));
// Throws TypePHP\Exception\TypeError on this exact .tphp line!
```

### 3. Run Immediately (No Build Step)

Mix `.tphp` and `.php` files freely inside your PSR-4 / classmap paths, run your app or **Pest** / **PHPUnit** suite normally, or execute any standalone script directly:

```bash
vendor/bin/tphp run script.tphp
# or with global shim installed (`vendor/bin/tphp shim:install`):
tphp script.tphp
```

---

## See It In Action

### 1. Bidirectional PHPDoc Interop (`.php` ↔ `.tphp`)

Apply `.tphp` `<...>` syntax directly onto existing plain `.php` `@template` and `@phpstan-type` classes, functions, and Composer packages — **with zero declaration overlays**:

```tphp
<?php

// Box.php, Pricing.php, and helpers.php are plain .php files with standard PHPDocs
use App\Collections\Box;
use App\Models\User;
use App\Types\Pricing;
use function App\firstItem;

class VipBox extends Box<User> {}

import type Money from Pricing;

$users = new Box<User>();
$top = firstItem<positive-int>([100, 200]);
```

And typing untyped framework parent properties (such as Laravel Eloquent's `Model::$fillable` or `Model::$casts`, even across traits and wrapped autoloaders) safely strips the native PHP hint while keeping `@var` active — avoiding fatal inheritance errors automatically:

```tphp
class User extends \Illuminate\Database\Eloquent\Model
{
    protected list<string> $fillable = ['name', 'email'];
    // Emits: /** @var list<string> */ protected $fillable = ['name', 'email'];
}
```

### 2. Multi-Line Auto-Capturing Short Closures

Omit verbose `use (...)` lists on multi-line closures. `ClosureCaptureScanner` analyzes variables, nested closures, `for` loops, typed locals, destructuring, and interpolation, lowering cleanly to `function (...) use (...) { ... }` with 1-to-1 line numbers:

```tphp
$prefix = 'ORDER';
$taxRate = 0.12;

$buildReceipt = fn (positive-int $id, positive-int $cents): array<string, mixed> {
    $withTax = fn (positive-int $amount): float {
        return round(($amount / 100) * (1 + $taxRate), 2);
    };

    return ['label' => "{$prefix}-{$id}", 'total' => $withTax($cents)];
};
```

### 3. Typestates (`mutates`) & Out Parameters (`out`)

```tphp
class Session<TState of 'guest'|'auth' = 'guest'>
{
    public function login(): $this mutates <'auth'>
    {
        return $this;
    }

    public function logout(): void mutates <'guest'> {}
}

function parsePositive(non-empty-string $raw, out positive-int &$id): bool
{
    $id = (int) $raw;

    return $id > 0;
}
```

### 4. Scoped & File-Level Type Aliases

```tphp
type UserId = positive-int;
type Unused = string; // Never hoisted!

class UserService
{
    type Pair<T, U = T> = array{0: T, 1: U};

    public function register(UserId $id, Pair<non-empty-string> $names): void
    {
        // Only referenced aliases (and transitive deps) are hoisted to @phpstan-type
    }
}
```

---

## Live Diagnostics (Zero Line-Drift)

Because Phase 1 preserves exact **1-to-1 line numbers** and runs through PHP's stream wrapper, web exception handlers (**Laravel**, **Symfony**) and CLI test runners (**Pest**, **PHPUnit**) highlight **the exact failing line inside your `.tphp` file**:

### Web Framework Trace (Laravel 13)
<p align="center">
  <img src=".github/assets/laravel-error-screen.png" alt="Laravel 13 TypePHP Error Trace in HomeController.tphp" width="100%">
</p>

### Web Framework Trace (Symfony + Doctrine `ArrayCollection`)
<p align="center">
  <img src=".github/assets/symfony-error-screen.png" alt="Symfony Exception Trace in WebController.tphp with Doctrine ArrayCollection" width="100%">
</p>

### CLI Test Runner Trace (Pest PHP)
<p align="center">
  <img src=".github/assets/pest-error-screen.png" alt="Pest CLI TypeError Trace in SomeTest.tphp" width="100%">
</p>

---

## Static Analysis (`tphp check`)

Run real **PHPStan** across both `.tphp` and plain `.php` files together — inheriting **Larastan**, **`phpstan-symfony`**, **`phpstan-doctrine`**, **`phpstan-phpunit`**, and existing `phpstan-baseline.neon` files with zero manual changes:

```bash
vendor/bin/tphp check                            # Auto-detects phpstan & phpstan.neon*
vendor/bin/tphp check app/ src/Box.tphp          # Check specific paths
vendor/bin/tphp check --format=json              # Machine-readable JSON output
vendor/bin/tphp check --format=github            # GitHub Actions PR annotations
vendor/bin/tphp check app -- --level=max         # Forward raw flags after `--`
```

Because runtime/AOT output squishes multiple PHPDoc tags onto a single line for 1-to-1 line preservation, `tphp check` compiles `.tphp` files using `lspMode: true` multi-line PHPDocs inside an isolated `<tmp>/tphp-check-<hash>` workspace, rewrites `.tphp` → `.php` on shadow copies of NEON configs/baselines (never touching your real files), and remaps every finding back to clickable `file.tphp:line` locations via `SourceMap`.

*(See [Static Analysis (`tphp check`)](https://typephp.dev/lang/docs/toolchain/static-analysis) for details on how PHPStan handles `@template-bind`, unassigned inline `new Box<T>()`, and one-shot `@var` typed locals.)*

---

## Incremental AOT Builds & Production Deployments

`tphp build` is **optional during development** and lets you uninstall `typephp/lang` completely before deploying (`composer install --no-dev`):

```bash
# Plan A: Isolated dist/ build (default; emits dist/autoload.php + .tphp-build-manifest.json)
vendor/bin/tphp build --force --strict --no-hooks
composer install --no-dev --optimize-autoloader --classmap-authoritative

# Plan B: Side-by-side build (zero bridge code per request)
vendor/bin/tphp build --side-by-side --force --strict --no-hooks
vendor/bin/tphp bridge:remove
composer install --no-dev --optimize-autoloader --classmap-authoritative
```

* **Manifest-backed incremental builds:** Tracks `Transpiler::CACHE_VERSION`, build options, file/output content hashes, cached symbols, and external `.php` ancestors (`git checkout` rollbacks, same-second edits, tampered outputs, and `composer update` ancestor changes invalidate accurately while `touch()` skips cleanly).
* **Zero runtime scanning in production:** `dist/autoload.php` injects a static classmap directly into Composer's `ClassLoader::addClassMap()` (compatible with `--classmap-authoritative` and `--apcu-autoloader`).
* **Production auditing (`--strict`):** `BuildAuditor` and `AotRequireRewriter` flag raw `.tphp` entries in `composer.json`, uncompiled `require`/`include` targets, unguarded Composer scripts, and missing bridges.

---

## Editor Support (VS Code & PhpStorm)

No manual LSP setup required. Install the extension and open any `.tphp` file — `tphp lsp` runs a regex-free stdio proxy over **`phpantom_lsp`** (auto-downloaded once per machine; opt out with `TPHP_NO_AUTO_DOWNLOAD=1`):

* **VS Code:** [`ReymartCalicdan.typephp-lang`](https://marketplace.visualstudio.com/items?itemName=ReymartCalicdan.typephp-lang) · [GitHub (`typephp-php/typephp-vscode`)](https://github.com/typephp-php/typephp-vscode)
  TextMate highlighting, live `.tphp`/`.php`/Composer watchers, CodeLens hydration, multi-root & WSL support, and non-locking Windows launches.
* **PhpStorm / JetBrains IDEs:** [`TypePHP (.tphp)`](https://plugins.jetbrains.com/plugin/37465-typephp--tphp-) · [GitHub (`typephp-php/typephp-phpstorm`)](https://github.com/typephp-php/typephp-phpstorm)
  Native IntelliJ Platform LSP API (zero LSP4IJ dependency), exclusive `Ctrl+Alt+L` LSP formatting, status bar widget, **Settings → Tools → TypePHP (.tphp)**, `TypePhpDocblockEnterHandler`, and automatic WSL / GUI `PATH` resolution.

Both editors deliver generic member completion, completion inside `<...>`, `import type` auto-imports, `fn (...) { ... }` outer-variable completions, `.tphp`-native hover signatures (including `vendor/` PHPDoc libraries and `{@inheritDoc}`), `F2` rename, formatting, and high-signal structural diagnostics (`GenericArityChecker`, `UnusedTemplateChecker`, `TphpStructureChecker`, PHP syntax & undefined symbols) with zero static mismatch noise.

---

## CLI Reference

| Command | Description |
| :--- | :--- |
| `tphp config:init` *(alias: `init`)* | Create `typephp.php` or append `'lang'`, and scaffold/register `tphp_autoload.php` |
| `tphp run <script.tphp>` | Execute a `.tphp` or `.php` script via JIT with filtered source traces |
| `tphp check [--tool=phpstan] [--format=text\|json\|github]` | Run PHPStan across `.tphp` and `.php` files with exact `.tphp:line` reporting |
| `tphp fmt [--check] [--tab-size=N] [--tabs] [paths...]` | Fail-safe, regex-free PSR-12 + `.tphp` formatter |
| `tphp build [--out=dir\|--side-by-side] [--force] [--no-incremental] [--strict] [--no-hooks]` | Incremental manifest-backed AOT build, `dist/autoload.php`, audit & hooks |
| `tphp clean [--out=dir\|--side-by-side\|--shadow [--all]]` | Remove generated `.php` artifacts/manifests or temporary shadow workspaces |
| `tphp bridge:remove [--keep-file] [--no-composer-update]` | Unregister and remove `tphp_autoload.php` |
| `tphp lsp [--backend=cmd] [--install-backend] [--no-auto-install]` | Start the stdio `phpantom_lsp` proxy server |
| `tphp shim:install` / `tphp shim:uninstall` | Install or remove global `tphp` / `tphp.bat` launcher shims safely |
| `tphp cache:warm` / `cache:clear` / `cache:rebuild` | Proxied TypePHP JIT transform cache commands |
| `tphp report` / `report:merge` / `report:clear` | Proxied TypePHP violation audit report commands |

---

## Documentation

Full documentation lives at **[typephp.dev/lang/](https://typephp.dev/lang/)**:

* [Installation & Requirements](https://typephp.dev/lang/docs/getting-started/installation)
* [Quick Start](https://typephp.dev/lang/docs/getting-started/quick-start)
* [Configuration (`typephp.php`)](https://typephp.dev/lang/docs/getting-started/configuration)
* [Comparison with Alternatives](https://typephp.dev/lang/docs/getting-started/comparison)
* [Generics, Bounds & Variance](https://typephp.dev/lang/docs/syntax/generics-and-variance)
* [Multi-Line Short Closures](https://typephp.dev/lang/docs/syntax/multi-line-short-closures)
* [Properties, Hooks & Constants](https://typephp.dev/lang/docs/syntax/properties-hooks-and-constants)
* [Type Aliases & Imports](https://typephp.dev/lang/docs/syntax/type-aliases-and-imports)
* [Typestates & Out Parameters](https://typephp.dev/lang/docs/syntax/typestates-and-out-params)
* [PHP & PHPDoc Interop](https://typephp.dev/lang/docs/toolchain/php-interop)
* [Native PHP, C Extensions & Stubs](https://typephp.dev/lang/docs/toolchain/native-php-and-stubs)
* [Static Analysis (`tphp check`)](https://typephp.dev/lang/docs/toolchain/static-analysis)
* [CLI, AOT Builds & Production Deployments](https://typephp.dev/lang/docs/toolchain/cli-and-builds)
* [Formatter (`tphp fmt`)](https://typephp.dev/lang/docs/toolchain/formatter)
* [Editor Plugins & LSP](https://typephp.dev/lang/docs/ide/lsp-and-editors)
* [Architecture & Source Maps](https://typephp.dev/lang/docs/reference/architecture-and-sourcemaps)
* [FAQ](https://typephp.dev/lang/docs/faq)

---

## Credits & Special Thanks

* **[`typephp/typephp`](https://github.com/typephp-php/typephp):** The pure-PHP runtime type enforcement and `\WeakMap` reified generics engine underneath `.tphp`.
* **[PHPStan](https://phpstan.org/) & [`phpstan/phpdoc-parser`](https://github.com/phpstan/phpdoc-parser)** (Ondřej Mirtes & contributors): Defines the modern PHP type standard targeted by `.tphp`, powers `typephp/typephp`'s PHPDoc parsing, and drives `tphp check` static analysis.
* **[`nikic/php-parser`](https://github.com/nikic/PHP-Parser)** (Nikita Popov & contributors): Powers fail-safe syntax validation in `tphp fmt` and AST transformation in `typephp/typephp`.
* **[`phpantom_lsp`](https://github.com/PHPantom-dev/phpantom_lsp):** The fast upstream PHP Language Server powering completions, navigation, references, rename, and undefined-symbol diagnostics behind `tphp lsp`.

---

## Sponsors

Want to support the open-source development and maintenance of TypePHP? [Sponsor me on GitHub »](https://github.com/sponsors/rcalicdan)

---

## Contributing

Contributions, bug reports, and framework compatibility feedback are welcome — feel free to open issues or pull requests on GitHub. Run `composer qa` (Pint, PHPStan level max, and Pest) before submitting changes.

---

## License

TypePHP Lang is open-source software licensed under the [MIT License](https://choosealicense.com/licenses/mit/).
