<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as LaravelValidator;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;

/**
 * Rules with a closure that the case gets, with data that passes and data that fails.
 *
 * @return array<string, array{Closure(Closure(): bool): array<string, mixed>, array<string, mixed>, array<string, mixed>}>
 */
function rulesWithAConditionalRule(): array
{
    $items = ['items' => [['a' => 'x'], ['a' => 'y']]];
    $failingItems = ['items' => [['a' => 'x'], ['a' => 'yyyy']]];

    return [
        'Rule::when() on a top-level field' => [static fn (Closure $closure): array => ['code' => Rule::when($closure, ['integer']), 'items.*.a' => 'max:3'], ['code' => 1, ...$items], ['code' => 'x', ...$items]],
        'Rule::when() on an item field' => [static fn (Closure $closure): array => ['items.*.a' => Rule::when($closure, ['max:3'])], $items, $failingItems],
        'Rule::when() in the rule list of an item field' => [static fn (Closure $closure): array => ['items.*.a' => ['string', Rule::when($closure, ['max:3'])]], $items, $failingItems],
        'Rule::when() that Rule::forEach() gives' => [static fn (Closure $closure): array => ['items.*.a' => Rule::forEach(static fn (): array => [Rule::when($closure, ['max:3'])])], $items, $failingItems],
        'Rule::when() next to an exclude rule that RuleSet cannot read per item' => [static fn (Closure $closure): array => ['items.*' => ['string', Rule::when($closure, ['nullable'])], 'items.*.b' => ['exclude_unless:items.*.b,b', 'integer']], ['items' => [['b' => 'b']]], ['items' => [['b' => ['v' => 'ab']]]]],
        'Rule::when() that gives its rules with a closure' => [static fn (Closure $closure): array => ['items.*.a' => Rule::when(true, static fn (): array => $closure() ? ['max:3'] : [])], $items, $failingItems],
    ];
}

/**
 * @return array<string, array{Closure(Closure(): bool): array<string, mixed>, array<string, mixed>, array<string, mixed>}>
 */
function rulesWithAConditionalRuleObject(): array
{
    $items = ['items' => [['a' => 'x'], ['a' => 'y']]];
    // The engine of a form request stops at the item that fails.
    $failingItems = ['items' => [['a' => 'x'], ['a' => 'yyyy'], ['a' => 'z']]];

    return [
        'Rule::requiredIf() on a top-level field' => [static fn (Closure $closure): array => ['code' => [Rule::requiredIf($closure), 'integer'], 'items.*.a' => 'max:3'], ['code' => 1, ...$items], ['code' => 'x', ...$items]],
        'Rule::requiredIf() on an item field' => [static fn (Closure $closure): array => ['items.*.a' => [Rule::requiredIf($closure), 'max:3']], $items, $failingItems],
        'Rule::excludeIf() on an item field' => [static fn (Closure $closure): array => ['items.*.a' => [Rule::excludeIf(static fn (): bool => $closure() === false), 'max:3']], $items, $failingItems],
        'Rule::prohibitedIf() on an item field' => [static fn (Closure $closure): array => ['items.*.a' => [Rule::prohibitedIf(static fn (): bool => $closure() === false), 'max:3']], $items, $failingItems],
        // Laravel runs the closure for each rule key that names the field.
        'Rule::requiredIf() on a field that a wildcard rule key also names' => [static fn (Closure $closure): array => ['items.*.a' => 'max:3', 'items.0.a' => [Rule::requiredIf($closure), 'string']], $items, $failingItems],
    ];
}

/**
 * Rules where an exclude rule removes a field that has a conditional rule
 * object, with data that passes and data that fails.
 *
 * @return array<string, array{Closure(Closure(): bool): array<string, mixed>, array<string, mixed>, array<string, mixed>}>
 */
