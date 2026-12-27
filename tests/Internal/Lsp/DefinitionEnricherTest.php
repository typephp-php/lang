<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\DefinitionEnricher;
use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Lang;

function defTestCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('DefinitionEnricher (Twig Templates & @see File Paths)', function () {
    afterEach(function () {
        Lang::reset();
    });

    test('resolves Twig template names via default templates/, twig.yaml default_path & namespaces, twig.php, bundle overrides, and config/bundles.php', function () {
        $projectDir = defTestCreateDir('tphp-def-twig');

        try {
            mkdir($projectDir . '/templates/blog', 0777, true);
            mkdir($projectDir . '/templates/bundles/ShopBundle', 0777, true);
            mkdir($projectDir . '/admin_views', 0777, true);
            mkdir($projectDir . '/extra_views', 0777, true);
            mkdir($projectDir . '/config/packages', 0777, true);
            mkdir($projectDir . '/src/Controller', 0777, true);
            mkdir($projectDir . '/vendor/acme/billing-bundle/src', 0777, true);
            mkdir($projectDir . '/vendor/acme/billing-bundle/templates', 0777, true);
            mkdir($projectDir . '/vendor/composer', 0777, true);

            $showTwig = $projectDir . '/templates/blog/show.html.twig';
            $adminTwig = $projectDir . '/admin_views/dashboard.html.twig';
            $extraTwig = $projectDir . '/extra_views/mail.txt.twig';
            $overrideTwig = $projectDir . '/templates/bundles/ShopBundle/cart.html.twig';
            $vendorBundleTwig = $projectDir . '/vendor/acme/billing-bundle/templates/invoice.html.twig';

            file_put_contents($showTwig, '<h1>Blog</h1>');
            file_put_contents($adminTwig, '<h1>Admin</h1>');
            file_put_contents($extraTwig, 'Mail');
            file_put_contents($overrideTwig, '<h1>Cart</h1>');
            file_put_contents($vendorBundleTwig, '<h1>Invoice</h1>');

            file_put_contents($projectDir . '/config/packages/twig.yaml', <<<'YAML'
twig:
    default_path: '%kernel.project_dir%/templates'
    paths:
        '%kernel.project_dir%/extra_views': ~
        '%kernel.project_dir%/admin_views': admin
YAML);

            file_put_contents($projectDir . '/vendor/acme/billing-bundle/src/BillingBundle.php', "<?php\nnamespace Acme\\BillingBundle;\nclass BillingBundle {}\n");
            file_put_contents($projectDir . '/vendor/composer/installed.json', (string) json_encode([
                'packages' => [
                    [
                        'name' => 'acme/billing-bundle',
                        'install-path' => '../acme/billing-bundle',
                        'autoload' => ['psr-4' => ['Acme\\BillingBundle\\' => 'src/']],
                    ],
                ],
            ]));
            file_put_contents($projectDir . '/config/bundles.php', <<<'PHP'
<?php
return [
    Acme\BillingBundle\BillingBundle::class => ['all' => true],
];
PHP);

            $controllerPath = $projectDir . '/src/Controller/BlogController.tphp';
            $source = <<<'TPHP'
<?php

namespace App\Controller;

class BlogController
{
    public function show(): mixed
    {
        $a = $this->render('blog/show.html.twig');
        $b = $this->render('@admin/dashboard.html.twig');
        $c = $this->render('@!admin/dashboard.html.twig');
        $d = $this->render('mail.txt.twig');
        $e = $this->render('@Shop/cart.html.twig');
        $f = $this->render('@Billing/invoice.html.twig');
        $missing = $this->render('missing/nope.html.twig');
        $plain = 'not-a-twig.php';

        return [$a, $b, $c, $d, $e, $f, $missing, $plain];
    }
}
TPHP;

            expect(DefinitionEnricher::resolve($source, 8, 32, $controllerPath, $projectDir))
                ->toBe([
                    'targetPath' => $showTwig,
                    'targetLine' => 0,
                    'originStartOffset' => (int) strpos($source, 'blog/show.html.twig'),
                    'originEndOffset' => (int) strpos($source, 'blog/show.html.twig') + \strlen('blog/show.html.twig'),
                ])
                ->and(DefinitionEnricher::resolve($source, 9, 34, $controllerPath, $projectDir)['targetPath'] ?? null)->toBe($adminTwig)
                ->and(DefinitionEnricher::resolve($source, 10, 35, $controllerPath, $projectDir)['targetPath'] ?? null)->toBe($adminTwig)
                ->and(DefinitionEnricher::resolve($source, 11, 32, $controllerPath, $projectDir)['targetPath'] ?? null)->toBe($extraTwig)
                ->and(DefinitionEnricher::resolve($source, 12, 34, $controllerPath, $projectDir)['targetPath'] ?? null)->toBe($overrideTwig)
                ->and(DefinitionEnricher::resolve($source, 13, 36, $controllerPath, $projectDir)['targetPath'] ?? null)->toBe($vendorBundleTwig)
                ->and(DefinitionEnricher::resolve($source, 14, 38, $controllerPath, $projectDir))->toBeNull()
                ->and(DefinitionEnricher::resolve($source, 15, 22, $controllerPath, $projectDir))->toBeNull()
            ;

            // Verify static twig.php parsing (without executing PHP config)
            unlink($projectDir . '/config/packages/twig.yaml');
            mkdir($projectDir . '/php_views', 0777, true);
            $phpView = $projectDir . '/php_views/custom.html.twig';
            file_put_contents($phpView, '<p>PHP config</p>');
            file_put_contents($projectDir . '/config/packages/twig.php', <<<'PHP'
<?php
return static function ($twig): void {
    $twig->path(__DIR__ . '/../../php_views', 'custom');
};
PHP);

            $phpCfgSrc = "<?php\n\$this->render('@custom/custom.html.twig');\n";
            expect(DefinitionEnricher::resolve($phpCfgSrc, 1, 20, $controllerPath, $projectDir)['targetPath'] ?? null)
                ->toBe($phpView)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('resolves relative, project-root, single-line, inline, and line-anchored file paths in @see tags while ignoring URLs and prose', function () {
        $projectDir = defTestCreateDir('tphp-def-see');

        try {
            mkdir($projectDir . '/src/Entity', 0777, true);
            mkdir($projectDir . '/config/doctrine', 0777, true);
            mkdir($projectDir . '/templates/blog', 0777, true);

            $ormXml = $projectDir . '/config/doctrine/Post.orm.xml';
            $siblingNotes = $projectDir . '/src/Entity/notes.md';
            $twigFile = $projectDir . '/templates/blog/show.html.twig';
            file_put_contents($ormXml, "<doctrine-mapping/>\n");
            file_put_contents($siblingNotes, "# Notes\n");
            file_put_contents($twigFile, '<h1>Post</h1>');

            $entityPath = $projectDir . '/src/Entity/Post.tphp';
            $source = <<<'TPHP'
<?php

namespace App\Entity;

/**
 * @see ../../config/doctrine/Post.orm.xml
 * @see ../../config/doctrine/Post.orm.xml:15 Doctrine XML mapping
 * @see ./notes.md#L4
 * @see config/doctrine/Post.orm.xml
 * @see blog/show.html.twig
 * @see https://symfony.com/doc/current/index.html
 * @see ../../config/doctrine/Missing.orm.xml
 * Uses {@see ../../config/doctrine/Post.orm.xml} and {@see ./notes.md local notes}.
 */
final class Post
{
    /** @see ../../config/doctrine/Post.orm.xml */
    public positive-int $id = 1;
}
TPHP;

            $match1 = DefinitionEnricher::resolve($source, 5, 16, $entityPath, $projectDir);
            expect($match1)->not()->toBeNull()
                ->and($match1['targetPath'])->toBe($ormXml)
                ->and($match1['targetLine'])->toBe(0)
            ;

            // Anchored :15 -> 0-based line 14; cursor on trailing prose "Doctrine" -> null
            $matchAnchored = DefinitionEnricher::resolve($source, 6, 20, $entityPath, $projectDir);
            expect($matchAnchored)->not()->toBeNull()
                ->and($matchAnchored['targetPath'])->toBe($ormXml)
                ->and($matchAnchored['targetLine'])->toBe(14)
                ->and(DefinitionEnricher::resolve($source, 6, 50, $entityPath, $projectDir))->toBeNull()
            ;

            // #L4 -> 0-based line 3
            $matchHashLine = DefinitionEnricher::resolve($source, 7, 12, $entityPath, $projectDir);
            expect($matchHashLine['targetPath'] ?? null)->toBe($siblingNotes)
                ->and($matchHashLine['targetLine'] ?? null)->toBe(3)
            ;

            // Project-root relative & Twig name inside @see
            expect(DefinitionEnricher::resolve($source, 8, 18, $entityPath, $projectDir)['targetPath'] ?? null)->toBe($ormXml)
                ->and(DefinitionEnricher::resolve($source, 9, 16, $entityPath, $projectDir)['targetPath'] ?? null)->toBe($twigFile)
            ;

            // URL & missing file -> null
            expect(DefinitionEnricher::resolve($source, 10, 20, $entityPath, $projectDir))->toBeNull()
                ->and(DefinitionEnricher::resolve($source, 11, 20, $entityPath, $projectDir))->toBeNull()
            ;

            // Inline {@see ...} tags
            $inlinePos1 = (int) strpos(explode("\n", $source)[12], '../../config/doctrine/Post.orm.xml') + 4;
            $inlinePos2 = (int) strpos(explode("\n", $source)[12], './notes.md') + 3;
            expect(DefinitionEnricher::resolve($source, 12, $inlinePos1, $entityPath, $projectDir)['targetPath'] ?? null)->toBe($ormXml)
                ->and(DefinitionEnricher::resolve($source, 12, $inlinePos2, $entityPath, $projectDir)['targetPath'] ?? null)->toBe($siblingNotes)
            ;

            // Single-line docblock /** @see ... */
            expect(DefinitionEnricher::resolve($source, 16, 20, $entityPath, $projectDir)['targetPath'] ?? null)->toBe($ormXml);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer falls back to DefinitionEnricher for Twig and @see paths (supporting Location and LocationLink) while preserving upstream symbol definitions', function () {
        $projectDir = defTestCreateDir('tphp-def-proxy-proj');
        $shadowDir = defTestCreateDir('tphp-def-proxy-shadow');

        try {
            mkdir($projectDir . '/src/Controller', 0777, true);
            mkdir($projectDir . '/templates/blog', 0777, true);
            mkdir($projectDir . '/config/doctrine', 0777, true);

            $twigFile = $projectDir . '/templates/blog/show.html.twig';
            $ormFile = $projectDir . '/config/doctrine/Post.orm.xml';
            $ctrlFile = $projectDir . '/src/Controller/BlogController.tphp';
            file_put_contents($twigFile, '<h1>Blog</h1>');
            file_put_contents($ormFile, "<doctrine-mapping/>\n");

            $ctrlSource = <<<'TPHP'
<?php

namespace App\Controller;

/**
 * @see ../../config/doctrine/Post.orm.xml
 */
class BlogController<T>
{
    public function show(positive-int $id): mixed
    {
        return $this->render('blog/show.html.twig');
    }
}
TPHP;
            file_put_contents($ctrlFile, $ctrlSource);

            $runProxyTest = static function (bool $linkSupport) use ($projectDir, $shadowDir, $ctrlFile, $ctrlSource, $twigFile, $ormFile): void {
                /** @var list<array<string, mixed>> $clientInbox */
                $clientInbox = [];
                $proxy = new ProxyServer(
                    sendToClient: static function (array $msg) use (&$clientInbox): void {
                        $clientInbox[] = $msg;
                    },
                    sendToUpstream: static function (array $msg): void {
                    },
                    workspace: new ShadowWorkspace($projectDir, $shadowDir),
                );

                $ctrlUri = UriMapper::pathToUri($ctrlFile);
                $proxy->handleClientMessage([
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'method' => 'initialize',
                    'params' => [
                        'rootUri' => UriMapper::pathToUri($projectDir),
                        'capabilities' => [
                            'textDocument' => [
                                'definition' => ['linkSupport' => $linkSupport],
                            ],
                        ],
                    ],
                ]);
                $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);

                $proxy->handleClientMessage([
                    'jsonrpc' => '2.0',
                    'method' => 'textDocument/didOpen',
                    'params' => [
                        'textDocument' => ['uri' => $ctrlUri, 'languageId' => 'tphp', 'version' => 1, 'text' => $ctrlSource],
                    ],
                ]);

                // 1. Twig template when upstream returns null
                $proxy->handleClientMessage([
                    'jsonrpc' => '2.0',
                    'id' => 10,
                    'method' => 'textDocument/definition',
                    'params' => [
                        'textDocument' => ['uri' => $ctrlUri],
                        'position' => ['line' => 11, 'character' => 35],
                    ],
                ]);
                $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 10, 'result' => null]);

                $twigRes = end($clientInbox)['result'];
                if ($linkSupport) {
                    expect($twigRes)->toHaveCount(1)
                        ->and($twigRes[0]['targetUri'])->toBe(UriMapper::pathToUri($twigFile))
                        ->and($twigRes[0]['originSelectionRange'])->toBe([
                            'start' => ['line' => 11, 'character' => 30],
                            'end' => ['line' => 11, 'character' => 49],
                        ])
                    ;
                } else {
                    expect($twigRes['uri'])->toBe(UriMapper::pathToUri($twigFile));
                }

                // 2. @see relative path when upstream returns []
                $proxy->handleClientMessage([
                    'jsonrpc' => '2.0',
                    'id' => 11,
                    'method' => 'textDocument/definition',
                    'params' => [
                        'textDocument' => ['uri' => $ctrlUri],
                        'position' => ['line' => 5, 'character' => 20],
                    ],
                ]);
                $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 11, 'result' => []]);

                $seeRes = end($clientInbox)['result'];
                if ($linkSupport) {
                    expect($seeRes[0]['targetUri'])->toBe(UriMapper::pathToUri($ormFile))
                        ->and($seeRes[0]['originSelectionRange'])->toBe([
                            'start' => ['line' => 5, 'character' => 8],
                            'end' => ['line' => 5, 'character' => 42],
                        ])
                    ;
                } else {
                    expect($seeRes['uri'])->toBe(UriMapper::pathToUri($ormFile));
                }

                // 3. Upstream PHP symbol resolution still takes precedence
                $upstreamLoc = [
                    'uri' => UriMapper::pathToUri($shadowDir . '/src/Controller/BlogController.php'),
                    'range' => ['start' => ['line' => 7, 'character' => 6], 'end' => ['line' => 7, 'character' => 20]],
                ];
                $proxy->handleClientMessage([
                    'jsonrpc' => '2.0',
                    'id' => 12,
                    'method' => 'textDocument/definition',
                    'params' => [
                        'textDocument' => ['uri' => $ctrlUri],
                        'position' => ['line' => 11, 'character' => 35],
                    ],
                ]);
                $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 12, 'result' => $upstreamLoc]);

                expect(end($clientInbox)['result']['uri'])->toBe($ctrlUri);
            };

            $runProxyTest(false);
            $runProxyTest(true);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('resolves Laravel Blade views across view(), View::*, Route::view(), Content, mail/Livewire methods, #[Layout], config/view.php, and vendor overrides without false positives', function () {
        $projectDir = defTestCreateDir('tphp-def-blade');
        $shadowDir = defTestCreateDir('tphp-def-blade-shadow');

        try {
            mkdir($projectDir . '/resources/views/blog', 0777, true);
            mkdir($projectDir . '/resources/views/emails/orders', 0777, true);
            mkdir($projectDir . '/resources/views/components/layouts', 0777, true);
            mkdir($projectDir . '/resources/views/vendor/mail/html', 0777, true);
            mkdir($projectDir . '/modules/Admin/views', 0777, true);
            mkdir($projectDir . '/config', 0777, true);
            mkdir($projectDir . '/app/Http/Controllers', 0777, true);

            $showBlade = $projectDir . '/resources/views/blog/show.blade.php';
            $shippedBlade = $projectDir . '/resources/views/emails/orders/shipped.blade.php';
            $plainTextBlade = $projectDir . '/resources/views/emails/orders/plain.blade.php';
            $layoutBlade = $projectDir . '/resources/views/components/layouts/app.blade.php';
            $vendorMailBlade = $projectDir . '/resources/views/vendor/mail/html/button.blade.php';
            $customModuleBlade = $projectDir . '/modules/Admin/views/panel.blade.php';
            $phpFallbackView = $projectDir . '/resources/views/blog/raw.php';

            file_put_contents($showBlade, '<h1>Show</h1>');
            file_put_contents($shippedBlade, '<p>Shipped</p>');
            file_put_contents($plainTextBlade, 'Shipped');
            file_put_contents($layoutBlade, '{{ $slot }}');
            file_put_contents($vendorMailBlade, '<button/>');
            file_put_contents($customModuleBlade, '<div>Admin</div>');
            file_put_contents($phpFallbackView, '<?php echo "raw";');

            file_put_contents($projectDir . '/config/view.php', <<<'PHP'
<?php
return [
    'paths' => [
        base_path('modules/Admin/views'),
        resource_path('views'),
    ],
];
PHP);

            $ctrlPath = $projectDir . '/app/Http/Controllers/BlogController.tphp';
            $source = <<<'TPHP'
<?php

namespace App\Http\Controllers;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Livewire\Attributes\Layout;

#[Layout('components.layouts.app')]
class BlogController
{
    public function demo(): mixed
    {
        $a = view('blog.show', ['title' => 'blog.show']);
        $b = View::make('blog.show');
        $c = View::exists('blog.raw');
        $d = View::first(['missing.view', 'blog.show']);
        $e = response()->view('blog.show');
        $f = Response::view('panel');
        $g = Route::view('/blog', 'blog.show');
        $h = new Content(view: 'emails.orders.shipped', text: 'emails.orders.plain');
        $i = new Content('emails.orders.shipped');
        $j = $this->markdown('mail::html.button');
        $k = $this->layout('components.layouts.app');
        $l = $this->extends('components.layouts.app');
        $explicit = 'blog/show.blade.php';

        // Must NOT falsely resolve non-view calls or wrong arg slots:
        $fp1 = route('blog.show');
        $fp2 = config('blog.show');
        $fp3 = __('blog.show');
        $fp4 = App::make('blog.show');
        $fp5 = Route::view('blog.show', 'missing.view');
        $fp6 = 'blog.show';

        return [$a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $explicit, $fp1, $fp2, $fp3, $fp4, $fp5, $fp6];
    }
}
TPHP;
            file_put_contents($ctrlPath, $source);
            $lines = explode("\n", $source);
            $colOf = static fn (int $lineIdx, string $needle): int => (int) strpos($lines[$lineIdx], $needle) + 2;

            expect(DefinitionEnricher::resolve($source, 10, $colOf(10, 'components.layouts.app'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($layoutBlade)
                ->and(DefinitionEnricher::resolve($source, 15, $colOf(15, "'blog.show'"), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($showBlade)
                ->and(DefinitionEnricher::resolve($source, 15, (int) strrpos($lines[15], 'blog.show') + 2, $ctrlPath, $projectDir))->toBeNull()
                ->and(DefinitionEnricher::resolve($source, 16, $colOf(16, 'blog.show'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($showBlade)
                ->and(DefinitionEnricher::resolve($source, 17, $colOf(17, 'blog.raw'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($phpFallbackView)
                ->and(DefinitionEnricher::resolve($source, 18, $colOf(18, 'blog.show'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($showBlade)
                ->and(DefinitionEnricher::resolve($source, 19, $colOf(19, 'blog.show'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($showBlade)
                ->and(DefinitionEnricher::resolve($source, 20, $colOf(20, 'panel'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($customModuleBlade)
                ->and(DefinitionEnricher::resolve($source, 21, $colOf(21, 'blog.show'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($showBlade)
                ->and(DefinitionEnricher::resolve($source, 22, $colOf(22, 'emails.orders.shipped'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($shippedBlade)
                ->and(DefinitionEnricher::resolve($source, 22, $colOf(22, 'emails.orders.plain'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($plainTextBlade)
                ->and(DefinitionEnricher::resolve($source, 23, $colOf(23, 'emails.orders.shipped'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($shippedBlade)
                ->and(DefinitionEnricher::resolve($source, 24, $colOf(24, 'mail::html.button'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($vendorMailBlade)
                ->and(DefinitionEnricher::resolve($source, 25, $colOf(25, 'components.layouts.app'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($layoutBlade)
                ->and(DefinitionEnricher::resolve($source, 26, $colOf(26, 'components.layouts.app'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($layoutBlade)
                ->and(DefinitionEnricher::resolve($source, 27, $colOf(27, 'blog/show.blade.php'), $ctrlPath, $projectDir)['targetPath'] ?? null)->toBe($showBlade)
                // False-positive guards
                ->and(DefinitionEnricher::resolve($source, 30, $colOf(30, 'blog.show'), $ctrlPath, $projectDir))->toBeNull()
                ->and(DefinitionEnricher::resolve($source, 31, $colOf(31, 'blog.show'), $ctrlPath, $projectDir))->toBeNull()
                ->and(DefinitionEnricher::resolve($source, 32, $colOf(32, 'blog.show'), $ctrlPath, $projectDir))->toBeNull()
                ->and(DefinitionEnricher::resolve($source, 33, $colOf(33, 'blog.show'), $ctrlPath, $projectDir))->toBeNull()
                ->and(DefinitionEnricher::resolve($source, 34, $colOf(34, 'blog.show'), $ctrlPath, $projectDir))->toBeNull()
                ->and(DefinitionEnricher::resolve($source, 35, $colOf(35, 'blog.show'), $ctrlPath, $projectDir))->toBeNull()
            ;

            // End-to-end ProxyServer check with LocationLink enabled
            /** @var list<array<string, mixed>> $clientInbox */
            $clientInbox = [];
            $proxy = new ProxyServer(
                sendToClient: static function (array $msg) use (&$clientInbox): void {
                    $clientInbox[] = $msg;
                },
                sendToUpstream: static function (array $msg): void {
                },
                workspace: new ShadowWorkspace($projectDir, $shadowDir),
            );

            $ctrlUri = UriMapper::pathToUri($ctrlPath);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'rootUri' => UriMapper::pathToUri($projectDir),
                    'capabilities' => ['textDocument' => ['definition' => ['linkSupport' => true]]],
                ],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => ['textDocument' => ['uri' => $ctrlUri, 'languageId' => 'tphp', 'version' => 1, 'text' => $source]],
            ]);
            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 50,
                'method' => 'textDocument/definition',
                'params' => ['textDocument' => ['uri' => $ctrlUri], 'position' => ['line' => 15, 'character' => $colOf(15, "'blog.show'")]],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 50, 'result' => null]);

            $bladeRes = end($clientInbox)['result'];
            expect($bladeRes)->toHaveCount(1)
                ->and($bladeRes[0]['targetUri'])->toBe(UriMapper::pathToUri($showBlade))
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
