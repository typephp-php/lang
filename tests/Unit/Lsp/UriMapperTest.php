<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Tests\Support\TempWorkspace;

describe('UriMapper', function () {
    test('UriMapper converts paths and shadow/real URIs bidirectionally', function () {
        $tmpDir = TempWorkspace::create('tphp-urimap')->root;
        $shadowDir = TempWorkspace::create('tphp-urimap-shadow')->root;

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $tphpFile = $tmpDir . '/src/Box.tphp';
            $phpFile = $tmpDir . '/src/Animal.php';
            file_put_contents($tphpFile, "<?php\nclass Box<T> {}\n");
            file_put_contents($phpFile, "<?php\nclass Animal {}\n");

            $mapper = new UriMapper($tmpDir, $shadowDir);

            $tphpUri = UriMapper::pathToUri($tphpFile);
            $shadowTphpUri = $mapper->toShadowUri($tphpUri);
            $phpUri = UriMapper::pathToUri($phpFile);
            $shadowPhpUri = $mapper->toShadowUri($phpUri);

            expect($shadowTphpUri)->toBe(UriMapper::pathToUri($shadowDir . '/src/Box.php'))
                ->and($mapper->toRealUri($shadowTphpUri))->toBe($tphpUri)
                ->and($shadowPhpUri)->toBe(UriMapper::pathToUri($shadowDir . '/src/Animal.php'))
                ->and($mapper->toRealUri($shadowPhpUri))->toBe($phpUri)
            ;

            $wslProject = '/home/dev/project';
            $wslTphpPath = $wslProject . '/src/Box.tphp';
            $wslMapper = new UriMapper($wslProject, $shadowDir, 'file://wsl.localhost/Ubuntu');
            $wslUri = 'file://wsl.localhost/Ubuntu' . $wslTphpPath;
            $wslShadow = $wslMapper->toShadowUri($wslUri);

            expect(UriMapper::uriToPath($wslUri))->toBe($wslTphpPath)
                ->and($wslShadow)->toBe(UriMapper::pathToUri($shadowDir . '/src/Box.php'))
                ->and($wslMapper->toRealUri(UriMapper::pathToUri($shadowDir . '/src/Animal.php')))
                ->toBe('file://wsl.localhost/Ubuntu' . $wslProject . '/src/Animal.php')
            ;

            if (\DIRECTORY_SEPARATOR !== '\\') {
                $liveWslMapper = new UriMapper($tmpDir, $shadowDir, 'file://wsl.localhost/Ubuntu');
                $liveWslUri = 'file://wsl.localhost/Ubuntu' . $tphpFile;
                $liveWslShadow = $liveWslMapper->toShadowUri($liveWslUri);

                expect(UriMapper::uriToPath($liveWslUri))->toBe($tphpFile)
                    ->and($liveWslShadow)->toBe(UriMapper::pathToUri($shadowDir . '/src/Box.php'))
                    ->and($liveWslMapper->toRealUri($liveWslShadow))->toBe($liveWslUri)
                ;
            }
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });

    test('UriMapper strips Windows verbatim extended-length prefixes (//?/, /?/, ///?/, and encoded backslashes) when mapping shadow URIs back to real project files', function () {
        $winProject = 'C:/wamp64/laravel/Generics';
        $winShadow = 'C:/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca';
        $mapper = new UriMapper($winProject, $winShadow);
        $expectedRealUri = 'file:///C:/wamp64/laravel/Generics/routes/web.php';

        $verbatimUris = [
            'file:///?/C:/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca/routes/web.php',
            'file:////?/C:/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca/routes/web.php',
            'file://///?/C:/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca/routes/web.php',
            'file:////?/c%3A/Users/ACER/AppData/Local/Temp/tphp-lsp-763b2b97b2ca/routes/web.php',
            'file://%5C%5C%3F%5CC%3A%5CUsers%5CACER%5CAppData%5CLocal%5CTemp%5Ctphp-lsp-763b2b97b2ca%5Croutes%5Cweb.php',
        ];

        foreach ($verbatimUris as $shadowUri) {
            expect($mapper->toRealUri($shadowUri))->toBe($expectedRealUri, "Failed for URI: {$shadowUri}");
        }

        $spacedMapper = new UriMapper('C:/My App', 'C:/Users/My User/AppData/Local/Temp/tphp-lsp-1234567890ab');
        expect($spacedMapper->toRealUri('file:////?/c%3A/Users/My%20User/AppData/Local/Temp/tphp-lsp-1234567890ab/routes/web.php'))
            ->toBe('file:///C:/My%20App/routes/web.php')
        ;
    });
});
