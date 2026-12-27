<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\Factory;
use SanderMuller\FluentValidation\Contracts\FluentRuleContract;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\RuleSet;

it('validates a form request whose body is a list with a top-level wildcard rule', function (array $data, array $errors): void {
    $formRequest = createFormRequest(rules: ['*' => FluentRule::array()->children([
        'title' => FluentRule::string('Title')->required()->max(255),
        'sort_order' => FluentRule::integer()->required()->min(0),
    ])], data: $data);

    $validator = (fn () => $this->createDefaultValidator(resolve(Factory::class)))->call($formRequest);

    expect($validator->errors()->toArray())->toBe($errors);
})->with([
    'valid' => [[['title' => 'X', 'sort_order' => 1]], []],
    'invalid' => [[['title' => 'X', 'sort_order' => -1], ['sort_order' => 2]], [
        '1.title' => ['The Title field is required.'],
        '0.sort_order' => ['The 0.sort_order field must be at least 0.'],
    ]],
]);

it('validates a list body for every FluentRule shape on a top-level wildcard', function (Closure $rule, array $data, array $errorKeys): void {
    $formRequest = createFormRequest(rules: ['*' => $rule()], data: $data);

    $validator = (fn () => $this->createDefaultValidator(resolve(Factory::class)))->call($formRequest);

    expect($validator->errors()->keys())->toBe($errorKeys);
})->with([
    'children() with a list of arrays' => [fn (): FluentRuleContract => FluentRule::array()->children(['t' => FluentRule::string()]), [['t' => 'x']], []],
    'children() with a list of strings' => [fn (): FluentRuleContract => FluentRule::array()->children(['t' => FluentRule::string()]), ['a', 'b'], [0, 1]],
    'each() with a list of arrays' => [fn (): FluentRuleContract => FluentRule::array()->each(FluentRule::string()), [['x']], []],
    'each() with a list of strings' => [fn (): FluentRuleContract => FluentRule::array()->each(FluentRule::string()), ['a', 'b'], [0, 1]],
    'array() with a list of arrays' => [fn (): FluentRuleContract => FluentRule::array(), [['x']], []],
    'array() with a list of strings' => [fn (): FluentRuleContract => FluentRule::array(), ['a', 'b'], [0, 1]],
    'string() with a list of strings' => [fn (): FluentRuleContract => FluentRule::string()->required(), ['a', 'b'], []],
    'string() with a list of arrays' => [fn (): FluentRuleContract => FluentRule::string()->required(), [['t' => 'x']], [0]],
    'string() with a label and a list of strings' => [fn (): FluentRuleContract => FluentRule::string()->label('Item'), ['a'], []],
    'string() with a label and a list of arrays' => [fn (): FluentRuleContract => FluentRule::string()->label('Item'), [['t' => 'x']], [0]],
]);

it('gives the result of Laravel for a rule key that starts with a wildcard', function (array $rules, array $data, string $outcome): void {
    /** @var array<string, mixed> $rules */
    /** @var array<string, mixed> $data */
    $expected = validationOutcome(fn (): array => validator($data, $rules)->validate());

    $formRequest = createFormRequest($rules, $data);
    $validator = new class ($data, $rules) extends FluentValidator {};
    $validator->excludeUnvalidatedArrayKeys = true;

    expect(validator($data, $rules)->passes())->toBe($outcome === 'valid')
        ->and(validationOutcome(fn (): array => RuleSet::from($rules)->validate($data)))->toBe($expected)
        ->and(validationOutcome(function () use ($formRequest): array {
            $formRequest->validateResolved();

            return $formRequest->validated();
        }))->toBe($expected)
        ->and(validationOutcome(fn (): array => $validator->validate()))->toBe($expected);
})->with([
    'an invalid field' => [['*.lines.*.price' => 'integer'], [['lines' => [['price' => 1], ['price' => 'x']]]], 'invalid'],
    'a missing required field' => [['*.lines.*.price' => 'required'], [['lines' => [[]]]], 'invalid'],
    'valid fields' => [['*.lines.*.price' => 'required|integer'], [['lines' => [['price' => 1, 'other' => 2]]]], 'valid'],
    'an invalid value in a list' => [['*.tags.*' => 'integer'], [['tags' => [1, 'x']]], 'invalid'],
    'valid values in a list' => [['*.tags.*' => 'required|integer'], [['tags' => [1, 2]]], 'valid'],
    'names in place of the first wildcard' => [['*.tags.*' => 'integer'], ['a' => ['tags' => ['x']], 'b' => ['tags' => [1]]], 'invalid'],
    'next to a rule for another list' => [['items.*.name' => 'string', '*.lines.*.price' => 'integer'], ['items' => [['name' => 'a']], 'order' => ['lines' => [['price' => 'x']]]], 'invalid'],
    'a value of the list' => [['*' => 'integer'], [1, 'x'], 'invalid'],
    'valid values of the list' => [['*' => 'integer'], [1, 2], 'valid'],
    'a duplicate value of the list' => [['*' => 'distinct'], ['a', 'b', 'a'], 'invalid'],
    'different values of the list' => [['*' => 'distinct'], ['a', 'b'], 'valid'],
    'a field of an item' => [['*.name' => 'required|string'], [['name' => 'a'], []], 'invalid'],
    'a valid field of an item' => [['*.name' => 'required|string'], [['name' => 'a', 'other' => 1]], 'valid'],
    'an excluded value' => [['*.lines.*.price' => 'exclude_if:*.kind,a|integer'], [['kind' => 'a', 'lines' => [['price' => 'x']]]], 'valid'],
]);

it('uses the label and message of a fluent rule for a list in RuleSet', function (): void {
    $rules = ['*' => FluentRule::array()->children(['name' => FluentRule::string('Name')->required()->min(2, message: 'Too short.')])];

    expect(RuleSet::from($rules)->check(['a' => ['name' => ''], 'b' => ['name' => 'a']])->errors()->toArray())
        ->toBe(['a.name' => ['The Name field is required.'], 'b.name' => ['Too short.']]);
});
