<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Formatter\EditorConfigReader;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Formatter\LineWrapper;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function lwTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('Formatter: max_line_length Wrapping & .editorconfig Support', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('splits long parameter lists and call/new argument lists PER-CS 3.1 style with trailing commas while protecting generics, comparisons, and non-call keywords', function () {
        $src = <<<'TPHP'
<?php

class SearchService
{
    public function search(non-empty-string $query, list<Category> $categories, positive-int $page, 'name:asc'|null $sortBy = null): list<Post> {}

    public function handle(array<string, int> $filters, int<1, 100> $limit, non-empty-string $cursor, bool $includeArchived = false): array
    {
        $result = $this->executeSearch($query, $filters, $limit, $cursor, $includeArchived, $extraFlagOne, $extraFlagTwo);
        $obj = new SearchQuery($query, $filters, $limit, $cursor, $includeArchived, $extraFlagOne, $extraFlagTwo, $extraFlagThree);
        $cmp = $this->compare($alpha < $beta, $gamma > $delta, $epsilonVeryLongName, $zetaVeryLongName, $etaVeryLongName);

        return $result;
    }
}
TPHP;

        $formatted = Formatter::format($src, 'src/SearchService.tphp', options: new FormatOptions(maxLineLength: 120));

        expect($formatted)->toContain(<<<'TPHP'
    public function search(
        non-empty-string $query,
        list<Category> $categories,
        positive-int $page,
        'name:asc'|null $sortBy = null,
    ): list<Post> {}
TPHP)
            ->and($formatted)->toContain(<<<'TPHP'
    public function handle(
        array<string, int> $filters,
        int<1, 100> $limit,
        non-empty-string $cursor,
        bool $includeArchived = false,
    ): array {
TPHP)
            ->and($formatted)->toContain(<<<'TPHP'
        $result = $this->executeSearch(
            $query,
            $filters,
            $limit,
            $cursor,
            $includeArchived,
            $extraFlagOne,
            $extraFlagTwo,
        );
TPHP)
            ->and($formatted)->toContain(<<<'TPHP'
        $obj = new SearchQuery(
            $query,
            $filters,
            $limit,
            $cursor,
            $includeArchived,
            $extraFlagOne,
            $extraFlagTwo,
            $extraFlagThree,
        );
TPHP)
            ->and($formatted)->toContain("\$alpha < \$beta,\n            \$gamma > \$delta,")
            ->and(Formatter::format($formatted, 'src/SearchService.tphp', options: new FormatOptions(maxLineLength: 120)))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/SearchService.tphp')))->not()->toBeNull()
        ;

        $off = Formatter::format($src, 'src/SearchService.tphp', options: new FormatOptions(maxLineLength: false));
        expect($off)->toContain("public function search(non-empty-string \$query, list<Category> \$categories, positive-int \$page, 'name:asc'|null \$sortBy = null): list<Post> {}");

        $fcc = "<?php\n\$veryLongVariableNameForFirstClassCallable = \$someVeryLongServiceInstanceName->someVeryLongMethodNameThatExceedsTheLimit(...);\n";
        expect(LineWrapper::wrap($fcc, 60, '    '))->toBe($fcc);
    });

    test('wraps nested long calls across multiple passes and preserves if/match/while conditions and comments', function () {
        $src = <<<'TPHP'
<?php

$x = $this->outer($this->inner($alphaLong, $betaLong, $gammaLong, $deltaLong), $epsilonLong, $zetaLong, $etaLong);
if ($veryLongConditionOne && $veryLongConditionTwo && $veryLongConditionThree && $veryLongConditionFour) {
    $a = 1;
}
$kept = foo(/* inline note */ $alphaLong, $betaLong, $gammaLong, $deltaLong, $epsilonLong, $zetaLong);
TPHP;

        $formatted = Formatter::format($src, 'src/NestedWrap.tphp', options: new FormatOptions(maxLineLength: 60));

        expect($formatted)->toContain("\$x = \$this->outer(\n    \$this->inner(\n        \$alphaLong,")
            ->and($formatted)->toContain('if ($veryLongConditionOne && $veryLongConditionTwo && $veryLongConditionThree && $veryLongConditionFour) {')
            ->and($formatted)->toContain('foo(/* inline note */ $alphaLong, $betaLong, $gammaLong, $deltaLong, $epsilonLong, $zetaLong);')
            ->and(Formatter::format($formatted, 'src/NestedWrap.tphp', options: new FormatOptions(maxLineLength: 60)))->toBe($formatted)
        ;
    });

    test('EditorConfigReader parses root=true, hierarchy, globs, tab_width, and max_line_length=off accurately', function () {
        $rootDir = lwTempDir('tphp-ec');

        try {
            mkdir($rootDir . '/sub/deep', 0777, true);
            file_put_contents($rootDir . '/.editorconfig', <<<'INI'
root = true

[*]
indent_style = space
indent_size = 4
max_line_length = 120

[*.{php,tphp}]
indent_size = 2
max_line_length = 80
INI);

            file_put_contents($rootDir . '/sub/.editorconfig', <<<'INI'
[*.tphp]
indent_style = tab
indent_size = tab
tab_width = 4
max_line_length = off
INI);

            expect(EditorConfigReader::forFile($rootDir . '/App.tphp'))->toBe([
                'use_tabs' => false,
                'indent_size' => 2,
                'max_line_length' => 80,
            ]);

            expect(EditorConfigReader::forFile($rootDir . '/sub/deep/Child.tphp'))->toBe([
                'use_tabs' => true,
                'indent_size' => 4,
                'max_line_length' => false,
            ]);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($rootDir);
        }

        $noRootDir = lwTempDir('tphp-ec-noroot');

        try {
            file_put_contents($noRootDir . '/.editorconfig', "[*.tphp]\nindent_size = 3\n");
            expect(EditorConfigReader::forFile($noRootDir . '/Item.tphp')['indent_size'] ?? null)->toBe(3);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($noRootDir);
        }
    });

    test('tphp fmt applies .editorconfig with proper precedence (CLI > typephp.php > .editorconfig > defaults) and invalidates cache on .editorconfig edits', function () {
        $tmpDir = lwTempDir('tphp-ec-cli');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/.editorconfig', <<<'INI'
root = true

[*.{php,tphp}]
indent_style = space
indent_size = 2
max_line_length = 60
INI);

            $file = $tmpDir . '/src/Demo.tphp';
            file_put_contents($file, "<?php\n\nfunction search(non-empty-string \$query, list<int> \$items): void {}\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**']]);

            expect(CommandRunner::run(['fmt', '--no-progress'], $out, $err))->toBe(0);
            $afterEc = (string) file_get_contents($file);

            expect($afterEc)->toContain("function search(\n  non-empty-string \$query,\n  list<int> \$items,\n): void {}");

            expect(CommandRunner::run(['fmt', '--no-progress', '--tab-size=4'], $out, $err))->toBe(0);
            $afterCli = (string) file_get_contents($file);
            expect($afterCli)->toContain("function search(\n    non-empty-string \$query,\n    list<int> \$items,\n): void {}");

            file_put_contents($file, "<?php\n\nfunction search(non-empty-string \$query, list<int> \$items): void {}\n");
            Lang::setConfig([
                'paths' => ['src/**'],
                'fmt' => ['max_line_length' => false],
            ]);
            expect(CommandRunner::run(['fmt', '--no-progress'], $out, $err))->toBe(0);
            expect((string) file_get_contents($file))->toContain('function search(non-empty-string $query, list<int> $items): void {}');

            Lang::reset();
            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**']]);
            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(1);

            $callFile = $tmpDir . '/src/ShortCall.tphp';
            file_put_contents($callFile, "<?php\n\n\$x = computeSomething(\$alpha, \$beta, \$gamma);\n");
            expect(CommandRunner::run(['fmt', '--no-progress'], $out, $err))->toBe(0)
                ->and(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0)
            ;

            file_put_contents($tmpDir . '/.editorconfig', <<<'INI'
root = true

[*.{php,tphp}]
indent_style = space
indent_size = 2
max_line_length = 40
INI);
            touch($tmpDir . '/.editorconfig', time() + 10);

            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(1);
        } finally {
            fclose($out);
            fclose($err);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('enforces multiline_semicolon modes (same_line default, new_line for chained calls, and preserve) while protecting comments', function () {
        $withNewlineSemi = <<<'TPHP'
<?php

$this->actingAs($employee, 'web')
    ->get('/settings/account')
    ->assertInertia(
        fn(Assert $page) => $page
            ->component('settings/Account')
    )
;

$this->foo()
    // keep comment safe
;
TPHP;

        $sameLine = Formatter::format($withNewlineSemi, 'src/Semi.tphp');
        expect($sameLine)->toContain("            ->component('settings/Account')\n    );")
            ->and($sameLine)->toContain("// keep comment safe\n;")
            ->and(Formatter::format($sameLine, 'src/Semi.tphp'))->toBe($sameLine)
        ;

        $withSameLineSemi = <<<'TPHP'
<?php

$this->actingAs($employee, 'web')
    ->get('/settings/account')
    ->assertInertia(
        fn(Assert $page) => $page
            ->component('settings/Account')
    );

$single = $this->foo()->bar();
$plain = [
    1,
    2,
];
TPHP;

        $newLineOpts = new FormatOptions(multilineSemicolon: 'new_line');
        $newLine = Formatter::format($withSameLineSemi, 'src/SemiNewLine.tphp', options: $newLineOpts);
        expect($newLine)->toContain("    )\n;")
            ->and($newLine)->toContain('$single = $this->foo()->bar();')
            ->and($newLine)->toContain("    2,\n];")
            ->and(Formatter::format($newLine, 'src/SemiNewLine.tphp', options: $newLineOpts))->toBe($newLine)
        ;

        $preserveOpts = new FormatOptions(multilineSemicolon: 'preserve');
        expect(Formatter::format($withNewlineSemi, 'src/Semi.tphp', options: $preserveOpts))->toContain("    )\n;")
            ->and(Formatter::format($withSameLineSemi, 'src/SemiNewLine.tphp', options: $preserveOpts))->toContain('    );')
        ;

        expect((new FormatOptions(multilineSemicolon: 'same_line'))->cacheHash())
            ->not()->toBe($newLineOpts->cacheHash())
        ;
    });

    test('does not split calls inside array literals, fluent method chains, or ending before max_line_length, and wraps closure use (...) per PER-CS 3.1', function () {
        $request = <<<'TPHP'
<?php

namespace App\Http\Requests\Api\User;

use App\Enums\UserRole;
use App\Models\User;
use App\Rules\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function rules(): array<string, mixed>
    {
        User $actor = $this->user();
        User $target = $this->route('user');

        $chain = Rule::unique('users', 'username')->whereNull('deleted_at')->where('tenant_id', $actor->id)->ignore($target->id);
        $commented = foo($actor, $target); // keep this short call untouched even though the trailing comment exceeds 120 chars

        $cb = function (int $x) use (&$veryLongCaptureOne, $veryLongCaptureTwo, $veryLongCaptureThree, $veryLongCaptureFour): string
        {
            return (string) $x;
        };

        return [
            'username' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('users', 'username')->whereNull('deleted_at')->ignore($target->id)],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')->whereNull('deleted_at')->ignore($target->id)],
            'phone_number' => ['sometimes', 'required', 'string', 'max:30', new PhoneNumber()],
            'legacy' => array('a', 'b', 'c', Rule::unique('users', 'legacy')->whereNull('deleted_at')->ignore($target->id)),
            'handler' => function (non-empty-string $firstArg, list<UserRole> $secondArg, positive-int $thirdArg, bool $fourthArg = false): void {},
        ];
    }
}
TPHP;

        $formatted = Formatter::format($request, 'app/Http/Requests/Api/User/UpdateUserRequest.tphp');

        expect($formatted)->toContain("        \$chain = Rule::unique('users', 'username')->whereNull('deleted_at')->where('tenant_id', \$actor->id)->ignore(\$target->id);")
            ->and($formatted)->toContain('        $commented = foo($actor, $target); // keep this short call untouched even though the trailing comment exceeds 120 chars')
            ->and($formatted)->toContain("            'username' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('users', 'username')->whereNull('deleted_at')->ignore(\$target->id)],")
            ->and($formatted)->toContain("            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')->whereNull('deleted_at')->ignore(\$target->id)],")
            ->and($formatted)->toContain("            'legacy' => array('a', 'b', 'c', Rule::unique('users', 'legacy')->whereNull('deleted_at')->ignore(\$target->id)),")
            ->and($formatted)->toContain(<<<'TPHP'
        $cb = function (int $x) use (
            &$veryLongCaptureOne,
            $veryLongCaptureTwo,
            $veryLongCaptureThree,
            $veryLongCaptureFour,
        ): string {
TPHP)
            ->and($formatted)->toContain(<<<'TPHP'
            'handler' => function (
                non-empty-string $firstArg,
                list<UserRole> $secondArg,
                positive-int $thirdArg,
                bool $fourthArg = false,
            ): void {},
TPHP)
            ->and(Formatter::format($formatted, 'app/Http/Requests/Api/User/UpdateUserRequest.tphp'))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'app/Http/Requests/Api/User/UpdateUserRequest.tphp')))->not()->toBeNull()
        ;
    });
});
