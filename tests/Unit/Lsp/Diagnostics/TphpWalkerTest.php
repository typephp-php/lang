<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\TphpWalker;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;

/**
 * Minimal concrete walker recording every lifecycle hook for isolated `TphpWalker` testing.
 */
final class RecordingTphpWalker extends TphpWalker
{
    /**
     * @var list<string>
     */
    public array $events = [];

    public static function record(string $source): self
    {
        $walker = new self($source, 'test.tphp');
        $walker->scanBlock(stopAtCloseBrace: false);

        return $walker;
    }

    /**
     * @return array{line: int, column: int}
     */
    public function mapOffset(int $offset): array
    {
        return $this->offsetToUtf16Position($offset);
    }

    protected function skipTrivia(): void
    {
        while (! $this->stream->eof()) {
            $tok = $this->stream->current();
            if ($tok === null || ! TokenStream::isTrivia($tok)) {
                return;
            }
            if ($tok->id === \T_DOC_COMMENT) {
                $this->events[] = 'doc:' . trim($tok->text);
            }
            $this->stream->advance();
        }
    }

    protected function onNamespaceDeclaration(string $namespace): void
    {
        $this->events[] = 'ns:' . $namespace;
    }

    protected function onBracedNamespaceExit(): void
    {
        $this->events[] = 'ns_exit';
    }

    protected function onFileUse(): bool
    {
        while (! $this->stream->eof() && $this->stream->currentText() !== ';') {
            $this->stream->advance();
        }
        if ($this->stream->currentText() === ';') {
            $this->stream->advance();
        }
        $this->events[] = 'file_use';

        return true;
    }

    protected function onEnterClassLike(string $name, ?PhpToken $precedingDoc): void
    {
        $this->events[] = 'enter_class:' . $name . ($precedingDoc !== null ? ':doc' : '');
    }

    protected function onClassLikeParent(bool $isExtends, string $rawParentName): void
    {
        $this->events[] = ($isExtends ? 'extends:' : 'implements:') . $rawParentName;
    }

    protected function onClassLikeBodyOpened(bool $isNonEmpty): void
    {
        $this->events[] = 'class_body:' . ($isNonEmpty ? 'non_empty' : 'empty');
    }

    protected function onExitClassLike(): void
    {
        $this->events[] = 'exit_class';
    }

    protected function onEnterAnonymousClass(): void
    {
        $this->events[] = 'enter_anon';
    }

    protected function onExitAnonymousClass(): void
    {
        $this->events[] = 'exit_anon';
    }

    protected function onEnterCallable(bool $isStatic, ?PhpToken $precedingDoc): void
    {
        $this->events[] = 'enter_callable:' . ($isStatic ? 'static' : 'instance');
    }

    protected function onExitCallable(): void
    {
        $this->events[] = 'exit_callable';
    }

    protected function onTemplateEntriesCommitted(string $ownerKind, array $entries): void
    {
        $names = array_map(static fn (array $e): string => $e['name'], $entries);
        $this->events[] = 'tpl:' . $ownerKind . ':' . implode(',', $names);
    }

    protected function onEnterTypeAlias(string $aliasName, array $entries): void
    {
        $names = array_map(static fn (array $e): string => $e['name'], $entries);
        $this->events[] = 'enter_alias:' . $aliasName . ($names !== [] ? '<' . implode(',', $names) . '>' : '');
    }

    protected function onExitTypeAlias(): void
    {
        $this->events[] = 'exit_alias';
    }

    protected function onImportTypeNames(array $localNames): void
    {
        $this->events[] = 'import_type:' . implode(',', $localNames);
    }

    protected function onTypeExpression(TypeExpression $expr): void
    {
        $this->events[] = 'type:' . $expr->phpDocType;
    }

    protected function onGenericArgs(
        string $context,
        ?string $rawTarget,
        ?string $memberName,
        array $phpDocArgs,
        int $genStart,
        int $genEnd,
    ): void {
        $target = ($rawTarget ?? '') . ($memberName !== null ? '::' . $memberName : '');
        $this->events[] = 'gen:' . $context . ':' . $target . '<' . implode(', ', $phpDocArgs) . '>';
    }

    protected function onMutatesGenericArgs(bool $isStatic, array $phpDocArgs, int $genStart, int $genEnd): void
    {
        $this->events[] = 'mutates_gen:' . ($isStatic ? 'static' : 'instance') . '<' . implode(', ', $phpDocArgs) . '>';
    }

    protected function onMutatesType(?TypeExpression $expr): void
    {
        $this->events[] = 'mutates_type:' . ($expr !== null ? $expr->phpDocType : 'null');
    }
}

