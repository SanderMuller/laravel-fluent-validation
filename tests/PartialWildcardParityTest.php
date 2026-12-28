<?php declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\WildcardExpander;

// =========================================================================
// A `*` can be a part of a name, such as in `items.*.foo_*`. Every entry point
// must give the result of Laravel for such a rule key, except for the
// differences in KnownDifferencesTest.
// =========================================================================

/**
 * @param  Closure(): array<mixed>  $validate
 * @return array<mixed>
 */
function partialWildcardOutcome(Closure $validate): array
{
    try {
        return ['validated' => $validate()];
    } catch (ValidationException $validationException) {
        return ['errors' => $validationException->errors()];
    }
}

it('gives the result of Laravel for a wildcard in a part of a name', function (array $rules, array $data, string $outcome): void {
    if (! laravelKeepsArraysInDataOrder() && in_array($rules, [['items.*.foo_*' => 'required'], ['items.*.*_id' => 'string', 'items.*.foo_*.x' => 'string']], true)) {
        $this->markTestSkipped('Laravel lists the items that hold an array last.');
    }

    /** @var array<string, mixed> $rules */
    /** @var array<string, mixed> $data */
    $expected = partialWildcardOutcome(fn (): array => validator($data, $rules)->validate());

    expect(array_key_first($expected))->toBe($outcome)
        ->and(partialWildcardOutcome(fn (): array => RuleSet::from($rules)->validate($data)))->toBe($expected)
        ->and(partialWildcardOutcome(fn (): array => validatedFormRequestData(createFormRequest($rules, $data))))->toBe($expected);

    $validator = new class ($data, $rules) extends FluentValidator {};
    $validator->excludeUnvalidatedArrayKeys = true;

    expect(partialWildcardOutcome(fn (): array => $validator->validate()))->toBe($expected);
})->with([
    'a condition on a field with a boolean rule' => [['items.*.foo_*' => 'boolean', 'items.*.b' => 'required_if:items.*.foo_a,true'], ['items' => [['foo_a' => '1'], ['foo_a' => '0']]], 'errors'],
    'a condition on a field with a boolean rule, at the end of a name' => [['items' => 'array', 'items.*.b' => 'required_if:items.*.is_a,true', 'items.*.*_a' => 'boolean'], ['items' => [['is_a' => '1']]], 'errors'],
    'a name that only ends as the rule key does' => [['items.*.foo_*' => 'integer'], ['items' => [['my_foo_a' => 'x', 'foo_a' => 1]]], 'validated'],
    'no text in place of the wildcard' => [['items.*.foo_*' => 'integer'], ['items' => [['foo_' => 'x']]], 'errors'],
    'a missing parent' => [['items.*.meta.foo_*' => 'required'], ['items' => [['a' => 1], ['meta' => ['foo_a' => 1]]]], 'validated'],
    'two wildcards in a name' => [['items.*.a*b*' => 'integer'], ['items' => [['axb1' => 'x', 'ac' => 'x']]], 'errors'],
    'an escaped dot in a name' => [['items.*.a\\.b_*' => 'integer'], ['items' => [['a.b_c' => 1, 'axb_c' => 'x']]], 'validated'],
    'an invalid field' => [['items.*.foo_*' => 'required|string'], ['items' => [['foo_a' => '', 'foo_b' => 'x', 'bar' => ''], ['foo_c' => 1]]], 'errors'],
    'valid fields' => [['items.*.foo_*' => 'required|string'], ['items' => [['foo_a' => 'a', 'bar' => ''], ['foo_c' => 'c', 'foo_b' => 'b'], []]], 'validated'],
    'an array and a text' => [['items.*.foo_*' => 'required'], ['items' => [['foo_a' => ['x' => 1], 'foo_b' => 'b']]], 'validated'],
    'a rule for all fields next to it' => [['items.*.foo_*.p*' => 'nullable|string', 'items.*.*' => 'nullable'], ['items' => [['foo_b' => ['p_q' => null], 't' => [], 'x' => '']]], 'validated'],
    'the end of a name' => [['items.*.*_id' => 'integer'], ['items' => [['user_id' => 'x', 'name' => 'y'], ['team_id' => 1]]], 'errors'],
    'a part of the item key' => [['items.*_new.name' => 'string'], ['items' => ['a_new' => ['name' => 1], 'b_old' => ['name' => 1]]], 'errors'],
    'an item key as a whole' => [['items.*_new' => 'string'], ['items' => ['a_new' => 1, 'b_old' => 1]], 'errors'],
    'a field below it' => [['items.*.foo_*.x' => 'string'], ['items' => [['foo_a' => ['x' => 1], 'bar' => ['x' => 1]]]], 'errors'],
    'an item key with a dot' => [['items.*.foo_*' => 'string'], ['items' => ['a.b' => ['foo_a' => 1, 'foo_c.d' => 2]]], 'errors'],
    'an explicit key for one of the fields' => [['items.0.foo_a' => 'integer', 'items.*.foo_*' => 'min:2'], ['items' => [['foo_a' => 'x', 'foo_b' => 'y']]], 'errors'],
    'an excluded field' => [['items.*.foo_*' => 'exclude_if:items.*.kind,a|integer', 'items.*.kind' => 'string'], ['items' => [['kind' => 'a', 'foo_a' => 'x'], ['kind' => 'b', 'foo_a' => 1]]], 'validated'],
    'duplicates' => [['items.*.foo_*' => 'distinct'], ['items' => [['foo_a' => 1, 'foo_b' => 1], ['foo_a' => 2]]], 'errors'],
    'arrays before other values' => [['items.*.*_id' => 'string', 'items.*.foo_*.x' => 'string'], ['items' => [['a_id' => ['p' => 1], 'foo_a' => ['x' => ['p' => 1]]], ['a_id' => 1, 'foo_a' => ['x' => 1]]]], 'errors'],
    'text before the first wildcard' => [['it*.*' => 'integer', 'items' => 'array'], ['items' => ['x']], 'validated'],
    'items that are not arrays' => [['items.*.foo_*' => 'required'], ['items' => ['x', 1]], 'validated'],
]);

it('uses the label and the messages of a fluent rule with a wildcard in a part of its name', function (): void {
    $rules = ['items' => FluentRule::array()->each(['foo_*' => FluentRule::string('Foo')->required()->min(2, message: 'Too short.')])];
    $data = ['items' => [['foo_a' => '', 'bar' => ''], ['foo_b' => 'b']]];
    $errors = ['items.0.foo_a' => ['The Foo field is required.'], 'items.1.foo_b' => ['Too short.']];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())->toBe($errors)
        ->and(validator($data, $rules)->errors()->toArray())->toBe($errors)
        ->and(array_keys(RuleSet::from($rules)->expandWildcards($data)))->toBe(['items', 'items.0.foo_a', 'items.1.foo_b']);
});

it('expands a wildcard in a part of a name to the names in the data', function (string $pattern, array $paths): void {
    $data = ['items' => [['foo_a' => ['x' => 1], 'foo_b' => 1, 'bar' => 1], ['foo_c.d' => 1]]];

    expect(WildcardExpander::expand($pattern, $data))->toBe($paths);
})->with([
    'the names of each item' => ['items.*.foo_*', ['items.0.foo_a', 'items.0.foo_b', 'items.1.foo_c\\.d']],
    'below an explicit key' => ['items.0.*_b', ['items.0.foo_b']],
    'nothing matches' => ['items.*.baz_*', []],
    'a missing array' => ['other.*.foo_*', []],
]);
