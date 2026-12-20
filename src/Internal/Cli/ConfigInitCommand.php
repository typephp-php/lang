<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use PhpToken;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * `tphp config:init` (alias `tphp init`)
 *
 * Creates `typephp.php` with TypePHP + `'lang'` configuration, or appends only the
 * `'lang' => [...]` section when `typephp.php` already exists without one.
 *
 * @internal
 */
final class ConfigInitCommand
{
    public function __construct(
        private readonly ?string $targetDir = null,
    ) {
    }

    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public function execute(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $c = [CliFormatter::class, 'color'];
        $baseDir = $this->targetDir !== null && $this->targetDir !== ''
            ? rtrim(str_replace('\\', '/', $this->targetDir), '/')
            : rtrim(str_replace('\\', '/', getcwd() ?: '.'), '/');
        $targetFile = $baseDir . '/typephp.php';

        if (! is_file($targetFile)) {
            if (@file_put_contents($targetFile, self::getFullTemplate()) === false) {
                fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
                fwrite($errorStream, '  ' . $c('✗', 'red') . ' Could not write ' . $c('"typephp.php"', 'bold') . ".\n\n");

                return 1;
            }

            fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Configuration Initializer', 'bold') . "\n\n");
            fwrite($outputStream, '  ' . $c('✓', 'green') . ' Created ' . $c('"typephp.php"', 'bold') . " with TypePHP and lang configuration.\n\n");

            return 0;
        }

        $existing = @file_get_contents($targetFile);
        if ($existing === false) {
            fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
            fwrite($errorStream, '  ' . $c('✗', 'red') . ' Could not read existing ' . $c('"typephp.php"', 'bold') . ".\n\n");

            return 1;
        }

        $result = self::appendLangSection($existing);

        if ($result['status'] === 'already_exists') {
            fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Configuration Initializer', 'bold') . "\n\n");
            fwrite($outputStream, '  ' . $c('•', 'cyan') . ' Configuration file ' . $c('"typephp.php"', 'bold') . ' already contains a ' . $c("'lang'", 'bold') . " section.\n\n");

            return 0;
        }

        if ($result['status'] === 'unsupported') {
            fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
            fwrite($errorStream, '  ' . $c('✗', 'red') . ' Existing ' . $c('"typephp.php"', 'bold') . " does not return a literal array; add this section manually:\n\n");
            fwrite($errorStream, self::buildLangSnippet('    ', "\n") . "\n\n");

            return 1;
        }

        if (@file_put_contents($targetFile, $result['content']) === false) {
            fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
            fwrite($errorStream, '  ' . $c('✗', 'red') . ' Could not update existing ' . $c('"typephp.php"', 'bold') . ".\n\n");

            return 1;
        }

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Configuration Initializer', 'bold') . "\n\n");
        fwrite($outputStream, '  ' . $c('✓', 'green') . ' Appended ' . $c("'lang'", 'bold') . ' configuration section to existing ' . $c('"typephp.php"', 'bold') . ".\n\n");

        return 0;
    }

    /**
     * Appends the `'lang' => [...]` section to an existing `typephp.php` file returning an array literal.
     *
     * @return array{status: 'updated'|'already_exists'|'unsupported', content: string}
     */
    public static function appendLangSection(string $source): array
    {
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        $count = \count($tokens);

        $braceDepth = 0;
        $parenDepth = 0;
        $bracketDepth = 0;
        $returnIdx = null;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if (TokenStream::isOpenBrace($tok)) {
                $braceDepth++;
            } elseif (TokenStream::isCloseBrace($tok) && $braceDepth > 0) {
                $braceDepth--;
            } elseif ($tok->text === '(') {
                $parenDepth++;
            } elseif ($tok->text === ')' && $parenDepth > 0) {
                $parenDepth--;
            } elseif ($tok->text === '[' || $tok->id === \T_ATTRIBUTE) {
                $bracketDepth++;
            } elseif ($tok->text === ']' && $bracketDepth > 0) {
                $bracketDepth--;
            } elseif ($tok->id === \T_RETURN && $braceDepth === 0 && $parenDepth === 0 && $bracketDepth === 0) {
                $returnIdx = $i;

                break;
            }
        }

