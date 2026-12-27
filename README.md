<h1 align="center">TypePHP Lang (<code>.tphp</code>)</h1>

<p align="center">
  <b>No mandatory build step. Zero DocBlock boilerplate. 1:1 exact line numbers.<br>
  A typed PHP 8.3+ superset with native PHPDoc interop, PHPStan &amp; Psalm support, and reified generics.</b>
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

TypePHP Lang (`typephp/lang`) compiles `.tphp` files on the fly (JIT) into clean, standard **PHP 8.3+ + PHPDoc** with exact **1-to-1 line numbers**, powered by [`typephp/typephp`](https://github.com/typephp-php/typephp) at runtime and reusable directly with **PHPStan** and **Psalm** via `tphp check`.

Choose **erased static-only generics** (`'enabled' => false` + `tphp check`), **runtime checks in dev/tests with zero prod overhead** (optional incremental `tphp build` / `tphp build --check`), or **full live reification in production** from the exact same `.tphp` codebase.

**[Read the Documentation »](https://typephp.dev/lang/)** | **[Try It in the Playground »](https://typephp.dev/playground)** | **[TypePHP Core »](https://typephp.dev/)**

---

## Install & Run

```bash
composer require --dev typephp/lang
vendor/bin/tphp config:init
vendor/bin/tphp run script.tphp
```

* PHP **8.3+** required. `typephp/typephp` is installed automatically as a dependency (only `composer require typephp/typephp` directly if you want Phase 2 runtime enforcement kept in prod after `composer install --no-dev`).
* Optional static analysis: `composer require --dev phpstan/phpstan` or `composer require --dev vimeo/psalm`, then run `vendor/bin/tphp check` (auto-detected, or pinned via `lang.check.tool` in `typephp.php`).
* **No build step required in dev:** run your Laravel/Symfony app or Pest/PHPUnit suites (`*Test.tphp`, serial or `--parallel`) directly.

---

## Highlights

### 1. Concise Generics, Refinements, Shapes, Aliases & Typestates

```php
<?php

type UserId = positive-int;

class Box<covariant T of Animal = Dog>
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

class Session<TState of 'guest'|'auth' = 'guest'>
{
    public function login(): $this mutates <'auth'>
    {
        return $this;
    }
}

function parseId(non-empty-string $raw, out UserId &$id): bool
{
    $id = (int) $raw;

    return $id > 0;
}

$dogs = new Box<Dog>();
$dogs->add(new Cat()); // Throws TypeError on this exact .tphp line!
```

*Automatically injects `declare(strict_types=1);` on line 1 (zero line-drift).*

### 2. Multi-Line Auto-Capturing Short Closures

Drop verbose `use (...)` lists on multi-line closures. Outer variables are captured automatically by value (including nested closures, `for` loops, destructuring, typed locals, and interpolation):

```php
$prefix = 'ORDER';
$taxRate = 0.12;

$buildReceipt = fn (positive-int $id, positive-int $cents): array<string, mixed> {
    $withTax = fn (positive-int $amount): float {
        return round(($amount / 100) * (1 + $taxRate), 2);
    };

    return [
        'label' => "{$prefix}-{$id}",
        'total' => $withTax($cents),
    ];
};
```

### 3. Seamless Native PHP & PHPDoc Compatibility

No declaration overlays (`.d.ts`) and no flag-day migration: `.tphp` and plain `.php` live side by side in the same Composer package:

```php
<?php

// Box.php, Pricing.php, and helpers.php are ordinary .php files with PHPDocs
use App\Collections\Box;
use App\Models\User;
use App\Types\Pricing;
use function App\firstItem;

class VipBox extends Box<User> {}

import type Money from Pricing;

$users = new Box<User>();
$top = firstItem<positive-int>([100, 200]);

// Untyped framework parent properties (e.g. Laravel Model::$fillable / $casts)
// automatically strip the native PHP hint while keeping @var active:
class Account extends \Illuminate\Database\Eloquent\Model
{
    protected list<string> $fillable = ['name', 'email'];
    // Emits: /** @var list<string> */ protected $fillable = ['name', 'email'];
}
```

* **Built-in PHP & C extensions:** Reify `ArrayObject`, `SplFixedArray`, `WeakMap`, `usort`, `ext-json`, `ext-pdo`, and more via standard `.stub` files.
* **Plain `.php` callers:** Existing `.php` code consumes `.tphp` classes as standard PHP 8.3+ + PHPDocs.

---

## Live Diagnostics (Zero Line-Drift)

<p align="center">
  <img src=".github/assets/laravel-error-screen.png" alt="Laravel 13 TypePHP Error Trace in HomeController.tphp" width="100%">
</p>

<p align="center">
  <img src=".github/assets/symfony-error-screen.png" alt="Symfony Exception Trace in WebController.tphp with Doctrine ArrayCollection" width="100%">
</p>

<p align="center">
  <img src=".github/assets/pest-error-screen.png" alt="Pest CLI TypeError Trace in SomeTest.tphp" width="100%">
</p>

---

## Tooling & Editor Support

Everything ships in one CLI (`vendor/bin/tphp`) plus zero-config IDE extensions:

* **Static Analysis:** `vendor/bin/tphp check` runs real **PHPStan** or **Psalm** across `.tphp` and `.php` files (auto-detected, whole-workspace result cached, inheriting Larastan, Symfony, Doctrine, Valinor, taint analysis & native `.tphp` baselines).
* **Formatting:** `vendor/bin/tphp fmt [--check]` formats `.tphp` files (PER-CS + `.tphp` syntax, fail-safe).
* **Optional AOT Builds:** `vendor/bin/tphp build [--strict]` compiles incrementally to `dist/` (or `--side-by-side`) so `typephp/lang` can be uninstalled in production. Pass `--check` (or set `lang.check_before_build => true` in `typephp.php`) to run `tphp check` first as a compile guard and aborting before emitting files or running hooks on errors (bypass with `--no-check`).
* **VS Code:** [`ReymartCalicdan.typephp-lang`](https://marketplace.visualstudio.com/items?itemName=ReymartCalicdan.typephp-lang) ([GitHub](https://github.com/typephp-php/typephp-vscode))
* **PhpStorm / JetBrains:** [`TypePHP (.tphp)`](https://plugins.jetbrains.com/plugin/37465-typephp--tphp-) ([GitHub](https://github.com/typephp-php/typephp-phpstorm))

---

## Documentation

For full syntax guides, configuration, Laravel/Symfony deployment recipes, static-analyzer limitations, and CLI reference, visit **[typephp.dev/lang/](https://typephp.dev/lang/)**:

* [Installation & Quick Start](https://typephp.dev/lang/docs/getting-started/installation) · [Configuration](https://typephp.dev/lang/docs/getting-started/configuration) · [Comparison](https://typephp.dev/lang/docs/getting-started/comparison)
* [Generics & Variance](https://typephp.dev/lang/docs/syntax/generics-and-variance) · [Multi-Line Short Closures](https://typephp.dev/lang/docs/syntax/multi-line-short-closures) · [Aliases & Imports](https://typephp.dev/lang/docs/syntax/type-aliases-and-imports) · [Typestates & Out Params](https://typephp.dev/lang/docs/syntax/typestates-and-out-params)
* [PHP & PHPDoc Interop](https://typephp.dev/lang/docs/toolchain/php-interop) · [Native PHP & Stubs](https://typephp.dev/lang/docs/toolchain/native-php-and-stubs) · [Static Analysis (`tphp check`)](https://typephp.dev/lang/docs/toolchain/static-analysis) · [CLI & AOT Builds](https://typephp.dev/lang/docs/toolchain/cli-and-builds) · [Editor Plugins & LSP](https://typephp.dev/lang/docs/ide/lsp-and-editors) · [FAQ](https://typephp.dev/lang/docs/faq)

---

## Credits

* **[`typephp/typephp`](https://github.com/typephp-php/typephp)**: runtime enforcement & `\WeakMap` reified generics engine.
* **[PHPStan](https://phpstan.org/) & [`phpstan/phpdoc-parser`](https://github.com/phpstan/phpdoc-parser)**: modern PHP type standard & `tphp check` backend.
* **[Psalm](https://psalm.dev/)**: supported `tphp check` static analysis & taint-analysis backend.
* **[`nikic/php-parser`](https://github.com/nikic/PHP-Parser)**: fail-safe formatter validation & AST transformation.
* **[`phpantom_lsp`](https://github.com/PHPantom-dev/phpantom_lsp)**: upstream PHP Language Server behind `tphp lsp`.

---

## Sponsors & Contributing

Support development via [GitHub Sponsors »](https://github.com/sponsors/rcalicdan). Issues and PRs are welcome. Run `composer qa` before submitting.

Licensed under the [MIT License](https://choosealicense.com/licenses/mit/).