function rulesThatExcludeAConditionalRuleObject(): array
{
    return [
        'a top-level field' => [
            static fn (Closure $closure): array => ['kind' => 'string', 'code' => ['exclude_if:kind,a', Rule::requiredIf($closure), 'integer'], 'items.*.a' => 'max:3'],
            ['kind' => 'a', 'code' => 'x', 'items' => [['a' => 'x']]],
            ['kind' => 'a', 'code' => 'x', 'items' => [['a' => 'xxxx']]],
        ],
        'an item field that its item excludes' => [
            static fn (Closure $closure): array => ['items.*.a' => ['exclude_if:items.*.k,1', Rule::requiredIf($closure), 'max:3']],
            ['items' => [['k' => 1, 'a' => 'x'], ['k' => 2, 'a' => 'y'], ['k' => 1, 'a' => 'z']]],
            ['items' => [['k' => 1, 'a' => 'x'], ['k' => 2, 'a' => 'yyyy'], ['k' => 1, 'a' => 'z'], ['k' => 2, 'a' => 'w']]],
        ],
        'item fields that a top-level field excludes' => [
            static fn (Closure $closure): array => ['kind' => 'string', 'items.*.a' => ['exclude_unless:kind,y', Rule::requiredIf($closure), 'max:3'], 'items.*.b' => 'max:3'],
            ['kind' => 'a', 'items' => [['a' => 'x'], ['a' => 'y']]],
            ['kind' => 'a', 'items' => [['a' => 'x', 'b' => 'bbbb'], ['a' => 'y']]],
        ],
        'the field below an excluded field' => [
            static fn (Closure $closure): array => ['kind' => 'string', 'meta' => ['exclude_if:kind,a', 'array'], 'meta.x' => [Rule::requiredIf($closure), 'string'], 'items.*.a' => 'max:3'],
            ['kind' => 'a', 'meta' => ['x' => 'q'], 'items' => [['a' => 'x']]],
            ['kind' => 'a', 'meta' => ['x' => 'q'], 'items' => [['a' => 'xxxx']]],
        ],
        'the item fields below an excluded item' => [
            static fn (Closure $closure): array => ['kind' => 'string', 'items.*' => ['exclude_if:kind,a', 'array'], 'items.*.a' => [Rule::requiredIf($closure), 'string'], 'rows.*' => 'max:3'],
            ['kind' => 'a', 'items' => [['a' => 'q'], ['a' => 'r']], 'rows' => ['x']],
            ['kind' => 'a', 'items' => [['a' => 'q'], ['a' => 'r']], 'rows' => ['xxxx']],
        ],
        'Rule::excludeIf() after an exclude rule' => [
            static fn (Closure $closure): array => ['items.*.a' => ['exclude_if:items.*.k,1', Rule::excludeIf(static fn (): bool => $closure() === false), 'max:3']],
            ['items' => [['k' => 1, 'a' => 'x'], ['k' => 2, 'a' => 'y']]],
            ['items' => [['k' => 1, 'a' => 'x'], ['k' => 2, 'a' => 'yyyy'], ['k' => 2, 'a' => 'z']]],
        ],
        'Rule::prohibitedIf() after an exclude rule' => [
            static fn (Closure $closure): array => ['kind' => 'string', 'code' => ['exclude_if:kind,a', Rule::prohibitedIf(static fn (): bool => $closure() === false)], 'items.*.a' => 'max:3'],
            ['kind' => 'a', 'code' => 'x', 'items' => [['a' => 'x']]],
            ['kind' => 'a', 'code' => 'x', 'items' => [['a' => 'xxxx']]],
        ],
    ];
}

/**
 * @return array<string, Closure(array<string, mixed>, array<string, mixed>): mixed>
 */
function conditionalRuleValidators(): array
{
    return [
        'FluentValidator' => static function (array $data, array $rules): void {
            (new class ($data, $rules) extends FluentValidator {})->passes();
        },
        'RuleSet::check()' => static function (array $data, array $rules): void {
            RuleSet::from($rules)->check($data);
        },
        'RuleSet::validate()' => static function (array $data, array $rules): void {
            validationOutcome(static fn (): array => RuleSet::from($rules)->validate($data));
        },
        'a form request' => static fn (array $data, array $rules): array => validateConditionRequest(createFormRequest($rules, $data)),
        'a form request with withValidator()' => static function (array $data, array $rules): array {
            $request = new class extends FormRequest {
                use HasFluentRules;

                /** @var array<string, mixed> */
                public static array $testRules = [];

                /** @return array<string, mixed> */
                public function rules(): array
                {
                    return self::$testRules;
                }

                public function withValidator(LaravelValidator $validator): void
                {
                    $validator->after(static function (): void {});
                }
            };
            $request::$testRules = $rules;

            return validateConditionRequest(bootFormRequest($request, $data));
        },
    ];
}

