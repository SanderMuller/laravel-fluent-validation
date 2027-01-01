<?php declare(strict_types=1);

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Laravel calls a closure from a file without strict types, so PHP converts
// the value to the type of the parameter: '5' becomes 5 for an int.
// =========================================================================

/** @return array<string, Closure> */
function typedClosures(): array
{
    return [
        'int' => static function (string $attribute, int $value, Closure $fail): void {
            if ($value === 9) {
                $fail('The :attribute is nine.');
            }
        },
        'string' => static function (string $attribute, string $value, Closure $fail): void {
            if ($value === '9') {
                $fail('The :attribute is nine.');
            }
        },
    ];
}

it('converts the value for a closure with a typed parameter, as Laravel does', function (string $type, string|int|bool $value, bool $passes): void {
    $rule = static fn (): array => ['bail', 'required', typedClosures()[$type]];

    assertEntryPointParity(static fn (): array => ['id' => $rule()], ['id' => $value], $passes);
    assertEntryPointParity(static fn (): array => ['ids.*' => $rule()], ['ids' => [$value]], $passes);
    assertEntryPointParity(static fn (): array => ['items.*.id' => $rule()], ['items' => [['id' => $value], ['id' => $value]]], $passes);
})->with([
    'numeric string for an int' => ['int', '5', true],
    'numeric string for an int that fails' => ['int', '9', false],
    'bool for an int' => ['int', true, true],
    'int for a string' => ['string', 5, true],
    'int for a string that fails' => ['string', 9, false],
]);

it('converts the value for a typed closure on a fluent rule', function (): void {
    $rule = FluentRule::integer()->bail()->required()->rule(typedClosures()['int']);

    expect(RuleSet::from(['id' => $rule])->validate(['id' => '5']))->toBe(['id' => '5'])
        ->and(RuleSet::from(['ids' => FluentRule::array()->each($rule)])->validate(['ids' => ['5']]))->toBe(['ids' => ['5']])
        ->and(RuleSet::from(['ids' => FluentRule::array()->each($rule)])->check(['ids' => ['9']])->errors()->toArray())->toBe(['ids.0' => ['The ids.0 is nine.']]);
});

it('throws for a value that PHP cannot convert, as Laravel does', function (string $field, array $data): void {
    $rules = [$field => ['required', typedClosures()['int']]];

    expect(static fn (): array => validator($data, $rules)->validate())->toThrow(TypeError::class)
        ->and(static fn (): array => RuleSet::from($rules)->validate(stringKeyed($data)))->toThrow(TypeError::class);
})->with([
    'top level' => ['id', ['id' => 'abc']],
    'list item' => ['ids.*', ['ids' => ['abc']]],
]);

it('converts the value for a typed closure when code validates again', function (string $field, array $data): void {
    try {
        RuleSet::from([$field => ['required', typedClosures()['int']]])->validate(stringKeyed($data));
    } catch (ValidationException $validationException) {
        $validator = $validationException->validator;
    }

    expect(isset($validator) && ! $validator->passes())->toBeTrue()
        ->and(isset($validator) && ! $validator->passes())->toBeTrue();
})->with([
    'top level' => ['id', ['id' => '9']],
    'list item' => ['ids.*', ['ids' => ['9']]],
]);

it('converts the value for a typed Rule::forEach() closure, as Laravel does', function (Closure $closure, string|int $value, bool $passes): void {
    assertEntryPointParity(static fn (): array => ['ids.*' => Rule::forEach($closure)], ['ids' => [$value]], $passes);
})->with([
    'numeric string for an int' => [static fn (int $value, string $attribute): array => ['numeric', 'max:' . ($value + 1)], '5', true],
    'numeric string for an int that fails' => [static fn (int $value, string $attribute): array => ['numeric', 'max:' . ($value - 1)], '5', false],
    'int for a string' => [static fn (string $value, string $attribute): array => ['in:' . $value], 5, true],
]);
