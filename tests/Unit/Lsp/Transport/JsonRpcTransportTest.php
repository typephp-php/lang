<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\JsonRpcTransport;

describe('JsonRpcTransport', function () {
    test('JsonRpcTransport decodes chunked and coalesced Content-Length frames', function () {
        $msg1 = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []];
        $msg2 = ['jsonrpc' => '2.0', 'method' => 'initialized', 'params' => []];
        $wire = JsonRpcTransport::encode($msg1) . JsonRpcTransport::encode($msg2);

        $transport = new JsonRpcTransport();
        $transport->feed(substr($wire, 0, 12));
        expect($transport->popMessage())->toBeNull();

        $transport->feed(substr($wire, 12));
        expect($transport->popMessage())->toBe($msg1)
            ->and($transport->popMessage())->toBe($msg2)
            ->and($transport->popMessage())->toBeNull()
        ;
    });
});
