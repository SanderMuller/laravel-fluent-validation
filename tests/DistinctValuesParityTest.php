<?php declare(strict_types=1);

use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Internal\DistinctValues;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// A `distinct` rule goes when all values differ, so the items validate one
// by one. The result must stay the result of native Laravel.
// =========================================================================

it('gives the result of native for a list with a distinct rule', function (string $rule): void {
    $pairs = [
        ['a', 'b'], ['a', 'a'], ['a', 'A'], ['é', 'É'], ['a', "a\n"], ['a.c', 'abc'], ['', null], ['', 0], [0, null], ['0', null], ['0', ''], [null, null], [null, 'a'],
        [1, 2], [1, '1'], [1, 1.0], [1, true], [2, true], [0, false], [1.5, '1.5'], [1.5, 2.5], ['1', '01'], ['1', '1.0'], ['10', '1e1'], ['1', ' 1'], ['1', '1 '], ['1', "1\n"], ['1', '+1'], ['0', '-0'],
        ['abc', 0], ['1a', 1], ['INF', INF], ['9223372036854775807', PHP_INT_MAX], ['9223372036854775807', '9223372036854775808'], ['9223372036854775808', '9223372036854775809'],
        [[], []], [[1], [2]], [['a'], 'a'], [new stdClass(), 'a'], ["\xff", "\xfe"],
    ];

    foreach ($pairs as [$first, $second]) {
        assertColumnParity(['items' => 'array', 'items.*.a' => $rule], ['items' => [['a' => $first], ['b' => 1], ['a' => $second], ['a' => 'last']]]);
        assertColumnParity(['items' => 'array', 'items.*.a' => explode('|', $rule)], ['items' => [['a' => $first, 'b' => 1], ['a' => $second]]]);
        assertColumnParity(['items' => 'array', 'items.*.rows.*.a' => $rule], ['items' => [['rows' => [['a' => $first]]], ['rows' => [['a' => $second], ['a' => 'last']]]]]);

        if (! laravelKeepsArraysInDataOrder() && (is_array($first) || is_array($second))) {
            continue;
        }

        assertColumnParity(['tags' => 'array', 'tags.*' => $rule], ['tags' => [$first, 'x', $second]]);
        assertColumnParity(['items' => 'array', 'items.*.tags.*' => $rule], ['items' => [['tags' => [$first]], ['tags' => [$second]]]]);
    }
})->with(['distinct', 'distinct:strict', 'distinct:ignore_case', 'nullable|distinct', 'nullable|string|distinct', 'required|distinct:ignore_case', 'bail|integer|distinct', 'nullable|distinct:ignore_case|max:3', 'distinct|distinct:ignore_case']);

it('gives the result of native in each entry point', function (array $codes, bool $passes): void {
    assertEntryPointParity(
        ['items' => 'required|array', 'items.*.code' => 'required|string|distinct|max:5', 'items.*.qty' => 'required|integer'],
        ['items' => array_map(static fn (mixed $code): array => ['code' => $code, 'qty' => 1], $codes)],
        $passes,
    );
})->with([
    'all differ' => [['a', 'b', 'c'], true],
    'a duplicate' => [['a', 'b', 'a'], false],
    'another rule fails' => [['a', 'b', 'too long'], false],
]);

it('reads the values of an item that is no array, an object, or has a key with a dot like native', function (mixed $item): void {
    foreach (['distinct', 'nullable|distinct'] as $rule) {
        assertColumnParity(['items' => 'array', 'items.*.a' => $rule], ['items' => [['a' => 'x'], $item, ['a' => 'y']]]);
        assertColumnParity(['items' => 'array', 'items.*.a.b' => $rule], ['items' => [['a' => ['b' => 'x']], $item, ['a' => $item], ['a' => ['b' => 'y']]]]);
    }
})->with([
    'text' => ['x'],
    'null' => [null],
    'empty' => [[]],
    'dotted key' => [['a.b' => 'x', 'a' => 'z']],
]);

it('reports a duplicate with the label and the message of the field', function (): void {
    $rules = ['items' => FluentRule::array()->required()->each(['code' => FluentRule::string('Code')->required()->distinct()->message('Use a code once.')])];
    $errors = validationOutcome(static fn (): array => RuleSet::from($rules)->validate(['items' => [['code' => 'a'], ['code' => 'a']]]));
    $other = validationOutcome(static fn (): array => RuleSet::from($rules)->validate(['items' => [['code' => 'a'], ['code' => '']]]));

    expect($errors)->toBe(['items.0.code' => ['Use a code once.'], 'items.1.code' => ['Use a code once.']])
        ->and($other)->toBe(['items.1.code' => ['The Code field is required.']]);
});

it('leaves out the rule only when it can compare all values', function (string|array $rule, array $values, string|array $expected): void {
    $rules = DistinctValues::withoutPassingRules(['tags' => 'array', 'tags.*' => $rule], ['tags' => $values]);

    expect($rules)->toBe(['tags' => 'array', 'tags.*' => $expected]);
})->with([
    'all differ' => ['string|distinct', ['a', 'b', '1', '2'], 'string'],
    'the only rule' => ['distinct', [1, 2], 'bail'],
    'a list' => [['distinct:strict', 'string'], ['a', 'b'], ['string']],
    'null values' => ['nullable|distinct', [null, 'a', null], 'nullable'],
    'null values without nullable' => ['distinct', [null, 'a'], 'distinct'],
    'a duplicate' => ['string|distinct', ['a', 'b', 'a'], 'string|distinct'],
    'text that is another number' => ['distinct', ['1e1', '10'], 'distinct'],
    'a decimal number' => ['distinct', [1.5, 2], 'distinct'],
    'other case' => ['distinct', ['a', 'A'], 'bail'],
    'other case, ignored' => ['distinct:ignore_case', ['a', 'A'], 'distinct:ignore_case'],
    'accents, case ignored' => ['distinct:ignore_case', ['é', 'a'], 'distinct:ignore_case'],
    'an unknown mode' => ['distinct:other', ['a', 'b'], 'distinct:other'],
]);
