<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

/**
 * Lowers parsed .tphp / PHPDoc type atoms, unions, and intersections into valid PHP 8.3+ native type hints.
 *
 * @internal
 */
final class NativeTypeLowerer
{
    private const array BUILTIN_LOWER_MAP = [
        'int' => 'int',
        'integer' => 'int',
        'positive-int' => 'int',
        'negative-int' => 'int',
        'non-positive-int' => 'int',
        'non-negative-int' => 'int',
        'non-zero-int' => 'int',
        'unsigned-int' => 'int',
        'int-mask' => 'int',
        'int-mask-of' => 'int',

        'string' => 'string',
        'non-empty-string' => 'string',
        'numeric-string' => 'string',
        'lowercase-string' => 'string',
        'non-empty-lowercase-string' => 'string',
        'uppercase-string' => 'string',
        'non-empty-uppercase-string' => 'string',
        'literal-string' => 'string',
        'truthy-string' => 'string',
        'non-falsy-string' => 'string',
        'class-string' => 'string',
        'interface-string' => 'string',
        'trait-string' => 'string',
        'enum-string' => 'string',
        'callable-string' => 'string',

        'float' => 'float',
        'double' => 'float',
        'positive-float' => 'float',
        'negative-float' => 'float',
        'non-positive-float' => 'float',
        'non-negative-float' => 'float',
        'non-zero-float' => 'float',
        'finite-float' => 'float',

        'bool' => 'bool',
        'boolean' => 'bool',
        'true' => 'true',
        'false' => 'false',

        'array' => 'array',
        'list' => 'array',
        'non-empty-array' => 'array',
        'non-empty-list' => 'array',
        'non-empty-array-list' => 'array',
        'class-string-map' => 'array',

        'iterable' => 'iterable',
        'object' => 'object',
        'null' => 'null',
        'void' => 'void',
        'never' => 'never',
        'never-return' => 'never',
        'never-returns' => 'never',
        'no-return' => 'never',

        'self' => 'self',
        'static' => 'static',
        'parent' => 'parent',

        'pure-closure' => '\Closure',
        'static-closure' => '\Closure',
        'static-pure-closure' => '\Closure',

        'array-key' => 'int|string',
        'scalar' => 'int|string|float|bool',
        'number' => 'int|float',
        'numeric' => 'int|float|string',

        'new' => 'object',

        'mixed' => 'mixed',
        '*' => 'mixed',
        'truthy' => 'mixed',
        'falsy' => 'mixed',
        'falsey' => 'mixed',
        'resource' => 'mixed',
        'open-resource' => 'mixed',
        'closed-resource' => 'mixed',
        'key-of' => 'mixed',
        'value-of' => 'mixed',
    ];

    private const array NON_INTERSECTABLE_NATIVES = [
        'int' => true,
        'string' => true,
        'float' => true,
        'bool' => true,
        'true' => true,
        'false' => true,
        'array' => true,
        'iterable' => true,
        'callable' => true,
        'null' => true,
        'void' => true,
        'never' => true,
        'mixed' => true,
        'object' => true,
        'self' => true,
        'static' => true,
        'parent' => true,
    ];

    /**
     * Lowers a single named/keyword type atom.
     *
     * @param array<string, true> $templates Active generic template parameter names
     * @param array<string, string> $aliasNativeTypes Known local/imported alias -> native PHP type map
     *
     * @return array{0: string, 1: bool} [nativePhpType, isRich]
     */
    public static function lowerIdentifier(
        string $name,
        array $templates = [],
        array $aliasNativeTypes = [],
        bool $isProperty = false,
        bool $isReturn = false,
    ): array {
        if (isset($templates[$name])) {
            return ['mixed', true];
        }

        if (isset($aliasNativeTypes[$name])) {
            $aliasNative = $aliasNativeTypes[$name];
            if ($isProperty && self::containsCallableMember($aliasNative)) {
                $aliasNative = 'mixed';
            }

            return [$aliasNative, true];
        }

        $lower = strtolower($name);

        if ($lower === '$this') {
            return [$isReturn ? 'static' : 'self', true];
        }

        if ($lower === 'callable' || $lower === 'pure-callable') {
            $native = $isProperty ? 'mixed' : 'callable';

            return [$native, $lower === 'pure-callable' || $isProperty];
        }

        if ($lower === 'static' && ! $isReturn) {
            return ['self', true];
        }

        if (isset(self::BUILTIN_LOWER_MAP[$lower])) {
            $native = self::BUILTIN_LOWER_MAP[$lower];
            $isRich = $native !== $lower;

            return [$native, $isRich];
        }

        return [$name, false];
    }

    public static function isKnownHyphenatedType(string $name): bool
    {
        $lower = strtolower($name);

        return isset(self::BUILTIN_LOWER_MAP[$lower]) || $lower === 'pure-callable';
    }

