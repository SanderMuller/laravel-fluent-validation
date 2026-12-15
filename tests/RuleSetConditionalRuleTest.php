<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

/**
 * @return array<string, Closure(): array<string, mixed>>
 */
function ruleSetsWithAConditionalRule(): array
{
    $items = ['items' => 'array', 'items.*.name' => 'string'];

    return [
        'on an item field' => static fn (): array => [...$items, 'items.*.code' => [Rule::when(true, 'string')]],
        'with default rules' => static fn (): array => [...$items, 'items.*.code' => [Rule::when(false, 'integer', 'string')]],
        'without rules for the condition' => static fn (): array => [...$items, 'items.*.code' => [Rule::when(false, 'integer')]],
        'without a list' => static fn (): array => [...$items, 'items.*.code' => Rule::when(true, 'string|max:9')],
        'in a fluent rule' => static fn (): array => ['items' => FluentRule::array()->each(['name' => FluentRule::string(), 'code' => FluentRule::string()->rule(Rule::when(true, 'max:9'))])],
        'on a nested item field' => static fn (): array => [...$items, 'items.*.parts.*.id' => [Rule::when(true, 'integer')]],
        'on the item itself' => static fn (): array => ['items' => 'array', 'items.*' => [Rule::when(true, 'array')], 'items.*.name' => 'string'],
        'on the list' => static fn (): array => ['items' => [Rule::when(true, 'array')], 'items.*.name' => 'string'],
        'on a top-level field' => static fn (): array => [...$items, 'flag' => [Rule::when(true, 'boolean')]],
        'that excludes' => static fn (): array => [...$items, 'items.*.code' => [Rule::when(true, 'exclude')]],
        'with a closure that reads a top-level field' => static fn (): array => [...$items, 'items.*.code' => [Rule::when(static fn (Fluent $input): bool => $input->get('flag') === true, 'required')]],
        'with a closure that gives the rules' => static fn (): array => [...$items, 'items.*.code' => [Rule::when(true, static fn (Fluent $input): array => $input->get('flag') === true ? ['required'] : [])]],
        'that names a top-level field' => static fn (): array => [...$items, 'items.*.code' => [Rule::when(true, 'same:code')]],
        'that names a field of the item' => static fn (): array => [...$items, 'items.*.code' => [Rule::when(true, 'same:items.*.name')]],
        'that compares the items' => static fn (): array => [...$items, 'items.*.kind' => [Rule::when(true, 'distinct')]],
    ];
}

/**
 * The errors, or else the validated data, of a rule set and of a form request.
 *
 * @param  Closure(): array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return array{array<array-key, mixed>, array<array-key, mixed>}
 */
function conditionalRuleResults(Closure $rules, array $data): array
{
    $result = RuleSet::from($rules())->check($data);
    $request = createFormRequest($rules(), $data);

    try {
        $request->validateResolved();
        $requestResult = $request->validated();
    } catch (ValidationException $validationException) {
        $requestResult = $validationException->errors();
    }

    return [$result->fails() ? $result->errors()->toArray() : $result->validated(), $requestResult];
}

it('validates a rule set with Rule::when() as Laravel does', function (string $case): void {
    $rules = ruleSetsWithAConditionalRule()[$case];
    $data = ['flag' => true, 'code' => 'x', 'items' => [
        ['name' => 'a', 'code' => 'x', 'kind' => 'k', 'parts' => [['id' => 1, 'unknown' => 1]], 'unknown' => 1],
        ['name' => 'b', 'kind' => 'k', 'unknown' => 2],
    ]];
    $native = validator($data, RuleSet::compile(RuleSet::from($rules())->flattenRules()));
    $expected = $native->fails() ? $native->errors()->toArray() : $native->validated();

    expect(conditionalRuleResults($rules, $data))->toBe([$expected, $expected]);
})->with(array_keys(ruleSetsWithAConditionalRule()));

it('evaluates Rule::when() again for other data', function (): void {
    $ruleSet = RuleSet::from(['items.*.code' => [Rule::when(static fn (Fluent $input): bool => $input->get('flag') === true, 'required', 'string')]]);

    expect($ruleSet->check(['flag' => true, 'items' => [['name' => 'a']]])->fails())->toBeTrue()
        ->and($ruleSet->check(['flag' => false, 'items' => [['name' => 'a']]])->fails())->toBeFalse()
        ->and($ruleSet->check(['flag' => true, 'items' => [['name' => 'a']]])->fails())->toBeTrue();
});

it('leaves out the item keys that no rule validates when another rule cannot be read per item', function (string $field, mixed $rule): void {
    $data = ['a.b' => 'x', 'items' => [['name' => 'a', 'code' => 'c', 'unknown' => 1]]];
    $rules = ['items' => 'array', 'items.*.name' => 'string', $field => $rule];

    expect(RuleSet::from($rules)->validate($data))->toEqual(validator($data, $rules)->validate());
})->with([
    'a key with an escaped dot' => ['a\.b', 'string'],
    'nested rules on an item field' => ['items.*.code', Rule::forEach(static fn (): array => ['string'])],
]);

it('gives a data-aware rule in Rule::when() all data of a form request', function (): void {
    $rule = new class implements DataAwareRule, ValidationRule {
        /** @var array<array-key, mixed> */
        private array $data = [];

        /** @param  array<array-key, mixed>  $data */
        public function setData(array $data): static
        {
            $this->data = $data;

            return $this;
        }

        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            if (($this->data['locked'] ?? false) === true) {
                $fail('The :attribute is locked.');
            }
        }
    };

    expect(static fn () => createFormRequest(['items.*.code' => [Rule::when(true, [$rule])]], ['locked' => true, 'items' => [['code' => 'a']]])->validateResolved())
        ->toThrow(ValidationException::class);
});

it('runs a rule object that comes before a string exclude rule', function (mixed $rule): void {
    assertEntryPointParity(
        ['items' => 'array', 'items.*.kind' => 'string', 'items.*.code' => [$rule, 'exclude_if:items.*.kind,a']],
        ['items' => [['kind' => 'a', 'code' => null], ['kind' => 'b', 'code' => 'x']]],
        passes: false,
    );
})->with([
    'Rule::requiredIf()' => [Rule::requiredIf(true)],
    'a tuple' => [['required_with', 'items.*.kind']],
]);
