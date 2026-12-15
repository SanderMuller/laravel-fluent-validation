<?php declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\RuleSet;

/**
 * The errors of an entry point. Laravel caches the wildcard pattern of each
 * attribute and the values of each `distinct` rule on the validator, and the
 * package reuses its validators for the items.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @param  array<string, string>  $attributes
 * @return array<array-key, mixed>
 */
function laravelPropertiesErrors(string $entryPoint, array $rules, array $data, array $attributes = []): array
{
    return match ($entryPoint) {
        'laravel' => Validator::make($data, $rules, [], $attributes)->errors()->toArray(),
        'rule set' => RuleSet::from($rules)->check($data, [], $attributes)->errors()->toArray(),
        'form request' => (static function () use ($rules, $data): array {
            try {
                createFormRequest($rules, $data)->validateResolved();
            } catch (ValidationException $validationException) {
                return $validationException->errors();
            }

            return [];
        })(),
        'fluent validator' => (new class ($data, $rules, [], $attributes) extends FluentValidator {})->errors()->toArray(),
        default => throw new InvalidArgumentException($entryPoint),
    };
}

it('validates distinct values and the names of nested wildcard attributes like Laravel over many items', function (string $entryPoint): void {
    $rules = [
        'items' => 'required|array',
        'items.*.code' => 'required|string|distinct:ignore_case',
        'items.*.tags' => 'array',
        'items.*.tags.*' => 'string|distinct:strict',
        'items.*.tags.*.name' => 'string',
    ];
    $data = ['items' => [
        ['code' => 'a', 'tags' => ['x', 'y']],
        ['code' => 'b', 'tags' => ['x', 'x', 'z']],
        ['code' => 'A', 'tags' => []],
        ['code' => 'c', 'tags' => ['1', 1, 'w', 'w']],
    ]];
    $attributes = $entryPoint === 'form request' ? [] : ['items.*.tags.*' => 'tag', 'items.*.code' => 'code'];

    $laravel = laravelPropertiesErrors('laravel', $rules, $data, $attributes);

    expect(array_keys($laravel))->toBe(['items.0.code', 'items.2.code', 'items.0.tags.0', 'items.1.tags.0', 'items.1.tags.1', 'items.3.tags.1', 'items.3.tags.2', 'items.3.tags.3'])
        ->and(laravelPropertiesErrors($entryPoint, $rules, $data, $attributes))->toBe($laravel);
})->with([
    'rule set',
    'form request',
    'fluent validator',
]);

it('reads the values of an in_array rule when Laravel does, also when an exclusion removes them between two rules', function (string $entryPoint): void {
    // Laravel 13.x keeps the values that the first in_array rule read. Before that, each rule read the data again.
    $rules = [
        'off' => 'boolean',
        'first' => 'in_array:allowed.*',
        'allowed' => 'exclude_if:off,true|array',
        'allowed.*' => 'string',
        'items' => 'array',
        'items.*.pick' => 'in_array:allowed.*',
    ];
    $data = ['off' => true, 'first' => 'a', 'allowed' => ['a', 'b'], 'items' => [['pick' => 'a'], ['pick' => 'z']]];
    $keepsValues = property_exists(BaseValidator::class, 'inArrayValueGroups');

    $laravel = laravelPropertiesErrors('laravel', $rules, $data);

    expect(array_keys($laravel))->toBe($keepsValues ? ['items.1.pick'] : ['items.0.pick', 'items.1.pick'])
        ->and(laravelPropertiesErrors($entryPoint, $rules, $data))->toBe($laravel);
})->with([
    'rule set',
    'form request',
    'fluent validator',
]);

it('compares the types of an in_array value as Laravel does', function (string $entryPoint): void {
    $rules = ['allowed' => 'array', 'items' => 'array', 'items.*' => 'in_array:allowed.*'];
    $data = ['allowed' => [1, '2', null, true, 1.5], 'items' => [1, '1', 2, '2', '', 0, '1.5', 'x']];

    expect(laravelPropertiesErrors($entryPoint, $rules, $data))->toBe(laravelPropertiesErrors('laravel', $rules, $data));
})->with([
    'rule set',
    'form request',
    'fluent validator',
]);

it('fakes the DNS lookups of the email and active_url rules as Laravel does', function (string $entryPoint): void {
    if (! (new ReflectionClass(BaseValidator::class))->hasMethod('fakeDnsLookups')) {
        $this->markTestSkipped('Laravel fakes DNS lookups since 13.x.');
    }

    $rules = ['site' => 'active_url', 'items' => 'array', 'items.*.email' => 'email:rfc,dns'];
    $data = ['site' => 'https://no-such-host.example-fake-tld', 'items' => [['email' => 'a@example.com'], ['email' => 'b@256.1.1.1']]];
    Validator::fakeDnsLookups();

    try {
        $laravel = laravelPropertiesErrors('laravel', $rules, $data);
        $errors = laravelPropertiesErrors($entryPoint, $rules, $data);
    } finally {
        Validator::fakeDnsLookups(false);
    }

    expect($laravel)->not->toHaveKey('site')
        ->and($errors)->toBe($laravel);
})->with([
    'rule set',
    'form request',
    'fluent validator',
]);
