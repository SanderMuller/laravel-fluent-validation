<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

/**
 * The errors, or else the validated data, of Laravel's validator.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return array<array-key, mixed>
 */
function ruleObjectNativeResult(array $rules, array $data): array
{
    $validator = validator($data, RuleSet::compile(RuleSet::from($rules)->flattenRules()));

    return $validator->fails() ? $validator->errors()->toArray() : $validator->validated();
}

/**
 * Rule objects with a field name, for `items.*.code`.
 *
 * @return array<string, Closure(): mixed>
 */
function ruleObjectsThatNameAField(): array
{
    $objects = [
        'numeric()->same() of a top-level field' => static fn (): array => ['nullable', Rule::numeric()->same('limit')],
        'date()->before() of a top-level field' => static fn (): array => [Rule::date()->before('start')],
        'a custom object that Laravel reads as a string' => static fn (): array => [new class implements Stringable {
            public function __toString(): string
            {
                return 'missing_with:flag';
            }
        }],
    ];

    // Laravel 12 and the first releases of Laravel 13 do not have these rules.
    if (! interface_exists(ParameterizedRule::class)) {
        return $objects;
    }

    return [
        ...$objects,
        'requiredWith() of a top-level field' => static fn (): array => [Rule::requiredWith('flag')],
        'requiredWith() of a field of the item' => static fn (): array => [Rule::requiredWith('items.*.type')],
        'requiredWith() without a list' => static fn (): object => Rule::requiredWith('flag'),
        'requiredWith() in a fluent rule' => static fn (): object => FluentRule::field()->rule(Rule::requiredWith('flag')),
        'missingIf() with a boolean value' => static fn (): array => [Rule::missingIf('flag', true)],
        'excludeWith() of a top-level field' => static fn (): array => [Rule::excludeWith('flag'), 'integer'],
        'excludeWithout() after a rule that can fail' => static fn (): array => ['integer', Rule::excludeWithout('none')],
        'inArray() of a top-level list' => static fn (): array => [Rule::inArray('codes.*')],
        'a custom parameterized rule' => static fn (): array => [new class implements ParameterizedRule {
            /** @return list<string> */
            public function toArray(): array
            {
                return ['required_with', 'flag'];
            }

            public function __toString(): string
            {
                return 'required_with:flag';
            }
        }],
    ];
}

it('reads the field that a rule object on an item field names as Laravel does', function (string $object): void {
    $rules = static fn (): array => [
        'flag' => 'boolean',
        'items' => 'array',
        'items.*.type' => 'string',
        'items.*.code' => ruleObjectsThatNameAField()[$object](),
    ];
    $top = ['flag' => true, 'limit' => 5, 'start' => '2024-06-01', 'codes' => ['x']];

    foreach ([[], ['code' => 'x'], ['code' => 5], ['code' => '2024-05-01']] as $code) {
        $data = [...$top, 'items' => [['type' => 'a', ...$code], ['type' => 'b', ...$code]]];
        $native = ruleObjectNativeResult($rules(), $data);
        $result = RuleSet::from($rules())->check($data);
        $prepared = RuleSet::from($rules())->prepare($data);
        $preparedValidator = validator($data, $prepared->rules, $prepared->messages, $prepared->attributes);
        $request = createFormRequest($rules(), $data);

        try {
            $request->validateResolved();
            $requestResult = $request->validated();
        } catch (ValidationException $validationException) {
            $requestResult = $validationException->errors();
        }

        expect($result->fails() ? $result->errors()->toArray() : $result->validated())->toBe($native)
            ->and($requestResult)->toBe($native)
            ->and($preparedValidator->errors()->toArray())->toBe(validator($data, RuleSet::compile($rules()))->errors()->toArray());
    }
})->with(array_keys(ruleObjectsThatNameAField()));

it('compares the items for distinct in a tuple or a rule object', function (Closure $rule): void {
    $result = RuleSet::from(['items.*.code' => [$rule()]])->check(['items' => [['code' => 'a'], ['code' => 'a']]]);

    expect($result->errors()->keys())->toBe(['items.0.code', 'items.1.code']);
})->with([
    'a tuple' => [static fn (): array => ['distinct']],
    ...(interface_exists(ParameterizedRule::class) ? ['Rule::distinct()' => [static fn (): object => Rule::distinct()]] : []),
]);

/**
 * The errors of Laravel, a rule set and a form request for the same rules.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return array{native: array<array-key, mixed>, ruleSet: array<array-key, mixed>, request: array<array-key, mixed>}
 */
function ruleObjectErrors(array $rules, array $data): array
{
    $requestErrors = [];

    try {
        createFormRequest($rules, $data)->validateResolved();
    } catch (ValidationException $validationException) {
        $requestErrors = $validationException->errors();
    }

    return [
        'native' => validator($data, $rules)->errors()->toArray(),
        'ruleSet' => RuleSet::from($rules)->check($data)->errors()->toArray(),
        'request' => $requestErrors,
    ];
}

it('stops after a failed requiredWith() as Laravel does', function (string $field, string $attribute): void {
    $errors = ruleObjectErrors(['flag' => 'boolean', $field => [Rule::requiredWith('flag'), Rule::requiredWith('limit')]], ['flag' => true, 'limit' => 1, 'items' => [['type' => 'a']]]);

    expect($errors['native'])->toBe([$attribute => ['The ' . $attribute . ' field is required when flag is present.']])
        ->and($errors['ruleSet'])->toBe($errors['native'])
        ->and($errors['request'])->toBe($errors['native']);
})->with([
    'a top-level field' => ['code', 'code'],
    'an item field' => ['items.*.code', 'items.0.code'],
])->skip(! interface_exists(ParameterizedRule::class), 'Laravel 12 may not have this rule.');

it('reads the boolean rule of a field that another rule names', function (Closure $rule): void {
    $errors = ruleObjectErrors(['flag' => 'boolean', 'code' => $rule()], ['flag' => 1, 'code' => 'x']);

    expect($errors['native'])->toHaveKey('code')
        ->and($errors['ruleSet'])->toBe($errors['native'])
        ->and($errors['request'])->toBe($errors['native']);
})->with([
    'in a string rule after a rule object' => [static fn (): array => [Rule::requiredIf(false), 'accepted_if:flag,true']],
    'in Rule::when()' => [static fn (): array => [Rule::when(true, 'accepted_if:flag,true')]],
    ...(interface_exists(ParameterizedRule::class) ? ['in Rule::acceptedIf()' => [static fn (): array => [Rule::acceptedIf('flag', true)]]] : []),
]);

it('keeps the rules of two items apart when each item drops another rule tuple', function (): void {
    $errors = ruleObjectErrors([
        'items.*.kind' => 'nullable',
        'items.*.code' => [['required_if', 'items.*.type', 'a'], ['required_without', 'items.*.code'], ['prohibited_if_accepted', 'items.*.kind']],
    ], ['items' => [['kind' => null, 'type' => 'a', 'code' => 'a'], ['kind' => true, 'type' => 5, 'code' => 5], ['kind' => 1, 'type' => true, 'code' => null]]]);

    expect($errors['native'])->toHaveKeys(['items.1.code', 'items.2.code'])
        ->and($errors['ruleSet'])->toBe($errors['native']);
});
