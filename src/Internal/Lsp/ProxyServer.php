<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use Closure;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Util\Utf16;
use TypePHP\Lang\Lang;
use TypePHP\Lang\SourceMap;
use TypePHP\Lang\TranspileResult;

/**
 * Thin Volar-style LSP proxy bridging `.tphp` editors (VS Code / PhpStorm) to an upstream PHP LSP
 * (`phpantom_lsp`), providing autocompletion (including generics), navigation, and `.tphp` + PHP syntax linting
 * with zero static type-inference false positives.
 *
 * @phpstan-type DocumentState array{
 *     realUri: string,
 *     shadowUri: string,
 *     realPath: string,
 *     source: string,
 *     result: TranspileResult,
 *     upstreamVersion: int,
 *     clientVersion: ?int
 * }
 * @phpstan-type PendingRequest array{
 *     method: string,
 *     realUri: ?string,
 *     sourceMap: ?SourceMap,
 *     source: ?string,
 *     inTypePosition: bool,
 *     includeLocalSymbols: bool,
 *     typePrefix: string,
 *     cursorOffset: int,
 *     probeLine: ?int,
 *     probeVersion: ?int,
 *     docVersion: ?int,
 *     realLine: int,
 *     realPrefixStartCol: int,
 *     realCursorCol: int
 * }
 *
 * @internal
 */
final class ProxyServer
{
    /**
     * @var Closure(array<string, mixed>): void
     */
    private Closure $sendToClient;

    /**
     * @var Closure(array<string, mixed>): void
     */
    private Closure $sendToUpstream;

    private ?ShadowWorkspace $workspace = null;

    /**
     * @var array<string, DocumentState> Keyed by real `.tphp` URI
     */
    private array $documents = [];

    /**
     * @var array<string, string> shadowUri => realUri
     */
    private array $shadowToReal = [];

    /**
     * @var array<int|string, PendingRequest>
     */
    private array $pendingRequests = [];

    private bool $shutdownRequested = false;

    private bool $exitRequested = false;

    private bool $pullDiagnosticsActive = false;

    private bool $clientDefinitionLinkSupport = false;

    private int $activeProbeCount = 0;

    /**
     * Whether to absorb one `workspace/codeLens/refresh` request after restoring
     * from a synthetic `__tphp_type_probe`.
     */
    private bool $suppressPostProbeCodeLensRefresh = false;

    /**
     * Last valid `textDocument/codeLens` response per real `.tphp` URI.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private array $lastCodeLenses = [];

    /**
     * Tracks whether the latest merged diagnostics for an open `.tphp` URI contained a syntax error.
     *
     * @var array<string, bool>
     */
    private array $docHasSyntaxError = [];

    /**
     * Latest `upstreamVersion` confirmed by diagnostics for an open `.tphp` URI.
     *
     * @var array<string, int>
     */
    private array $docSyntaxCheckedVersion = [];

    /**
     * Tracks URIs whose latest CodeLens response was held back while syntax state was unconfirmed.
     *
     * @var array<string, bool>
     */
    private array $codeLensRefreshNeeded = [];

    private bool $clientCodeLensRefreshSupport = false;

    private int $localRequestSeq = 0;

    /**
     * @var array<string, true>
     */
    private array $localClientRequestIds = [];

    private const array COMPOSER_WATCH_FILES = [
        'composer.json',
        'composer.lock',
        'vendor/composer/installed.json',
        'vendor/composer/autoload_psr4.php',
    ];

    /**
     * Last observed mtimes (`-1` when absent) for Composer metadata files under `$projectRoot`.
     *
     * @var array<string, int>
     */
    private array $composerWatchState = [];

    private float $lastComposerPollAt = 0.0;

    /**
     * @param callable(array<string, mixed>): void $sendToClient
     * @param callable(array<string, mixed>): void $sendToUpstream
     */
    public function __construct(
        callable $sendToClient,
        callable $sendToUpstream,
        ?ShadowWorkspace $workspace = null,
    ) {
        $this->sendToClient = Closure::fromCallable($sendToClient);
        $this->sendToUpstream = Closure::fromCallable($sendToUpstream);
        $this->workspace = $workspace;
    }

    public function shouldExit(): bool
    {
        return $this->exitRequested;
    }

    public function exitCode(): int
    {
        return $this->shutdownRequested ? 0 : 1;
    }

    /**
     * Handles an incoming JSON-RPC message from the editor client (VS Code / PhpStorm).
     *
     * @param array<string, mixed> $msg
     */
    public function handleClientMessage(array $msg): void
    {
        $method = self::asString($msg['method'] ?? null);
        $id = self::asId($msg['id'] ?? null);

        if ($method === null) {
            if ($id !== null && \is_string($id) && isset($this->localClientRequestIds[$id])) {
                unset($this->localClientRequestIds[$id]);

                return;
            }
            ($this->sendToUpstream)($msg);

            return;
        }

        if ($method === 'exit') {
            $this->exitRequested = true;
            ($this->sendToUpstream)($msg);

            return;
        }

        if ($method === 'shutdown') {
            $this->shutdownRequested = true;
            if ($id !== null) {
                $this->pendingRequests[$id] = self::emptyPending('shutdown');
            }
            ($this->sendToUpstream)($msg);

            return;
        }

        if ($method === 'initialize') {
            $this->handleInitialize($msg, $id);

            return;
        }

        if ($method === 'textDocument/didOpen') {
            $this->handleDidOpen($msg);

            return;
        }

        if ($method === 'textDocument/didChange') {
            $this->handleDidChange($msg);

            return;
        }

        if ($method === 'textDocument/didSave') {
            $this->handleDidSave($msg);

            return;
        }

        if ($method === 'textDocument/didClose') {
            $this->handleDidClose($msg);

            return;
        }

        if ($method === 'textDocument/completion') {
            $this->handleCompletion($msg, $id);

            return;
        }

        if (
            $method === 'textDocument/hover'
            || $method === 'textDocument/definition'
            || $method === 'textDocument/typeDefinition'
            || $method === 'textDocument/implementation'
            || $method === 'textDocument/references'
            || $method === 'textDocument/signatureHelp'
            || $method === 'textDocument/prepareRename'
            || $method === 'textDocument/rename'
        ) {
            $this->handlePositionRequest($msg, $method, $id);

            return;
        }

        if ($method === 'textDocument/documentSymbol') {
            $this->handleDocumentSymbol($msg, $id);

            return;
        }

        if ($method === 'textDocument/diagnostic') {
            $this->handleDiagnosticPull($msg, $id);

            return;
        }

        if ($method === 'textDocument/formatting') {
            $this->handleFormatting($msg, $id);

            return;
        }

        if ($method === 'textDocument/rangeFormatting') {
            $this->handleRangeFormatting($msg, $id);

            return;
        }

        if ($method === 'textDocument/inlayHint') {
            if ($id !== null) {
                ($this->sendToClient)([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => [],
                ]);
            }

            return;
        }

        if (str_starts_with($method, 'textDocument/semanticTokens/')) {
            if ($id !== null) {
                ($this->sendToClient)([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => ['data' => []],
                ]);
            }

            return;
        }

        $this->handleDefaultPassthrough($msg, $method, $id);
    }

    /**
     * Handles an incoming JSON-RPC message from the upstream PHP LSP (`phpantom_lsp`).
     *
     * @param array<string, mixed> $msg
     */
    public function handleUpstreamMessage(array $msg): void
    {
        $method = self::asString($msg['method'] ?? null);
        $id = self::asId($msg['id'] ?? null);

        if ($method !== null && $id === null) {
            if ($method === 'textDocument/publishDiagnostics') {
                $this->handleUpstreamDiagnostics($msg);

                return;
            }

            ($this->sendToClient)($msg);

            return;
        }

        if ($method !== null && $id !== null) {
            if ($this->shouldSuppressUpstreamRefresh($method)) {
                ($this->sendToUpstream)([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => null,
                ]);

                return;
            }

            ($this->sendToClient)($msg);

            return;
        }

        if ($id === null || ! isset($this->pendingRequests[$id])) {
            ($this->sendToClient)($msg);

            return;
        }

        $pending = $this->pendingRequests[$id];
        unset($this->pendingRequests[$id]);

        if (\array_key_exists('error', $msg)) {
            if (
                $pending['method'] === 'textDocument/codeLens'
                && $pending['realUri'] !== null
                && isset($this->lastCodeLenses[$pending['realUri']])
                && self::isTransientUpstreamError($msg['error'])
            ) {
                ($this->sendToClient)([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => $this->lastCodeLenses[$pending['realUri']],
                ]);

                return;
            }

            ($this->sendToClient)($msg);
            $this->restoreAfterProbeIfCurrent($pending);

            return;
        }

        if ($pending['method'] === 'initialize') {
            $msg['result'] = $this->filterInitializeResult($msg['result'] ?? null);
            ($this->sendToClient)($msg);

            return;
        }

        if ($pending['method'] === 'textDocument/completion') {
            $msg['result'] = $this->transformCompletionResult($msg['result'] ?? null, $pending);
            ($this->sendToClient)($msg);
            $this->restoreAfterProbeIfCurrent($pending);

            return;
        }

        if ($pending['method'] === 'completionItem/resolve') {
            $itemArr = self::asArray($msg['result'] ?? null);
            if ($itemArr !== null) {
                $msg['result'] = self::sanitizeCompletionSnippetItem($itemArr);
            }
            ($this->sendToClient)($msg);

            return;
        }

        if ($pending['method'] === 'textDocument/hover') {
            $msg['result'] = $this->transformHoverResult($msg['result'] ?? null, $pending);
            ($this->sendToClient)($msg);

            return;
        }

        if ($pending['method'] === 'textDocument/prepareRename') {
            $msg['result'] = $this->transformPrepareRenameResult($msg['result'] ?? null, $pending['sourceMap']);
            ($this->sendToClient)($msg);

            return;
        }

        if ($pending['method'] === 'textDocument/rename') {
            $msg['result'] = $this->transformWorkspaceEdit($msg['result'] ?? null);
            ($this->sendToClient)($msg);

            return;
        }

        if (
            $pending['method'] === 'textDocument/definition'
            || $pending['method'] === 'textDocument/typeDefinition'
            || $pending['method'] === 'textDocument/implementation'
            || $pending['method'] === 'textDocument/references'
        ) {
            if (
                $pending['method'] === 'textDocument/definition'
                || $pending['method'] === 'textDocument/typeDefinition'
            ) {
                $aliasDef = $this->resolveAliasDefinition($pending);
                if ($aliasDef !== null) {
                    $msg['result'] = $aliasDef;
                    ($this->sendToClient)($msg);

                    return;
                }
            }

            $transformed = $this->transformLocationsResult($msg['result'] ?? null);
            if ($pending['method'] === 'textDocument/definition' && self::isEmptyLocationResult($transformed)) {
                $fallback = $this->resolveCustomDefinition($pending);
                if ($fallback !== null) {
                    $transformed = $fallback;
                }
            }
            $msg['result'] = $transformed;
            ($this->sendToClient)($msg);

            return;
        }

        if ($pending['method'] === 'textDocument/documentSymbol') {
            $msg['result'] = $this->transformDocumentSymbols($msg['result'] ?? null, $pending['sourceMap']);
            ($this->sendToClient)($msg);

            return;
        }

        if ($pending['method'] === 'textDocument/diagnostic') {
            $msg['result'] = $this->transformDiagnosticPullResult($msg['result'] ?? null, $pending);
            ($this->sendToClient)($msg);

            return;
        }

        if ($pending['method'] === 'textDocument/codeLens') {
            $rewritten = $this->transformCodeLensResult($msg['result'] ?? null, $pending['sourceMap']);
            if ($pending['realUri'] !== null) {
                $rewritten = $this->reconcileCodeLensResponse($pending, $rewritten);
            }
            $msg['result'] = $rewritten;
            ($this->sendToClient)($msg);

            return;
        }

        if ($pending['method'] === 'codeLens/resolve') {
            $lensArr = self::asArray($msg['result'] ?? null);
            $msg['result'] = $lensArr !== null
                ? $this->transformCodeLensItem($lensArr, $pending['sourceMap'])
                : $msg['result'];
            ($this->sendToClient)($msg);

            return;
        }

        $msg['result'] = $this->rewritePassthroughResult($msg['result'] ?? null, $pending['sourceMap']);
        ($this->sendToClient)($msg);
    }

    /**
     * Runs the proxy over live `STDIN`/`STDOUT` coupled to an upstream LSP process command.
     *
     * @param list<string> $backendCommand
     */
    public static function runStdio(array $backendCommand, ?string $shadowRootOverride = null): int
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($backendCommand, $descriptors, $pipes);
        if (! \is_resource($proc)) {
            fwrite(\STDERR, 'Error: Failed to start upstream LSP backend: ' . implode(' ', $backendCommand) . "\n");

            return 1;
        }