        if ($returnIdx === null) {
            return ['status' => 'unsupported', 'content' => $source];
        }

        $firstAfterReturn = self::nextSignificantIndex($tokens, $returnIdx + 1, $count);
        if ($firstAfterReturn === null) {
            return ['status' => 'unsupported', 'content' => $source];
        }

        $openIdx = null;
        $rootIsBracket = true;

        if ($tokens[$firstAfterReturn]->text === '[') {
            $openIdx = $firstAfterReturn;
            $rootIsBracket = true;
        } elseif ($tokens[$firstAfterReturn]->id === \T_ARRAY) {
            $parenIdx = self::nextSignificantIndex($tokens, $firstAfterReturn + 1, $count);
            if ($parenIdx !== null && $tokens[$parenIdx]->text === '(') {
                $openIdx = $parenIdx;
                $rootIsBracket = false;
            }
        }

        if ($openIdx === null) {
            return ['status' => 'unsupported', 'content' => $source];
        }

        $bDepth = $rootIsBracket ? 1 : 0;
        $pDepth = $rootIsBracket ? 0 : 1;
        $cDepth = 0;
        $targetB = $bDepth;
        $targetP = $pDepth;

        $closeIdx = null;
        $lastSigIdx = null;
        $detectedIndent = null;

        for ($i = $openIdx + 1; $i < $count; $i++) {
            $tok = $tokens[$i];

            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            $atRoot = ($bDepth === $targetB && $pDepth === $targetP && $cDepth === 0);

            if ($rootIsBracket && $tok->text === ']' && $bDepth === 1 && $pDepth === 0 && $cDepth === 0) {
                $closeIdx = $i;

                break;
            }

            if (! $rootIsBracket && $tok->text === ')' && $pDepth === 1 && $bDepth === 0 && $cDepth === 0) {
                $closeIdx = $i;

                break;
            }

            if ($atRoot) {
                if ($tok->id === \T_CONSTANT_ENCAPSED_STRING) {
                    $nextSig = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($nextSig !== null && $tokens[$nextSig]->id === \T_DOUBLE_ARROW) {
                        $keyName = substr($tok->text, 1, -1);
                        if ($keyName === 'lang') {
                            return ['status' => 'already_exists', 'content' => $source];
                        }

                        if ($detectedIndent === null) {
                            $detectedIndent = self::extractLineLeadingIndent($source, $tok->pos);
                        }
                    }
                }
            }

            if ($tok->text === '[' || $tok->id === \T_ATTRIBUTE) {
                $bDepth++;
            } elseif ($tok->text === ']' && $bDepth > 0) {
                $bDepth--;
            } elseif ($tok->text === '(') {
                $pDepth++;
            } elseif ($tok->text === ')' && $pDepth > 0) {
                $pDepth--;
            } elseif (TokenStream::isOpenBrace($tok)) {
                $cDepth++;
            } elseif (TokenStream::isCloseBrace($tok) && $cDepth > 0) {
                $cDepth--;
            }

            $lastSigIdx = $i;
        }

        if ($closeIdx === null) {
            return ['status' => 'unsupported', 'content' => $source];
        }

        $afterCloseIdx = self::nextSignificantIndex($tokens, $closeIdx + 1, $count);
        if ($afterCloseIdx === null || $tokens[$afterCloseIdx]->text !== ';') {
            return ['status' => 'unsupported', 'content' => $source];
        }

        $nl = str_contains($source, "\r\n") ? "\r\n" : "\n";
        $closeTok = $tokens[$closeIdx];
        $closeLineStart = self::findLineStart($source, $closeTok->pos);
        $closeIndent = self::extractLineLeadingIndent($source, $closeTok->pos) ?? '';
        $entryIndent = $detectedIndent ?? ($closeIndent . '    ');

        $snippet = self::buildLangSnippet($entryIndent, $nl);
        $patches = new PatchSet();

        if ($lastSigIdx === null) {
            $patches->add($closeTok->pos, $closeTok->pos, $nl . $snippet . $nl . $closeIndent);

            return ['status' => 'updated', 'content' => $patches->apply($source)];
        }

