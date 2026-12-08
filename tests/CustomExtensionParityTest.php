<?php declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

/**
 * The factory adds the names of `Validator::extendImplicit()` and
 * `Validator::extendDependent()` rules to each validator it makes. The package
 * builds its own validators from a validator of the factory, so they must take
 * those names too.
 *
 * @param  Closure(): array<string, mixed>  $makeRules
 * @param  array<string, mixed>  $data
 * @return array<array-key, mixed>
 */
function customExtensionErrors(string $entryPoint, Closure $makeRules, array $data): array
{
    $rules = $makeRules();

    try {
        match ($entryPoint) {
            'form request' => createFormRequest($rules, $data)->validateResolved(),
            'rule set' => RuleSet::from($rules)->validate($data),
            default => throw new InvalidArgumentException($entryPoint),
        };
    } catch (ValidationException $validationException) {
        return $validationException->errors();
    }

    return [];
}

it('runs a custom implicit rule on an absent field like Laravel', function (Closure $rules, string $entryPoint): void {
    Validator::extendImplicit('always_fails', static fn (): bool => false, 'The :attribute always fails.');

    $native = Validator::make(['name' => 'x', 'items' => [['name' => 'x']]], [
        'name' => ['required', 'string'],
        'note' => ['always_fails'],
        'items' => ['required', 'array'],
        'items.*.name' => ['required', 'string'],
        'items.*.note' => ['always_fails'],
    ])->errors()->toArray();

    expect($native)->toBe(['note' => ['The note always fails.'], 'items.0.note' => ['The items.0.note always fails.']])
        ->and(customExtensionErrors($entryPoint, $rules, ['name' => 'x', 'items' => [['name' => 'x']]]))->toBe($native);
})->with([
    'string rules' => [static fn (): array => [
        'name' => 'required|string',
        'note' => 'always_fails',
        'items' => 'required|array',
        'items.*.name' => 'required|string',
        'items.*.note' => 'always_fails',
    ]],
    'each()' => [static fn (): array => [
        'name' => FluentRule::string()->required(),
        'note' => FluentRule::field()->rule('always_fails'),
        'items' => FluentRule::array()->required()->each([
            'name' => FluentRule::string()->required(),
            'note' => FluentRule::field()->rule('always_fails'),
        ]),
    ]],
])->with(['form request', 'rule set']);

it('resolves the item reference of a custom dependent rule in a form request like Laravel', function (): void {
    Validator::extendDependent(
        'matches_sibling',
        static fn (string $attribute, mixed $value, array $parameters, BaseValidator $validator): bool => $validator->validateSame($attribute, $value, array_values(array_filter($parameters, is_string(...)))),
    );

    $rules = ['items' => 'required|array', 'items.*.other' => 'required|string', 'items.*.b' => 'matches_sibling:items.*.other'];
    $data = ['items' => [['other' => 'x', 'b' => 'x'], ['other' => 'x', 'b' => 'y']]];

    expect(Validator::make($data, $rules)->errors()->keys())->toBe(['items.1.b'])
        ->and(array_keys(customExtensionErrors('form request', static fn (): array => $rules, $data)))->toBe(['items.1.b']);
});