describe('TphpWalker (Shared LSP Recursive-Descent Walker)', function () {
    test('walks namespaces, imports, classlikes, templates, traits, properties, hooks, methods, mutates, aliases, and anonymous classes', function () {
        $tphp = <<<'TPHP'
<?php

namespace Demo {
    use App\Base;

    class EmptyMarker<T> {}

    /** Class doc */
    class Box<covariant T of Animal = Dog> extends Base<T> implements Countable
    {
        use LogTrait<T>;

        type Pair<A, B = A> = array{0: A, 1: B};
        import type { UserId, UserRow as Row } from UserTypes;

        public const positive-int LIMIT = 10;
        public list<T> $items = [];

        public $hooked {
            set(non-empty-string $v) {
                positive-int $n = 1;
                $this->hooked = $v;
            }
        }

        public function transition<R>(T $x): R mutates <'ready'>
        {
            return new #[MyAttr] class(new Box<int>(1)) extends Base<R> {};
        }

        public function altMutate(): void mutates self<'done'> {}
    }
}
TPHP;

        $walker = RecordingTphpWalker::record($tphp);

        expect($walker->events)->toContain('ns:Demo')
            ->and($walker->events)->toContain('file_use')
            ->and($walker->events)->toContain('enter_class:EmptyMarker')
            ->and($walker->events)->toContain('tpl:classlike:T')
            ->and($walker->events)->toContain('class_body:empty')
            ->and($walker->events)->toContain('enter_class:Box:doc')
            ->and($walker->events)->toContain('extends:Base')
            ->and($walker->events)->toContain('gen:classlike:Base<T>')
            ->and($walker->events)->toContain('implements:Countable')
            ->and($walker->events)->toContain('class_body:non_empty')
            ->and($walker->events)->toContain('gen:trait_use:LogTrait<T>')
            ->and($walker->events)->toContain('enter_alias:Pair<A,B>')
            ->and($walker->events)->toContain('type:array{0: A, 1: B}')
            ->and($walker->events)->toContain('exit_alias')
            ->and($walker->events)->toContain('import_type:UserId,Row')
            ->and($walker->events)->toContain('type:positive-int')
            ->and($walker->events)->toContain('type:list<T>')
            ->and($walker->events)->toContain('type:non-empty-string')
            ->and($walker->events)->toContain('tpl:callable:R')
            ->and($walker->events)->toContain('mutates_gen:instance<\'ready\'>')
            ->and($walker->events)->toContain('enter_anon')
            ->and($walker->events)->toContain('gen:new:Box<int>')
            ->and($walker->events)->toContain('gen:classlike:Base<R>')
            ->and($walker->events)->toContain('exit_anon')
            ->and($walker->events)->toContain('mutates_type:self<\'done\'>')
            ->and($walker->events)->toContain('ns_exit')
        ;
    });

    test('walks shorthand generic arrows, call-site generics, braceless/switch typed locals, and ignores casts, turbofish, and comparisons', function () {
        $tphp = <<<'TPHP'
<?php

function demo(mixed $raw, bool $flag, object $obj): void
{
    $a = <T>(T $x): T => $x;
    $b = static <U>(U $y): Box<U> => new Box<U>($y);
    $cmp = ($raw < B && $flag > ($obj));

    (int) $castAssign = $raw;
    if ($flag)
        positive-int $braceless = 1;

    switch ($raw) {
        case $flag ? 1 : 2:
            non-empty-string $afterTernary = 'ok';
            break;
    }

    int $u1, $u2;

    /** @var string $raw */
    Cls::make<int>(1);
    $obj->map<string>($a);
    $obj?->map<bool>($b);
    helper<float>(1.5);
    Cls::<int>(1);
}
TPHP;

        $walker = RecordingTphpWalker::record($tphp);

        expect($walker->events)->toContain('tpl:callable:T')
            ->and($walker->events)->toContain('tpl:callable:U')
            ->and($walker->events)->toContain('gen:new:Box<U>')
            ->and($walker->events)->toContain('type:positive-int')
            ->and($walker->events)->toContain('type:non-empty-string')
            ->and($walker->events)->toContain('type:int')
            ->and($walker->events)->toContain('doc:/** @var string $raw */')
            ->and($walker->events)->toContain('gen:static_call:Cls::make<int>')
            ->and($walker->events)->toContain('gen:member_call:::map<string>')
            ->and($walker->events)->toContain('gen:member_call:::map<bool>')
            ->and($walker->events)->toContain('gen:direct_call:helper<float>')
            ->and($walker->events)->not()->toContain('type:(int)')
            ->and($walker->events)->not()->toContain('gen:static_call:Cls::<int>')
        ;
    });

    test('offsetToUtf16Position maps ASCII, multi-byte UTF-8, surrogate-pair emoji, and out-of-bounds offsets accurately', function () {
        $src = "<?php\n// café 🚀 \$x\nreturn 1;\n";
        $walker = RecordingTphpWalker::record($src);

        $varOffset = (int) strpos($src, '$x');
        $retOffset = (int) strpos($src, 'return');

        expect($walker->mapOffset($varOffset))->toBe(['line' => 1, 'column' => 11])
            ->and($walker->mapOffset($retOffset))->toBe(['line' => 2, 'column' => 0])
            ->and($walker->mapOffset(-5))->toBe(['line' => 0, 'column' => 0])
            ->and($walker->mapOffset(999999))->toBe(['line' => 3, 'column' => 0])
        ;
    });
});