        $upStdin = $pipes[0];
        $upStdout = $pipes[1];
        $upStderr = $pipes[2];

        stream_set_blocking(\STDIN, false);
        stream_set_blocking($upStdout, false);
        stream_set_blocking($upStderr, false);

        $clientTransport = new JsonRpcTransport();
        $upstreamTransport = new JsonRpcTransport();

        $workspace = $shadowRootOverride !== null
            ? new ShadowWorkspace(getcwd() ?: '.', $shadowRootOverride)
            : null;

        $proxy = new self(
            sendToClient: static function (array $msg): void {
                JsonRpcTransport::write(\STDOUT, $msg);
            },
            sendToUpstream: static function (array $msg) use ($upStdin): void {
                JsonRpcTransport::write($upStdin, $msg);
            },
            workspace: $workspace,
        );

        while (! $proxy->shouldExit()) {
            $read = [];
            if (! feof(\STDIN)) {
                $read[] = \STDIN;
            }
            if (! feof($upStdout)) {
                $read[] = $upStdout;
            }
            if (! feof($upStderr)) {
                $read[] = $upStderr;
            }

            if ($read === []) {
                break;
            }

            $write = null;
            $except = null;
            $changed = @stream_select($read, $write, $except, 0, 200_000);
            if ($changed === false) {
                break;
            }

            if ($changed === 0) {
                $proxy->pollWorkspaceChanges();
                $status = proc_get_status($proc);
                if (! $status['running'] && feof($upStdout)) {
                    break;
                }

                continue;
            }

            foreach ($read as $stream) {
                $chunk = @fread($stream, 65536);
                if (! \is_string($chunk) || $chunk === '') {
                    continue;
                }

                if ($stream === \STDIN) {
                    $clientTransport->feed($chunk);
                    while (($msg = $clientTransport->popMessage()) !== null) {
                        $proxy->handleClientMessage($msg);
                    }
                } elseif ($stream === $upStdout) {
                    $upstreamTransport->feed($chunk);
                    while (($msg = $upstreamTransport->popMessage()) !== null) {
                        $proxy->handleUpstreamMessage($msg);
                    }
                } elseif ($stream === $upStderr) {
                    @fwrite(\STDERR, $chunk);
                }
            }

            $proxy->pollWorkspaceChanges();
        }

        @fclose($upStdin);
        @fclose($upStdout);
        @fclose($upStderr);

        $status = proc_get_status($proc);
        if ($status['running']) {
            @proc_terminate($proc);
        }
        @proc_close($proc);