/** @return array<array-key, mixed> the validated data, or the errors */
function validateConditionRequest(FormRequest $request): array
{
    return validationOutcome(static function () use ($request): array {
        $request->validateResolved();

        return $request->validated();
    });
}

/**
 * How often the closure runs in Laravel's validator and in the validator of the package.
 *
 * @param  Closure(Closure(): bool): array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return array{int, int}
 */
function conditionClosureRuns(Closure $rules, array $data, string $validator): array
{
    $runs = 0;
    $closure = static function () use (&$runs): bool {
        $runs++;

        return true;
    };

    Validator::make($data, $rules($closure))->passes();
    $laravelRuns = $runs;
    $runs = 0;
    conditionalRuleValidators()[$validator]($data, $rules($closure));

    return [$runs, $laravelRuns];
}

it('runs the closures of Rule::when() as often as Laravel', function (string $case, string $validator, bool $passes): void {
    [$rules, $passingData, $failingData] = rulesWithAConditionalRule()[$case];
    [$runs, $laravelRuns] = conditionClosureRuns($rules, $passes ? $passingData : $failingData, $validator);

    expect($runs)->toBe($laravelRuns);
})
    ->with(array_keys(rulesWithAConditionalRule()))
    ->with(array_keys(conditionalRuleValidators()))
    ->with(['data that passes' => true, 'data that fails' => false]);

it('runs the closure of a conditional rule object as often as Laravel', function (string $case, string $validator, bool $passes): void {
    [$rules, $passingData, $failingData] = rulesWithAConditionalRuleObject()[$case];
    [$runs, $laravelRuns] = conditionClosureRuns($rules, $passes ? $passingData : $failingData, $validator);

    expect($runs)->toBe($laravelRuns);
})
    ->with(array_keys(rulesWithAConditionalRuleObject()))
    ->with(array_keys(conditionalRuleValidators()))
    ->with(['data that passes' => true, 'data that fails' => false]);

it('runs the closure of a conditional rule object for a field that an exclude rule removes, as Laravel does', function (string $case, string $validator, bool $passes): void {
    [$rules, $passingData, $failingData] = rulesThatExcludeAConditionalRuleObject()[$case];
    [$runs, $laravelRuns] = conditionClosureRuns($rules, $passes ? $passingData : $failingData, $validator);

    expect($runs)->toBe($laravelRuns);
})
    ->with(array_keys(rulesThatExcludeAConditionalRuleObject()))
    ->with(array_keys(conditionalRuleValidators()))
    ->with(['data that passes' => true, 'data that fails' => false]);

it('runs the closures of conditional rule objects in the order of Laravel', function (string $validator, bool $passes): void {
    $data = ['code' => $passes ? 1 : 'x', 'items' => [['a' => 'x', 'b' => 'y'], ['a' => 'x', 'b' => 'y']]];
    $runs = [];
    $rules = static function () use (&$runs): array {
        $closure = static function (string $name) use (&$runs): Closure {
            return static function () use ($name, &$runs): bool {
                $runs[] = $name;

                return true;
            };
        };

        return ['items.*.a' => [Rule::requiredIf($closure('a')), 'string'], 'items.*.b' => [Rule::requiredIf($closure('b')), 'string'], 'code' => [Rule::requiredIf($closure('code')), 'integer']];
    };

    Validator::make($data, $rules())->passes();
    $laravelRuns = $runs;
    $runs = [];
    conditionalRuleValidators()[$validator]($data, $rules());

    expect($runs)->toBe($laravelRuns);
})
    ->with(array_keys(conditionalRuleValidators()))
    ->with(['data that passes' => true, 'data that fails' => false]);

