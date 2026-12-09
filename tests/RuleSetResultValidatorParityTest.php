<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\RuleSet;

/**
 * What code reads from a validator after it ran.
 *
 * @return array<string, mixed>
 */
function resultValidatorState(ValidatorContract $validator): array
{
    assert($validator instanceof BaseValidator);

    try {
        $validated = $validator->validated();
    } catch (ValidationException) {
        $validated = 'fails';
    }

    return [
        'errors' => $validator->errors()->toArray(),
        'failed' => $validator->failed(),
        'invalid' => $validator->invalid(),
        'valid' => $validator->valid(),
        'rules' => $validator->getRules(),
        'data' => $validator->getData(),
        'validated' => $validated,
    ];
}

/**
 * The parts of the state that the validators of the package do not give as
 * Laravel does yet, also for form requests and FluentValidator. Laravel
 * removes the data of an excluded attribute after a pass, and with
 * stopOnFirstFailure it does not reach the exclude rules after the first
 * failure.
 *
 * @param  array<string, mixed>  $rules
 * @return array<string, true>
 */
function resultValidatorKnownGaps(array $rules, BaseValidator $laravel, bool $stopOnFirstFailure): array
{
    $excludes = str_contains((string) json_encode($rules), 'exclude_');

    return match (true) {
        $excludes && $laravel->messages()->isEmpty() => ['data' => true, 'valid' => true],
        $excludes && $stopOnFirstFailure => ['data' => true, 'rules' => true],
        default => [],
    };
}

/**
 * @return array<string, array{array<string, mixed>, array<string, mixed>}>
 */
function resultValidatorCases(): array
{
    return [
        'items fail' => [
            ['title' => 'required|string', 'items' => 'required|array', 'items.*.name' => 'required|string|max:3', 'items.*.qty' => 'integer|min:1'],
            ['title' => 't', 'items' => [['name' => 'ab', 'qty' => 1], ['name' => 'abcdef', 'qty' => 0], ['qty' => 'x']]],
        ],
        'top-level fields and items fail' => [
            ['title' => 'required|string', 'items' => 'required|array', 'items.*.name' => 'required|string|max:3'],
            ['title' => 5, 'items' => [['name' => 'ab'], ['name' => 'abcdef']]],
        ],
        'a required_if rule on an item fails' => [
            ['items' => 'array', 'items.*.type' => 'required|in:a,b', 'items.*.code' => 'required_if:items.*.type,a|string'],
            ['items' => [['type' => 'a'], ['type' => 'b'], ['type' => 'c', 'code' => 1]]],
        ],
        'an exclude rule removes an item field' => [
            ['items' => 'array', 'items.*.type' => 'required|string', 'items.*.extra' => 'exclude_unless:items.*.type,keep|required|integer'],
            ['items' => [['type' => 'keep', 'extra' => 'x'], ['type' => 'drop', 'extra' => 'x'], ['type' => 5]]],
        ],
        'a nested item fails' => [
            ['items' => 'array', 'items.*.tags' => 'array', 'items.*.tags.*' => 'string|max:2'],
            ['items' => [['tags' => ['ab', 'abc']], ['tags' => [1]]]],
        ],
        'items of scalars fail' => [
            ['codes' => 'array', 'codes.*' => 'integer|min:1'],
            ['codes' => [1, 0, 'x']],
        ],
        'items fail next to a key with a dot' => [
            ['items' => 'array', 'items.*.x' => 'integer'],
            ['a.b' => 1, 'items' => [['x' => 'a'], ['x' => 2]]],
        ],
        'only top-level rules fail' => [
            ['title' => 'required|string', 'count' => 'integer'],
            ['title' => 5, 'count' => 'x', 'extra' => 1],
        ],
        'items pass' => [
            ['title' => 'required|string', 'items' => 'required|array', 'items.*.name' => 'required|string|max:3'],
            ['title' => 't', 'items' => [['name' => 'ab', 'other' => 1]], 'extra' => 1],
        ],
        'items pass after an exclude rule' => [
            ['items' => 'array', 'items.*.type' => 'required|string', 'items.*.extra' => 'exclude_unless:items.*.type,keep|required|integer'],
            ['items' => [['type' => 'keep', 'extra' => 1], ['type' => 'drop', 'extra' => 'x']]],
        ],
        'only top-level rules pass' => [
            ['title' => 'required|string', 'count' => 'integer'],
            ['title' => 't', 'count' => 1, 'extra' => 1],
        ],
    ];
}

it('gives the validator of Laravel from a check of a rule set', function (string $case, bool $stopOnFirstFailure): void {
    [$rules, $data] = resultValidatorCases()[$case];
    $laravel = Validator::make($data, $rules)->stopOnFirstFailure($stopOnFirstFailure);
    $laravel->passes();

    $ruleSet = RuleSet::from($rules);

    if ($stopOnFirstFailure) {
        $ruleSet->stopOnFirstFailure();
    }

    $gaps = resultValidatorKnownGaps($rules, $laravel, $stopOnFirstFailure);

    expect(array_diff_key(resultValidatorState($ruleSet->check($data)->validator()), $gaps))
        ->toBe(array_diff_key(resultValidatorState($laravel), $gaps));
})->with(array_keys(resultValidatorCases()))->with([
    'all errors' => false,
    'stop on first failure' => true,
]);

it('throws the validator of Laravel from a rule set', function (string $case): void {
    [$rules, $data] = resultValidatorCases()[$case];
    $laravel = Validator::make($data, $rules);

    if ($laravel->passes()) {
        expect(RuleSet::from($rules)->validate($data))->toBe($laravel->validated());

        return;
    }

    try {
        RuleSet::from($rules)->validate($data);
        $state = 'passed';
    } catch (ValidationException $validationException) {
        $state = resultValidatorState($validationException->validator);
    }

    expect($state)->toBe(resultValidatorState($laravel));
})->with(array_keys(resultValidatorCases()));

final class ShoutedRuleValidator extends BaseValidator
{
    public function validateShouted(string $attribute, mixed $value): bool
    {
        return is_string($value) && strtoupper($value) === $value;
    }
}

it('gives the validator of the class of a custom resolver from a check that passes', function (): void {
    Validator::resolver(static fn (Translator $translator, array $data, array $rules, array $messages, array $attributes): BaseValidator => new ShoutedRuleValidator($translator, $data, $rules, $messages, $attributes));
    $rules = ['items' => 'array', 'items.*.name' => 'required|shouted'];
    $data = ['items' => [['name' => 'AB'], ['name' => 'CD']]];
    $laravel = Validator::make($data, $rules);
    $laravel->passes();

    $validator = RuleSet::from($rules)->check($data)->validator();
    assert($validator instanceof BaseValidator);
    $validator->getRules();

    expect($validator->passes())->toBeTrue()
        ->and(resultValidatorState($validator))->toBe(resultValidatorState($laravel));
});
