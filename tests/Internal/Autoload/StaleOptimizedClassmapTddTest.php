<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use TypePHP\Lang\Internal\Autoload\ComposerAutoloadMap;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function staleClassmapCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function staleClassmapRemoveDir(string $dir): void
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

/**
 * @param array<string, string> $extraEnv
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function staleClassmapRunPhp(string $code, array $extraEnv = []): array
{
    $env = getenv();
    if (! \is_array($env)) {
        $env = [];
    }
    $env['TPHP_NO_SHIM'] = '1';
    foreach ($extraEnv as $k => $v) {
        $env[$k] = $v;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open([\PHP_BINARY, '-r', $code], $descriptors, $pipes, null, $env);
    expect($proc)->not()->toBeFalse();

    if (! \is_resource($proc)) {
        return ['exit' => -1, 'stdout' => '', 'stderr' => 'proc_open failed'];
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'exit' => proc_close($proc),
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

describe('TDD: Stale Composer Optimized Classmap After .php -> .tphp Rename', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('1. autoloads renamed .php -> .tphp via JIT before stale Composer optimized classmap fails, canonicalizing vendor/composer/../../ so Phase 2 enforcement stays active', function () {
        $tmpDir = staleClassmapCreateDir('tphp-stale-opt');
        $autoloadPath = realpath(__DIR__ . '/../../../vendor/autoload.php');
        expect($autoloadPath)->not()->toBeFalse();

        $ns = 'StaleOpt_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/app/Enums', 0777, true);
            mkdir($tmpDir . '/vendor/composer', 0777, true);

            $tphpFile = $tmpDir . '/app/Enums/ProjectStatus.tphp';
            file_put_contents($tphpFile, <<<TPHP
<?php

namespace {$ns}\\Enums;

enum ProjectStatus: string
{
    case Active = 'active';
    case Archived = 'archived';

    public static function requirePositive(positive-int \$n): positive-int
    {
        return \$n;
    }
}
TPHP);

            $stalePhpPath = $tmpDir . '/vendor/composer/../../app/Enums/ProjectStatus.php';

            $autoloadVar = var_export(str_replace('\\', '/', (string) $autoloadPath), true);
            $tmpDirVar = var_export($tmpDir, true);
            $vendorVar = var_export($tmpDir . '/vendor', true);
            $nsVar = var_export($ns . '\\', true);
            $appDirVar = var_export($tmpDir . '/app', true);
            $fqcnVar = var_export($ns . '\\Enums\\ProjectStatus', true);
            $stalePathVar = var_export($stalePhpPath, true);

            $script = <<<PHP
require {$autoloadVar};

// Simulate Laravel's error handler converting include() warnings into ErrorException
set_error_handler(static function (int \$severity, string \$message, string \$file, int \$line): never {
    throw new \\ErrorException(\$message, 0, \$severity, \$file, \$line);
});

// Simulate vendor/autoload.php boot order:
// 1. Composer ClassLoader registered first with stale optimized classmap entry
\\TypePHP\\Lang\\Internal\\Autoload\\TphpAutoloader::unregister();
\$loader = new \\Composer\\Autoload\\ClassLoader({$vendorVar});
\$loader->addPsr4({$nsVar}, {$appDirVar});
\$loader->addClassMap([{$fqcnVar} => {$stalePathVar}]);
\$loader->register(true);

// 2. TypePHP + Lang boot with standard Laravel include/exclude (vendor/** excluded!)
\\TypePHP\\TypePHP::setConfig([
    'include' => [{$tmpDirVar} . '/app/**'],
    'exclude' => ['vendor/**', {$tmpDirVar} . '/vendor/**'],
    'cache' => false,
]);
\\TypePHP\\Lang\\Lang::boot();

\$cls = {$fqcnVar};
\$value = \$cls::Active->value;
\$valid = \$cls::requirePositive(5);

\$enforcedPhase2 = false;
try {
    \$cls::requirePositive(-1);
} catch (\\TypePHP\\Exception\\TypeError) {
    \$enforcedPhase2 = true;
}

\$refFile = str_replace('\\\\', '/', (string) (new \\ReflectionEnum(\$cls))->getFileName());

echo json_encode([
    'value' => \$value,
    'valid' => \$valid,
    'enforced_phase2' => \$enforcedPhase2,
    'file' => \$refFile,
]);
PHP;

            $proc = staleClassmapRunPhp($script);
            expect($proc['exit'])->toBe(0, $proc['stderr'] . "\n" . $proc['stdout']);

            $decoded = json_decode($proc['stdout'], true);
            expect($decoded)->toBe([
                'value' => 'active',
                'valid' => 5,
                'enforced_phase2' => true,
                'file' => $tphpFile,
            ]);
        } finally {
            staleClassmapRemoveDir($tmpDir);
        }
    });

    test('2. works with classmap-authoritative for both renamed .php -> .tphp and brand-new .tphp files, plus classes moved to a new PSR-4 .tphp path', function () {
        $tmpDir = staleClassmapCreateDir('tphp-stale-auth');
        $autoloadPath = realpath(__DIR__ . '/../../../vendor/autoload.php');
        expect($autoloadPath)->not()->toBeFalse();

        $ns = 'StaleAuth_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/app/Enums', 0777, true);
            mkdir($tmpDir . '/vendor/composer', 0777, true);

            file_put_contents($tmpDir . '/app/Enums/RenamedRole.tphp', <<<TPHP
<?php

namespace {$ns}\\Enums;

enum RenamedRole: string { case Admin = 'admin'; }
TPHP);

            file_put_contents($tmpDir . '/app/Enums/BrandNewRole.tphp', <<<TPHP
<?php

namespace {$ns}\\Enums;

enum BrandNewRole: string { case Guest = 'guest'; }
TPHP);

            file_put_contents($tmpDir . '/app/Enums/MovedStatus.tphp', <<<TPHP
<?php

namespace {$ns}\\Enums;

enum MovedStatus: string { case Open = 'open'; }
TPHP);

            $autoloadVar = var_export(str_replace('\\', '/', (string) $autoloadPath), true);
            $tmpDirVar = var_export($tmpDir, true);
            $vendorVar = var_export($tmpDir . '/vendor', true);
            $nsVar = var_export($ns . '\\', true);
            $appDirVar = var_export($tmpDir . '/app', true);
            $renamedFqcn = var_export($ns . '\\Enums\\RenamedRole', true);
            $newFqcn = var_export($ns . '\\Enums\\BrandNewRole', true);
            $movedFqcn = var_export($ns . '\\Enums\\MovedStatus', true);
            $staleRenamed = var_export($tmpDir . '/vendor/composer/../../app/Enums/RenamedRole.php', true);
            $staleMoved = var_export($tmpDir . '/vendor/composer/../../app/Legacy/MovedStatus.php', true);

            $script = <<<PHP
require {$autoloadVar};

set_error_handler(static function (int \$severity, string \$message, string \$file, int \$line): never {
    throw new \\ErrorException(\$message, 0, \$severity, \$file, \$line);
});

\\TypePHP\\Lang\\Internal\\Autoload\\TphpAutoloader::unregister();
\$loader = new \\Composer\\Autoload\\ClassLoader({$vendorVar});
\$loader->addPsr4({$nsVar}, {$appDirVar});
\$loader->addClassMap([
    {$renamedFqcn} => {$staleRenamed},
    {$movedFqcn} => {$staleMoved},
]);
\$loader->setClassMapAuthoritative(true);
\$loader->register(true);

\\TypePHP\\TypePHP::setConfig([
    'include' => [{$tmpDirVar} . '/app/**'],
    'exclude' => ['vendor/**'],
    'cache' => false,
]);
\\TypePHP\\Lang\\Lang::boot();

echo json_encode([
    'renamed' => ({$renamedFqcn})::Admin->value,
    'brand_new' => ({$newFqcn})::Guest->value,
    'moved' => ({$movedFqcn})::Open->value,
]);
PHP;

            $proc = staleClassmapRunPhp($script);
            expect($proc['exit'])->toBe(0, $proc['stderr'] . "\n" . $proc['stdout']);

            expect(json_decode($proc['stdout'], true))->toBe([
                'renamed' => 'admin',
                'brand_new' => 'guest',
                'moved' => 'open',
            ]);
        } finally {
            staleClassmapRemoveDir($tmpDir);
        }
    });

    test('3. preserves side-by-side .php precedence, TPHP_USE_DIST=1 dist/ autoloading, and normal errors for genuinely missing .php files', function () {
        $tmpDir = staleClassmapCreateDir('tphp-stale-precedence');
        $autoloadPath = realpath(__DIR__ . '/../../../vendor/autoload.php');
        expect($autoloadPath)->not()->toBeFalse();

        $ns = 'StalePrec_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/app/Enums', 0777, true);
            mkdir($tmpDir . '/vendor/composer', 0777, true);

            $dualTphp = $tmpDir . '/app/Enums/DualStatus.tphp';
            $dualPhp = $tmpDir . '/app/Enums/DualStatus.php';
            file_put_contents($dualTphp, "<?php\nnamespace {$ns}\\Enums;\nclass DualStatus { public const string SRC = 'tphp'; }\n");
            file_put_contents($dualPhp, "<?php\ndeclare(strict_types=1);\nnamespace {$ns}\\Enums;\nclass DualStatus { public const string SRC = 'php'; }\n");

            $distOnlyTphp = $tmpDir . '/app/Enums/DistStatus.tphp';
            file_put_contents($distOnlyTphp, "<?php\nnamespace {$ns}\\Enums;\nclass DistStatus { public const string SRC = 'src'; }\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['app/**'],
                'out_dir' => 'dist',
            ]);
            $build = Builder::build(force: true);
            $bridge = AutoloadGenerator::writeBridge(
                AutoloadGenerator::defaultBridgePath($tmpDir),
                $tmpDir,
                $build['out_dir'],
            );

            $autoloadVar = var_export(str_replace('\\', '/', (string) $autoloadPath), true);
            $vendorVar = var_export($tmpDir . '/vendor', true);
            $nsVar = var_export($ns . '\\', true);
            $appDirVar = var_export($tmpDir . '/app', true);
            $dualFqcn = var_export($ns . '\\Enums\\DualStatus', true);
            $distFqcn = var_export($ns . '\\Enums\\DistStatus', true);
            $missingFqcn = var_export($ns . '\\Enums\\GhostStatus', true);
            $dualMapped = var_export($tmpDir . '/vendor/composer/../../app/Enums/DualStatus.php', true);
            $distStaleMapped = var_export($tmpDir . '/vendor/composer/../../app/Enums/DistStatus.php', true);
            $ghostMapped = var_export($tmpDir . '/vendor/composer/../../app/Enums/GhostStatus.php', true);
            $bridgeVar = var_export($bridge['path'], true);

            $devScript = <<<PHP
require {$autoloadVar};

set_error_handler(static function (int \$severity, string \$message, string \$file, int \$line): never {
    throw new \\ErrorException(\$message, 0, \$severity, \$file, \$line);
});

\\TypePHP\\Lang\\Internal\\Autoload\\TphpAutoloader::unregister();
\$loader = new \\Composer\\Autoload\\ClassLoader({$vendorVar});
\$loader->addPsr4({$nsVar}, {$appDirVar});
\$loader->addClassMap([
    {$dualFqcn} => {$dualMapped},
    {$missingFqcn} => {$ghostMapped},
]);
\$loader->register(true);

\\TypePHP\\Lang\\Lang::boot();

\$dualSrc = ({$dualFqcn})::SRC;

\$ghostFailed = false;
try {
    class_exists({$missingFqcn});
} catch (\\ErrorException \$e) {
    \$ghostFailed = str_contains(\$e->getMessage(), 'GhostStatus.php');
}

echo json_encode([
    'dual_src' => \$dualSrc,
    'ghost_failed' => \$ghostFailed,
]);
PHP;

            $devProc = staleClassmapRunPhp($devScript);
            expect($devProc['exit'])->toBe(0, $devProc['stderr'] . "\n" . $devProc['stdout']);
            expect(json_decode($devProc['stdout'], true))->toBe([
                'dual_src' => 'php',
                'ghost_failed' => true,
            ]);

            $distScript = <<<PHP
require {$autoloadVar};

set_error_handler(static function (int \$severity, string \$message, string \$file, int \$line): never {
    throw new \\ErrorException(\$message, 0, \$severity, \$file, \$line);
});

\\TypePHP\\Lang\\Internal\\Autoload\\TphpAutoloader::unregister();
\$loader = new \\Composer\\Autoload\\ClassLoader({$vendorVar});
\$loader->addPsr4({$nsVar}, {$appDirVar});
\$loader->addClassMap([
    {$distFqcn} => {$distStaleMapped},
]);
\$loader->register(true);

\\TypePHP\\Lang\\Lang::boot();
require_once {$bridgeVar};

echo str_replace('\\\\', '/', (string) (new \\ReflectionClass({$distFqcn}))->getFileName());
PHP;

            $distProc = staleClassmapRunPhp($distScript, ['TPHP_USE_DIST' => '1']);
            expect($distProc['exit'])->toBe(0, $distProc['stderr'] . "\n" . $distProc['stdout'])
                ->and($distProc['stdout'])->toBe($tmpDir . '/dist/app/Enums/DistStatus.php')
            ;
        } finally {
            staleClassmapRemoveDir($tmpDir);
        }
    });

    test('4. stays compatible with Symfony DebugClassLoader wrapping and cleanly unregisters both callbacks', function () {
        $tmpDir = staleClassmapCreateDir('tphp-stale-debug');
        $autoloadPath = realpath(__DIR__ . '/../../../vendor/autoload.php');
        expect($autoloadPath)->not()->toBeFalse();

        $ns = 'StaleDebug_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/app/Enums', 0777, true);
            mkdir($tmpDir . '/vendor/composer', 0777, true);
            file_put_contents($tmpDir . '/app/Enums/WrappedStatus.tphp', "<?php\nnamespace {$ns}\\Enums;\nenum WrappedStatus: string { case Ready = 'ready'; }\n");

            $autoloadVar = var_export(str_replace('\\', '/', (string) $autoloadPath), true);
            $tmpDirVar = var_export($tmpDir, true);
            $vendorVar = var_export($tmpDir . '/vendor', true);
            $nsVar = var_export($ns . '\\', true);
            $appDirVar = var_export($tmpDir . '/app', true);
            $fqcnVar = var_export($ns . '\\Enums\\WrappedStatus', true);
            $stalePathVar = var_export($tmpDir . '/vendor/composer/../../app/Enums/WrappedStatus.php', true);

            $script = <<<PHP
require {$autoloadVar};

set_error_handler(static function (int \$severity, string \$message, string \$file, int \$line): never {
    throw new \\ErrorException(\$message, 0, \$severity, \$file, \$line);
});

\\TypePHP\\Lang\\Internal\\Autoload\\TphpAutoloader::unregister();
\$loader = new \\Composer\\Autoload\\ClassLoader({$vendorVar});
\$loader->addPsr4({$nsVar}, {$appDirVar});
\$loader->addClassMap([{$fqcnVar} => {$stalePathVar}]);
\$loader->register(true);

\\TypePHP\\TypePHP::setConfig([
    'include' => [{$tmpDirVar} . '/app/**'],
    'exclude' => ['vendor/**'],
    'cache' => false,
]);
\\TypePHP\\Lang\\Lang::boot();

// Wrap every SPL autoloader in a closure like Symfony DebugClassLoader
\$orig = spl_autoload_functions();
foreach (\$orig as \$fn) {
    spl_autoload_unregister(\$fn);
}
foreach (\$orig as \$fn) {
    spl_autoload_register(static function (string \$class) use (\$fn): void {
        \$fn(\$class);
    });
}

echo ({$fqcnVar})::Ready->value;
PHP;

            $proc = staleClassmapRunPhp($script);
            expect($proc['exit'])->toBe(0, $proc['stderr'] . "\n" . $proc['stdout'])
                ->and($proc['stdout'])->toBe('ready')
            ;

            $before = \count(spl_autoload_functions());
            TphpAutoloader::unregister();
            $afterUnreg = \count(spl_autoload_functions());
            TphpAutoloader::register();
            $afterReg = \count(spl_autoload_functions());

            expect($before - $afterUnreg)->toBe(2)
                ->and($afterReg)->toBe($before)
            ;
        } finally {
            staleClassmapRemoveDir($tmpDir);
        }
    });

    test('5. ComposerAutoloadMap::findStaleClassMapTphpFile() resolves sibling .tphp only when mapped .php is missing', function () {
        $tmpDir = staleClassmapCreateDir('tphp-stale-unit');
        $tempLoader = new ClassLoader($tmpDir . '/vendor');
        $ns = 'StaleUnit_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/app/Enums', 0777, true);
            mkdir($tmpDir . '/vendor/composer', 0777, true);

            $renamedTphp = $tmpDir . '/app/Enums/TaskStatus.tphp';
            $existingPhp = $tmpDir . '/app/Enums/ExistingStatus.php';
            file_put_contents($renamedTphp, "<?php\nnamespace {$ns}\\Enums;\nenum TaskStatus {}\n");
            file_put_contents($existingPhp, "<?php\nnamespace {$ns}\\Enums;\nenum ExistingStatus {}\n");

            $tempLoader->addClassMap([
                $ns . '\\Enums\\TaskStatus' => $tmpDir . '/vendor/composer/../../app/Enums/TaskStatus.php',
                $ns . '\\Enums\\ExistingStatus' => $tmpDir . '/vendor/composer/../../app/Enums/ExistingStatus.php',
                $ns . '\\Enums\\MissingStatus' => $tmpDir . '/vendor/composer/../../app/Enums/MissingStatus.php',
            ]);
            $tempLoader->register();

            expect(ComposerAutoloadMap::findStaleClassMapTphpFile($ns . '\\Enums\\TaskStatus'))->toBe($renamedTphp)
                ->and(ComposerAutoloadMap::findStaleClassMapTphpFile($ns . '\\Enums\\ExistingStatus'))->toBeNull()
                ->and(ComposerAutoloadMap::findStaleClassMapTphpFile($ns . '\\Enums\\MissingStatus'))->toBeNull()
                ->and(ComposerAutoloadMap::findStaleClassMapTphpFile($ns . '\\Enums\\NotInMap'))->toBeNull()
            ;
        } finally {
            $tempLoader->unregister();
            staleClassmapRemoveDir($tmpDir);
        }
    });
});
