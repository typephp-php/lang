<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\ProxyServer;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\TypeAliasResolver;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Internal\Util\Utf16;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;

function cursorPosOf(string $source, string $needle, int $occurrence = 0, int $charOffset = 1): array
{
    $searchFrom = 0;
    $pos = false;
    for ($i = 0; $i <= $occurrence; $i++) {
        $pos = strpos($source, $needle, $searchFrom);
        if ($pos === false) {
            throw new RuntimeException("Needle not found (occurrence {$occurrence}): {$needle}");
        }
        $searchFrom = $pos + 1;
    }

    return Utf16::offsetToPosition($source, $pos + $charOffset);
}

describe('TypeAliasResolver & ProxyServer (Hover & Go to Definition for type / import type)', function () {
    afterEach(function () {
        Lang::reset();
        TypeAliasResolver::reset();
    });

    test('resolves local, forward-declared, generic, shadowed, and docblock-documented type aliases for both definition and hover', function () {
        $src = <<<'TPHP'
<?php

namespace Demo;

/**
 * Positive identifier for orders.
 */
type OrderId = positive-int;

type Pair<T, U = T> = array{0: T, 1: U};

class Service(
    public TagList $tags = [],
) {
    type TagList = list<non-empty-string>;

    public function run(OrderId $id, Pair<int, string> $pair): OrderId
    {
        type OrderId = non-empty-string;
        OrderId $local = 'ord-1';
        $bad = $OrderId;
        $prop = $this->OrderId;

        return $local;
    }
}
TPHP;

        $file = '/tmp/DemoService.tphp';

        $tagUsage = cursorPosOf($src, 'TagList', 0);
        $tagDef = TypeAliasResolver::resolveDefinition($src, $tagUsage['line'], $tagUsage['column'], $file);
        $tagDecl = cursorPosOf($src, 'TagList', 1, 0);
        expect($tagDef)->not()->toBeNull()
            ->and($tagDef['targetPath'])->toBe($file)
            ->and($tagDef['targetLine'])->toBe($tagDecl['line'])
            ->and($tagDef['targetCol'])->toBe($tagDecl['column'])
        ;
        $tagHover = TypeAliasResolver::resolveHover($src, $tagUsage['line'], $tagUsage['column'], $file);
        expect($tagHover)->not()->toBeNull()
            ->and($tagHover['markdown'])->toContain('type TagList = list<non-empty-string>;')
            ->and($tagHover['markdown'])->toContain('Defined in `Demo\Service`')
        ;

        $pairUsage = cursorPosOf($src, 'Pair<int', 0);
        $pairHover = TypeAliasResolver::resolveHover($src, $pairUsage['line'], $pairUsage['column'], $file);
        expect($pairHover)->not()->toBeNull()
            ->and($pairHover['markdown'])->toContain('type Pair<T, U = T> = array{0: T, 1: U};')
            ->and($pairHover['markdown'])->toContain('Defined in `file`')
        ;

        $methodParam = cursorPosOf($src, 'OrderId $id', 0);
        $methodOrderDecl = cursorPosOf($src, 'type OrderId = non-empty-string', 0, 5);
        $shadowDef = TypeAliasResolver::resolveDefinition($src, $methodParam['line'], $methodParam['column'], $file);
        expect($shadowDef)->not()->toBeNull()
            ->and($shadowDef['targetLine'])->toBe($methodOrderDecl['line'])
        ;
        $shadowHover = TypeAliasResolver::resolveHover($src, $methodParam['line'], $methodParam['column'], $file);
        expect($shadowHover)->not()->toBeNull()
            ->and($shadowHover['markdown'])->toContain('type OrderId = non-empty-string;')
            ->and($shadowHover['markdown'])->toContain('Defined in `run()`')
        ;

        $fileOrderDecl = cursorPosOf($src, 'type OrderId = positive-int', 0, 5);
        $fileHover = TypeAliasResolver::resolveHover($src, $fileOrderDecl['line'], $fileOrderDecl['column'], $file);
        expect($fileHover)->not()->toBeNull()
            ->and($fileHover['markdown'])->toContain('type OrderId = positive-int;')
            ->and($fileHover['markdown'])->toContain('Positive identifier for orders.')
        ;

        $varPos = cursorPosOf($src, '$OrderId', 0, 2);
        $propPos = cursorPosOf($src, '->OrderId', 0, 3);
        expect(TypeAliasResolver::resolveDefinition($src, $varPos['line'], $varPos['column'], $file))->toBeNull()
            ->and(TypeAliasResolver::resolveHover($src, $varPos['line'], $varPos['column'], $file))->toBeNull()
            ->and(TypeAliasResolver::resolveDefinition($src, $propPos['line'], $propPos['column'], $file))->toBeNull()
            ->and(TypeAliasResolver::resolveHover($src, $propPos['line'], $propPos['column'], $file))->toBeNull()
        ;
    });

    test('resolves cross-file import type aliases, as renames, re-export chains, inherited aliases, phpdoc @phpstan-type, methods, functions, openBuffers, and cycles', function () {
        $projectDir = TempWorkspace::create('tphp-alias-lsp')->root;

        try {
            mkdir($projectDir . '/app/Services', 0777, true);
            mkdir($projectDir . '/app/Http/Controllers', 0777, true);
            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['App\\' => 'app/']],
            ]));

            $baseServicePath = UriMapper::normalizePath($projectDir . '/app/Services/BaseService.tphp');
            $baseServiceSrc = <<<'TPHP'
<?php

namespace App\Services;

class BaseService
{
    type InheritedId = positive-int;
}
TPHP;
            file_put_contents($baseServicePath, $baseServiceSrc);

            $taskServicePath = UriMapper::normalizePath($projectDir . '/app/Services/TaskService.tphp');
            $taskServiceSrc = <<<'TPHP'
<?php

namespace App\Services;

class TaskService extends BaseService
{
    /**
     * Payload accepted by createTask().
     */
    type CreateTaskData = array{
        title: non-empty-string,
        due_date?: ?string,
    };

    public function execute(): void
    {
        type ExecResult = array{ok: bool};
    }
}
TPHP;
            file_put_contents($taskServicePath, $taskServiceSrc);

            $reexportPath = UriMapper::normalizePath($projectDir . '/app/Services/TaskFacade.tphp');
            $reexportSrc = <<<'TPHP'
<?php

namespace App\Services;

class TaskFacade
{
    import type { CreateTaskData as FacadeTaskData } from TaskService;
}
TPHP;
            file_put_contents($reexportPath, $reexportSrc);

            $cycleAPath = UriMapper::normalizePath($projectDir . '/app/Services/CycleA.tphp');
            $cycleBPath = UriMapper::normalizePath($projectDir . '/app/Services/CycleB.tphp');
            file_put_contents($cycleAPath, "<?php\n\nnamespace App\\Services;\n\nclass CycleA\n{\n    import type Loop from CycleB;\n}\n");
            file_put_contents($cycleBPath, "<?php\n\nnamespace App\\Services;\n\nclass CycleB\n{\n    import type Loop from CycleA;\n}\n");

            $phpTypesPath = UriMapper::normalizePath($projectDir . '/app/Services/LegacyTypes.php');
            $phpTypesSrc = <<<'PHP'
<?php

namespace App\Services;

/**
 * @phpstan-type LegacyPayload array{id: int, label: string}
 */
class LegacyTypes
{
}
PHP;
            file_put_contents($phpTypesPath, $phpTypesSrc);

            $helperPath = UriMapper::normalizePath($projectDir . '/app/Services/helpers.tphp');
            $helperSrc = <<<'TPHP'
<?php

namespace App\Services;

function parseHeader(): void
{
    type HeaderToken = non-empty-string;
}
TPHP;
            file_put_contents($helperPath, $helperSrc);

            $controllerPath = UriMapper::normalizePath($projectDir . '/app/Http/Controllers/TaskController.tphp');
            $controllerSrc = <<<'TPHP'
<?php

namespace App\Http\Controllers;

use App\Services\CycleA;
use App\Services\LegacyTypes;
use App\Services\TaskFacade;
use App\Services\TaskService;
use function App\Services\parseHeader;

import type CreateTaskData from TaskService;
import type { CreateTaskData as TaskDto, InheritedId } from TaskService;
import type FacadeTaskData from TaskFacade;
import type ExecResult from TaskService::execute;
import type LegacyPayload from LegacyTypes;
import type HeaderToken from function parseHeader;
import type Loop from CycleA;
import type MissingType from MissingService;

class TaskController
{
    public function store(TaskDto $dto, InheritedId $id, FacadeTaskData $f, ExecResult $r, LegacyPayload $l, HeaderToken $h, Loop $loop): void
    {
        CreateTaskData $payload = ['title' => 'Ship'];
    }
}
TPHP;

            $originCreatePos = cursorPosOf($taskServiceSrc, 'type CreateTaskData', 0, 5);
            $usageCreatePos = cursorPosOf($controllerSrc, 'CreateTaskData $payload', 0);
            $def = TypeAliasResolver::resolveDefinition($controllerSrc, $usageCreatePos['line'], $usageCreatePos['column'], $controllerPath, $projectDir);
            expect($def)->not()->toBeNull()
                ->and($def['targetPath'])->toBe($taskServicePath)
                ->and($def['targetLine'])->toBe($originCreatePos['line'])
                ->and($def['targetCol'])->toBe($originCreatePos['column'])
            ;

            $hover = TypeAliasResolver::resolveHover($controllerSrc, $usageCreatePos['line'], $usageCreatePos['column'], $controllerPath, $projectDir);
            expect($hover)->not()->toBeNull()
                ->and($hover['markdown'])->toContain('type CreateTaskData = array{')
                ->and($hover['markdown'])->toContain('Payload accepted by createTask().')
                ->and($hover['markdown'])->toContain('Imported from `App\Services\TaskService`')
            ;

            $asUsagePos = cursorPosOf($controllerSrc, 'TaskDto $dto', 0);
            $asDeclPos = cursorPosOf($controllerSrc, 'as TaskDto', 0, 3);
            $asDef = TypeAliasResolver::resolveDefinition($controllerSrc, $asDeclPos['line'], $asDeclPos['column'], $controllerPath, $projectDir);
            $asHover = TypeAliasResolver::resolveHover($controllerSrc, $asUsagePos['line'], $asUsagePos['column'], $controllerPath, $projectDir);
            expect($asDef)->not()->toBeNull()
                ->and($asDef['targetPath'])->toBe($taskServicePath)
                ->and($asDef['targetLine'])->toBe($originCreatePos['line'])
                ->and($asHover['markdown'])->toContain('Imported as `TaskDto` from `App\Services\TaskService`')
            ;

            $inheritedOrigin = cursorPosOf($baseServiceSrc, 'type InheritedId', 0, 5);
            $inheritedUsage = cursorPosOf($controllerSrc, 'InheritedId $id', 0);
            $inheritedDef = TypeAliasResolver::resolveDefinition($controllerSrc, $inheritedUsage['line'], $inheritedUsage['column'], $controllerPath, $projectDir);
            expect($inheritedDef)->not()->toBeNull()
                ->and($inheritedDef['targetPath'])->toBe($baseServicePath)
                ->and($inheritedDef['targetLine'])->toBe($inheritedOrigin['line'])
            ;

            $facadeUsage = cursorPosOf($controllerSrc, 'FacadeTaskData $f', 0);
            $facadeDef = TypeAliasResolver::resolveDefinition($controllerSrc, $facadeUsage['line'], $facadeUsage['column'], $controllerPath, $projectDir);
            expect($facadeDef)->not()->toBeNull()
                ->and($facadeDef['targetPath'])->toBe($taskServicePath)
                ->and($facadeDef['targetLine'])->toBe($originCreatePos['line'])
            ;

            $execOrigin = cursorPosOf($taskServiceSrc, 'type ExecResult', 0, 5);
            $execUsage = cursorPosOf($controllerSrc, 'ExecResult $r', 0);
            $execDef = TypeAliasResolver::resolveDefinition($controllerSrc, $execUsage['line'], $execUsage['column'], $controllerPath, $projectDir);
            expect($execDef)->not()->toBeNull()
                ->and($execDef['targetPath'])->toBe($taskServicePath)
                ->and($execDef['targetLine'])->toBe($execOrigin['line'])
            ;

            $legacyOrigin = cursorPosOf($phpTypesSrc, 'LegacyPayload', 0, 0);
            $legacyUsage = cursorPosOf($controllerSrc, 'LegacyPayload $l', 0);
            $legacyDef = TypeAliasResolver::resolveDefinition($controllerSrc, $legacyUsage['line'], $legacyUsage['column'], $controllerPath, $projectDir);
            $legacyHover = TypeAliasResolver::resolveHover($controllerSrc, $legacyUsage['line'], $legacyUsage['column'], $controllerPath, $projectDir);
            expect($legacyDef)->not()->toBeNull()
                ->and($legacyDef['targetPath'])->toBe($phpTypesPath)
                ->and($legacyDef['targetLine'])->toBe($legacyOrigin['line'])
                ->and($legacyDef['targetCol'])->toBe($legacyOrigin['column'])
                ->and($legacyHover['markdown'])->toContain('@phpstan-type LegacyPayload array{id: int, label: string}')
            ;

            $headerOrigin = cursorPosOf($helperSrc, 'type HeaderToken', 0, 5);
            $headerUsage = cursorPosOf($controllerSrc, 'HeaderToken $h', 0);
            $headerDef = TypeAliasResolver::resolveDefinition($controllerSrc, $headerUsage['line'], $headerUsage['column'], $controllerPath, $projectDir);
            expect($headerDef)->not()->toBeNull()
                ->and($headerDef['targetPath'])->toBe($helperPath)
                ->and($headerDef['targetLine'])->toBe($headerOrigin['line'])
            ;

            $fromClassPos = cursorPosOf($controllerSrc, 'from TaskService;', 0, 5);
            $taskClassOrigin = cursorPosOf($taskServiceSrc, 'class TaskService', 0, 6);
            $fromClassDef = TypeAliasResolver::resolveDefinition($controllerSrc, $fromClassPos['line'], $fromClassPos['column'], $controllerPath, $projectDir);
            expect($fromClassDef)->not()->toBeNull()
                ->and($fromClassDef['targetPath'])->toBe($taskServicePath)
                ->and($fromClassDef['targetLine'])->toBe($taskClassOrigin['line'])
                ->and($fromClassDef['targetCol'])->toBe($taskClassOrigin['column'])
            ;

            $fromMethodPos = cursorPosOf($controllerSrc, 'TaskService::execute', 0, 14);
            $methodOrigin = cursorPosOf($taskServiceSrc, 'function execute', 0, 9);
            $fromMethodDef = TypeAliasResolver::resolveDefinition($controllerSrc, $fromMethodPos['line'], $fromMethodPos['column'], $controllerPath, $projectDir);
            expect($fromMethodDef)->not()->toBeNull()
                ->and($fromMethodDef['targetPath'])->toBe($taskServicePath)
                ->and($fromMethodDef['targetLine'])->toBe($methodOrigin['line'])
            ;

            $fromFnPos = cursorPosOf($controllerSrc, 'from function parseHeader', 0, 15);
            $fnOrigin = cursorPosOf($helperSrc, 'function parseHeader', 0, 9);
            $fromFnDef = TypeAliasResolver::resolveDefinition($controllerSrc, $fromFnPos['line'], $fromFnPos['column'], $controllerPath, $projectDir);
            expect($fromFnDef)->not()->toBeNull()
                ->and($fromFnDef['targetPath'])->toBe($helperPath)
                ->and($fromFnDef['targetLine'])->toBe($fnOrigin['line'])
            ;

            $cycleUsage = cursorPosOf($controllerSrc, 'Loop $loop', 0);
            $cycleDecl = cursorPosOf($controllerSrc, 'import type Loop', 0, 12);
            $cycleDef = TypeAliasResolver::resolveDefinition($controllerSrc, $cycleUsage['line'], $cycleUsage['column'], $controllerPath, $projectDir);
            expect($cycleDef)->not()->toBeNull()
                ->and($cycleDef['targetPath'])->toBe($controllerPath)
                ->and($cycleDef['targetLine'])->toBe($cycleDecl['line'])
            ;

            $missingDecl = cursorPosOf($controllerSrc, 'MissingType', 0, 0);
            $missingDef = TypeAliasResolver::resolveDefinition($controllerSrc, $missingDecl['line'], $missingDecl['column'], $controllerPath, $projectDir);
            $missingHover = TypeAliasResolver::resolveHover($controllerSrc, $missingDecl['line'], $missingDecl['column'], $controllerPath, $projectDir);
            expect($missingDef)->not()->toBeNull()
                ->and($missingDef['targetPath'])->toBe($controllerPath)
                ->and($missingDef['targetLine'])->toBe($missingDecl['line'])
                ->and($missingHover['markdown'])->toContain('source could not be located')
            ;

            $unsavedSrc = str_replace('due_date?: ?string,', 'unsaved_field: bool,', $taskServiceSrc);
            $unsavedHover = TypeAliasResolver::resolveHover(
                $controllerSrc,
                $usageCreatePos['line'],
                $usageCreatePos['column'],
                $controllerPath,
                $projectDir,
                [$taskServicePath => $unsavedSrc],
            );
            expect($unsavedHover['markdown'])->toContain('unsaved_field: bool,');
        } finally {
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('ProxyServer serves alias hover when upstream returns null and returns DefinitionLink/Location overriding local import type redirects', function () {
        $projectDir = TempWorkspace::create('tphp-alias-proxy')->root;
        $shadowDir = TempWorkspace::create('tphp-alias-proxy-shadow')->root;

        try {
            mkdir($projectDir . '/app/Services', 0777, true);
            mkdir($projectDir . '/app/Http/Controllers', 0777, true);
            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => ['App\\' => 'app/']],
            ]));

            $taskServicePath = $projectDir . '/app/Services/TaskService.tphp';
            $taskServiceSrc = "<?php\n\nnamespace App\\Services;\n\nclass TaskService\n{\n    type CreateTaskData = array{title: string};\n}\n";
            file_put_contents($taskServicePath, $taskServiceSrc);

            $controllerPath = $projectDir . '/app/Http/Controllers/TaskController.tphp';
            $controllerSrc = <<<'TPHP'
