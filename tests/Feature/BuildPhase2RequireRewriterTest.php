<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\AotRequireRewriter;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function phase2TempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-build-p2-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function phase2RemoveDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (! ($item instanceof SplFileInfo)) {
            continue;
        }
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('Build Phase 2: AotRequireRewriter', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('rewrites static require/include .tphp paths preserving exact lines while leaving strings, comments, member calls, and dynamic paths untouched', function () {
        $php = <<<'PHP'
<?php declare(strict_types=1);

// require 'helpers.tphp';
$note = 'helpers.tphp';
$path = __DIR__ . '/helpers.tphp';
$obj->require('helpers.tphp');
require 'helpers.tphp';
require_once(__DIR__ . '/helpers.tphp');
include __DIR__ . "/sub/util.tphp";
include_once \dirname(__DIR__) . '/shared/boot.tphp';
require_once dirname(__DIR__) . '/root_helper.tphp';
require_once (__DIR__ . '/helpers' . '.tphp');
require_once $dynamic . '/helpers.tphp';
require_once __DIR__ . "/$dynamic/helpers.tphp";
require_once ($flag ? 'helpers.tphp' : 'sub/util.tphp');
require_once __DIR__ . '/helpers.tphp' or die('fail');
PHP;

        $map = [
            '/proj/src/helpers.tphp' => '/proj/dist/src/helpers.php',
            '/proj/src/sub/util.tphp' => '/proj/dist/src/sub/util.php',
            '/proj/shared/boot.tphp' => '/proj/dist/shared/boot.php',
            '/proj/root_helper.tphp' => '/proj/dist/root_helper.php',
        ];

        $res = AotRequireRewriter::rewrite(
            php: $php,
            sourceFile: '/proj/src/app.tphp',
            targetPhp: '/proj/dist/src/app.php',
            compiledSourceMap: $map,
            projectRoot: '/proj',
            resolvedOutDir: '/proj/dist',
            copyPhp: false,
        );

        expect($res['diagnostics'])->toBe([])
            ->and(substr_count($res['code'], "\n"))->toBe(substr_count($php, "\n"))
            ->and($res['code'])->toContain("// require 'helpers.tphp';")
            ->and($res['code'])->toContain("\$note = 'helpers.tphp';")
            ->and($res['code'])->toContain("\$path = __DIR__ . '/helpers.tphp';")
            ->and($res['code'])->toContain("\$obj->require('helpers.tphp');")
            ->and($res['code'])->toContain("require 'helpers.php';")
            ->and($res['code'])->toContain("require_once(__DIR__ . '/helpers.php');")
            ->and($res['code'])->toContain('include __DIR__ . "/sub/util.php";')
            ->and($res['code'])->toContain("include_once \\dirname(__DIR__) . '/shared/boot.php';")
            ->and($res['code'])->toContain("require_once dirname(__DIR__) . '/root_helper.php';")
            ->and($res['code'])->toContain("require_once (__DIR__ . '/helpers' . '.php');")
            ->and($res['code'])->toContain("require_once \$dynamic . '/helpers.tphp';")
            ->and($res['code'])->toContain('require_once __DIR__ . "/$dynamic/helpers.tphp";')
            ->and($res['code'])->toContain("require_once (\$flag ? 'helpers.tphp' : 'sub/util.tphp');")
            ->and($res['code'])->toContain("require_once __DIR__ . '/helpers.php' or die('fail');")
        ;

        $nestedRes = AotRequireRewriter::rewrite(
            php: "<?php declare(strict_types=1);\nrequire_once dirname(dirname(__DIR__)) . '/shared/boot.tphp';\n",
            sourceFile: '/proj/src/deep/app.tphp',
            targetPhp: '/proj/dist/src/deep/app.php',
            compiledSourceMap: $map,
            projectRoot: '/proj',
            resolvedOutDir: '/proj/dist',
            copyPhp: false,
        );
        expect($nestedRes['diagnostics'])->toBe([])
            ->and($nestedRes['code'])->toContain("require_once dirname(dirname(__DIR__)) . '/shared/boot.php';")
        ;
    });

    test('reports uncompiled .tphp requires, external out_dir mismatches, and missing handwritten .php siblings', function () {
        $tmpDir = phase2TempDir();
        $extDir = phase2TempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $plainSibling = $tmpDir . '/src/plain.php';
            $compiledSiblingTphp = $tmpDir . '/src/compiled_helper.tphp';
            $appTphp = $tmpDir . '/src/app.tphp';
            $extHelper = $extDir . '/ext_helper.tphp';

            file_put_contents($plainSibling, "<?php\n");
            file_put_contents($compiledSiblingTphp, "<?php\n");
            file_put_contents($extHelper, "<?php\n");

            $code = <<<'PHP'
<?php declare(strict_types=1);

require_once __DIR__ . '/excluded.tphp';
require_once __DIR__ . '/plain.php';
require_once __DIR__ . '/compiled_helper.php';
PHP;

            $extRelPhp = "<?php declare(strict_types=1);\nrequire_once dirname(__DIR__) . '/ext_helper.tphp';\n";

            $map = [
                $compiledSiblingTphp => $tmpDir . '/dist/src/compiled_helper.php',
                $extHelper => $tmpDir . '/dist/_external/tmp/ext_helper.php',
            ];

            $res = AotRequireRewriter::rewrite(
                php: $code,
                sourceFile: $appTphp,
                targetPhp: $tmpDir . '/dist/src/app.php',
                compiledSourceMap: $map,
                projectRoot: $tmpDir,
                resolvedOutDir: $tmpDir . '/dist',
                copyPhp: false,
            );

            $codes = array_column($res['diagnostics'], 'code');
            expect($res['code'])->toContain("'/excluded.tphp'")
                ->and($codes)->toBe(['uncompiled_tphp_require', 'missing_php_sibling'])
                ->and($res['diagnostics'][0]['severity'])->toBe('error')
                ->and($res['diagnostics'][0]['line'])->toBe(3)
                ->and($res['diagnostics'][1]['severity'])->toBe('warning')
                ->and($res['diagnostics'][1]['line'])->toBe(4)
            ;

            $noWarnWithCopy = AotRequireRewriter::rewrite(
                php: $code,
                sourceFile: $appTphp,
                targetPhp: $tmpDir . '/dist/src/app.php',
                compiledSourceMap: $map,
                projectRoot: $tmpDir,
                resolvedOutDir: $tmpDir . '/dist',
                copyPhp: true,
            );
            expect(array_column($noWarnWithCopy['diagnostics'], 'code'))->toBe(['uncompiled_tphp_require']);

            $extRes = AotRequireRewriter::rewrite(
                php: $extRelPhp,
                sourceFile: $tmpDir . '/src/app.tphp',
                targetPhp: $tmpDir . '/dist/src/app.php',
                compiledSourceMap: [
                    $tmpDir . '/ext_helper.tphp' => $tmpDir . '/dist/_external/ext_helper.php',
                ],
                projectRoot: $tmpDir,
                resolvedOutDir: $tmpDir . '/dist',
                copyPhp: false,
            );
            expect(array_column($extRes['diagnostics'], 'code'))->toBe(['external_out_dir_require'])
                ->and($extRes['code'])->toContain("'/ext_helper.tphp'")
            ;
        } finally {
            phase2RemoveDir($tmpDir);
            phase2RemoveDir($extDir);
        }
    });

    test('integrates with Builder::build() in AOT mode while leaving JIT Transpiler::transpile() untouched and honoring rewrite_requires => false', function () {
        $tmpDir = phase2TempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $helperTphp = $tmpDir . '/src/helpers.tphp';
            $entryTphp = $tmpDir . '/src/entry.tphp';
            $entrySrc = "<?php\n\nrequire_once __DIR__ . '/helpers.tphp';\n\nfunction boot(): positive-int { return helperVal(); }\n";

            file_put_contents($helperTphp, "<?php\n\nfunction helperVal(): positive-int { return 7; }\n");
            file_put_contents($entryTphp, $entrySrc);

            expect(Transpiler::transpile($entrySrc, $entryTphp))->toContain("require_once __DIR__ . '/helpers.tphp';");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => 'dist']);

            $res = Builder::build();
            $distEntry = $tmpDir . '/dist/src/entry.php';

            expect($res['compiled'])->toBe(2)
                ->and($res['diagnostics'])->toBe([])
                ->and((string) file_get_contents($distEntry))->toContain("require_once __DIR__ . '/helpers.php';")
                ->and(substr_count((string) file_get_contents($distEntry), "\n"))->toBe(substr_count($entrySrc, "\n"))
            ;

            $disabled = Builder::build(force: true, rewriteRequiresOverride: false);
            expect($disabled['diagnostics'])->toBe([])
                ->and((string) file_get_contents($distEntry))->toContain("require_once __DIR__ . '/helpers.tphp';")
            ;
        } finally {
            phase2RemoveDir($tmpDir);
        }
    });
});