    public static function suggestTypeKeyword(string $typo): ?string
    {
        $lower = strtolower($typo);
        $best = null;
        $bestDist = 4;

        $candidates = array_keys(self::BUILTIN_LOWER_MAP);
        $candidates[] = 'pure-callable';

        foreach ($candidates as $candidate) {
            if (! str_contains($candidate, '-')) {
                continue;
            }

            $dist = levenshtein($lower, $candidate);
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Normalizes and deduplicates a union of lowered native PHP type strings into valid PHP 8.3+ syntax.
     *
     * @param list<string> $members
     */
    public static function lowerUnion(array $members, bool $preferQuestionMark = false): string
    {
        /** @var list<string> $flat */
        $flat = [];

        foreach ($members as $member) {
            $member = trim($member);
            if ($member === '') {
                continue;
            }

            if ($member === 'mixed') {
                return 'mixed';
            }

            if (str_starts_with($member, '?')) {
                $flat[] = 'null';
                $member = substr($member, 1);
            }

            if (str_contains($member, '|')) {
                foreach (self::splitTopLevelUnion($member) as $part) {
                    $flat[] = $part;
                }
            } else {
                $flat[] = $member;
            }
        }

        /** @var array<string, string> $unique */
        $unique = [];
        foreach ($flat as $item) {
            if (str_starts_with($item, '(') && str_ends_with($item, ')')) {
                $item = trim(substr($item, 1, -1));
            }
            if ($item === '') {
                continue;
            }

            $lower = strtolower($item);
            if ($lower === 'mixed') {
                return 'mixed';
            }
            if (($lower === 'void' || $lower === 'never') && \count($flat) > 1) {
                return 'mixed';
            }

            if (str_contains($lower, '&')) {
                $parts = array_map('trim', explode('&', $lower));
                sort($parts);
                $key = implode('&', $parts);
            } else {
                $key = $lower === '\closure' ? 'closure' : $lower;
            }

            if (! isset($unique[$key])) {
                $unique[$key] = $item;
            } elseif ($lower === '\closure') {
                $unique[$key] = '\Closure';
            }
        }

        if ($unique === []) {
            return 'mixed';
        }

        if (isset($unique['bool'])) {
            unset($unique['true'], $unique['false']);
        } elseif (isset($unique['true'], $unique['false'])) {
            unset($unique['true'], $unique['false']);
            $unique['bool'] = 'bool';
        }

        if (isset($unique['iterable'])) {
            unset($unique['array'], $unique['traversable'], $unique['\traversable']);
        }

        $result = array_values($unique);

        if (\count($result) === 1) {
            return $result[0];
        }

        $formatted = [];
        foreach ($result as $part) {
            if (str_contains($part, '&') && ! str_starts_with($part, '(')) {
                $formatted[] = '(' . $part . ')';
            } else {
                $formatted[] = $part;
            }
        }

        if ($preferQuestionMark && \count($formatted) === 2) {
            if (strtolower($formatted[0]) === 'null' && ! str_contains($formatted[1], '&')) {
                return '?' . $formatted[1];
            }
            if (strtolower($formatted[1]) === 'null' && ! str_contains($formatted[0], '&')) {
                return '?' . $formatted[0];
            }
        }

        return implode('|', $formatted);
    }

    /**
     * Lowers an intersection of native PHP type strings into a valid PHP 8.3+ intersection or fallback.
     *
     * @param list<string> $members
     */
    public static function lowerIntersection(array $members): string
    {
        /** @var array<string, string> $classes */
        $classes = [];
        $hasObject = false;

        foreach ($members as $member) {
            $member = trim($member, " \t\r\n()");
            if ($member === '') {
                continue;
            }

            if (str_contains($member, '|') || str_starts_with($member, '?')) {
                return 'mixed';
            }

            $parts = str_contains($member, '&') ? explode('&', $member) : [$member];
            foreach ($parts as $part) {
                $part = trim($part);
                $lower = strtolower($part);

                if ($lower === 'object') {
                    $hasObject = true;

                    continue;
                }

                if (isset(self::NON_INTERSECTABLE_NATIVES[$lower])) {
                    return 'mixed';
                }

                if (! isset($classes[$lower])) {
                    $classes[$lower] = $part;
                }
            }
        }

        if ($classes === []) {
            return $hasObject ? 'object' : 'mixed';
        }

        return implode('&', array_values($classes));
    }

    /**
     * Splits a lowered native PHP union string on top-level `|` characters outside `(...)`.
     *
     * @return list<string>
     */
    private static function splitTopLevelUnion(string $type): array
    {
        /** @var list<string> $parts */
        $parts = [];
        $len = \strlen($type);
        $depth = 0;
        $start = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $type[$i];
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && $depth > 0) {
                $depth--;
            } elseif ($ch === '|' && $depth === 0) {
                $part = trim(substr($type, $start, $i - $start));
                if ($part !== '') {
                    $parts[] = $part;
                }
                $start = $i + 1;
            }
        }

        $tail = trim(substr($type, $start));
        if ($tail !== '') {
            $parts[] = $tail;
        }

        return $parts;
    }

    private static function containsCallableMember(string $nativeType): bool
    {
        $trimmed = trim($nativeType);
        if (str_starts_with($trimmed, '?')) {
            $trimmed = substr($trimmed, 1);
        }

        foreach (self::splitTopLevelUnion($trimmed) as $part) {
            if (strtolower($part) === 'callable') {
                return true;
            }
        }

        return false;
    }
}
