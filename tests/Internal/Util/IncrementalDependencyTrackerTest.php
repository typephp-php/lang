<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Util\IncrementalDependencyTracker;
use TypePHP\Lang\Lang;

function depTrackerTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('IncrementalDependencyTracker', function () {
    afterEach(function () {
        Lang::reset();
        HierarchySymbolScanner::reset();
        HierarchySymbolScanner::setSourceOverrides([]);
    });

    test('scanSources uses mtime+size fast path when safely older than prevTimestamp, catches same-second/older-mtime edits via SHA-1, and avoids false dirty states on touch', function () {
        $dir = depTrackerTempDir('tphp-dep-scan');

        try {
            $file = $dir . '/Box.tphp';
            $srcV1 = "<?php\n\nnamespace DepScan;\n\nclass Box extends BaseBox {}\n";
            file_put_contents($file, $srcV1);
            $past = time() - 120;
            touch($file, $past);

            $dirty = false;
            $first = IncrementalDependencyTracker::scanSources([$file], [], 0, $dirty);
            $state1 = $first['sourceStates'][$file];

            expect($state1['unchanged'])->toBeFalse()
                ->and($state1['declared'])->toBe(['DepScan\Box'])
                ->and($state1['parents'])->toBe(['DepScan\BaseBox'])
                ->and($first['symbolMap'])->toBe(['depscan\box' => $file])
                ->and($first['fileDirectParents'])->toBe([$file => ['DepScan\BaseBox']])
            ;

            $prevEntries = [
                $file => [
                    'mtime' => $state1['mtime'],
                    'size' => $state1['size'],
                    'sha1' => $state1['sha1'],
                    'declared' => $state1['declared'],
                    'parents' => $state1['parents'],
                ],
            ];

            // Fast path: mtime < prevTimestamp - 1 skips reading file contents (raw === null)
            $dirty = false;
            $fast = IncrementalDependencyTracker::scanSources([$file], $prevEntries, time(), $dirty);
            expect($fast['sourceStates'][$file]['unchanged'])->toBeTrue()
                ->and($fast['sourceStates'][$file]['raw'])->toBeNull()
                ->and($dirty)->toBeFalse()
            ;

            // Touch with identical bytes marks manifestDirty without marking file changed
            touch($file, time() + 60);
            $dirty = false;
            $touched = IncrementalDependencyTracker::scanSources([$file], $prevEntries, time(), $dirty);
            expect($touched['sourceStates'][$file]['unchanged'])->toBeTrue()
                ->and($dirty)->toBeTrue()
            ;

            // Older mtime (git checkout) with changed content marks unchanged=false
            file_put_contents($file, "<?php\n\nnamespace DepScan;\n\nclass Box extends OtherBox {}\n");
            touch($file, time() - 3600);
            $dirty = false;
            $checkout = IncrementalDependencyTracker::scanSources([$file], $prevEntries, time(), $dirty);
            expect($checkout['sourceStates'][$file]['unchanged'])->toBeFalse()
                ->and($checkout['fileDirectParents'])->toBe([$file => ['DepScan\OtherBox']])
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($dir);
        }
    });

    test('resolveAncestorsHash hashes transitive .tphp and external .php ancestors, handles cycles safely, and detects external changes', function () {
        $dir = depTrackerTempDir('tphp-dep-anc');
        $ns = 'DepAnc_' . bin2hex(random_bytes(3));

        try {
            mkdir($dir . '/src', 0777, true);
            file_put_contents($dir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => [$ns . '\\' => 'src/']],
            ]));

            $extPhp = $dir . '/src/Base.php';
            $midTphp = $dir . '/src/Mid.tphp';
            $leafTphp = $dir . '/src/Leaf.tphp';
            $cycATphp = $dir . '/src/CycleA.tphp';
            $cycBTphp = $dir . '/src/CycleB.tphp';

            file_put_contents($extPhp, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$ns};\n\nclass Base { public int \$v = 1; }\n");
            file_put_contents($midTphp, "<?php\n\nnamespace {$ns};\n\nclass Mid extends Base {}\n");
            file_put_contents($leafTphp, "<?php\n\nnamespace {$ns};\n\nclass Leaf extends Mid {}\n");
            file_put_contents($cycATphp, "<?php\n\nnamespace {$ns};\n\nclass CycleA extends CycleB {}\n");
            file_put_contents($cycBTphp, "<?php\n\nnamespace {$ns};\n\nclass CycleB extends CycleA {}\n");

            $past = time() - 120;
            foreach ([$extPhp, $midTphp, $leafTphp, $cycATphp, $cycBTphp] as $f) {
                touch($f, $past);
            }

            $dirty = false;
            $scanned = IncrementalDependencyTracker::scanSources([$midTphp, $leafTphp, $cycATphp, $cycBTphp], [], 0, $dirty);
            $symbolMap = $scanned['symbolMap'];
            $external1 = [];

            $hash1 = IncrementalDependencyTracker::resolveAncestorsHash(
                $leafTphp,
                $dir,
                $scanned['fileDirectParents'],
                $symbolMap,
                $scanned['sourceStates'],
                [],
                0,
                $external1,
                $dirty,
            );

            $cycleHash = IncrementalDependencyTracker::resolveAncestorsHash(
                $cycATphp,
                $dir,
                $scanned['fileDirectParents'],
                $symbolMap,
                $scanned['sourceStates'],
                [],
                0,
                $external1,
                $dirty,
            );

            expect($hash1)->not()->toBe('')
                ->and($cycleHash)->not()->toBe('')
                ->and(isset($external1[$extPhp]))->toBeTrue()
            ;

            file_put_contents($extPhp, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$ns};\n\nclass Base { public \$v = 1; }\n");
            touch($extPhp, time() - 3600);

            $external2 = [];
            $dirty2 = false;
            $hash2 = IncrementalDependencyTracker::resolveAncestorsHash(
                $leafTphp,
                $dir,
                $scanned['fileDirectParents'],
                $symbolMap,
                $scanned['sourceStates'],
                $external1,
                time(),
                $external2,
                $dirty2,
            );

            expect($hash2)->not()->toBe($hash1)
                ->and($dirty2)->toBeTrue()
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($dir);
        }
    });

    test('isOutputIntact validates fast-path, content tampering, missing files, and optional symlink rejection', function () {
        $dir = depTrackerTempDir('tphp-dep-out');

        try {
            $outFile = $dir . '/Out.php';
            $content = "<?php\ndeclare(strict_types=1);\nreturn 1;\n";
            file_put_contents($outFile, $content);
            $past = time() - 120;
            touch($outFile, $past);

            $entry = [
                'out_path' => $outFile,
                'out_mtime' => $past,
                'out_size' => \strlen($content),
                'out_sha1' => sha1($content),
            ];

            expect(IncrementalDependencyTracker::isOutputIntact($outFile, $entry, time()))->toBeTrue();

            // Tampered with same byte length and newer mtime -> detected via SHA-1
            file_put_contents($outFile, "<?php\ndeclare(strict_types=1);\nreturn 2;\n");
            touch($outFile, time() + 60);
            expect(IncrementalDependencyTracker::isOutputIntact($outFile, $entry, time()))->toBeFalse();

            // Missing file -> false
            unlink($outFile);
            expect(IncrementalDependencyTracker::isOutputIntact($outFile, $entry, time()))->toBeFalse();

            if (\DIRECTORY_SEPARATOR !== '\\') {
                $target = $dir . '/Real.php';
                $link = $dir . '/Link.php';
                file_put_contents($target, $content);
                touch($target, $past);
                symlink($target, $link);

                $linkEntry = [
                    'out_path' => $link,
                    'out_mtime' => $past,
                    'out_size' => \strlen($content),
                    'out_sha1' => sha1($content),
                ];

                expect(IncrementalDependencyTracker::isOutputIntact($link, $linkEntry, time(), rejectSymlink: true))->toBeFalse();
            }
        } finally {
            ShadowWorkspace::deleteDirectorySafe($dir);
        }
    });
});
