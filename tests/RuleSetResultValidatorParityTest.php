<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentRule;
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

    expect(resultValidatorState($ruleSet->check($data)->validator()))
        ->toBe(resultValidatorState($laravel));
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

/**
 * What a validator gives when code runs it again.
 *
 * @return array<string, mixed>
 */
function rerunOutcome(BaseValidator $validator): array
{
    try {
        $passes = $validator->passes();
    } catch (Throwable $throwable) {
        return ['exception' => $throwable::class];
    }

    return ['passes' => $passes, 'errors' => $validator->errors()->toArray(), 'validated' => $passes ? $validator->validated() : null];
}

it('runs all rules again when code runs the validator of a check that passed, as Laravel does', function (Closure $change): void {
    $runs = 0;
    $rules = [
        'size' => 'numeric|max:5000000',
        'items' => 'array',
        'items.*.name' => ['string', static function () use (&$runs): void {
            $runs++;
        }],
        'items.*.type' => 'string',
        'items.*.extra' => 'exclude_unless:items.*.type,keep|integer',
    ];
    $data = ['size' => '1e5', 'items' => [['name' => 'a', 'type' => 'keep', 'extra' => 1], ['name' => 'b', 'type' => 'drop', 'extra' => 'x']]];
    $laravel = Validator::make($data, $rules);
    $laravel->passes();
    $change($laravel);
    $runs = 0;
    $laravelOutcome = rerunOutcome($laravel);
    $laravelRuns = $runs;

    $validator = RuleSet::from($rules)->check($data)->validator();
    assert($validator instanceof BaseValidator);
    $change($validator);
    $runs = 0;

    expect(rerunOutcome($validator))->toBe($laravelOutcome)
        ->and($runs)->toBe($laravelRuns);
})->with([
    'without a change' => [static fn (BaseValidator $validator): BaseValidator => $validator],
    'after a new exponent check' => [static fn (BaseValidator $validator): BaseValidator => $validator->ensureExponentWithinAllowedRangeUsing(static fn (int $scale): bool => $scale <= 2)],
    'after a new after hook' => [static fn (BaseValidator $validator): BaseValidator => $validator->after(static function (BaseValidator $validator): void {
        $validator->errors()->add('size', 'The size is too big.');
    })],
]);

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

it('gives the validator of a result the names of the rules, until code replaces them', function (int $size): void {
    $result = static function () use ($size): BaseValidator {
        $validator = RuleSet::from(['items' => FluentRule::array()->each([
            'size' => FluentRule::integer('The size')->max(5),
            'first_name' => FluentRule::string()->nullable(),
        ])])->check(['items' => [['size' => $size]]])->validator();
        assert($validator instanceof BaseValidator);

        return $validator;
    };

    $renamed = $result()->setAttributeNames(['items.*.first_name' => 'name']);
    $renamed->addFailure('items.0.size', 'Integer');

    expect($result()->getDisplayableAttribute('items.0.size'))->toBe('The size')
        ->and($result()->getDisplayableAttribute('items.0.first_name'))->toBe('items.0.first_name')
        ->and($renamed->errors()->get('items.0.size'))->toContain('The items.0.size field must be an integer.');
})->with(['a pass' => [3], 'a failure' => [9]]);
