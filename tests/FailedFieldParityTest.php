<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Internal\ItemRuleCompiler;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\TestIntEnum;

// =========================================================================
// An item that fails a fast check goes to Laravel for its messages. With
// field-local rules, only the fields that failed go; a field that passed its
// fast check has no errors. Rules that read another field's rules keep all
// fields, so the errors stay the same as native.
// =========================================================================

final class NeedsQtyRulesRule implements ValidationRule, ValidatorAwareRule
{
    private Validator $validator;

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! isset($this->validator->getRules()['qty']) && ! isset($this->validator->getRules()['items.0.qty'])) {
            $fail('The :attribute needs the qty rules.');
        }
    }
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<mixed>  $items
 */
function assertFailedFieldParity(array $rules, array $items): void
{
    $data = ['items' => $items];

    expect(RuleSet::from($rules)->check($data)->errors()->keys())
        ->toBe(validator($data, $rules)->errors()->keys());
}

it('reports the same errors as native when some fields of an item fail', function (array $item): void {
    assertFailedFieldParity([
        'items.*.name' => 'required|string|max:5',
        'items.*.qty' => 'required|integer|min:1',
        'items.*.tag' => ['nullable', 'string', 'in:a,b'],
        'items.*.code' => 'required|string|regex:/^C-/',
    ], [['name' => 'ok', 'qty' => 1, 'tag' => 'a', 'code' => 'C-1'], $item]);
})->with([
    'one field fails' => [['name' => ['x'], 'qty' => 1, 'tag' => 'a', 'code' => 'C-1']],
    'two fields fail' => [['name' => 'too long', 'qty' => 0, 'tag' => 'a', 'code' => 'C-1']],
    'every field fails' => [['name' => 1, 'qty' => 'x', 'tag' => 'z', 'code' => 'D']],
    'fields absent' => [['tag' => 'a']],
]);

it('keeps the rules of a field that a dependent rule reads', function (): void {
    // after:start parses start with start's date_format. Without start's
    // rules, Laravel parses 01/12/2025 as 12 January and the end passes.
    assertFailedFieldParity([
        'items.*.name' => 'required|string',
        'items.*.start' => 'date_format:d/m/Y',
        'items.*.end' => 'date_format:Y-m-d|after:items.*.start',
    ], [['name' => ['x'], 'start' => '01/12/2025', 'end' => '2025-06-01']]);
});

it('gives Laravel the rules that a slow rule reads when the item passes its fast checks', function (): void {
    // The fast check passes start, and end's date_format comparison is slow.
    // Laravel must still parse start with start's date_format.
    assertFailedFieldParity([
        'items.*.start' => 'date_format:d/m/Y',
        'items.*.end' => 'date_format:Y-m-d|after:items.*.start',
    ], [['start' => '01/12/2025', 'end' => '2025-06-01']]);
});

it('keeps every field when a rule can read the validator', function (): void {
    assertFailedFieldParity([
        'items.*.name' => 'required|string',
        'items.*.qty' => 'required|integer',
        'items.*.v' => ['required', new NeedsQtyRulesRule()],
    ], [['name' => ['x'], 'qty' => 2, 'v' => 'a']]);
});

it('keeps every field for an item that passes its fast checks when a rule can read the validator', function (array $qtyRule): void {
    assertFailedFieldParity([
        'items.*.name' => 'required|string',
        'items.*.qty' => $qtyRule,
        'items.*.v' => ['required', new NeedsQtyRulesRule()],
    ], [['name' => 'x', 'qty' => 2, 'v' => 'a']]);
})->with([
    'a string rule' => [['required', 'integer']],
    'an enum rule' => [['required', Rule::enum(TestIntEnum::class)]],
]);

