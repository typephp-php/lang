<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use stdClass;

/**
 * Incremental JSON-RPC 2.0 `Content-Length` frame encoder/decoder for stdio LSP streams.
 *
 * @internal
 */
final class JsonRpcTransport
{
    private string $buffer = '';

    public function feed(string $chunk): void
    {
        if ($chunk !== '') {
            $this->buffer .= $chunk;
        }
    }

    /**
     * Pops the next complete JSON-RPC message from the internal buffer, or returns `null` if incomplete.
     *
     * @return array<string, mixed>|null
     */
    public function popMessage(): ?array
    {
        while ($this->buffer !== '') {
            $headerEnd = strpos($this->buffer, "\r\n\r\n");
            $sepLen = 4;
            if ($headerEnd === false) {
                $headerEnd = strpos($this->buffer, "\n\n");
                $sepLen = 2;
            }
            if ($headerEnd === false) {
                return null;
            }

            $headerBlock = substr($this->buffer, 0, $headerEnd);
            $contentLength = self::parseContentLength($headerBlock);
            if ($contentLength === null) {
                // Discard malformed header block and continue scanning
                $this->buffer = substr($this->buffer, $headerEnd + $sepLen);

                continue;
            }

            $bodyStart = $headerEnd + $sepLen;
            if (\strlen($this->buffer) < $bodyStart + $contentLength) {
                return null;
            }

            $body = substr($this->buffer, $bodyStart, $contentLength);
            $this->buffer = substr($this->buffer, $bodyStart + $contentLength);

            $decoded = json_decode($body, false);
            if ($decoded instanceof stdClass) {
                $converted = self::preserveEmptyObjects($decoded);
                if (\is_array($converted)) {
                    /** @var array<string, mixed> $converted */
                    return $converted;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $message
     */
    public static function encode(array $message): string
    {
        $json = json_encode($message, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = '{}';
        }

        return 'Content-Length: ' . \strlen($json) . "\r\n\r\n" . $json;
    }

    /**
     * Writes a complete JSON-RPC frame to `$stream`, handling partial writes on non-blocking pipes.
     *
     * @param resource $stream
     * @param array<string, mixed> $message
     */
    public static function write($stream, array $message): void
    {
        $payload = self::encode($message);
        $total = \strlen($payload);
        $written = 0;

        while ($written < $total) {
            $chunk = @fwrite($stream, substr($payload, $written));
            if ($chunk === false) {
                break;
            }
            if ($chunk === 0) {
                usleep(1000);

                continue;
            }
            $written += $chunk;
        }

        @fflush($stream);
    }

    private static function parseContentLength(string $headerBlock): ?int
    {
        foreach (explode("\n", str_replace("\r\n", "\n", $headerBlock)) as $line) {
            if (stripos($line, 'Content-Length:') === 0) {
                $val = trim(substr($line, 15));
                if (ctype_digit($val)) {
                    return (int) $val;
                }
            }
        }

        return null;
    }

    private static function preserveEmptyObjects(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $vars = get_object_vars($value);
            if ($vars === []) {
                return new stdClass();
            }

            $out = [];
            foreach ($vars as $k => $v) {
                $out[$k] = self::preserveEmptyObjects($v);
            }

            return $out;
        }

        if (\is_array($value)) {
            $out = [];
            foreach ($value as $item) {
                $out[] = self::preserveEmptyObjects($item);
            }

            return $out;
        }

        return $value;
    }
}
