<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

function assertPrimaryInitFormatted(
    string $input,
    string $expected,
    ?FormatOptions $options = null,
    string $file = 'src/PrimaryInitFmt.tphp',
): void {
    $formatted = Formatter::format($input, $file, options: $options);

    expect($formatted)->toBe($expected)
        ->and(Formatter::format($formatted, $file, options: $options))->toBe($formatted)
        ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, $file)))->not()->toBeNull()
    ;
}

describe('Formatter & Sorters: Primary Constructor init {} Blocks', function () {
    test('1. formats init { same-line, collapses empty init {}, normalizes Allman init, preserves blank-line separation, and leaves public function init() Allman', function () {
        $dirty = <<<'TPHP'
<?php

final readonly class Email(non-empty-string $raw){
public non-empty-string $value;
/**
* Validates the email address.
*/
init
{
$normalized=strtolower(trim($raw));
if(!str_contains($normalized,'@')){
throw new \InvalidArgumentException('Invalid email');
}
$this->value=$normalized;
}
public function domain():string{
return explode('@',$this->value)[1];
}
}

final class EmptyInit(public positive-int $n){
init
{
}
public function ok():bool{return true;}
}

final class TightInit(
positive-int $id,
non-empty-string $rawName,
)extends BaseUser{
public string $tag;
init{
type LocalTag=non-empty-string;
LocalTag $clean=trim($rawName);
parent::__construct($id,$clean);
$this->tag=$clean;
return;
}
public function init():string{
return $this->tag;
}
}
TPHP;

        $expected = <<<'TPHP'
<?php

final readonly class Email(non-empty-string $raw)
{
    public non-empty-string $value;

    /**
     * Validates the email address.
     */
    init {
        $normalized = strtolower(trim($raw));
        if (! str_contains($normalized, '@')) {
            throw new \InvalidArgumentException('Invalid email');
        }
        $this->value = $normalized;
    }

    public function domain(): string
    {
        return explode('@', $this->value)[1];
    }
}

final class EmptyInit(public positive-int $n)
{
    init {}

    public function ok(): bool
    {
        return true;
    }
}

final class TightInit(
    positive-int $id,
    non-empty-string $rawName,
) extends BaseUser
{
    public string $tag;

    init {
        type LocalTag = non-empty-string;
        LocalTag $clean = trim($rawName);
        parent::__construct($id, $clean);
        $this->tag = $clean;

        return;
    }

    public function init(): string
    {
        return $this->tag;
    }
}

TPHP;

        assertPrimaryInitFormatted($dirty, $expected, file: 'src/InitBasicsFmt.tphp');
    });

    test('2. wraps long primary constructors and calls inside init {}, and respects blank_line_between_properties: false around init {}', function () {
        $dirty = <<<'TPHP'
<?php

final readonly class Order(positive-int $id, non-empty-string $rawCustomerName, public positive-int $minAmount, public positive-int $maxAmount)
{
    public non-empty-string $customerName;

    public positive-int $span;

    init {
        $this->customerName = $this->normalizeCustomerName($rawCustomerName, $id, $this->minAmount, $this->maxAmount, 'default-locale');
        $this->span = $this->maxAmount - $this->minAmount;
    }
}
TPHP;

        $expected = <<<'TPHP'
<?php

final readonly class Order(
    positive-int $id,
    non-empty-string $rawCustomerName,
    public positive-int $minAmount,
    public positive-int $maxAmount,
) {
    public non-empty-string $customerName;
    public positive-int $span;

    init {
        $this->customerName = $this->normalizeCustomerName(
            $rawCustomerName,
            $id,
            $this->minAmount,
            $this->maxAmount,
            'default-locale',
        );
        $this->span = $this->maxAmount - $this->minAmount;
    }
}

TPHP;

        $options = new FormatOptions(
            maxLineLength: 100,
            blankLineBetweenProperties: false,
        );

        assertPrimaryInitFormatted($dirty, $expected, $options, 'src/InitWrapFmt.tphp');
    });

    test('3. ClassMethodSorter sorts methods after init {}, treats init {} as a barrier, and sorts nested anonymous classes inside init {}', function () {
        $dirty = <<<'TPHP'
<?php

final class Service(public positive-int $id)
{
    public object $helper;

    private function beforePriv(): void {}

    public function beforePub(): void {}

    init {
        $this->helper = new class {
            private function innerPriv(): void {}

            public function innerPub(): void {}
        };
    }

    private function afterPriv(): void {}

    protected function afterProt(): void {}

    public function afterPub(): void {}
}
TPHP;

        $options = new FormatOptions(sortMethods: ['public', 'protected', 'private']);
        $formatted = Formatter::format($dirty, 'src/InitMethodSort.tphp', options: $options);

        expect((int) strpos($formatted, 'public function beforePub()'))
            ->toBeLessThan((int) strpos($formatted, 'private function beforePriv()'))
            ->and((int) strpos($formatted, 'private function beforePriv()'))
            ->toBeLessThan((int) strpos($formatted, 'init {'))
            ->and((int) strpos($formatted, 'public function innerPub()'))
            ->toBeLessThan((int) strpos($formatted, 'private function innerPriv()'))
            ->and((int) strpos($formatted, 'init {'))
            ->toBeLessThan((int) strpos($formatted, 'public function afterPub()'))
            ->and((int) strpos($formatted, 'public function afterPub()'))
            ->toBeLessThan((int) strpos($formatted, 'protected function afterProt()'))
            ->and((int) strpos($formatted, 'protected function afterProt()'))
            ->toBeLessThan((int) strpos($formatted, 'private function afterPriv()'))
            ->and(Formatter::format($formatted, 'src/InitMethodSort.tphp', options: $options))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/InitMethodSort.tphp')))->not()->toBeNull()
        ;
    });

    test('4. ClassPropertySorter sorts properties before and after init {}, treats init {} as a barrier, and preserves primary constructor param order', function () {
        $dirty = <<<'TPHP'
<?php

final class Account(
    private positive-int $internalId,
    public non-empty-string $code,
) {
    private int $beforePriv = 1;

    public int $beforePub = 2;

    init {
        $this->afterPub = $this->internalId;
    }

    private int $afterPriv = 3;

    protected int $afterProt = 4;

    public int $afterPub;
}
TPHP;

        $options = new FormatOptions(sortProperties: ['public', 'protected', 'private']);
        $formatted = Formatter::format($dirty, 'src/InitPropSort.tphp', options: $options);

        expect($formatted)->toContain("final class Account(\n    private positive-int \$internalId,\n    public non-empty-string \$code,\n) {")
            ->and((int) strpos($formatted, 'public int $beforePub = 2;'))
            ->toBeLessThan((int) strpos($formatted, 'private int $beforePriv = 1;'))
            ->and((int) strpos($formatted, 'private int $beforePriv = 1;'))
            ->toBeLessThan((int) strpos($formatted, 'init {'))
            ->and((int) strpos($formatted, 'init {'))
            ->toBeLessThan((int) strpos($formatted, 'public int $afterPub;'))
            ->and((int) strpos($formatted, 'public int $afterPub;'))
            ->toBeLessThan((int) strpos($formatted, 'protected int $afterProt = 4;'))
            ->and((int) strpos($formatted, 'protected int $afterProt = 4;'))
            ->toBeLessThan((int) strpos($formatted, 'private int $afterPriv = 3;'))
            ->and(Formatter::format($formatted, 'src/InitPropSort.tphp', options: $options))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/InitPropSort.tphp')))->not()->toBeNull()
        ;
    });
});