<?php

namespace App\Http\Controllers;

use App\Services\TaskService;

import type CreateTaskData from TaskService;

class TaskController
{
    public function store(): void
    {
        CreateTaskData $payload = ['title' => 'Hi'];
    }
}
TPHP;
            file_put_contents($controllerPath, $controllerSrc);

            $makeProxy = static function (array &$inbox) use ($projectDir, $shadowDir): ProxyServer {
                return new ProxyServer(
                    sendToClient: static function (array $msg) use (&$inbox): void {
                        $inbox[] = $msg;
                    },
                    sendToUpstream: static function (array $msg): void {
                    },
                    workspace: new ShadowWorkspace($projectDir, $shadowDir),
                );
            };

            /** @var list<array<string, mixed>> $inbox */
            $inbox = [];
            $proxy = $makeProxy($inbox);
            $uri = UriMapper::pathToUri($controllerPath);
            $serviceUri = UriMapper::pathToUri($taskServicePath);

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
                'params' => [
                    'textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $controllerSrc],
                ],
            ]);

            $usagePos = cursorPosOf($controllerSrc, 'CreateTaskData $payload', 0);

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 10,
                'method' => 'textDocument/hover',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'position' => ['line' => $usagePos['line'], 'character' => $usagePos['column']],
                ],
            ]);
            $proxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 10, 'result' => null]);

            $hoverRes = end($inbox);
            expect($hoverRes['id'])->toBe(10)
                ->and($hoverRes['result']['contents']['kind'])->toBe('markdown')
                ->and($hoverRes['result']['contents']['value'])->toContain('type CreateTaskData = array{title: string};')
                ->and($hoverRes['result']['contents']['value'])->toContain('Imported from `App\Services\TaskService`')
            ;

            $proxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 11,
                'method' => 'textDocument/definition',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'position' => ['line' => $usagePos['line'], 'character' => $usagePos['column']],
                ],
            ]);
            $proxy->handleUpstreamMessage([
                'jsonrpc' => '2.0',
                'id' => 11,
                'result' => [
                    'uri' => $uri,
                    'range' => [
                        'start' => ['line' => 6, 'character' => 12],
                        'end' => ['line' => 6, 'character' => 26],
                    ],
                ],
            ]);

            $defRes = end($inbox);
            expect($defRes['id'])->toBe(11)
                ->and($defRes['result'][0]['targetUri'])->toBe($serviceUri)
                ->and($defRes['result'][0]['targetRange']['start'])->toBe(['line' => 6, 'character' => 9])
                ->and($defRes['result'][0]['targetSelectionRange']['end'])->toBe(['line' => 6, 'character' => 23])
            ;

            /** @var list<array<string, mixed>> $locInbox */
            $locInbox = [];
            $locProxy = $makeProxy($locInbox);
            $locProxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['rootUri' => UriMapper::pathToUri($projectDir)],
            ]);
            $locProxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['capabilities' => []]]);
            $locProxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didOpen',
                'params' => [
                    'textDocument' => ['uri' => $uri, 'languageId' => 'tphp', 'version' => 1, 'text' => $controllerSrc],
                ],
            ]);
            $locProxy->handleClientMessage([
                'jsonrpc' => '2.0',
                'id' => 12,
                'method' => 'textDocument/definition',
                'params' => [
                    'textDocument' => ['uri' => $uri],
                    'position' => ['line' => $usagePos['line'], 'character' => $usagePos['column']],
                ],
            ]);
            $locProxy->handleUpstreamMessage(['jsonrpc' => '2.0', 'id' => 12, 'result' => null]);

            $locRes = end($locInbox);
            expect($locRes['id'])->toBe(12)
                ->and($locRes['result']['uri'])->toBe($serviceUri)
                ->and($locRes['result']['range']['start'])->toBe(['line' => 6, 'character' => 9])
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });
});
