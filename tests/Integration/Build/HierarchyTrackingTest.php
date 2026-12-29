<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;
use TypePHP\TypePHP;

describe('Builder: External Hierarchy Tracking', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('2. Builder resolves and tracks external plain .php parents via ComposerProjectIndex even without ClassLoader or addPsr4 registered', function () {
        $projectDir = TempWorkspace::create('tphp-bug2-proj')->root;
        $ns = 'Bug2Index_' . bin2hex(random_bytes(3));

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => [$ns . '\\' => 'src/']],
            ]));

            $parentFile = $projectDir . '/src/LegacyBase.php';
            $childFile = $projectDir . '/src/TypedChild.tphp';
            $distChild = $projectDir . '/dist/src/TypedChild.php';

            file_put_contents($parentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class LegacyBase
{
    public \$val = 0;
}
PHP);

            file_put_contents($childFile, <<<TPHP
<?php

namespace {$ns};

class TypedChild extends LegacyBase
{
    public positive-int \$val = 1;
}
TPHP);

            $past = time() - 120;
            touch($parentFile, $past);
            touch($childFile, $past);

            Config::setProjectRoot($projectDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
            ]);

            $first = Builder::build();
            expect($first['compiled'])->toBe(1)
                ->and((string) file_get_contents($distChild))->toContain('/** @var positive-int */ public $val = 1;')
                ->and((string) file_get_contents($distChild))->not()->toContain('public int $val = 1;')
            ;

            file_put_contents($parentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class LegacyBase
{
    public int \$val = 0;
}
PHP);
            touch($parentFile, time() - 3600);

            $second = Builder::build();
            expect($second['compiled'])->toBe(1)
                ->and($second['skipped'])->toBe(0)
                ->and((string) file_get_contents($distChild))->toContain('/** @var positive-int */ public int $val = 1;')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
