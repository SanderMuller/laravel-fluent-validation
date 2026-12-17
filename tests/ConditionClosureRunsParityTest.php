<?php declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use SanderMuller\FluentValidation\FluentValidator;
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
    $failingItems = ['items' => [['a' => 'x'], ['a' => 'yyyy']]];

    return [
        'Rule::requiredIf() on a top-level field' => [static fn (Closure $closure): array => ['code' => [Rule::requiredIf($closure), 'integer'], 'items.*.a' => 'max:3'], ['code' => 1, ...$items], ['code' => 'x', ...$items]],
        'Rule::requiredIf() on an item field' => [static fn (Closure $closure): array => ['items.*.a' => [Rule::requiredIf($closure), 'max:3']], $items, $failingItems],
        'Rule::excludeIf() on an item field' => [static fn (Closure $closure): array => ['items.*.a' => [Rule::excludeIf(static fn (): bool => $closure() === false), 'max:3']], $items, $failingItems],
        'Rule::prohibitedIf() on an item field' => [static fn (Closure $closure): array => ['items.*.a' => [Rule::prohibitedIf(static fn (): bool => $closure() === false), 'max:3']], $items, $failingItems],
    ];
}

/**
 * @return array<string, Closure(array<string, mixed>, array<string, mixed>): void>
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
        'a form request' => static function (array $data, array $rules): void {
            $request = createFormRequest($rules, $data);
            validationOutcome(static function () use ($request): array {
                $request->validateResolved();

                return $request->validated();
            });
        },
    ];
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
    ->with(['FluentValidator', 'RuleSet::check()', 'RuleSet::validate()'])
    ->with(['data that passes' => true, 'data that fails' => false]);

it('runs the closure of a conditional rule object as often as Laravel in a form request that passes', function (string $case): void {
    [$rules, $passingData] = rulesWithAConditionalRuleObject()[$case];
    [$runs, $laravelRuns] = conditionClosureRuns($rules, $passingData, 'a form request');

    expect($runs)->toBe($laravelRuns);
})->with(array_keys(rulesWithAConditionalRuleObject()));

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
