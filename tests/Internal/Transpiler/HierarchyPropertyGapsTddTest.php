<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

function hierarchyGapTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function hierarchyGapRemoveDir(string $dir): void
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

describe('TDD: HierarchySymbolScanner & Multi-Property Override Gaps', function () {
    test('Gap #1: resolves unloaded vendor/plain .php parent properties (incl. trait $fillable) and methods when Composer ClassLoader is wrapped in a closure', function () {
        $tmpDir = hierarchyGapTempDir('tphp-gap1-wrapped');
        $autoloadPath = realpath(__DIR__ . '/../../../vendor/autoload.php');
        expect($autoloadPath)->not()->toBeFalse();

        $ns = 'Gap1Wrapped_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Concerns', 0777, true);
            mkdir($tmpDir . '/vendor', 0777, true);

            file_put_contents($tmpDir . '/src/Concerns/GuardsAttributes.php', <<<PHP
<?php

declare(strict_types=1);

namespace {$ns}\\Concerns;

trait GuardsAttributes
{
    protected \$fillable = [];
}
PHP);

            file_put_contents($tmpDir . '/src/BaseModel.php', <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

abstract class BaseModel
{
    use Concerns\\GuardsAttributes;

    public function fill(mixed \$attributes): void {}
}
PHP);

            $childSource = <<<TPHP
<?php

namespace {$ns};

class UserModel extends BaseModel
{
    protected list<string> \$fillable = ['name', 'email'];

    public function fill(array \$attributes): void {}
}
TPHP;

            $childFile = $tmpDir . '/src/UserModel.tphp';
            file_put_contents($childFile, $childSource);

            $autoloadVar = var_export(str_replace('\\', '/', (string) $autoloadPath), true);
            $vendorVar = var_export($tmpDir . '/vendor', true);
            $srcVar = var_export($tmpDir . '/src', true);
            $nsVar = var_export($ns . '\\', true);
            $childVar = var_export($childFile, true);
            $childClassVar = var_export($ns . '\\UserModel', true);
            $baseFileVar = var_export($tmpDir . '/src/BaseModel.php', true);
            $traitFileVar = var_export($tmpDir . '/src/Concerns/GuardsAttributes.php', true);

            $script = <<<PHP
require {$autoloadVar};

\$customLoader = new \\Composer\\Autoload\\ClassLoader({$vendorVar});
\$customLoader->addPsr4({$nsVar}, {$srcVar});
\$customLoader->register(true);

// Simulate Symfony DebugClassLoader wrapping every registered autoloader in a closure
\$existing = spl_autoload_functions();
foreach (\$existing as \$fn) {
    spl_autoload_unregister(\$fn);
}
foreach (\$existing as \$fn) {
    spl_autoload_register(static function (string \$class) use (\$fn): void {
        \$fn(\$class);
    });
}

\$source = (string) file_get_contents({$childVar});
\$php = \\TypePHP\\Lang\\Internal\\Transpiler\\Transpiler::transpile(\$source, {$childVar});

require_once {$traitFileVar};
require_once {$baseFileVar};
eval(preg_replace('/^<\\?php\\b/', '', \$php) ?? \$php);

\$cls = {$childClassVar};
\$ref = new \\ReflectionClass(\$cls);
\$prop = \$ref->getProperty('fillable');
\$method = \$ref->getMethod('fill');

echo json_encode([
    'php' => \$php,
    'line_match' => substr_count(\$php, "\\n") === substr_count(\$source, "\\n"),
    'fillable_has_type' => \$prop->getType() !== null,
    'fill_param_type' => (string) \$method->getParameters()[0]->getType(),
]);
PHP;

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $proc = proc_open([\PHP_BINARY, '-r', $script], $descriptors, $pipes);
            expect($proc)->not()->toBeFalse();

            if (\is_resource($proc)) {
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($proc);

                expect($exit)->toBe(0, "Subprocess failed: {$stderr}\n{$stdout}");
                $decoded = json_decode($stdout, true);

                expect($decoded)->toBeArray()
                    ->and($decoded['line_match'])->toBeTrue()
                    ->and($decoded['fillable_has_type'])->toBeFalse()
                    ->and($decoded['fill_param_type'])->toBe('mixed')
                    ->and($decoded['php'])->toContain("/** @var list<string> */ protected \$fillable = ['name', 'email'];")
                    ->and($decoded['php'])->toContain('/** @param array $attributes */ public function fill(mixed $attributes): void {}')
                ;
            }
        } finally {
            hierarchyGapRemoveDir($tmpDir);
        }
    });

    test('Gap #2: resolves untyped and mixed invariance across ALL names in multi-property declarations (even after defaults with commas)', function () {
        $ns = 'Gap2Multi_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

class ChildModel extends BaseModel
{
    protected list<string> \$custom = ['a', 'b'], \$fillable = [];
    protected array \$extra = [1, 2], \$casts = [];
    protected positive-int \$local = 1, \$shared = 2;
    protected int \$plainLocal = 3, \$plainShared = 4;
    protected list<string> \$okA = ['x'], \$okB = ['y'];
}

class BaseModel
{
    protected \$fillable = [];
    protected \$casts = [];
    protected mixed \$shared = null;
    protected mixed \$plainShared = null;
    protected array \$okB = [];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/MultiOverride.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain("/** @var list<string> */ protected \$custom = ['a', 'b'], \$fillable = [];")
            ->and($php)->toContain('/** @var array */ protected $extra = [1, 2], $casts = [];')
            ->and($php)->toContain('/** @var positive-int */ protected mixed $local = 1, $shared = 2;')
            ->and($php)->toContain('/** @var int */ protected mixed $plainLocal = 3, $plainShared = 4;')
            ->and($php)->toContain("/** @var list<string> */ protected array \$okA = ['x'], \$okB = ['y'];")
        ;

        $codeWithoutTag = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($codeWithoutTag);
        $instance = new ($ns . '\\ChildModel')();
        expect($instance)->toBeObject();
    });
});