        return $proxy->exitCode();
    }

    /**
     * Detects out-of-band `composer install` / `composer update` changes (even when `vendor/` and
     * `composer.lock` are ignored by editor watchers), refreshes shadow symlinks, and notifies
     * the upstream PHP LSP using shadow workspace URIs.
     */
    public function pollWorkspaceChanges(bool $force = false): void
    {
        if ($this->workspace === null || $this->shutdownRequested || $this->exitRequested) {
            return;
        }

        $now = microtime(true);
        if (! $force && ($now - $this->lastComposerPollAt) < 0.5) {
            return;
        }
        $this->lastComposerPollAt = $now;

        $projectRoot = $this->workspace->uriMapper()->projectRoot();
        /** @var list<array{uri: string, type: int}> $changes */
        $changes = [];
        $vendorMetadataChanged = false;
        $hasLockChange = false;

        foreach (self::COMPOSER_WATCH_FILES as $relPath) {
            $absPath = $projectRoot . '/' . $relPath;
            clearstatcache(true, $absPath);
            $mtime = is_file($absPath) ? (@filemtime($absPath) ?: 0) : -1;
            $prev = $this->composerWatchState[$relPath] ?? -1;

            if ($mtime === $prev) {
                continue;
            }

            $this->composerWatchState[$relPath] = $mtime;
            $changeType = $prev === -1 ? 1 : ($mtime === -1 ? 3 : 2);
            $changes[] = [
                'uri' => $this->workspace->uriMapper()->toShadowUri(UriMapper::pathToUri($absPath)),
                'type' => $changeType,
            ];

            if ($relPath === 'composer.lock') {
                $hasLockChange = true;
            } elseif (str_starts_with($relPath, 'vendor/')) {
                $vendorMetadataChanged = true;
            }
        }

        if ($changes === []) {
            return;
        }

        $this->workspace->syncTopLevelComposerEntries();
        GenericArityChecker::reset();
        ComposerProjectIndex::reset();
        CompletionEnricher::reset();
        DefinitionEnricher::reset();
        HoverEnricher::reset();
        TypeAliasResolver::reset();

        if ($vendorMetadataChanged && ! $hasLockChange) {
            $lockPath = $projectRoot . '/composer.lock';
            $triggerPath = is_file($lockPath) ? $lockPath : ($projectRoot . '/composer.json');
            if (is_file($triggerPath)) {
                $changes[] = [
                    'uri' => $this->workspace->uriMapper()->toShadowUri(UriMapper::pathToUri($triggerPath)),
                    'type' => 2,
                ];
            }
        }

        ($this->sendToUpstream)([
            'jsonrpc' => '2.0',
            'method' => 'workspace/didChangeWatchedFiles',
            'params' => [
                'changes' => $changes,
            ],
        ]);
    }

    private function snapshotComposerWatchState(): void
    {
        if ($this->workspace === null) {
            return;
        }

        $projectRoot = $this->workspace->uriMapper()->projectRoot();
        foreach (self::COMPOSER_WATCH_FILES as $relPath) {
            $absPath = $projectRoot . '/' . $relPath;
            clearstatcache(true, $absPath);
            $this->composerWatchState[$relPath] = is_file($absPath) ? (@filemtime($absPath) ?: 0) : -1;
        }
        $this->lastComposerPollAt = microtime(true);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleInitialize(array $msg, int|string|null $id): void
    {
        $params = self::asArray($msg['params'] ?? null) ?? [];
        $clientCaps = self::asArray($params['capabilities'] ?? null);
        $textDocCaps = $clientCaps !== null ? self::asArray($clientCaps['textDocument'] ?? null) : null;
        $defCaps = $textDocCaps !== null ? self::asArray($textDocCaps['definition'] ?? null) : null;
        $this->clientDefinitionLinkSupport = ($defCaps['linkSupport'] ?? false) === true;
        $workspaceCaps = $clientCaps !== null ? self::asArray($clientCaps['workspace'] ?? null) : null;
        $codeLensCaps = $workspaceCaps !== null ? self::asArray($workspaceCaps['codeLens'] ?? null) : null;
        $this->clientCodeLensRefreshSupport = ($codeLensCaps['refreshSupport'] ?? false) === true;

        $rootUri = self::asString($params['rootUri'] ?? null);
        $wslPrefix = $rootUri !== null ? UriMapper::extractWslUriPrefix($rootUri) : '';
        if ($wslPrefix === '') {
            $foldersInit = self::asArray($params['workspaceFolders'] ?? null);
            if ($foldersInit !== null && isset($foldersInit[0]) && \is_array($foldersInit[0])) {
                $firstFolderUri = self::asString($foldersInit[0]['uri'] ?? null);
                if ($firstFolderUri !== null) {
                    $wslPrefix = UriMapper::extractWslUriPrefix($firstFolderUri);
                }
            }
        }

        if ($this->workspace === null) {
            $rootPath = $this->extractRootPath($params);
            $this->workspace = new ShadowWorkspace($rootPath);
        }

        $this->workspace->syncAll();
        $this->snapshotComposerWatchState();
        $mapper = $this->workspace->uriMapper();
        if ($wslPrefix !== '') {
            $mapper->setClientUriPrefix($wslPrefix);
        }

        $params['rootUri'] = $mapper->shadowRootUri();
        $params['rootPath'] = $mapper->shadowRoot();

        $folders = self::asArray($params['workspaceFolders'] ?? null);
        if ($folders !== null) {
            $rewrittenFolders = [];
            foreach ($folders as $folder) {
                $fArr = self::asArray($folder);
                if ($fArr === null) {
                    continue;
                }
                $fUri = self::asString($fArr['uri'] ?? null);
                if ($fUri !== null) {
                    $fArr['uri'] = $mapper->toShadowUri($fUri);
                }
                $rewrittenFolders[] = $fArr;
            }
            $params['workspaceFolders'] = $rewrittenFolders;
        }

        $msg['params'] = $params;
        if ($id !== null) {
            $this->pendingRequests[$id] = self::emptyPending('initialize');
        }

        ($this->sendToUpstream)($msg);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleDidOpen(array $msg): void
    {
        $this->pollWorkspaceChanges();
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);
        $text = self::asString($textDoc['text'] ?? null);

        if ($params === null || $textDoc === null || $realUri === null || $text === null) {
            ($this->sendToUpstream)($msg);

            return;
        }

        $realPath = UriMapper::uriToPath($realUri);
        if ($realPath === null || ! UriMapper::isTphpPath($realPath)) {
            ($this->sendToUpstream)($msg);

            return;
        }

        $workspace = $this->ensureWorkspaceForPath($realPath);
        $wslPrefix = UriMapper::extractWslUriPrefix($realUri);
        if ($wslPrefix !== '') {
            $workspace->uriMapper()->setClientUriPrefix($wslPrefix);
        }

        $result = Lang::transpileWithMap($text, $realPath, tolerant: true, lspMode: true);
        $shadowPath = $workspace->writeShadowFile($realPath, $result->code);
        $shadowUri = UriMapper::pathToUri($shadowPath);

        $this->documents[$realUri] = [
            'realUri' => $realUri,
            'shadowUri' => $shadowUri,
            'realPath' => $realPath,
            'source' => $text,
            'result' => $result,
            'upstreamVersion' => 1,
            'clientVersion' => self::asInt($textDoc['version'] ?? null),
        ];
        $this->shadowToReal[$shadowUri] = $realUri;
        $this->docHasSyntaxError[$realUri] = $result->diagnostics !== [];
        if ($result->diagnostics !== []) {
            $this->docSyntaxCheckedVersion[$realUri] = 1;
        } else {
            unset($this->docSyntaxCheckedVersion[$realUri]);
        }
        unset($this->codeLensRefreshNeeded[$realUri]);

        $textDoc['uri'] = $shadowUri;
        $textDoc['languageId'] = 'php';
        $textDoc['version'] = 1;
        $textDoc['text'] = $result->code;
        $params['textDocument'] = $textDoc;
        $msg['params'] = $params;

        ($this->sendToUpstream)($msg);
        $this->publishTphpDiagnostics($realUri, $text, $result, $realPath);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleDidChange(array $msg): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $changes = self::asArray($params['contentChanges'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);

        if ($params === null || $textDoc === null || $changes === null || $realUri === null || ! isset($this->documents[$realUri])) {
            ($this->sendToUpstream)($msg);

            return;
        }

        $doc = $this->documents[$realUri];
        $newSource = $doc['source'];

        foreach ($changes as $change) {
            $cArr = self::asArray($change);
            if ($cArr === null) {
                continue;
            }
            $cText = self::asString($cArr['text'] ?? null);
            if ($cText === null) {
                continue;
            }
            if (! isset($cArr['range'])) {
                $newSource = $cText;
            } else {
                $newSource = self::applyIncrementalChange($newSource, $cArr['range'], $cText);
            }
        }

        $result = Lang::transpileWithMap($newSource, $doc['realPath'], tolerant: true, lspMode: true);
        $nextVersion = $doc['upstreamVersion'] + 1;

        $doc['source'] = $newSource;
        $doc['result'] = $result;
        $doc['upstreamVersion'] = $nextVersion;
        if (\array_key_exists('version', $textDoc)) {
            $doc['clientVersion'] = self::asInt($textDoc['version'] ?? null);
        }
        $this->documents[$realUri] = $doc;
        if ($result->diagnostics !== []) {
            $this->docHasSyntaxError[$realUri] = true;
            $this->docSyntaxCheckedVersion[$realUri] = $nextVersion;
        }

        ($this->sendToUpstream)([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didChange',
            'params' => [
                'textDocument' => [
                    'uri' => $doc['shadowUri'],
                    'version' => $nextVersion,
                ],
                'contentChanges' => [
                    ['text' => $result->code],
                ],
            ],
        ]);

        $this->publishTphpDiagnostics($realUri, $newSource, $result, $doc['realPath']);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleDidSave(array $msg): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);

        if ($params === null || $textDoc === null || $realUri === null || ! isset($this->documents[$realUri])) {
            ($this->sendToUpstream)($msg);

            return;
        }

        $doc = $this->documents[$realUri];
        $savedText = self::asString($params['text'] ?? null);
        if ($savedText !== null && $savedText !== $doc['source']) {
            $doc['source'] = $savedText;
            $doc['result'] = Lang::transpileWithMap($savedText, $doc['realPath'], tolerant: true, lspMode: true);
            $this->documents[$realUri] = $doc;
        }

        if ($this->workspace !== null) {
            $this->workspace->writeShadowFile($doc['realPath'], $doc['result']->code);
        }

        $textDoc['uri'] = $doc['shadowUri'];
        $params['textDocument'] = $textDoc;
        if (\array_key_exists('text', $params)) {
            $params['text'] = $doc['result']->code;
        }
        $msg['params'] = $params;

        ($this->sendToUpstream)($msg);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleDidClose(array $msg): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);

        if ($params === null || $textDoc === null || $realUri === null || ! isset($this->documents[$realUri])) {
            ($this->sendToUpstream)($msg);

            return;
        }

        $doc = $this->documents[$realUri];
        unset(
            $this->documents[$realUri],
            $this->shadowToReal[$doc['shadowUri']],
            $this->lastCodeLenses[$realUri],
            $this->docHasSyntaxError[$realUri],
            $this->docSyntaxCheckedVersion[$realUri],
            $this->codeLensRefreshNeeded[$realUri],
        );

        $textDoc['uri'] = $doc['shadowUri'];
        $params['textDocument'] = $textDoc;
        $msg['params'] = $params;

        ($this->sendToUpstream)($msg);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleCompletion(array $msg, int|string|null $id): void
    {
        $this->pollWorkspaceChanges();
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $position = self::asArray($params['position'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);
        $line = self::asInt($position['line'] ?? null);
        $char = self::asInt($position['character'] ?? null);

        if (
            $params === null
            || $textDoc === null
            || $position === null
            || $realUri === null
            || $line === null
            || $char === null
            || ! isset($this->documents[$realUri])
        ) {
            if ($id !== null) {
                $this->pendingRequests[$id] = self::emptyPending('textDocument/completion');
            }
            ($this->sendToUpstream)($msg);

            return;
        }

        $doc = $this->documents[$realUri];
        $prep = CompletionEnricher::prepareForCompletion($doc['source'], $line, $char);

        $importComp = CompletionEnricher::importTypeCompletions(
            $doc['source'],
            $prep['cursorOffset'],
            $doc['realPath'],
            $this->projectRoot(),
            $this->collectOpenBuffers(),
        );
        if ($importComp['matched']) {
            if ($id !== null) {
                ($this->sendToClient)([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => $importComp['items'],
                ]);
            }

            return;
        }

        $typePrefix = CompletionEnricher::extractTypePrefix($doc['source'], $prep['cursorOffset']);

        $activeMap = $doc['result']->sourceMap;
        $usedVirtual = $prep['insertedLength'] > 0;

        if ($prep['inTypePosition']) {
            $startNeutralize = $prep['unclosedOpenLine'] >= 0 ? min($prep['unclosedOpenLine'], $line) : $line;
            $probeSource = $usedVirtual
                ? CompletionEnricher::neutralizeLines($doc['source'], $startNeutralize, $line)
                : $doc['source'];
            $basePhp = $usedVirtual
                ? Lang::transpileWithMap($probeSource, $doc['realPath'], tolerant: true, lspMode: true)->code
                : $doc['result']->code;

            $probe = CompletionEnricher::buildTypeProbe($basePhp, $typePrefix);
            $realPrefixStartPos = Utf16::offsetToPosition(
                $doc['source'],
                max(0, $prep['cursorOffset'] - \strlen($typePrefix)),
            );

            $probeVer = $doc['upstreamVersion'] + 1;
            $doc['upstreamVersion'] = $probeVer;
            $this->documents[$realUri] = $doc;

            if ($id !== null) {
                $this->activeProbeCount++;
            }

            ($this->sendToUpstream)([
                'jsonrpc' => '2.0',
                'method' => 'textDocument/didChange',
                'params' => [
                    'textDocument' => ['uri' => $doc['shadowUri'], 'version' => $probeVer],
                    'contentChanges' => [['text' => $probe['code']]],
                ],
            ]);

            $textDoc['uri'] = $doc['shadowUri'];
            $params['textDocument'] = $textDoc;
            $params['position'] = ['line' => $probe['line'], 'character' => $probe['prefixEndCol']];
            $msg['params'] = $params;

            if ($id !== null) {
                $this->pendingRequests[$id] = [
                    'method' => 'textDocument/completion',
                    'realUri' => $realUri,
                    'sourceMap' => $doc['result']->sourceMap,
                    'source' => $doc['source'],
                    'inTypePosition' => true,
                    'includeLocalSymbols' => true,
                    'typePrefix' => $typePrefix,
                    'cursorOffset' => $prep['cursorOffset'],
                    'probeLine' => $probe['line'],
                    'probeVersion' => $probeVer,
                    'docVersion' => null,
                    'realLine' => $line,
                    'realPrefixStartCol' => $realPrefixStartPos['column'],
                    'realCursorCol' => $char,
                ];
            }

            ($this->sendToUpstream)($msg);

            return;
        }

        $mappedPos = $activeMap->toGeneratedPosition($line, $char, utf16: true);
        $textDoc['uri'] = $doc['shadowUri'];
        $params['textDocument'] = $textDoc;
        $params['position'] = ['line' => $mappedPos['line'], 'character' => $mappedPos['column']];
        $msg['params'] = $params;

        if ($id !== null) {
            $this->pendingRequests[$id] = [
                'method' => 'textDocument/completion',
                'realUri' => $realUri,
                'sourceMap' => $activeMap,
                'source' => $doc['source'],
                'inTypePosition' => false,
                'includeLocalSymbols' => $prep['includeLocalSymbols'],
                'typePrefix' => $typePrefix,
                'cursorOffset' => $prep['cursorOffset'],
                'probeLine' => null,
                'probeVersion' => null,
                'docVersion' => null,
                'realLine' => $line,
                'realPrefixStartCol' => $char,
                'realCursorCol' => $char,
            ];
        }

        ($this->sendToUpstream)($msg);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handlePositionRequest(array $msg, string $method, int|string|null $id): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $position = self::asArray($params['position'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);
        $line = self::asInt($position['line'] ?? null);
        $char = self::asInt($position['character'] ?? null);

        if (
            $params === null
            || $textDoc === null
            || $position === null
            || $realUri === null
            || $line === null
            || $char === null
            || ! isset($this->documents[$realUri])
        ) {
            if ($id !== null) {
                $this->pendingRequests[$id] = self::emptyPending($method);
            }
            ($this->sendToUpstream)($msg);

            return;
        }

        $doc = $this->documents[$realUri];
        $mappedPos = $doc['result']->sourceMap->toGeneratedPosition($line, $char, utf16: true);
        $textDoc['uri'] = $doc['shadowUri'];
        $params['textDocument'] = $textDoc;
        $params['position'] = ['line' => $mappedPos['line'], 'character' => $mappedPos['column']];
        $msg['params'] = $params;

        if ($id !== null) {
            $this->pendingRequests[$id] = [
                'method' => $method,
                'realUri' => $realUri,
                'sourceMap' => $doc['result']->sourceMap,
                'source' => $doc['source'],
                'inTypePosition' => false,
                'includeLocalSymbols' => false,
                'typePrefix' => '',
                'cursorOffset' => 0,
                'probeLine' => null,
                'probeVersion' => null,
                'docVersion' => null,
                'realLine' => $line,
                'realPrefixStartCol' => $char,
                'realCursorCol' => $char,
            ];
        }

        ($this->sendToUpstream)($msg);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleDocumentSymbol(array $msg, int|string|null $id): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);

        if ($params === null || $textDoc === null || $realUri === null || ! isset($this->documents[$realUri])) {
            if ($id !== null) {
                $this->pendingRequests[$id] = self::emptyPending('textDocument/documentSymbol');
            }
            ($this->sendToUpstream)($msg);

            return;
        }

        $doc = $this->documents[$realUri];
        $textDoc['uri'] = $doc['shadowUri'];
        $params['textDocument'] = $textDoc;
        $msg['params'] = $params;

        if ($id !== null) {
            $this->pendingRequests[$id] = [
                'method' => 'textDocument/documentSymbol',
                'realUri' => $realUri,
                'sourceMap' => $doc['result']->sourceMap,
                'source' => $doc['source'],
                'inTypePosition' => false,
                'includeLocalSymbols' => false,
                'typePrefix' => '',
                'cursorOffset' => 0,
                'probeLine' => null,
                'probeVersion' => null,
                'docVersion' => null,
                'realLine' => 0,
                'realPrefixStartCol' => 0,
                'realCursorCol' => 0,
            ];
        }

        ($this->sendToUpstream)($msg);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleUpstreamDiagnostics(array $msg): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $shadowUri = self::asString($params['uri'] ?? null);
        if ($params === null || $shadowUri === null) {
            return;
        }

        $realUri = $this->shadowToReal[$shadowUri] ?? null;
        if ($realUri === null || ! isset($this->documents[$realUri])) {
            return;
        }

        $doc = $this->documents[$realUri];
        $rawUpstream = self::asArray($params['diagnostics'] ?? null) ?? [];
        /** @var list<array<string, mixed>> $upstreamList */
        $upstreamList = [];
        foreach ($rawUpstream as $item) {
            $itemArr = self::asArray($item);
            if ($itemArr !== null) {
                $upstreamList[] = $itemArr;
            }
        }

        $merged = DiagnosticFilter::merge(
            $doc['result']->diagnostics,
            $doc['source'],
            $doc['result']->sourceMap,
            $upstreamList,
            $doc['realPath'],
            $this->projectRoot(),
            $this->collectOpenBuffers(),
        );
        $diagVersion = self::asInt($params['version'] ?? null);
        if ($diagVersion === null || $diagVersion === $doc['upstreamVersion']) {
            $this->recordSyntaxStateFromDiagnostics($realUri, $doc['upstreamVersion'], $merged);
        }

        ($this->sendToClient)([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/publishDiagnostics',
            'params' => [
                'uri' => $realUri,
                'diagnostics' => $merged,
            ],
        ]);
    }

    private function publishTphpDiagnostics(
        string $realUri,
        string $source,
        TranspileResult $result,
        string $realPath = '',
    ): void {
        if ($this->pullDiagnosticsActive) {
            return;
        }

        if ($result->diagnostics !== []) {
            $this->docHasSyntaxError[$realUri] = true;
        }

        $diagnostics = DiagnosticFilter::fromTranspileErrors($result->diagnostics, $source);
        if ($result->diagnostics === []) {
            $diagnostics = GenericArityChecker::check(
                $source,
                $realPath,
                $this->projectRoot(),
                $this->collectOpenBuffers(),
            );
            foreach (UnusedTemplateChecker::check($source) as $unusedWarning) {
                $diagnostics[] = $unusedWarning;
            }

            foreach (TphpStructureChecker::check($source, $realPath, $this->projectRoot(), $this->collectOpenBuffers()) as $structureDiag) {
                $diagnostics[] = $structureDiag;
            }
        }

        ($this->sendToClient)([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/publishDiagnostics',
            'params' => [
                'uri' => $realUri,
                'diagnostics' => $diagnostics,
            ],
        ]);
    }

    private function projectRoot(): ?string
    {
        return $this->workspace?->uriMapper()->projectRoot();
    }

    /**
     * @return array<string, string>
     */
    private function collectOpenBuffers(): array
    {
        /** @var array<string, string> $buffers */
        $buffers = [];
        foreach ($this->documents as $doc) {
            $buffers[UriMapper::normalizePath($doc['realPath'])] = $doc['source'];
        }

        return $buffers;
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleFormatting(array $msg, int|string|null $id): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);

        if ($params === null || $textDoc === null || $realUri === null || ! isset($this->documents[$realUri])) {
            if ($id !== null) {
                ($this->sendToClient)(['jsonrpc' => '2.0', 'id' => $id, 'result' => []]);
            }

            return;
        }

        $opts = self::asArray($params['options'] ?? null) ?? [];
        $tabSize = max(1, min(16, self::asInt($opts['tabSize'] ?? null) ?? 4));
        $insertSpaces = \is_bool($opts['insertSpaces'] ?? null) ? $opts['insertSpaces'] : true;
        $doc = $this->documents[$realUri];
        $formatOptions = FormatOptions::forProjectRoot($this->projectRoot(), $tabSize, $insertSpaces)
            ->withEditorConfigForFile($doc['realPath'])
        ;

        $projectRoot = $this->projectRoot();
        if ($projectRoot !== null && $formatOptions->isPathExcluded($doc['realPath'], $projectRoot)) {
            if ($id !== null) {
                ($this->sendToClient)(['jsonrpc' => '2.0', 'id' => $id, 'result' => []]);
            }

            return;
        }

        if ($id !== null) {
            ($this->sendToClient)([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => Formatter::formatToEdits($doc['source'], $doc['realPath'], options: $formatOptions),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleRangeFormatting(array $msg, int|string|null $id): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $range = self::asArray($params['range'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);
        $start = $range !== null ? self::asArray($range['start'] ?? null) : null;
        $end = $range !== null ? self::asArray($range['end'] ?? null) : null;
        $startLine = self::asInt($start['line'] ?? null);
        $endLine = self::asInt($end['line'] ?? null);

        if (
            $params === null
            || $textDoc === null
            || $realUri === null
            || $startLine === null
            || $endLine === null
            || ! isset($this->documents[$realUri])
        ) {
            if ($id !== null) {
                ($this->sendToClient)(['jsonrpc' => '2.0', 'id' => $id, 'result' => []]);
            }

            return;
        }

        $opts = self::asArray($params['options'] ?? null) ?? [];
        $tabSize = max(1, min(16, self::asInt($opts['tabSize'] ?? null) ?? 4));
        $insertSpaces = \is_bool($opts['insertSpaces'] ?? null) ? $opts['insertSpaces'] : true;
        $doc = $this->documents[$realUri];
        $formatOptions = FormatOptions::forProjectRoot($this->projectRoot(), $tabSize, $insertSpaces)
            ->withEditorConfigForFile($doc['realPath'])
        ;

        $projectRoot = $this->projectRoot();
        if ($projectRoot !== null && $formatOptions->isPathExcluded($doc['realPath'], $projectRoot)) {
            if ($id !== null) {
                ($this->sendToClient)(['jsonrpc' => '2.0', 'id' => $id, 'result' => []]);
            }

            return;
        }

        if ($id !== null) {
            ($this->sendToClient)([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => Formatter::formatRangeToEdits($doc['source'], $startLine, $endLine, $doc['realPath'], options: $formatOptions),
            ]);
        }
    }

    private function shouldSuppressUpstreamRefresh(string $method): bool
    {
        if ($method === 'workspace/inlayHint/refresh') {
            return true;
        }

        if ($method !== 'workspace/codeLens/refresh') {
            return false;
        }

        if ($this->activeProbeCount > 0) {
            return true;
        }

        if ($this->suppressPostProbeCodeLensRefresh) {
            $this->suppressPostProbeCodeLensRefresh = false;

            return true;
        }

        return false;
    }

    /**
     * @param PendingRequest $pending
     */
    private function reconcileCodeLensResponse(array $pending, mixed $rewritten): mixed
    {
        $realUri = $pending['realUri'];
        if ($realUri === null || ! isset($this->documents[$realUri])) {
            return $rewritten;
        }

        $doc = $this->documents[$realUri];
        $cached = $this->lastCodeLenses[$realUri] ?? null;
        $isStale = $pending['docVersion'] !== null && $doc['upstreamVersion'] !== $pending['docVersion'];
        $hasErrors = $doc['result']->diagnostics !== [] || ($this->docHasSyntaxError[$realUri] ?? false);
        $isSyntaxUnconfirmed = $this->pullDiagnosticsActive
            && ($this->docSyntaxCheckedVersion[$realUri] ?? -1) !== $doc['upstreamVersion'];
        $isEmpty = $rewritten === null || (\is_array($rewritten) && $rewritten === []);
        $isDropped = $isEmpty
            || ($cached !== null && \is_array($rewritten) && \count($rewritten) < \count($cached));

        if ($cached !== null && $isDropped && ($this->activeProbeCount > 0 || $isStale || $hasErrors || $isSyntaxUnconfirmed)) {
            if (! $isStale && $this->activeProbeCount === 0) {
                $this->codeLensRefreshNeeded[$realUri] = true;
            }

            return $cached;
        }

        if ($this->activeProbeCount === 0 && ! $isStale && \is_array($rewritten)) {
            if (! $isEmpty || (! $hasErrors && ! $isSyntaxUnconfirmed)) {
                $this->lastCodeLenses[$realUri] = $rewritten;
                unset($this->codeLensRefreshNeeded[$realUri]);
            }
        }

        return $rewritten;
    }

    private static function isTransientUpstreamError(mixed $error): bool
    {
        $errArr = self::asArray($error);
        if ($errArr === null) {
            return false;
        }

        $code = self::asInt($errArr['code'] ?? null);

        return $code === -32800 || $code === -32801 || $code === -32802;
    }

    /**
     * @param list<array<string, mixed>> $merged
     */
    private function recordSyntaxStateFromDiagnostics(string $realUri, int $docVersion, array $merged): void
    {
        $hasSyntaxError = self::hasSyntaxErrorSeverity($merged);
        $this->docHasSyntaxError[$realUri] = $hasSyntaxError;
        $this->docSyntaxCheckedVersion[$realUri] = $docVersion;

        if (! $hasSyntaxError && ($this->codeLensRefreshNeeded[$realUri] ?? false)) {
            unset($this->codeLensRefreshNeeded[$realUri]);
            if ($this->clientCodeLensRefreshSupport) {
                $reqId = '__tphp_cl_refresh_' . (++$this->localRequestSeq);
                $this->localClientRequestIds[$reqId] = true;
                ($this->sendToClient)([
                    'jsonrpc' => '2.0',
                    'id' => $reqId,
                    'method' => 'workspace/codeLens/refresh',
                    'params' => null,
                ]);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $diagnostics
     */
    private static function hasSyntaxErrorSeverity(array $diagnostics): bool
    {
        foreach ($diagnostics as $diag) {
            if (($diag['severity'] ?? null) !== 1) {
                continue;
            }
            $source = $diag['source'] ?? null;
            if ($source === 'tphp' || $source === 'tphp-php-syntax') {
                return true;
            }
        }

        return false;
    }

    private function filterInitializeResult(mixed $result): mixed
    {
        $resArr = self::asArray($result);
        if ($resArr === null) {
            return $result;
        }

        $caps = self::asArray($resArr['capabilities'] ?? null) ?? [];

        $caps['textDocumentSync'] = [
            'openClose' => true,
            'change' => 1,
            'save' => ['includeText' => true],
        ];

        $comp = self::asArray($caps['completionProvider'] ?? null) ?? [];
        $triggers = [];
        if (\is_array($comp['triggerCharacters'] ?? null)) {
            foreach ($comp['triggerCharacters'] as $ch) {
                if (\is_string($ch)) {
                    $triggers[] = $ch;
                }
            }
        }
        foreach (['>', ':', '$', '\\', '<', '@'] as $requiredTrigger) {
            if (! \in_array($requiredTrigger, $triggers, true)) {
                $triggers[] = $requiredTrigger;
            }
        }
        $comp['triggerCharacters'] = $triggers;
        $caps['completionProvider'] = $comp;

        if (isset($caps['diagnosticProvider'])) {
            $this->pullDiagnosticsActive = true;
            $caps['diagnosticProvider'] = [
                'interFileDependencies' => false,
                'workspaceDiagnostics' => false,
            ];
        }

        $caps['documentFormattingProvider'] = true;
        $caps['documentRangeFormattingProvider'] = true;
        unset($caps['documentOnTypeFormattingProvider']);
        unset($caps['semanticTokensProvider']);
        unset($caps['inlayHintProvider']);
        $caps['codeActionProvider'] = false;
        if (! \array_key_exists('renameProvider', $caps)) {
            $caps['renameProvider'] = false;
        }

        $resArr['capabilities'] = $caps;

        return $resArr;
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleDiagnosticPull(array $msg, int|string|null $id): void
    {
        $this->pullDiagnosticsActive = true;

        $params = self::asArray($msg['params'] ?? null);
        $textDoc = self::asArray($params['textDocument'] ?? null);
        $realUri = self::asString($textDoc['uri'] ?? null);

        if ($params === null || $textDoc === null || $realUri === null || ! isset($this->documents[$realUri])) {
            if ($id !== null) {
                $this->pendingRequests[$id] = self::emptyPending('textDocument/diagnostic');
            }
            ($this->sendToUpstream)($msg);

            return;
        }

        $doc = $this->documents[$realUri];
        $textDoc['uri'] = $doc['shadowUri'];
        $params['textDocument'] = $textDoc;
        $msg['params'] = $params;

        if ($id !== null) {
            $this->pendingRequests[$id] = [
                'method' => 'textDocument/diagnostic',
                'realUri' => $realUri,
                'sourceMap' => $doc['result']->sourceMap,
                'source' => $doc['source'],
                'inTypePosition' => false,
                'includeLocalSymbols' => false,
                'typePrefix' => '',
                'cursorOffset' => 0,
                'probeLine' => null,
                'probeVersion' => null,
                'docVersion' => $doc['upstreamVersion'],
                'realLine' => 0,
                'realPrefixStartCol' => 0,
                'realCursorCol' => 0,
            ];
        }

        ($this->sendToUpstream)($msg);
    }

    /**
     * @param PendingRequest $pending
     */
    private function transformDiagnosticPullResult(mixed $result, array $pending): mixed
    {
        $realUri = $pending['realUri'];
        if ($realUri === null || ! isset($this->documents[$realUri])) {
            return $result;
        }

        $doc = $this->documents[$realUri];
        $resArr = self::asArray($result);
        $rawItems = $resArr !== null ? (self::asArray($resArr['items'] ?? null) ?? []) : [];

        /** @var list<array<string, mixed>> $upstreamList */
        $upstreamList = [];
        foreach ($rawItems as $item) {
            $itemArr = self::asArray($item);
            if ($itemArr !== null) {
                $upstreamList[] = $itemArr;
            }
        }

        $merged = DiagnosticFilter::merge(
            $doc['result']->diagnostics,
            $doc['source'],
            $doc['result']->sourceMap,
            $upstreamList,
            $doc['realPath'],
            $this->projectRoot(),
            $this->collectOpenBuffers(),
        );
        if ($pending['docVersion'] === null || $pending['docVersion'] === $doc['upstreamVersion']) {
            $this->recordSyntaxStateFromDiagnostics($realUri, $doc['upstreamVersion'], $merged);
        }

        return [
            'kind' => 'full',
            'items' => $merged,
        ];
    }

    /**
     * @param PendingRequest $pending
     */
    private function transformCompletionResult(mixed $result, array $pending): mixed
    {
        $isIncomplete = false;
        /** @var list<array<string, mixed>> $items */
        $items = [];
        $wasListObject = false;

        if (\is_array($result)) {
            if (\array_key_exists('items', $result) && \is_array($result['items'])) {
                $wasListObject = true;
                $isIncomplete = (bool) ($result['isIncomplete'] ?? false);
                foreach ($result['items'] as $rawItem) {
                    $itemArr = self::asArray($rawItem);
                    if ($itemArr !== null) {
                        $items[] = $itemArr;
                    }
                }
            } else {
                foreach ($result as $rawItem) {
                    $itemArr = self::asArray($rawItem);
                    if ($itemArr !== null) {
                        $items[] = $itemArr;
                    }
                }
            }
        }

        $map = $pending['sourceMap'];
        $transformed = [];
        /** @var array<string, true> $seenLabels */
        $seenLabels = [];

        foreach ($items as $item) {
            $label = self::asString($item['label'] ?? null);
            if ($label === '__tphp_type_probe' || $label === '$__tphp') {
                continue;
            }
            if ($label !== null) {
                $seenLabels[$label] = true;
            }

            if ($map !== null) {
                $textEdit = self::asArray($item['textEdit'] ?? null);
                if ($textEdit !== null) {
                    $mappedEdit = $this->mapTextEditToSource($textEdit, $map, $pending);
                    if ($mappedEdit !== null) {
                        $item['textEdit'] = $mappedEdit;
                    } else {
                        unset($item['textEdit']);
                    }
                }

                $additional = self::asArray($item['additionalTextEdits'] ?? null);
                if ($additional !== null) {
                    $mappedAdditional = [];
                    foreach ($additional as $addEdit) {
                        $addArr = self::asArray($addEdit);
                        if ($addArr === null) {
                            continue;
                        }
                        $mappedAdd = $this->mapTextEditToSource($addArr, $map, $pending);
                        if ($mappedAdd !== null) {
                            if ($pending['source'] !== null) {
                                $mappedAdd = self::normalizeAutoImportEdit($mappedAdd, $pending['source']);
                            }
                            $mappedAdditional[] = $mappedAdd;
                        }
                    }
                    $item['additionalTextEdits'] = $mappedAdditional;
                }
            }

            $item = self::sanitizeCompletionSnippetItem($item);
            $transformed[] = $item;
        }

        if (($pending['inTypePosition'] || $pending['includeLocalSymbols']) && $pending['source'] !== null) {
            foreach (CompletionEnricher::localTypeSymbolCompletions($pending['source'], $pending['cursorOffset'], $pending['typePrefix']) as $localItem) {
                $localLabel = self::asString($localItem['label'] ?? null);
                if ($localLabel !== null && ! isset($seenLabels[$localLabel])) {
                    $transformed[] = $localItem;
                    $seenLabels[$localLabel] = true;
                }
            }
        }

        if ($pending['inTypePosition']) {
            foreach (CompletionEnricher::builtinTypeCompletionItems($pending['typePrefix']) as $builtinItem) {
                $kwLabel = self::asString($builtinItem['label'] ?? null);
                if ($kwLabel !== null && ! isset($seenLabels[$kwLabel])) {
                    $transformed[] = $builtinItem;
                    $seenLabels[$kwLabel] = true;
                }
            }
        }

        if (($pending['inTypePosition'] || $pending['includeLocalSymbols']) && $pending['source'] !== null) {
            $realUri = $pending['realUri'];
            $realPath = ($realUri !== null && isset($this->documents[$realUri]))
                ? $this->documents[$realUri]['realPath']
                : '';

            foreach (
                CompletionEnricher::unimportedAliasCompletions(
                    $pending['source'],
                    $pending['cursorOffset'],
                    $pending['typePrefix'],
                    $seenLabels,
                    $realPath,
                    $this->projectRoot(),
                    $this->collectOpenBuffers(),
                ) as $autoImportItem
            ) {
                $transformed[] = $autoImportItem;
            }
        }

        if (! $pending['inTypePosition'] && $pending['source'] !== null) {
            foreach (
                CompletionEnricher::shortClosureOuterVariableCompletions(
                    $pending['source'],
                    $pending['cursorOffset'],
                    $pending['realLine'],
                    $pending['realCursorCol'],
                ) as $varItem
            ) {
                $varLabel = self::asString($varItem['label'] ?? null);
                if ($varLabel !== null && ! isset($seenLabels[$varLabel])) {
                    $transformed[] = $varItem;
                    $seenLabels[$varLabel] = true;
                }
            }

            foreach (CompletionEnricher::contextualKeywordCompletions($pending['source'], $pending['cursorOffset'], $pending['typePrefix']) as $ctxItem) {
                $ctxLabel = self::asString($ctxItem['label'] ?? null);
                if ($ctxLabel !== null && ! isset($seenLabels[$ctxLabel])) {
                    $transformed[] = $ctxItem;
                    $seenLabels[$ctxLabel] = true;
                }
            }
        }

        if ($wasListObject) {
            return [
                'isIncomplete' => $isIncomplete,
                'items' => $transformed,
            ];
        }

        return $transformed;
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private static function sanitizeCompletionSnippetItem(array $item): array
    {
        $kind = self::asInt($item['kind'] ?? null);
        $isClass = $kind === 7;
        $insertFormat = self::asInt($item['insertTextFormat'] ?? null);

        if (! $isClass && $insertFormat !== 2) {
            return $item;
        }

        if ($kind !== null && ! \in_array($kind, [2, 3, 4, 7], true)) {
            return $item;
        }

        $rawInsert = self::asString($item['insertText'] ?? null);
        if ($rawInsert !== null) {
            $updated = CompletionEnricher::stripCallableSnippetArgs($rawInsert, stripParens: $isClass);
            $item['insertText'] = $updated;
            if ($isClass && $updated !== $rawInsert && $insertFormat === 2) {
                $item['insertTextFormat'] = 1;
            }
        }

        $te = self::asArray($item['textEdit'] ?? null);
        if ($te !== null && \is_string($te['newText'] ?? null)) {
            $rawNewText = $te['newText'];
            $updatedNewText = CompletionEnricher::stripCallableSnippetArgs($rawNewText, stripParens: $isClass);
            $te['newText'] = $updatedNewText;
            $item['textEdit'] = $te;
            if ($isClass && $updatedNewText !== $rawNewText && $insertFormat === 2) {
                $item['insertTextFormat'] = 1;
            }
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $textEdit
     * @param PendingRequest $pending
     *
     * @return array<string, mixed>|null
     */
    private function mapTextEditToSource(array $textEdit, SourceMap $map, array $pending): ?array
    {
        $range = self::asArray($textEdit['range'] ?? null);
        if ($range === null) {
            return null;
        }

        if ($pending['probeLine'] !== null) {
            $start = self::asArray($range['start'] ?? null);
            if (self::asInt($start['line'] ?? null) === $pending['probeLine']) {
                $textEdit['range'] = [
                    'start' => ['line' => $pending['realLine'], 'character' => $pending['realPrefixStartCol']],
                    'end' => ['line' => $pending['realLine'], 'character' => $pending['realCursorCol']],
                ];

                return $textEdit;
            }
        }

        $mappedRange = self::mapRangeToSource($range, $map);
        if ($mappedRange === null) {
            return null;
        }

        $textEdit['range'] = $mappedRange;

        return $textEdit;
    }

    /**
     * Ensures auto-imported `use ...;` completion edits have a blank line after `<?php`,
     * `declare(...);`, or `namespace ...;` headers and before non-`use` declarations,
     * without adding extra blank lines between existing `use` statements.
     *
     * @param array<string, mixed> $textEdit
     *
     * @return array<string, mixed>
     */
    private static function normalizeAutoImportEdit(array $textEdit, string $source): array
    {
        $newText = self::asString($textEdit['newText'] ?? null);
        $range = self::asArray($textEdit['range'] ?? null);
        if ($newText === null || $range === null) {
            return $textEdit;
        }

        $trimmedNew = trim($newText);
        if (! str_starts_with($trimmedNew, 'use ') || ! str_ends_with($trimmedNew, ';')) {
            return $textEdit;
        }

        $start = self::asArray($range['start'] ?? null);
        $end = self::asArray($range['end'] ?? null);
        $sLine = self::asInt($start['line'] ?? null);
        $sChar = self::asInt($start['character'] ?? null);
        $eLine = self::asInt($end['line'] ?? null);
        $eChar = self::asInt($end['character'] ?? null);

        if ($sLine === null || $sChar === null || $eLine === null || $eChar === null) {
            return $textEdit;
        }

        if ($sLine !== $eLine || $sChar !== $eChar) {
            return $textEdit;
        }

        $nl = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $lines = explode("\n", $source);
        $lineCount = \count($lines);

        $beforeText = '';
        $isAtLineStart = $sChar === 0;
        if ($isAtLineStart && $sLine > 0 && isset($lines[$sLine - 1])) {
            $beforeText = rtrim($lines[$sLine - 1], "\r");
        } elseif (! $isAtLineStart && isset($lines[$sLine])) {
            $lineStr = rtrim($lines[$sLine], "\r");
            $byteCol = CompletionEnricher::utf16PositionToByteOffset($lineStr, 0, $sChar);
            $beforeText = substr($lineStr, 0, $byteCol);
        }

        if (self::isPhpHeaderLine($beforeText)) {
            if ($isAtLineStart) {
                if (! str_starts_with($newText, "\n") && ! str_starts_with($newText, "\r\n")) {
                    $newText = $nl . $newText;
                }
            } elseif (! str_starts_with($newText, "\n\n") && ! str_starts_with($newText, "\r\n\r\n")) {
                if (str_starts_with($newText, "\r\n")) {
                    $newText = "\r\n" . $newText;
                } elseif (str_starts_with($newText, "\n")) {
                    $newText = "\n" . $newText;
                } else {
                    $newText = $nl . $nl . $newText;
                }
            }
        }

        $afterLineIdx = $isAtLineStart ? $eLine : ($eLine + 1);
        $hasLineAfter = $afterLineIdx < $lineCount;
        $afterTrimmed = $hasLineAfter ? trim(rtrim($lines[$afterLineIdx], "\r")) : '';

        if ($hasLineAfter && $afterTrimmed === '') {
            if (str_ends_with($newText, "\r\n\r\n")) {
                $newText = substr($newText, 0, -2);
            } elseif (str_ends_with($newText, "\n\n")) {
                $newText = substr($newText, 0, -1);
            } elseif (! $isAtLineStart && str_ends_with($newText, "\r\n")) {
                $newText = substr($newText, 0, -2);
            } elseif (! $isAtLineStart && str_ends_with($newText, "\n")) {
                $newText = substr($newText, 0, -1);
            }
        } elseif ($hasLineAfter && ! str_starts_with($afterTrimmed, 'use ')) {
            if (str_ends_with($newText, "\r\n") && ! str_ends_with($newText, "\r\n\r\n")) {
                $newText .= "\r\n";
            } elseif (str_ends_with($newText, "\n") && ! str_ends_with($newText, "\n\n")) {
                $newText .= "\n";
            } elseif (! str_ends_with($newText, "\n")) {
                $newText .= $nl . $nl;
            }
        }

        $textEdit['newText'] = $newText;

        return $textEdit;
    }

    private static function isPhpHeaderLine(string $line): bool
    {
        $t = strtolower(trim($line));
        if ($t === '<?php' || $t === '<?') {
            return true;
        }
        if (str_starts_with($t, '<?php ') && str_ends_with($t, ';') && str_contains($t, 'declare')) {
            return true;
        }
        if (str_starts_with($t, 'declare(') && str_ends_with($t, ';')) {
            return true;
        }

        return str_starts_with($t, 'namespace ') && str_ends_with($t, ';');
    }

    /**
     * @param PendingRequest $pending
     */
    private function transformHoverResult(mixed $result, array $pending): mixed
    {
        $realUri = $pending['realUri'];
        $source = $pending['source'];
        $realPath = ($realUri !== null && isset($this->documents[$realUri]))
            ? $this->documents[$realUri]['realPath']
            : '';
        $resArr = self::asArray($result);

        if ($source !== null && $realUri !== null && isset($this->documents[$realUri])) {
            $aliasHover = TypeAliasResolver::resolveHover(
                $source,
                $pending['realLine'],
                $pending['realCursorCol'],
                $realPath,
                $this->projectRoot(),
                $this->collectOpenBuffers(),
                allowFromTargetFallback: $resArr === null,
            );

            if ($aliasHover !== null) {
                $originStart = Utf16::offsetToPosition($source, $aliasHover['originStartOffset']);
                $originEnd = Utf16::offsetToPosition($source, $aliasHover['originEndOffset']);

                return [
                    'contents' => [
                        'kind' => 'markdown',
                        'value' => $aliasHover['markdown'],
                    ],
                    'range' => [
                        'start' => ['line' => $originStart['line'], 'character' => $originStart['column']],
                        'end' => ['line' => $originEnd['line'], 'character' => $originEnd['column']],
                    ],
                ];
            }
        }

        if ($resArr === null) {
            return $result;
        }

        $map = $pending['sourceMap'];
        if ($map !== null && isset($resArr['range'])) {
            $mapped = self::mapRangeToSource(self::asArray($resArr['range']), $map);
            if ($mapped !== null) {
                $resArr['range'] = $mapped;
            }
        }

        if (\array_key_exists('contents', $resArr)) {
            $resArr['contents'] = HoverEnricher::enrich(
                $resArr['contents'],
                $source ?? '',
                $realPath,
                $this->projectRoot(),
                $this->collectOpenBuffers(),
            );
        }

        return $resArr;
    }

    /**
     * Resolves Go to Definition targets for `.tphp` `type` and `import type` aliases
     * (including `from` targets) before falling back to upstream PHP locations.
     *
     * @param PendingRequest $pending
     *
     * @return array<int|string, mixed>|null
     */
    private function resolveAliasDefinition(array $pending): ?array
    {
        $realUri = $pending['realUri'];
        $source = $pending['source'];
        if ($realUri === null || $source === null || ! isset($this->documents[$realUri])) {
            return null;
        }

        $doc = $this->documents[$realUri];
        $match = TypeAliasResolver::resolveDefinition(
            $source,
            $pending['realLine'],
            $pending['realCursorCol'],
            $doc['realPath'],
            $this->projectRoot(),
            $this->collectOpenBuffers(),
        );

        if ($match === null) {
            return null;
        }

        return $this->formatDefinitionMatch(
            $match['targetPath'],
            $match['targetLine'],
            $match['targetCol'],
            $match['targetEndCol'],
            $match['originStartOffset'],
            $match['originEndOffset'],
            $source,
        );
    }

    /**
     * Resolves `.tphp`-specific Go to Definition fallbacks (Twig template string literals
     * and relative/project file paths in `@see` PHPDoc tags) when upstream returns empty.
     *
     * @param PendingRequest $pending
     *
     * @return array<int|string, mixed>|null
     */
    private function resolveCustomDefinition(array $pending): ?array
    {
        $realUri = $pending['realUri'];
        $source = $pending['source'];
        if ($realUri === null || $source === null || ! isset($this->documents[$realUri])) {
            return null;
        }

        $doc = $this->documents[$realUri];
        $match = DefinitionEnricher::resolve(
            $source,
            $pending['realLine'],
            $pending['realCursorCol'],
            $doc['realPath'],
            $this->projectRoot(),
        );

        if ($match === null) {
            return null;
        }

        return $this->formatDefinitionMatch(
            $match['targetPath'],
            $match['targetLine'],
            0,
            0,
            $match['originStartOffset'],
            $match['originEndOffset'],
            $source,
        );
    }

    /**
     * @return array<int|string, mixed>
     */
    private function formatDefinitionMatch(
        string $targetPath,
        int $targetLine,
        int $targetCol,
        int $targetEndCol,
        int $originStartOffset,
        int $originEndOffset,
        string $source,
    ): array {
        $wslPrefix = $this->workspace !== null ? $this->workspace->uriMapper()->clientUriPrefix() : '';
        $targetUri = UriMapper::pathToUri($targetPath, $wslPrefix);
        $targetRange = [
            'start' => ['line' => $targetLine, 'character' => $targetCol],
            'end' => ['line' => $targetLine, 'character' => $targetEndCol],
        ];

        if ($this->clientDefinitionLinkSupport) {
            $originStart = Utf16::offsetToPosition($source, $originStartOffset);
            $originEnd = Utf16::offsetToPosition($source, $originEndOffset);

            return [[
                'originSelectionRange' => [
                    'start' => ['line' => $originStart['line'], 'character' => $originStart['column']],
                    'end' => ['line' => $originEnd['line'], 'character' => $originEnd['column']],
                ],
                'targetUri' => $targetUri,
                'targetRange' => $targetRange,
                'targetSelectionRange' => $targetRange,
            ]];
        }

        return [
            'uri' => $targetUri,
            'range' => $targetRange,
        ];
    }

    private static function isEmptyLocationResult(mixed $result): bool
    {
        return $result === null || (\is_array($result) && $result === []);
    }

    private function transformLocationsResult(mixed $result): mixed
    {
        if (! \is_array($result)) {
            return $result;
        }

        $resultArr = self::asArray($result);
        if ($resultArr !== null && isset($resultArr['uri']) && \is_string($resultArr['uri'])) {
            return $this->mapLocation($resultArr);
        }

        $out = [];
        foreach ($result as $entry) {
            $entryArr = self::asArray($entry);
            if ($entryArr === null) {
                continue;
            }
            $out[] = $this->mapLocation($entryArr);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $loc
     *
     * @return array<string, mixed>
     */
    private function mapLocation(array $loc): array
    {
        if (isset($loc['uri']) && \is_string($loc['uri'])) {
            $shadowUri = $loc['uri'];
            $realUri = $this->resolveRealUri($shadowUri);
            $loc['uri'] = $realUri;
            $targetMap = $this->getSourceMapForUri($realUri);
            if ($targetMap !== null && isset($loc['range'])) {
                $mapped = self::mapRangeToSource(self::asArray($loc['range']), $targetMap);
                if ($mapped !== null) {
                    $loc['range'] = $mapped;
                }
            }
        }

        if (isset($loc['targetUri']) && \is_string($loc['targetUri'])) {
            $realTarget = $this->resolveRealUri($loc['targetUri']);
            $loc['targetUri'] = $realTarget;
            $targetMap = $this->getSourceMapForUri($realTarget);
            if ($targetMap !== null) {
                foreach (['targetRange', 'targetSelectionRange'] as $rangeKey) {
                    if (isset($loc[$rangeKey])) {
                        $mapped = self::mapRangeToSource(self::asArray($loc[$rangeKey]), $targetMap);
                        if ($mapped !== null) {
                            $loc[$rangeKey] = $mapped;
                        }
                    }
                }
            }
        }

        return $loc;
    }

    private function transformDocumentSymbols(mixed $result, ?SourceMap $map): mixed
    {
        if (! \is_array($result) || $map === null) {
            return $result;
        }

        $out = [];
        foreach ($result as $sym) {
            $symArr = self::asArray($sym);
            if ($symArr === null) {
                continue;
            }

            foreach (['range', 'selectionRange'] as $key) {
                if (isset($symArr[$key])) {
                    $mapped = self::mapRangeToSource(self::asArray($symArr[$key]), $map);
                    if ($mapped !== null) {
                        $symArr[$key] = $mapped;
                    }
                }
            }

            $symLoc = self::asArray($symArr['location'] ?? null);
            if ($symLoc !== null) {
                $symArr['location'] = $this->mapLocation($symLoc);
            }

            if (isset($symArr['children']) && \is_array($symArr['children'])) {
                $symArr['children'] = $this->transformDocumentSymbols($symArr['children'], $map);
            }

            $out[] = $symArr;
        }

        return $out;
    }

    private function transformCodeLensResult(mixed $result, ?SourceMap $defaultMap): mixed
    {
        if (! \is_array($result)) {
            return $result;
        }

        /** @var list<array<string, mixed>> $out */
        $out = [];
        foreach ($result as $entry) {
            $lens = self::asArray($entry);
            if ($lens === null) {
                continue;
            }

            $command = self::asArray($lens['command'] ?? null);
            if ($command !== null) {
                $cmdName = self::asString($command['command'] ?? null);
                if ($cmdName === null || $cmdName === '') {
                    continue;
                }
            } elseif (! \array_key_exists('data', $lens)) {
                continue;
            }

            $out[] = $this->transformCodeLensItem($lens, $defaultMap);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $lens
     *
     * @return array<string, mixed>
     */
    private function transformCodeLensItem(array $lens, ?SourceMap $defaultMap): array
    {
        if ($defaultMap !== null && isset($lens['range'])) {
            $mapped = self::mapRangeToSource(self::asArray($lens['range']), $defaultMap);
            if ($mapped !== null) {
                $lens['range'] = $mapped;
            }
        }

        $command = self::asArray($lens['command'] ?? null);
        if ($command === null) {
            return $lens;
        }

        $cmdName = self::asString($command['command'] ?? null);
        $args = $command['arguments'] ?? null;

        if ($cmdName === 'editor.action.showReferences' && \is_array($args)) {
            $activeMap = $defaultMap;
            if (isset($args[0]) && \is_string($args[0])) {
                $realUri = $this->resolveRealUri($args[0]);
                $args[0] = $realUri;
                $activeMap = $this->getSourceMapForUri($realUri) ?? $defaultMap;
            }

            if (isset($args[1]) && \is_array($args[1]) && $activeMap !== null) {
                $mappedPos = self::mapPositionToSource(self::asArray($args[1]), $activeMap);
                if ($mappedPos !== null) {
                    $args[1] = $mappedPos;
                }
            }

            if (isset($args[2]) && \is_array($args[2])) {
                $args[2] = $this->transformLocationsResult($args[2]);
            }

            $command['arguments'] = $args;
            $lens['command'] = $command;

            return $lens;
        }

        $lens['command'] = $this->rewritePassthroughResult($command, $defaultMap);

        return $lens;
    }

    private function resolveRealUri(string $shadowUri): string
    {
        if (isset($this->shadowToReal[$shadowUri])) {
            return $this->shadowToReal[$shadowUri];
        }

        if ($this->workspace !== null) {
            return $this->workspace->uriMapper()->toRealUri($shadowUri);
        }

        return $shadowUri;
    }

    private function getSourceMapForUri(string $realUri): ?SourceMap
    {
        if (isset($this->documents[$realUri])) {
            return $this->documents[$realUri]['result']->sourceMap;
        }

        $path = UriMapper::uriToPath($realUri);
        if ($path !== null && UriMapper::isTphpPath($path) && is_file($path)) {
            $src = @file_get_contents($path);
            if ($src !== false) {
                return Lang::transpileWithMap($src, $path, tolerant: true, lspMode: true)->sourceMap;
            }
        }

        return null;
    }

    private function ensureWorkspaceForPath(string $realPath): ShadowWorkspace
    {
        if ($this->workspace === null) {
            $this->workspace = new ShadowWorkspace(\dirname($realPath));
        }

        return $this->workspace;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function extractRootPath(array $params): string
    {
        $rootUri = self::asString($params['rootUri'] ?? null);
        if ($rootUri !== null) {
            $path = UriMapper::uriToPath($rootUri);
            if ($path !== null) {
                return $path;
            }
        }

        $folders = self::asArray($params['workspaceFolders'] ?? null);
        if ($folders !== null && isset($folders[0]) && \is_array($folders[0])) {
            $firstUri = self::asString($folders[0]['uri'] ?? null);
            if ($firstUri !== null) {
                $path = UriMapper::uriToPath($firstUri);
                if ($path !== null) {
                    return $path;
                }
            }
        }

        $rootPath = self::asString($params['rootPath'] ?? null);
        if ($rootPath !== null && $rootPath !== '') {
            return $rootPath;
        }

        return getcwd() ?: '.';
    }

    /**
     * @param PendingRequest $pending
     */
    private function restoreAfterProbeIfCurrent(array $pending): void
    {
        $realUri = $pending['realUri'];
        $probeVer = $pending['probeVersion'];
        if ($probeVer === null) {
            return;
        }

        if ($this->activeProbeCount > 0) {
            $this->activeProbeCount--;
        }

        if ($realUri === null || ! isset($this->documents[$realUri])) {
            return;
        }

        $doc = $this->documents[$realUri];
        if ($doc['upstreamVersion'] !== $probeVer) {
            return;
        }

        $restoreVer = $doc['upstreamVersion'] + 1;
        $doc['upstreamVersion'] = $restoreVer;
        $this->documents[$realUri] = $doc;
        $this->suppressPostProbeCodeLensRefresh = true;

        ($this->sendToUpstream)([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didChange',
            'params' => [
                'textDocument' => ['uri' => $doc['shadowUri'], 'version' => $restoreVer],
                'contentChanges' => [['text' => $doc['result']->code]],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleDefaultPassthrough(array $msg, string $method, int|string|null $id): void
    {
        $params = self::asArray($msg['params'] ?? null);
        $realUri = null;
        $sourceMap = null;

        if ($params !== null) {
            $textDoc = self::asArray($params['textDocument'] ?? null);
            if ($textDoc !== null) {
                $docUri = self::asString($textDoc['uri'] ?? null);
                if ($docUri !== null) {
                    $resolved = $this->resolveShadowTarget($docUri);
                    if ($resolved !== null) {
                        $realUri = $docUri;
                        $sourceMap = $resolved['sourceMap'];
                        $textDoc['uri'] = $resolved['shadowUri'];
                        $params['textDocument'] = $textDoc;
                    }
                }
            }

            $item = self::asArray($params['item'] ?? null);
            if ($item !== null) {
                $itemUri = self::asString($item['uri'] ?? null);
                if ($itemUri !== null) {
                    $resolved = $this->resolveShadowTarget($itemUri);
                    if ($resolved !== null) {
                        $realUri ??= $itemUri;
                        $sourceMap ??= $resolved['sourceMap'];
                        $item['uri'] = $resolved['shadowUri'];
                        if ($resolved['sourceMap'] !== null) {
                            foreach (['range', 'selectionRange'] as $rKey) {
                                if (isset($item[$rKey]) && \is_array($item[$rKey])) {
                                    $mapped = self::mapRangeToGenerated(self::asArray($item[$rKey]), $resolved['sourceMap']);
                                    if ($mapped !== null) {
                                        $item[$rKey] = $mapped;
                                    }
                                }
                            }
                        }
                        $params['item'] = $item;
                    }
                }
            }

            if ($sourceMap !== null) {
                if (isset($params['position']) && \is_array($params['position'])) {
                    $mappedPos = self::mapPositionToGenerated(self::asArray($params['position']), $sourceMap);
                    if ($mappedPos !== null) {
                        $params['position'] = $mappedPos;
                    }
                }

                if (isset($params['positions']) && \is_array($params['positions'])) {
                    $mappedPositions = [];
                    foreach ($params['positions'] as $posItem) {
                        $mappedPos = self::mapPositionToGenerated(self::asArray($posItem), $sourceMap);
                        $mappedPositions[] = $mappedPos ?? $posItem;
                    }
                    $params['positions'] = $mappedPositions;
                }

                if (isset($params['range']) && \is_array($params['range'])) {
                    $mappedRange = self::mapRangeToGenerated(self::asArray($params['range']), $sourceMap);
                    if ($mappedRange !== null) {
                        $params['range'] = $mappedRange;
                    }
                }
            }

            if ($method === 'workspace/didChangeWatchedFiles' && isset($params['changes']) && \is_array($params['changes'])) {
                $rewrittenChanges = [];
                $syncComposerNeeded = false;

                foreach ($params['changes'] as $change) {
                    $cArr = self::asArray($change);
                    if ($cArr === null) {
                        continue;
                    }
                    $cUri = self::asString($cArr['uri'] ?? null);
                    if ($cUri !== null) {
                        $cPath = UriMapper::uriToPath($cUri);
                        $cType = self::asInt($cArr['type'] ?? null) ?? 2;
                        $resolved = $this->resolveShadowTarget($cUri);

                        if ($resolved !== null) {
                            if (
                                $cPath !== null
                                && UriMapper::isTphpPath($cPath)
                                && ! isset($this->documents[$cUri])
                                && $this->workspace !== null
                            ) {
                                if ($cType === 3) {
                                    $shadowPath = $this->workspace->uriMapper()->toShadowPath($cPath);
                                    if (is_file($shadowPath)) {
                                        @unlink($shadowPath);
                                    }
                                } elseif (is_file($cPath)) {
                                    $src = @file_get_contents($cPath);
                                    if ($src !== false) {
                                        $transpiled = Lang::transpileWithMap($src, $cPath, tolerant: true, lspMode: true);
                                        $this->workspace->writeShadowFile($cPath, $transpiled->code);
                                    }
                                }
                            }
                            $cArr['uri'] = $resolved['shadowUri'];
                        } elseif ($cPath !== null && $this->workspace !== null) {
                            $projectRoot = $this->workspace->uriMapper()->projectRoot();
                            if ($cPath === $projectRoot || str_starts_with($cPath, $projectRoot . '/')) {
                                $rel = $cPath === $projectRoot ? '' : substr($cPath, \strlen($projectRoot) + 1);
                                if (
                                    $rel === 'composer.json'
                                    || $rel === 'composer.lock'
                                    || $rel === 'vendor'
                                    || str_starts_with($rel, 'vendor/')
                                ) {
                                    $syncComposerNeeded = true;
                                } elseif (str_ends_with(strtolower($cPath), '.php')) {
                                    $this->workspace->syncPhpFile($cPath, $cType);
                                }
                                $cArr['uri'] = $this->workspace->uriMapper()->toShadowUri($cUri);
                            }
                        }
                    }
                    $rewrittenChanges[] = $cArr;
                }

                if ($syncComposerNeeded && $this->workspace !== null) {
                    $this->workspace->syncTopLevelComposerEntries();
                    $this->snapshotComposerWatchState();
                    GenericArityChecker::reset();
                    ComposerProjectIndex::reset();
                    CompletionEnricher::reset();
                    DefinitionEnricher::reset();
                    HoverEnricher::reset();
                }

                $params['changes'] = $rewrittenChanges;
            }

            $msg['params'] = $params;
        }

        if (
            $method === 'textDocument/codeLens'
            && $realUri !== null
            && isset($this->documents[$realUri])
            && ($this->activeProbeCount > 0 || $this->documents[$realUri]['result']->diagnostics !== [])
        ) {
            if ($id !== null) {
                ($this->sendToClient)([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => $this->lastCodeLenses[$realUri] ?? [],
                ]);
            }

            return;
        }

        if ($id !== null) {
            $pending = self::emptyPending($method);
            $pending['realUri'] = $realUri;
            $pending['sourceMap'] = $sourceMap;
            if ($realUri !== null && isset($this->documents[$realUri])) {
                $pending['source'] = $this->documents[$realUri]['source'];
                $pending['docVersion'] = $this->documents[$realUri]['upstreamVersion'];
            }
            $this->pendingRequests[$id] = $pending;
        }

        ($this->sendToUpstream)($msg);
    }

    /**
     * @return array{shadowUri: string, sourceMap: ?SourceMap}|null
     */
    private function resolveShadowTarget(string $realUri): ?array
    {
        if (isset($this->documents[$realUri])) {
            $doc = $this->documents[$realUri];

            return [
                'shadowUri' => $doc['shadowUri'],
                'sourceMap' => $doc['result']->sourceMap,
            ];
        }

        $path = UriMapper::uriToPath($realUri);
        if ($path === null || ! UriMapper::isTphpPath($path) || $this->workspace === null) {
            return null;
        }

        $shadowUri = $this->workspace->uriMapper()->toShadowUri($realUri);
        if ($shadowUri === $realUri) {
            return null;
        }

        return [
            'shadowUri' => $shadowUri,
            'sourceMap' => $this->getSourceMapForUri($realUri),
        ];
    }

    private function rewritePassthroughResult(mixed $value, ?SourceMap $defaultMap): mixed
    {
        if (! \is_array($value) || $value === []) {
            return $value;
        }

        $activeMap = $defaultMap;

        if (isset($value['uri']) && \is_string($value['uri'])) {
            $realUri = $this->resolveRealUri($value['uri']);
            $value['uri'] = $realUri;
            $activeMap = $this->getSourceMapForUri($realUri);
        } elseif (isset($value['targetUri']) && \is_string($value['targetUri'])) {
            $realTarget = $this->resolveRealUri($value['targetUri']);
            $value['targetUri'] = $realTarget;
            $activeMap = $this->getSourceMapForUri($realTarget);
        } elseif (isset($value['target']) && \is_string($value['target'])) {
            $value['target'] = $this->resolveRealUri($value['target']);
        }

        if ($activeMap !== null) {
            foreach (['range', 'selectionRange', 'targetRange', 'targetSelectionRange'] as $rangeKey) {
                if (isset($value[$rangeKey]) && \is_array($value[$rangeKey])) {
                    $mapped = self::mapRangeToSource(self::asArray($value[$rangeKey]), $activeMap);
                    if ($mapped !== null) {
                        $value[$rangeKey] = $mapped;
                    }
                }
            }

            if (isset($value['position']) && \is_array($value['position'])) {
                $mappedPos = self::mapPositionToSource(self::asArray($value['position']), $activeMap);
                if ($mappedPos !== null) {
                    $value['position'] = $mappedPos;
                }
            }

            if (
                isset($value['startLine'], $value['endLine'])
                && \is_int($value['startLine'])
                && \is_int($value['endLine'])
            ) {
                $startChar = self::asInt($value['startCharacter'] ?? null) ?? 0;
                $endChar = self::asInt($value['endCharacter'] ?? null) ?? 0;
                $mappedStart = $activeMap->toSourcePosition($value['startLine'], $startChar, utf16: true);
                $mappedEnd = $activeMap->toSourcePosition($value['endLine'], $endChar, utf16: true);
                $value['startLine'] = $mappedStart['line'];
                $value['endLine'] = $mappedEnd['line'];
                if (isset($value['startCharacter']) && \is_int($value['startCharacter'])) {
                    $value['startCharacter'] = $mappedStart['column'];
                }
                if (isset($value['endCharacter']) && \is_int($value['endCharacter'])) {
                    $value['endCharacter'] = $mappedEnd['column'];
                }
            }
        }

        if (isset($value['fromRanges']) && \is_array($value['fromRanges'])) {
            $fromMap = $activeMap;
            $fromArr = self::asArray($value['from'] ?? null);
            $fromUri = self::asString($fromArr['uri'] ?? null);
            if ($fromUri !== null) {
                $fromMap = $this->getSourceMapForUri($this->resolveRealUri($fromUri));
            }
            if ($fromMap !== null) {
                $mappedRanges = [];
                foreach ($value['fromRanges'] as $r) {
                    $mapped = self::mapRangeToSource(self::asArray($r), $fromMap);
                    $mappedRanges[] = $mapped ?? $r;
                }
                $value['fromRanges'] = $mappedRanges;
            }
        }

        $skipKeys = [
            'range' => true,
            'selectionRange' => true,
            'targetRange' => true,
            'targetSelectionRange' => true,
            'position' => true,
            'fromRanges' => true,
        ];

        foreach ($value as $k => $child) {
            if (\is_string($k) && isset($skipKeys[$k])) {
                continue;
            }
            if (\is_array($child)) {
                $value[$k] = $this->rewritePassthroughResult($child, $activeMap);
            }
        }

        return $value;
    }

    /**
     * @param array<string, mixed>|null $position
     *
     * @return array{line: int, character: int}|null
     */
    private static function mapPositionToGenerated(?array $position, SourceMap $map): ?array
    {
        if ($position === null) {
            return null;
        }

        $line = self::asInt($position['line'] ?? null);
        $char = self::asInt($position['character'] ?? null);
        if ($line === null || $char === null) {
            return null;
        }

        $mapped = $map->toGeneratedPosition($line, $char, utf16: true);

        return ['line' => $mapped['line'], 'character' => $mapped['column']];
    }

    /**
     * @param array<string, mixed>|null $position
     *
     * @return array{line: int, character: int}|null
     */
    private static function mapPositionToSource(?array $position, SourceMap $map): ?array
    {
        if ($position === null) {
            return null;
        }

        $line = self::asInt($position['line'] ?? null);
        $char = self::asInt($position['character'] ?? null);
        if ($line === null || $char === null) {
            return null;
        }

        $mapped = $map->toSourcePosition($line, $char, utf16: true);

        return ['line' => $mapped['line'], 'character' => $mapped['column']];
    }

    /**
     * @param array<string, mixed>|null $range
     *
     * @return array{start: array{line: int, character: int}, end: array{line: int, character: int}}|null
     */
    private static function mapRangeToGenerated(?array $range, SourceMap $map): ?array
    {
        if ($range === null) {
            return null;
        }

        $start = self::asArray($range['start'] ?? null);
        $end = self::asArray($range['end'] ?? null);
        if ($start === null || $end === null) {
            return null;
        }

        $mappedStart = self::mapPositionToGenerated($start, $map);
        $mappedEnd = self::mapPositionToGenerated($end, $map);
        if ($mappedStart === null || $mappedEnd === null) {
            return null;
        }

        return [
            'start' => $mappedStart,
            'end' => $mappedEnd,
        ];
    }

    /**
     * @return PendingRequest
     */
    private static function emptyPending(string $method): array
    {
        return [
            'method' => $method,
            'realUri' => null,
            'sourceMap' => null,
            'source' => null,
            'inTypePosition' => false,
            'includeLocalSymbols' => false,
            'typePrefix' => '',
            'cursorOffset' => 0,
            'probeLine' => null,
            'probeVersion' => null,
            'docVersion' => null,
            'realLine' => 0,
            'realPrefixStartCol' => 0,
            'realCursorCol' => 0,
        ];
    }

    private function transformPrepareRenameResult(mixed $result, ?SourceMap $map): mixed
    {
        if ($map === null) {
            return $result;
        }

        $resArr = self::asArray($result);
        if ($resArr === null) {
            return $result;
        }

        if (isset($resArr['start'], $resArr['end'])) {
            return self::mapRangeToSource($resArr, $map) ?? $resArr;
        }

        if (isset($resArr['range']) && \is_array($resArr['range'])) {
            $mapped = self::mapRangeToSource(self::asArray($resArr['range']), $map);
            if ($mapped !== null) {
                $resArr['range'] = $mapped;
            }
        }

        return $resArr;
    }

    private function transformWorkspaceEdit(mixed $result): mixed
    {
        $edit = self::asArray($result);
        if ($edit === null) {
            return $result;
        }

        if (isset($edit['changes']) && \is_array($edit['changes'])) {
            /** @var array<string, list<array<string, mixed>>> $mappedChanges */
            $mappedChanges = [];
            foreach ($edit['changes'] as $shadowUri => $rawEdits) {
                if (! \is_string($shadowUri) || ! \is_array($rawEdits)) {
                    continue;
                }
                $realUri = $this->resolveRealUri($shadowUri);
                $mappedEdits = $this->mapRenameTextEditsForUri($realUri, $rawEdits);
                if ($mappedEdits !== []) {
                    $existing = $mappedChanges[$realUri] ?? [];
                    $mappedChanges[$realUri] = self::deduplicateMappedEdits([...$existing, ...$mappedEdits]);
                }
            }
            $edit['changes'] = $mappedChanges;
        }

        if (isset($edit['documentChanges']) && \is_array($edit['documentChanges'])) {
            /** @var list<array<string, mixed>> $mappedDocChanges */
            $mappedDocChanges = [];

            foreach ($edit['documentChanges'] as $entry) {
                $entryArr = self::asArray($entry);
                if ($entryArr === null) {
                    continue;
                }

                $kind = self::asString($entryArr['kind'] ?? null);
                if ($kind !== null) {
                    if ($kind === 'rename') {
                        $oldShadow = self::asString($entryArr['oldUri'] ?? null);
                        $newShadow = self::asString($entryArr['newUri'] ?? null);
                        if ($oldShadow !== null) {
                            $oldReal = $this->resolveRealUri($oldShadow);
                            $entryArr['oldUri'] = $oldReal;
                            if ($newShadow !== null) {
                                $newReal = $this->resolveRealUri($newShadow);
                                $oldPath = UriMapper::uriToPath($oldReal);
                                $newPath = UriMapper::uriToPath($newReal);
                                if (
                                    $oldPath !== null
                                    && $newPath !== null
                                    && UriMapper::isTphpPath($oldPath)
                                    && ! UriMapper::isTphpPath($newPath)
                                    && str_ends_with(strtolower($newReal), '.php')
                                ) {
                                    $newReal = substr($newReal, 0, -4) . '.tphp';
                                }
                                $entryArr['newUri'] = $newReal;
                            }
                        }
                    } elseif (isset($entryArr['uri']) && \is_string($entryArr['uri'])) {
                        $entryArr['uri'] = $this->resolveRealUri($entryArr['uri']);
                    }
                    $mappedDocChanges[] = $entryArr;

                    continue;
                }

                $textDoc = self::asArray($entryArr['textDocument'] ?? null);
                $rawEdits = self::asArray($entryArr['edits'] ?? null);
                $shadowUri = $textDoc !== null ? self::asString($textDoc['uri'] ?? null) : null;

                if ($textDoc === null || $rawEdits === null || $shadowUri === null) {
                    $mappedDocChanges[] = $entryArr;

                    continue;
                }

                $realUri = $this->resolveRealUri($shadowUri);
                $mappedEdits = $this->mapRenameTextEditsForUri($realUri, $rawEdits);
                if ($mappedEdits === []) {
                    continue;
                }

                $textDoc['uri'] = $realUri;
                if (\array_key_exists('version', $textDoc) && $textDoc['version'] !== null) {
                    $textDoc['version'] = isset($this->documents[$realUri])
                        ? $this->documents[$realUri]['clientVersion']
                        : null;
                }

                $entryArr['textDocument'] = $textDoc;
                $entryArr['edits'] = $mappedEdits;
                $mappedDocChanges[] = $entryArr;
            }

            $edit['documentChanges'] = $mappedDocChanges;
        }

        return $edit;
    }

    /**
     * Maps rename TextEdits for `$realUri` back to real `.tphp` coordinates while dropping
     * synthetic transpiler insertions (`use (...)`, `@var`, lowered `mixed`) and verifying
     * source-slice integrity so `.tphp` files can never be corrupted.
     *
     * @param array<mixed, mixed> $rawEdits
     *
     * @return list<array<string, mixed>>
     */
    private function mapRenameTextEditsForUri(string $realUri, array $rawEdits): array
    {
        $docData = $this->getTranspiledDocumentForUri($realUri);
        if ($docData === null) {
            /** @var list<array<string, mixed>> $passthrough */
            $passthrough = [];
            foreach ($rawEdits as $rawEdit) {
                $editArr = self::asArray($rawEdit);
                if ($editArr !== null) {
                    $passthrough[] = $editArr;
                }
            }

            return $passthrough;
        }

        $source = $docData['source'];
        $generated = $docData['code'];
        $map = $docData['map'];

        /** @var list<array{srcStart: int, srcEnd: int, newText: string, edit: array<string, mixed>}> $candidates */
        $candidates = [];

        foreach ($rawEdits as $rawEdit) {
            $editArr = self::asArray($rawEdit);
            $range = $editArr !== null ? self::asArray($editArr['range'] ?? null) : null;
            $newText = $editArr !== null ? self::asString($editArr['newText'] ?? null) : null;
            if ($editArr === null || $range === null || $newText === null) {
                continue;
            }

            $start = self::asArray($range['start'] ?? null);
            $end = self::asArray($range['end'] ?? null);
            $sLine = $start !== null ? self::asInt($start['line'] ?? null) : null;
            $sChar = $start !== null ? self::asInt($start['character'] ?? null) : null;
            $eLine = $end !== null ? self::asInt($end['line'] ?? null) : null;
            $eChar = $end !== null ? self::asInt($end['character'] ?? null) : null;

            if ($sLine === null || $sChar === null || $eLine === null || $eChar === null) {
                continue;
            }

            $genStart = $map->generatedPositionToOffset($sLine, $sChar, utf16: true);
            $genEnd = $map->generatedPositionToOffset($eLine, $eChar, utf16: true);
            if ($genEnd < $genStart) {
                continue;
            }

            if ($map->isSyntheticInsertion($genStart, $genEnd)) {
                continue;
            }

            $genSlice = substr($generated, $genStart, $genEnd - $genStart);
            $srcSpan = self::resolveExactSourceSpan($source, $generated, $map, $genStart, $genEnd, $genSlice);
            if ($srcSpan === null) {
                continue;
            }

            $startPos = $map->offsetToSourcePosition($srcSpan['start'], utf16: true);
            $endPos = $map->offsetToSourcePosition($srcSpan['end'], utf16: true);

            $editArr['range'] = [
                'start' => ['line' => $startPos['line'], 'character' => $startPos['column']],
                'end' => ['line' => $endPos['line'], 'character' => $endPos['column']],
            ];

            $candidates[] = [
                'srcStart' => $srcSpan['start'],
                'srcEnd' => $srcSpan['end'],
                'newText' => $newText,
                'edit' => $editArr,
            ];
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => ($a['srcStart'] <=> $b['srcStart'])
                ?: ($a['srcEnd'] <=> $b['srcEnd']),
        );

        /** @var list<array<string, mixed>> $result */
        $result = [];
        /** @var array<string, true> $seen */
        $seen = [];
        $lastEnd = -1;

        foreach ($candidates as $cand) {
            $dedupeKey = $cand['srcStart'] . ':' . $cand['srcEnd'] . ':' . $cand['newText'];
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            if ($cand['srcStart'] < $lastEnd) {
                continue;
            }
            $seen[$dedupeKey] = true;
            $lastEnd = $cand['srcEnd'];
            $result[] = $cand['edit'];
        }

        return $result;
    }

    /**
     * @return array{start: int, end: int}|null
     */
    private static function resolveExactSourceSpan(
        string $source,
        string $generated,
        SourceMap $map,
        int $genStart,
        int $genEnd,
        string $genSlice,
    ): ?array {
        $isNonEmpty = $genEnd > $genStart;
        $srcStart = $map->toSourceOffset($genStart);
        $srcEnd = $map->toSourceOffset($genEnd, isRangeEnd: $isNonEmpty);

        if ($srcEnd >= $srcStart && substr($source, $srcStart, $srcEnd - $srcStart) === $genSlice) {
            return ['start' => $srcStart, 'end' => $srcEnd];
        }

        if ($genSlice === '') {
            return null;
        }

        $rel = $map->findRelocationContaining($genStart, $genEnd);
        if ($rel === null) {
            return null;
        }

        $occIndex = self::findIdentifierOccurrenceIndex($generated, $rel['genStart'], $rel['genEnd'], $genStart, $genSlice);
        if ($occIndex === null) {
            return null;
        }

        $matchedStart = self::findNthIdentifierOccurrence($source, $rel['srcStart'], $rel['srcEnd'], $genSlice, $occIndex);
        if ($matchedStart === null) {
            return null;
        }

        return ['start' => $matchedStart, 'end' => $matchedStart + \strlen($genSlice)];
    }

    private static function findIdentifierOccurrenceIndex(
        string $text,
        int $regionStart,
        int $regionEnd,
        int $targetStart,
        string $needle,
    ): ?int {
        $needleLen = \strlen($needle);
        if ($needleLen === 0 || $targetStart < $regionStart || $targetStart + $needleLen > $regionEnd) {
            return null;
        }

        $count = 0;
        $pos = $regionStart;

        while ($pos <= $regionEnd - $needleLen) {
            $found = strpos($text, $needle, $pos);
            if ($found === false || $found + $needleLen > $regionEnd) {
                break;
            }
            if (self::hasIdentifierBoundaries($text, $found, $found + $needleLen, $regionStart, $regionEnd)) {
                if ($found === $targetStart) {
                    return $count;
                }
                $count++;
            }
            $pos = $found + 1;
        }

        return null;
    }

    private static function findNthIdentifierOccurrence(
        string $text,
        int $regionStart,
        int $regionEnd,
        string $needle,
        int $targetIndex,
    ): ?int {
        $needleLen = \strlen($needle);
        if ($needleLen === 0) {
            return null;
        }

        $count = 0;
        $pos = $regionStart;

        while ($pos <= $regionEnd - $needleLen) {
            $found = strpos($text, $needle, $pos);
            if ($found === false || $found + $needleLen > $regionEnd) {
                break;
            }
            if (self::hasIdentifierBoundaries($text, $found, $found + $needleLen, $regionStart, $regionEnd)) {
                if ($count === $targetIndex) {
                    return $found;
                }
                $count++;
            }
            $pos = $found + 1;
        }

        return null;
    }

    private static function hasIdentifierBoundaries(
        string $text,
        int $start,
        int $end,
        int $minBound,
        int $maxBound,
    ): bool {
        if ($start > $minBound && self::isIdentByte($text[$start - 1])) {
            return false;
        }

        if ($end < $maxBound && self::isIdentByte($text[$end])) {
            return false;
        }

        return true;
    }

    private static function isIdentByte(string $ch): bool
    {
        $b = \ord($ch);

        return ($b >= 65 && $b <= 90)
            || ($b >= 97 && $b <= 122)
            || ($b >= 48 && $b <= 57)
            || $b === 95
            || $b === 36
            || $b >= 128;
    }

    /**
     * @param list<array<string, mixed>> $edits
     *
     * @return list<array<string, mixed>>
     */
    private static function deduplicateMappedEdits(array $edits): array
    {
        /** @var list<array<string, mixed>> $out */
        $out = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($edits as $edit) {
            $encoded = json_encode($edit);
            $key = $encoded !== false ? $encoded : '';
            if ($key !== '' && isset($seen[$key])) {
                continue;
            }
            if ($key !== '') {
                $seen[$key] = true;
            }
            $out[] = $edit;
        }

        return $out;
    }

    /**
     * @return array{source: string, code: string, map: SourceMap}|null
     */
    private function getTranspiledDocumentForUri(string $realUri): ?array
    {
        if (isset($this->documents[$realUri])) {
            $doc = $this->documents[$realUri];

            return [
                'source' => $doc['source'],
                'code' => $doc['result']->code,
                'map' => $doc['result']->sourceMap,
            ];
        }

        $path = UriMapper::uriToPath($realUri);
        if ($path !== null && UriMapper::isTphpPath($path) && is_file($path)) {
            $src = @file_get_contents($path);
            if ($src !== false) {
                $res = Lang::transpileWithMap($src, $path, tolerant: true, lspMode: true);

                return [
                    'source' => $src,
                    'code' => $res->code,
                    'map' => $res->sourceMap,
                ];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $range
     *
     * @return array{start: array{line: int, character: int}, end: array{line: int, character: int}}|null
     */
    private static function mapRangeToSource(?array $range, SourceMap $map): ?array
    {
        if ($range === null) {
            return null;
        }

        $start = self::asArray($range['start'] ?? null);
        $end = self::asArray($range['end'] ?? null);
        if ($start === null || $end === null) {
            return null;
        }

        $sLine = self::asInt($start['line'] ?? null);
        $sChar = self::asInt($start['character'] ?? null);
        $eLine = self::asInt($end['line'] ?? null);
        $eChar = self::asInt($end['character'] ?? null);

        if ($sLine === null || $sChar === null || $eLine === null || $eChar === null) {
            return null;
        }

        $isNonEmpty = $eLine > $sLine || ($eLine === $sLine && $eChar > $sChar);
        $mappedStart = $map->toSourcePosition($sLine, $sChar, utf16: true);
        $mappedEnd = $map->toSourcePosition($eLine, $eChar, utf16: true, isRangeEnd: $isNonEmpty);

        return [
            'start' => ['line' => $mappedStart['line'], 'character' => $mappedStart['column']],
            'end' => ['line' => $mappedEnd['line'], 'character' => $mappedEnd['column']],
        ];
    }

    private static function applyIncrementalChange(string $source, mixed $range, string $replacement): string
    {
        $rArr = self::asArray($range);
        if ($rArr === null) {
            return $replacement;
        }

        $start = self::asArray($rArr['start'] ?? null);
        $end = self::asArray($rArr['end'] ?? null);
        if ($start === null || $end === null) {
            return $replacement;
        }

        $sLine = self::asInt($start['line'] ?? null);
        $sChar = self::asInt($start['character'] ?? null);
        $eLine = self::asInt($end['line'] ?? null);
        $eChar = self::asInt($end['character'] ?? null);

        if ($sLine === null || $sChar === null || $eLine === null || $eChar === null) {
            return $replacement;
        }

        $startOff = CompletionEnricher::utf16PositionToByteOffset($source, $sLine, $sChar);
        $endOff = CompletionEnricher::utf16PositionToByteOffset($source, $eLine, $eChar);

        return substr($source, 0, $startOff) . $replacement . substr($source, $endOff);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function asArray(mixed $value): ?array
    {
        if (! \is_array($value)) {
            return null;
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function asString(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    private static function asInt(mixed $value): ?int
    {
        return \is_int($value) ? $value : null;
    }

    private static function asId(mixed $value): int|string|null
    {
        return (\is_int($value) || \is_string($value)) ? $value : null;
    }
}
