<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;
use TypePHP\Lang\Lang;

function edgeCreateTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function edgeRemoveDirRecursive(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (! ($item instanceof SplFileInfo)) {
            continue;
        }
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

function edgeParseType(string $typeSource): TypeExpression
{
    $stream = TokenStream::fromSource('<?php ' . $typeSource, 'edge.tphp');
    $stream->advance(); // <?php

    $expr = TypeParser::parse($stream);
    expect($expr)->not()->toBeNull();

    /** @var TypeExpression $expr */
    return $expr;
}

describe('Transpiler & SourceMap Edge Cases (TDD)', function () {
    afterEach(function () {
        Lang::reset();
        HierarchySymbolScanner::reset();
    });

    // Edge Case #1a: Cross-file static generic property invariance
    test('erases static property overrides across files when ancestor declares a generic/mixed static property', function () {
        $tmpDir = edgeCreateTempDir('tphp-edge-static');
        $ns = 'TphpEdgeStatic_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($tmpDir . '/BaseStatic.tphp', <<<TPHP
<?php

namespace {$ns};

class BaseStatic<T>
{
    public static T \$shared;
}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir);
            HierarchySymbolScanner::reset();

            $childSource = <<<TPHP
<?php

namespace {$ns};

class ChildStatic extends BaseStatic<int>
{
    public static int \$shared;
}
TPHP;

            $php = Transpiler::transpile($childSource, $tmpDir . '/ChildStatic.tphp');

            expect(substr_count($php, "\n"))->toBe(substr_count($childSource, "\n"))
                ->and($php)->toContain('/** @var int */ public static mixed $shared;')
            ;
        } finally {
            edgeRemoveDirRecursive($tmpDir);
        }
    });

    // Edge Case #1b: Untyped parent property (PHP forbids ANY native type on overriding child property, even mixed)
    test('strips native property type when overriding an untyped ancestor property (same-file and cross-file)', function () {
        $sameFile = <<<'TPHP'
<?php

class LegacyBase
{
    public $value;
}

class TypedChild extends LegacyBase
{
    public positive-int $value;
}
TPHP;

        $samePhp = Transpiler::transpile($sameFile, 'src/UntypedSame.tphp');

        expect(substr_count($samePhp, "\n"))->toBe(substr_count($sameFile, "\n"))
            ->and($samePhp)->toContain('/** @var positive-int */ public $value;')
            ->and($samePhp)->not()->toContain('public int $value;')
            ->and($samePhp)->not()->toContain('public mixed $value;')
        ;

        $tmpDir = edgeCreateTempDir('tphp-edge-untyped');
        $ns = 'TphpEdgeUntyped_' . bin2hex(random_bytes(3));

        try {
            file_put_contents($tmpDir . '/LegacyBase.tphp', <<<TPHP
<?php

namespace {$ns};

class LegacyBase
{
    public \$value;
}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir);
            HierarchySymbolScanner::reset();

            $childSource = <<<TPHP
<?php

namespace {$ns};

class TypedChild extends LegacyBase
{
    public positive-int \$value;
}
TPHP;

            $crossPhp = Transpiler::transpile($childSource, $tmpDir . '/TypedChild.tphp');

            expect(substr_count($crossPhp, "\n"))->toBe(substr_count($childSource, "\n"))
                ->and($crossPhp)->toContain('/** @var positive-int */ public $value;')
                ->and($crossPhp)->not()->toContain('public int $value;')
                ->and($crossPhp)->not()->toContain('public mixed $value;')
            ;
        } finally {
            edgeRemoveDirRecursive($tmpDir);
        }
    });

    // Edge Case #2: Arrow callable return-type union/intersection precedence
    test('binds arrow callable return types across unions and intersections while preserving explicit outer unions', function () {
        $unionRet = edgeParseType('(int) => string|null');
        $intersectRet = edgeParseType('(int) => Countable&ArrayAccess');
        $curriedUnionRet = edgeParseType('(int) => (string) => positive-int|false');
        $outerUnion = edgeParseType('((int) => string)|null');
        $nullableArrow = edgeParseType('?(int) => string');
        $phpstanUnion = edgeParseType('Closure(int): string|null');

        expect($unionRet->phpDocType)->toBe('\Closure(int): (string|null)')
            ->and($unionRet->nativePhpType)->toBe('\Closure')
            ->and($intersectRet->phpDocType)->toBe('\Closure(int): (Countable&ArrayAccess)')
            ->and($intersectRet->nativePhpType)->toBe('\Closure')
            ->and($curriedUnionRet->phpDocType)->toBe('\Closure(int): \Closure(string): (positive-int|false)')
            ->and($curriedUnionRet->nativePhpType)->toBe('\Closure')
            ->and($outerUnion->phpDocType)->toBe('(\Closure(int): string)|null')
            ->and($outerUnion->nativePhpType)->toBe('\Closure|null')
            ->and($nullableArrow->phpDocType)->toBe('?\Closure(int): string')
            ->and($nullableArrow->nativePhpType)->toBe('?\Closure')
            ->and($phpstanUnion->phpDocType)->toBe('Closure(int): string|null')
            ->and($phpstanUnion->nativePhpType)->toBe('\Closure|null')
        ;
    });

    // Edge Case #3: Typed locals in braceless control-structure bodies
    test('transpiles typed locals inside braceless if/elseif/else/while/for/foreach statements', function () {
        $tphp = <<<'TPHP'
<?php

function run(bool $ok, bool $alt, array $items): void
{
    if ($ok)
        positive-int $a = 1;
    elseif ($alt)
        non-empty-string $b = 'hi';
    else
        positive-int $c = 2;

    while ($ok)
        positive-int $d = 3;

    foreach ($items as $item)
        positive-int $e = $item;

    for ($i = 0; $i < 1; $i++)
        positive-int $f = $i;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/Braceless.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @var positive-int $a */ $a = 1;')
            ->and($php)->toContain('/** @var non-empty-string $b */ $b = \'hi\';')
            ->and($php)->toContain('/** @var positive-int $c */ $c = 2;')
            ->and($php)->toContain('/** @var positive-int $d */ $d = 3;')
            ->and($php)->toContain('/** @var positive-int $e */ $e = $item;')
            ->and($php)->toContain('/** @var positive-int $f */ $f = $i;')
        ;
    });

    // Edge Case #4: PHP cast-assignment expressions must not be mistaken for typed locals
    test('leaves PHP cast-assignment expressions untouched while preserving real parenthesized typed locals', function () {
        $tphp = <<<'TPHP'
<?php

function casts(mixed $raw, object $obj): void
{
    (int) $a = $raw;
    (string) $b = $raw;
    (bool) $c = $raw;
    (array) $d = $raw;

    (int|string) $unionVar = 1;
    (Countable&ArrayAccess) $dnfVar = $obj;
    ((int) => string) $cbVar = fn (int $n): string => (string) $n;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/CastAssign.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('(int) $a = $raw;')
            ->and($php)->toContain('(string) $b = $raw;')
            ->and($php)->toContain('(bool) $c = $raw;')
            ->and($php)->toContain('(array) $d = $raw;')
            ->and($php)->not()->toContain('@var (int) $a')
            ->and($php)->not()->toContain('@var (string) $b')
            ->and($php)->toContain('/** @var (int|string) $unionVar */ $unionVar = 1;')
            ->and($php)->toContain('/** @var (Countable&ArrayAccess) $dnfVar */ $dnfVar = $obj;')
            ->and($php)->toContain('/** @var (\Closure(int): string) $cbVar */ $cbVar = fn (int $n): string => (string) $n;')
        ;
    });

    // Edge Case #6: Same-file forward-declared parent classes and interfaces
    test('resolves method parameter contravariance and property invariance when parent is declared later in the same file', function () {
        $tphp = <<<'TPHP'
<?php

namespace App\Forward;

class AdminUser extends User
{
    public int $value = 1;

    public function compareTo(User $other): int
    {
        return 2;
    }

    public function keepNative(User $friend): User
    {
        return $friend;
    }
}

class User implements Comparable<User>, MutableBox<int>
{
    public int $value = 0;

    public function compareTo(User $other): int
    {
        return 0;
    }
}

interface Comparable<T of Comparable<T>>
{
    public function compareTo(T $other): int;
}

interface MutableBox<T>
{
    public T $value { get; set; }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/ForwardParents.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(substr_count($php, '/** @param User $other */ public function compareTo(mixed $other): int'))->toBe(2)
            ->and($php)->toContain('public function keepNative(User $friend): User')
            ->and($php)->toContain('/** @var int */ public mixed $value = 1;')
            ->and($php)->toContain('/** @var int */ public mixed $value = 0;')
        ;
    });

    // Edge Case #7: SourceMap UTF-16 LSP position encoding alongside default UTF-8 byte columns
    test('maps multi-byte UTF-8 and surrogate-pair characters accurately in UTF-16 LSP mode', function () {
        // Line 2 has: `// café 🚀 ` before `function`
        //   `// caf` = 6 bytes / 6 UTF-16 units
        //   `é`      = 2 bytes / 1 UTF-16 unit
        //   ` `      = 1 byte  / 1 UTF-16 unit
        //   `🚀`     = 4 bytes / 2 UTF-16 units (surrogate pair)
        //   ` `      = 1 byte  / 1 UTF-16 unit
        //   Total before `/*` or `positive-int`: 14 bytes, 11 UTF-16 units
        $tphp = "<?php\n\n/* café 🚀 */ function id<T>(T \$x): T\n{\n    return \$x;\n}\n";

        $result = Lang::transpileWithMap($tphp, 'src/Unicode.tphp');
        $map = $result->sourceMap;

        $tphpLines = explode("\n", $tphp);
        $phpLines = explode("\n", $result->code);

        $srcVarByteCol = (int) strpos($tphpLines[2], '$x');
        $genVarByteCol = (int) strpos($phpLines[2], '$x)');

        $srcVarUtf16Col = \strlen((string) mb_convert_encoding(substr($tphpLines[2], 0, $srcVarByteCol), 'UTF-16LE', 'UTF-8')) / 2;
        $genVarUtf16Col = \strlen((string) mb_convert_encoding(substr($phpLines[2], 0, $genVarByteCol), 'UTF-16LE', 'UTF-8')) / 2;

        // Default byte-column mode stays backwards-compatible
        expect($map->toGeneratedPosition(2, $srcVarByteCol))->toBe(['line' => 2, 'column' => $genVarByteCol])
            ->and($map->toSourcePosition(2, $genVarByteCol))->toBe(['line' => 2, 'column' => $srcVarByteCol])
        ;

        // UTF-16 LSP mode translates surrogate pairs and BMP multibyte chars accurately
        expect($map->toGeneratedPosition(2, (int) $srcVarUtf16Col, utf16: true))
            ->toBe(['line' => 2, 'column' => (int) $genVarUtf16Col])
            ->and($map->toSourcePosition(2, (int) $genVarUtf16Col, utf16: true))
            ->toBe(['line' => 2, 'column' => (int) $srcVarUtf16Col])
        ;
    });

    // Edge Case #8: Multi-property declarations with defaults (untyped & mixed/template)
    test('handles multi-property declarations with initializers across untyped and generic mixed overrides', function () {
        $sameFile = <<<'TPHP'
<?php

class MultiUntypedParent
{
    public $first = 1, $second = [1, 2], $third;
}

class MultiUntypedChild extends MultiUntypedParent
{
    public positive-int $first;
    public positive-int $second;
    public non-empty-string $third;
}

class MultiMixedParent<T>
{
    public mixed $a = null, $b = null;
    public ?T $c = null, $d = null;
}

class MultiMixedChild extends MultiMixedParent<int>
{
    public int $a = 1;
    public int $b = 2;
    public int $c = 3;
    public int $d = 4;
}
TPHP;

        $php = Transpiler::transpile($sameFile, 'src/MultiProps.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($sameFile, "\n"))
            ->and($php)->toContain('/** @var positive-int */ public $first;')
            ->and($php)->toContain('/** @var positive-int */ public $second;')
            ->and($php)->toContain('/** @var non-empty-string */ public $third;')
            ->and($php)->toContain('/** @var int */ public mixed $a = 1;')
            ->and($php)->toContain('/** @var int */ public mixed $b = 2;')
            ->and($php)->toContain('/** @var int */ public mixed $c = 3;')
            ->and($php)->toContain('/** @var int */ public mixed $d = 4;')
        ;

        // Also verify forward-declared multi-property parent
        $forwardFile = <<<'TPHP'
<?php

class ForwardMultiChild extends ForwardMultiParent
{
    public positive-int $alpha;
    public non-empty-string $beta;
}

class ForwardMultiParent
{
    public $alpha = 10, $beta;
}
TPHP;

        $forwardPhp = Transpiler::transpile($forwardFile, 'src/ForwardMulti.tphp');

        expect(substr_count($forwardPhp, "\n"))->toBe(substr_count($forwardFile, "\n"))
            ->and($forwardPhp)->toContain('/** @var positive-int */ public $alpha;')
            ->and($forwardPhp)->toContain('/** @var non-empty-string */ public $beta;')
        ;
    });
});