        $lastSig = $tokens[$lastSigIdx];
        $lastSigEnd = $lastSig->pos + \strlen($lastSig->text);

        if ($lastSig->text !== ',') {
            $patches->add($lastSigEnd, $lastSigEnd, ',');
        }

        if ($closeLineStart > $lastSigEnd) {
            $between = substr($source, $lastSigEnd, $closeLineStart - $lastSigEnd);
            $hasBlankLine = str_ends_with($between, $nl . $nl);
            $leadingNl = $hasBlankLine ? '' : $nl;
            $patches->add($closeLineStart, $closeLineStart, $leadingNl . $snippet . $nl);
        } else {
            $patches->add($closeTok->pos, $closeTok->pos, $nl . $snippet . $nl . $closeIndent);
        }

        return ['status' => 'updated', 'content' => $patches->apply($source)];
    }

    private static function buildLangSnippet(string $indent, string $nl): string
    {
        $unit = str_contains($indent, "\t") ? "\t" : ($indent !== '' ? $indent : '    ');
        $i1 = $indent;
        $i2 = $indent . $unit;
        $i3 = $i2 . $unit;
        $i4 = $i3 . $unit;

        return implode($nl, [
            "{$i1}'lang' => [",
            "{$i2}'paths' => [",
            "{$i3}'src/**',",
            "{$i2}],",
            "{$i2}'out_dir' => 'dist',",
            "{$i2}'hooks' => [",
            "{$i3}'after_build' => [",
            "{$i4}// App\\Build\\OptimizeAutoloadHook::class,",
            "{$i3}],",
            "{$i2}],",
            "{$i1}],",
        ]);
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function nextSignificantIndex(array $tokens, int $from, int $count): ?int
    {
        for ($i = $from; $i < $count; $i++) {
            if (! TokenStream::isTrivia($tokens[$i])) {
                return $i;
            }
        }

        return null;
    }

    private static function findLineStart(string $source, int $offset): int
    {
        if ($offset <= 0) {
            return 0;
        }

        $nlPos = strrpos(substr($source, 0, $offset), "\n");

        return $nlPos !== false ? $nlPos + 1 : 0;
    }

    /**
     * Returns the leading horizontal indentation if `$offset` is the first non-whitespace
     * character on its line, or `null` otherwise.
     */
    private static function extractLineLeadingIndent(string $source, int $offset): ?string
    {
        $lineStart = self::findLineStart($source, $offset);
        $prefix = substr($source, $lineStart, $offset - $lineStart);

        if ($prefix === '') {
            return '';
        }

        return trim($prefix, " \t") === '' ? $prefix : null;
    }

    private static function getFullTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

return [
    'enabled' => true,
    'eliminate_statically_proven_checks' => true,
    'auto_boot' => true,
    'on_violation'       => 'throw',
    'report_file'        => null,
    'fail_on_report'     => false,
    'fail_on_zero_files' => false,
    'redact_values'      => false,
    'params'             => true,
    'returns'            => true,
    'params_out'         => true,
    'self_out'           => true,
    'strict_return_generic_invariance' => true,
    'vendor_boundary_only' => true,
    'magic_properties' => [
        'write' => true,
        'read'  => false,
    ],
    'magic_methods' => true,
    'respect_ignore_tags' => true,
    'ignore_trace_depth' => 25,
    'array_validation' => 'full',
    'respect_native_nullability' => true,
    'cache' => true,
    'cache_dir' => null,
    'cache_check_mtime' => true,
    'extensions' => [
    ],
    'stubs' => [
    ],
    'inline_vars' => [
        'properties' => true,
        'generics'   => true,
        'callables'  => true,
        'scalars'    => true,
        'arrays'     => true,
        'objects'    => true,
    ],
    'include' => [
        'src/**',
        'app/**',
        'tests/**',
    ],
    'exclude' => [
        'vendor/**',
        'storage/**',
        'var/**',
        'cache/**',
    ],
    'lang' => [
        'paths' => [
            'src/**',
        ],
        'out_dir' => 'dist',
        'hooks' => [
            'after_build' => [
                // App\Build\OptimizeAutoloadHook::class,
            ],
        ],
    ],
];

PHP;
    }
}
