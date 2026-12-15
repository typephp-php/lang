<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

/**
 * Bidirectional LSP `file://` URI mapper between a real project root and its shadow PHP workspace.
 *
 * @internal
 */
final class UriMapper
{
    private readonly string $projectRoot;

    private readonly string $shadowRoot;

    public function __construct(string $projectRoot, string $shadowRoot)
    {
        $this->projectRoot = self::normalizePath($projectRoot);
        $this->shadowRoot = self::normalizePath($shadowRoot);
    }

    public function projectRoot(): string
    {
        return $this->projectRoot;
    }

    public function shadowRoot(): string
    {
        return $this->shadowRoot;
    }

    public function projectRootUri(): string
    {
        return self::pathToUri($this->projectRoot);
    }

    public function shadowRootUri(): string
    {
        return self::pathToUri($this->shadowRoot);
    }

    public static function normalizePath(string $path): string
    {
        $norm = str_replace('\\', '/', $path);
        if ($norm === '/') {
            return '/';
        }

        return rtrim($norm, '/');
    }

    public static function pathToUri(string $path): string
    {
        $norm = str_replace('\\', '/', $path);
        $isWindowsDrive = \strlen($norm) >= 2 && ctype_alpha($norm[0]) && $norm[1] === ':';

        $segments = explode('/', ltrim($norm, '/'));
        $encoded = [];
        foreach ($segments as $idx => $seg) {
            if ($idx === 0 && $isWindowsDrive) {
                $encoded[] = $seg;
            } else {
                $encoded[] = rawurlencode($seg);
            }
        }

        return 'file:///' . implode('/', $encoded);
    }

    public static function uriToPath(string $uri): ?string
    {
        if (! str_starts_with($uri, 'file://')) {
            return null;
        }

        $rest = substr($uri, 7);
        if (str_starts_with($rest, 'localhost/')) {
            $rest = substr($rest, 9);
        }

        $decoded = rawurldecode($rest);
        // Strip leading slash before Windows drive letter (`/C:/...` -> `C:/...`)
        if (\strlen($decoded) >= 3 && $decoded[0] === '/' && ctype_alpha($decoded[1]) && $decoded[2] === ':') {
            $decoded = substr($decoded, 1);
        }

        return self::normalizePath($decoded);
    }

    public static function isTphpPath(string $path): bool
    {
        return str_ends_with(strtolower($path), '.tphp');
    }

    public function toShadowPath(string $realPath): string
    {
        $norm = self::normalizePath($realPath);
        if (! str_starts_with($norm, $this->projectRoot . '/')) {
            return $norm;
        }

        $rel = substr($norm, \strlen($this->projectRoot) + 1);
        if (self::isTphpPath($rel)) {
            $rel = substr($rel, 0, -5) . '.php';
        }

        return $this->shadowRoot . '/' . $rel;
    }

    public function toShadowUri(string $realUri): string
    {
        $path = self::uriToPath($realUri);
        if ($path === null) {
            return $realUri;
        }

        if ($path === $this->projectRoot) {
            return $this->shadowRootUri();
        }

        if (! str_starts_with($path, $this->projectRoot . '/')) {
            return $realUri;
        }

        return self::pathToUri($this->toShadowPath($path));
    }

    /**
     * Maps a shadow workspace `.php` URI back to the real `.tphp` (if present) or `.php` URI.
     */
    public function toRealUri(string $shadowUri): string
    {
        $path = self::uriToPath($shadowUri);
        if ($path === null) {
            return $shadowUri;
        }

        if ($path === $this->shadowRoot) {
            return $this->projectRootUri();
        }

        if (! str_starts_with($path, $this->shadowRoot . '/')) {
            return $shadowUri;
        }

        $rel = substr($path, \strlen($this->shadowRoot) + 1);
        $realDirect = $this->projectRoot . '/' . $rel;

        if (str_ends_with(strtolower($rel), '.php')) {
            $tphpCandidate = $this->projectRoot . '/' . substr($rel, 0, -4) . '.tphp';
            if (is_file($tphpCandidate)) {
                return self::pathToUri($tphpCandidate);
            }
        }

        return self::pathToUri($realDirect);
    }
}