it('keeps every field for an item that passes its fast checks when a custom extension can read the validator', function (array|string $rule): void {
    ValidatorFacade::extend('needs_qty_rules', static fn (string $attribute, mixed $value, array $parameters, Validator $validator): bool => isset($validator->getRules()['qty']) || isset($validator->getRules()['items.0.qty']));

    assertFailedFieldParity([
        'items.*.name' => 'required|string',
        'items.*.qty' => 'required|integer',
        'items.*.v' => $rule,
    ], [['name' => 'x', 'qty' => 2, 'v' => 'a']]);
})->with([
    'in a rule string' => ['required|needs_qty_rules'],
    'beside a rule object of Laravel' => [['required', 'needs_qty_rules', Password::min(1)]],
]);

it('sends every field to Laravel beside an anonymous subclass of a rule of Laravel', function (): void {
    $rules = ['name' => 'required|string', 'other' => ['required', new class (8) extends Password {}]];

    expect(array_keys((new ItemRuleCompiler())->buildFastChecks($rules)[1]))->toBe(['name', 'other']);
});

it('gives a passing item beside a rule that reads the validator the result of Laravel', function (): void {
    $rules = [
        'items.*.type' => 'required|string',
        'items.*.qty' => 'required_if:items.*.type,a|integer',
        'items.*.v' => ['required', new NeedsQtyRulesRule()],
    ];
    $data = ['items' => [['type' => 'a', 'qty' => 2, 'v' => 'x', 'unknown' => 1], ['type' => 'b', 'v' => 'y'], ['type' => 'a', 'v' => 'z']]];
    $native = validator($data, $rules);
    $result = RuleSet::from($rules)->check($data);

    expect($result->errors()->toArray())->toBe($native->errors()->toArray());

    $passing = ['items' => array_slice($data['items'], 0, 2)];

    expect(RuleSet::from($rules)->check($passing)->validated())->toBe(validator($passing, $rules)->validated());
});

it('keeps the fast path for an item beside a validator-aware rule of Laravel or of this package', function (array $slowRule): void {
    [$checks, $slowRules] = (new ItemRuleCompiler())->buildFastChecks([
        'name' => 'required|string',
        'other' => $slowRule,
    ]);

    expect(array_keys($checks))->toBe(['name'])
        ->and(array_keys($slowRules))->toBe(['other']);
})->with([
    'a password rule of Laravel' => [['required', Password::min(8)]],
    'a fluent rule in a list' => [['required', FluentRule::string()]],
]);

it('reports the same errors as native for a failing item with conditional rules', function (array $item): void {
    assertFailedFieldParity([
        'items.*.type' => 'required|string|in:a,b',
        'items.*.flag' => 'nullable|boolean',
        'items.*.title' => 'nullable|string',
        'items.*.size' => ['exclude_unless:items.*.type,a', 'required', 'integer'],
        'items.*.url' => ['required_if:items.*.flag,true', 'nullable', 'string'],
        'items.*.end' => 'nullable|integer|gte:items.*.start',
        'items.*.start' => 'nullable|numeric',
    ], [['type' => 'a', 'size' => 1, 'flag' => false], $item]);
})->with([
    'title fails' => [['type' => 'a', 'size' => 1, 'title' => ['x']]],
    'title fails, flag as 1' => [['type' => 'b', 'flag' => '1', 'title' => ['x']]],
    'title fails, excluded size invalid' => [['type' => 'b', 'size' => 'x', 'title' => ['x']]],
    'size fails' => [['type' => 'a', 'size' => 'x']],
    'end below a numeric-string start' => [['type' => 'b', 'title' => ['x'], 'start' => '10', 'end' => 9]],
]);

it('writes the messages for the failed fields only', function (): void {
    $result = RuleSet::from([
        'items.*.name' => 'required|string',
        'items.*.qty' => 'required|integer',
    ])->check(['items' => [['name' => ['x'], 'qty' => 2]]]);

    expect($result->errors()->toArray())->toBe(['items.0.name' => ['The items.0.name field must be a string.']]);
});
