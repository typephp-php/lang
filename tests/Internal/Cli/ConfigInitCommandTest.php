<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Cli\ConfigInitCommand;

function configInitTempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-cfg-init-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('CLI `tphp config:init` Command', function () {
    test('creates a fresh typephp.php with TypePHP and lang config when missing', function () {
        $dir = configInitTempDir();
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            $code = (new ConfigInitCommand($dir))->execute(['config:init'], $out, $err);
            $file = $dir . '/typephp.php';

            expect($code)->toBe(0)
                ->and(is_file($file))->toBeTrue()
            ;

            $loaded = require $file;
            expect($loaded)->toBeArray()
                ->and($loaded['enabled'])->toBeTrue()
                ->and($loaded['lang']['paths'])->toBe(['src/**', 'app/**'])
                ->and($loaded['lang']['out_dir'])->toBe('dist')
                ->and($loaded['lang']['hooks']['after_build'])->toBe([])
            ;
        } finally {
            @unlink($dir . '/typephp.php');
            @rmdir($dir);
            fclose($out);
            fclose($err);
        }
    });

    test('appends only the lang section to an existing typephp.php and is idempotent on re-run', function () {
        $dir = configInitTempDir();
        $file = $dir . '/typephp.php';
        $original = <<<'PHP'
<?php

declare(strict_types=1);

return [
    'enabled' => true,
    'include' => [
        'src/**',
    ],
    'exclude' => [
        'vendor/**',
    ],
];

PHP;
        file_put_contents($file, $original);

        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            $firstCode = (new ConfigInitCommand($dir))->execute(['config:init'], $out, $err);
            $updatedContent = (string) file_get_contents($file);

            expect($firstCode)->toBe(0)
                ->and($updatedContent)->toContain("'enabled' => true,")
                ->and($updatedContent)->toContain("'lang' => [")
            ;

            $loaded = require $file;
            expect($loaded['enabled'])->toBeTrue()
                ->and($loaded['include'])->toBe(['src/**'])
                ->and($loaded['lang']['paths'])->toBe(['src/**', 'app/**'])
                ->and($loaded['lang']['out_dir'])->toBe('dist')
            ;

            $secondCode = (new ConfigInitCommand($dir))->execute(['config:init'], $out, $err);
            expect($secondCode)->toBe(0)
                ->and((string) file_get_contents($file))->toBe($updatedContent)
            ;
        } finally {
            @unlink($file);
            @rmdir($dir);
            fclose($out);
            fclose($err);
        }
    });

    test('handles missing trailing commas, inline comments, empty arrays, legacy array(), nested lang keys, and helper closures', function () {
        $noCommaWithComment = "<?php\nreturn [\n    'enabled' => true // toggle\n];\n";
        $res1 = ConfigInitCommand::appendLangSection($noCommaWithComment);
        expect($res1['status'])->toBe('updated')
            ->and($res1['content'])->toContain("'enabled' => true, // toggle")
            ->and($res1['content'])->toContain("'lang' => [")
        ;

        $empty = "<?php\nreturn [];\n";
        $res2 = ConfigInitCommand::appendLangSection($empty);
        expect($res2['status'])->toBe('updated')
            ->and($res2['content'])->toContain("'lang' => [")
        ;

        $legacyArray = "<?php\nreturn array(\n    'enabled' => true\n);\n";
        $res3 = ConfigInitCommand::appendLangSection($legacyArray);
        expect($res3['status'])->toBe('updated')
            ->and($res3['content'])->toContain("'enabled' => true,")
            ->and($res3['content'])->toContain("'lang' => [")
        ;

        $nestedAndClosure = <<<'PHP'
<?php
$helper = static function (): array {
    return ['lang' => ['ignored' => true]];
};
// 'lang' => []
return [
    'nested' => ['lang' => true],
];
PHP;
        $res4 = ConfigInitCommand::appendLangSection($nestedAndClosure);
        expect($res4['status'])->toBe('updated')
            ->and(substr_count($res4['content'], "'lang' => ["))->toBe(3)
            ->and($res4['content'])->toContain("'paths' => [")
        ;

        $dynamic = "<?php\n\$cfg = ['enabled' => true];\nreturn \$cfg;\n";
        $res5 = ConfigInitCommand::appendLangSection($dynamic);
        expect($res5['status'])->toBe('unsupported')
            ->and($res5['content'])->toBe($dynamic)
        ;
    });

    test('appears in CommandRunner help output', function () {
        $out = fopen('php://memory', 'r+');
        /** @var resource $out */
        CommandRunner::printHelp($out);
        rewind($out);

        expect((string) stream_get_contents($out))->toContain('config:init');
        fclose($out);
    });
});