it('runs no closure of a rule again when code reads and runs the validator again, as Laravel does', function (string $case, string $validator, bool $passes, bool $rulesFirst): void {
    [$rules, $passingData, $failingData] = [...rulesWithAConditionalRule(), ...rulesThatExcludeAConditionalRuleObject()][$case];
    $data = $passes ? $passingData : $failingData;
    $runs = 0;
    $closure = static function () use (&$runs): bool {
        $runs++;

        return true;
    };
    $validator = match ($validator) {
        'FluentValidator' => new class ($data, $rules($closure)) extends FluentValidator {},
        'the validator of RuleSet::check()' => RuleSet::from($rules($closure))->check($data)->validator(),
        'the validator of a form request' => (fn (): ValidatorContract => $this->getValidatorInstance())->call(createFormRequest($rules($closure), $data)),
        default => throw new InvalidArgumentException($validator),
    };
    assert($validator instanceof LaravelValidator);
    $runs = 0;

    if ($rulesFirst) {
        $validator->getRules();
    }

    $validator->passes();
    $validator->getRules();
    $validator->passes();

    expect($runs)->toBe(0);
})
    ->with(['Rule::when() on a top-level field', 'Rule::when() on an item field', 'an item field that its item excludes'])
    ->with(['FluentValidator', 'the validator of RuleSet::check()', 'the validator of a form request'])
    ->with(['data that passes' => true, 'data that fails' => false])
    ->with(['a run first' => false, 'a read of the rules first' => true]);

it('runs the closures of Rule::when() again for new data in FluentValidator, as Laravel does', function (string $case): void {
    [$rules, $passingData, $failingData] = rulesWithAConditionalRule()[$case];
    $runs = 0;
    $closure = static function () use (&$runs): bool {
        $runs++;

        return true;
    };

    $laravel = Validator::make($passingData, $rules($closure))->setData($failingData);
    $laravelRuns = $runs;
    $runs = 0;
    $validator = (new class ($passingData, $rules($closure)) extends FluentValidator {})->setData($failingData);

    expect($runs)->toBe($laravelRuns)
        ->and($validator->errors()->toArray())->toBe($laravel->errors()->toArray());
})->with(array_keys(rulesWithAConditionalRule()));

it('gives the closure of Rule::when() the data as Laravel does', function (string $validator): void {
    $data = ['a.b' => 1, 'items' => [['a' => 'x']]];
    $keys = [];
    $rules = static function () use (&$keys): array {
        return ['items.*.a' => Rule::when(static function (Fluent $input) use (&$keys): bool {
            $keys[] = array_keys($input->toArray());

            return true;
        }, ['string'])];
    };

    Validator::make($data, $rules())->passes();
    $laravelKeys = $keys;
    $keys = [];
    conditionalRuleValidators()[$validator]($data, $rules());

    expect($keys)->toBe($laravelKeys);
})->with(array_keys(conditionalRuleValidators()));

it('gives each attribute the result of the closure of a conditional rule object that Laravel gives it', function (string $validator): void {
    $data = ['items' => [['b' => 1], ['a' => 'yyyy'], ['b' => 1]]];
    $runs = 0;
    // The result changes from run to run, so each attribute shows which run it got.
    $rules = static function () use (&$runs): array {
        return ['items.*.a' => [Rule::requiredIf(static function () use (&$runs): bool {
            return $runs++ % 2 === 0;
        }), 'max:3']];
    };

    $laravelErrors = Validator::make($data, $rules())->errors()->toArray();
    $runs = 0;

    expect($laravelErrors)->toHaveKeys(['items.0.a', 'items.1.a', 'items.2.a'])
        ->and(conditionalRuleValidators()[$validator]($data, $rules()))->toBe($laravelErrors);
})->with(['a form request', 'a form request with withValidator()']);

it('leaves the closure of a conditional rule object as it was after a form request', function (bool $passes): void {
    $closure = static fn (): bool => true;
    $rule = Rule::requiredIf($closure);

    validateConditionRequest(createFormRequest(['items.*.a' => [$rule, 'max:3']], ['items' => [['a' => 'x'], ['a' => $passes ? 'y' : 'yyyy']]]));

    expect($rule->condition)->toBe($closure);
})->with(['data that passes' => true, 'data that fails' => false]);
