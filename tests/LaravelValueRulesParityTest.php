<?php declare(strict_types=1);

use Egulias\EmailValidator\Validation\RFCValidation;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FastCheck\LaravelValueRules;
use SanderMuller\FluentValidation\FastCheckCompiler;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// The rules whose fast check calls Laravel's own method, and the size rules
// without a type rule. Each value must give the result of native Laravel.
// =========================================================================

/** @return list<mixed> */
function laravelRuleValues(): array
{
    return [
        null, '', ' ', "\0", "a\n", 'a', 'A', 'abc', 'ABC', 'a,b', 'é', 'É', 'abcd', "\xff\xfe",
        0, 1, 2, 3, 5, 10, 15, 123, 1234, -5, 1.0, 1.5, 1.25, 1.255, 2.5, INF, NAN, PHP_INT_MAX,
        '0', '1', '3', '5', '05', '15', '99', '123', '-5', '1.0', '1.5', '1.25', '1.250', '+1.25', '.5', '5.', '1e1', ' 5', "5\n", '1e1001',
        true, false, [], [1], ['1', '2'], [1, 2, 3], ['a,b'], ['x' => 1], ['x' => null, 'y' => 2], [1 => 'a'], [[]], [null], new stdClass(),
        '{}', '[1', '"a"', 'null', '#fff', '#FFFF', '#ggg', '1.2.3.4', '1.2.3.256', '::1', '00:11:22:33:44:55', '00-11-22-33-44-55', '0011.2233.4455', 'UTC', 'Europe/Amsterdam', 'europe/amsterdam', 'Mars/Base',
        'jan@example.com', 'jan@localhost', 'jan@@example.com', 'jän@example.com', '"jan doe"@example.com', 'jan.@example.com',
        'http://example.com', 'https://example.com/a?b=1#c', 'ftp://example.com', 'HTTP://example.com', '//example.com',
    ];
}

/** @return list<string> */
function laravelValueRuleStrings(): array
{
    return [
        'ascii', 'boolean:strict', 'contains:1', 'contains:1,2', 'contains:"a,b"', 'decimal:2', 'decimal:0,2', 'doesnt_contain:1', 'doesnt_end_with:c,5', 'doesnt_start_with:a,5',
        'email:rfc', 'email:strict', 'email:rfc,spoof', 'email:filter', 'email:filter_unicode', 'encoding:UTF-8', 'ends_with:c,5', 'hex_color', 'ipv4', 'ipv6', 'json', 'list',
        'lowercase', 'mac_address', 'max_digits:2', 'min_digits:2', 'multiple_of:5', 'multiple_of:0.5', 'multiple_of:0', 'numeric:strict', 'required_array_keys:x', 'required_array_keys:x,y',
        'starts_with:a,5', 'timezone', 'timezone:Europe', 'timezone:all', 'timezone:per_country,NL', 'uppercase', 'url:http,https', 'url:ftp',
        'min:2', 'max:3', 'size:3', 'size:0', 'size:1.5', 'between:1,3', 'min:1|max:3',
        'string|size:3', 'numeric|size:3', 'integer|size:5', 'array|size:3', 'size:3|max:2', 'numeric|size:1.5|min:1',
        'decimal:0,2|max:3', 'max:3|decimal:0,2', 'decimal:2|size:1.25', 'numeric:strict|max:3', 'numeric:strict|size:3', 'numeric|decimal:0,2|between:1,3', 'list|size:3',
        'string|starts_with:a|max:3', 'string|lowercase|min:3', 'array|list|contains:1', 'string|json|max:4',
    ];
}

it('checks a value of a list, a form and a nested field like native', function (string $rule): void {
    foreach (['', 'required|', 'nullable|', 'sometimes|'] as $presence) {
        foreach (laravelRuleValues() as $value) {
            $rules = $presence . $rule;

            assertColumnParity(['items' => 'required|array', 'items.*.a' => $rules], ['items' => [['a' => $value], ['b' => 1]]]);
            assertColumnParity(['a' => $rules, 'b.c' => explode('|', $rules)], ['a' => $value, 'b' => ['c' => $value, 'other' => 1]]);
        }
    }
})->with(laravelValueRuleStrings());

/** @return array<array-key, mixed> */
function failedRulesOrValidated(FormRequest $request): array
{
    try {
        return validatedFormRequestData($request);
    } catch (ValidationException $validationException) {
        return $validationException->validator->failed();
    }
}

it('checks a value in a form request like native', function (string $rule): void {
    foreach (laravelRuleValues() as $value) {
        $rules = ['a' => $rule, 'items.*.a' => 'required|' . $rule];
        $data = ['a' => $value, 'items' => [['a' => $value]]];

        foreach (['createFormRequest', 'createFullPathFormRequest'] as $make) {
            $request = $make($rules, $data);
            $native = validator($data, $rules);

            expect(columnOutcome(static fn (): array => failedRulesOrValidated($request)))
                ->toBe(columnOutcome(static fn (): array => $native->fails() ? $native->failed() : $native->validated()));
        }
    }
})->with(laravelValueRuleStrings());

it('has a fast check that accepts a valid value and leaves an invalid one to Laravel', function (string $rule, mixed $valid, mixed $invalid): void {
    if (! method_exists(Validator::class, 'validate' . Str::studly(explode(':', $rule)[0]))) {
        test()->markTestSkipped('This Laravel version does not have the rule.');
    }

    $check = FastCheckCompiler::compile('required|' . $rule);

    expect($check)->toBeInstanceOf(Closure::class)
        ->and($check instanceof Closure && $check($valid))->toBeTrue()
        ->and($check instanceof Closure && $check($invalid))->toBeFalse();
})->with([
    ['ascii', 'a', 'é'], ['boolean:strict', true, 'x'], ['contains:1,2', [1, 2, 3], [1]], ['decimal:0,2', '1.25', '1.255'], ['doesnt_contain:1', [2], [1]],
    ['doesnt_end_with:c', 'ab', 'abc'], ['doesnt_start_with:a', 'b', 'a'], ['email:rfc,spoof', 'jan@example.com', 'jan'], 'encoding' => ['encoding:UTF-8', 'é', "\xff"], ['ends_with:c', 'abc', 'ab'],
    ['hex_color', '#fff', '#ggg'], ['ipv4', '1.2.3.4', '::1'], ['ipv6', '::1', '1.2.3.4'], ['json', '{}', '{'], ['list', [1], ['a' => 1]], ['lowercase', 'a', 'A'],
    ['mac_address', '00:11:22:33:44:55', '00'], ['max_digits:2', '12', '123'], ['min_digits:2', '12', '1'], ['multiple_of:5', 15, 16], ['numeric:strict', 1.5, 'x'],
    ['required_array_keys:x', ['x' => 1], ['y' => 1]], ['starts_with:a', 'abc', 'b'], ['timezone', 'UTC', 'Mars/Base'], ['uppercase', 'A', 'a'], ['url:https', 'https://example.com', 'http://example.com'],
    ['size:3', 'abc', 'ab'], ['min:2', [1, 2], 'a'], ['between:1,3', 'ab', 'abcd'],
]);

it('leaves a rule to Laravel that needs the network, a class or a parameter', function (string $rule): void {
    expect(LaravelValueRules::check($rule))->toBeNull();
})->with(['email:rfc,dns', 'email:' . RFCValidation::class, 'email', 'starts_with', 'decimal', 'multiple_of', 'StartsWith:a', 'unknown:1', 'same:a']);

it('reports the exception of Laravel for a wrong parameter', function (string $rule): void {
    assertColumnParity(['items' => 'array', 'items.*.a' => $rule], ['items' => [['a' => '5']]]);
    assertColumnParity(['a' => $rule], ['a' => '5']);
})->with(['starts_with', 'decimal', 'multiple_of:x', 'encoding:none', 'timezone:none', 'timezone:per_country', 'size', 'size:x', 'max_digits']);

it('keeps the class of a custom validator that changes a rule', function (): void {
    Illuminate\Support\Facades\Validator::resolver(static fn (Translator $translator, array $data, array $rules, array $messages, array $attributes): Validator => new class ($translator, $data, $rules, $messages, $attributes) extends Validator {
        public function validateStartsWith($attribute, $value, $parameters): bool
        {
            return false;
        }
    });

    $rules = ['items' => 'array', 'items.*.a' => 'string|starts_with:a', 'b' => 'string|starts_with:a'];
    $data = ['items' => [['a' => 'abc']], 'b' => 'abc'];

    assertColumnParity($rules, $data);

    expect(array_keys(validationOutcome(static fn (): array => RuleSet::from($rules)->validate($data))))->toBe(['b', 'items.0.a'])
        ->and(array_keys(validationOutcome(static fn (): array => validatedFormRequestData(createFormRequest($rules, $data)))))->toBe(['b', 'items.0.a']);
});
