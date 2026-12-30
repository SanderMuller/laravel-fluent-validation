<?php declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// RuleSet checks the items of a wildcard group field by field. Each rule and
// value must give the result of native Laravel, and the same validated data.
// =========================================================================

/**
 * The result without the key order of the data, which can differ.
 *
 * @param  Closure(): mixed  $validate
 */
function columnOutcome(Closure $validate): string
{
    try {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (is_array($value)) {
                ksort($value);

                return array_map($sort, $value);
            }

            return $value;
        };

        return 'validated: ' . serialize($sort($validate()));
    } catch (ValidationException $exception) {
        return 'errors: ' . serialize($exception->errors());
    } catch (Throwable $exception) {
        return $exception::class . ': ' . $exception->getMessage();
    }
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 */
function assertColumnParity(array $rules, array $data): void
{
    expect(columnOutcome(static fn (): mixed => RuleSet::from($rules)->validate($data)))
        ->toBe(columnOutcome(static fn (): mixed => validator($data, $rules)->validate()));
}

/** @return list<mixed> */
function columnValues(): array
{
    return [
        null, '', ' ', "\t\n", "\0", "\u{A0}", ' a', 'a', 'ab', 'abcde', 'SKU-1', 'a_b-1', 'a b', "a\n", '日本', 'ééééé', '👍👍', '👍👍👍👍',
        0, 1, 5, -3, 11, PHP_INT_MAX, 1.0, 1.5, 0.4, 1e30,
        '0', '1', '5', '1.5', '-3', '1e1', ' 5', '05',
        true, false, [], [1], ['a' => 1], [1, 2, 3], [[]], [null], new stdClass(),
    ];
}

it('checks a field of all items like native', function (string $rule): void {
    foreach (columnValues() as $value) {
        foreach (['items.*.a' => ['a' => $value], 'items.*.rows.*.a' => ['rows' => [['a' => $value]]]] as $key => $item) {
            assertColumnParity(['items' => 'required|array', $key => $rule], ['items' => [$item, $item]]);
        }
    }
})->with([
    'required', 'nullable',
    'string', 'required|string', 'nullable|string', 'required|string|min:1', 'string|min:2|max:4', 'required|string|min:5', 'required|string|max:2', 'string|between:2,5', 'nullable|string|max:0',
    'required|string|in:a,ab,5', 'nullable|string|in:"SKU-1","a b"|max:3', 'string|not_in:a',
    'required|string|alpha', 'nullable|string|alpha_dash|min:2', 'string|alpha_num|max:3', 'required|string|regex:/^SKU-/', 'nullable|string|regex:/^\pL+$/u', 'string|alpha|regex:/b/', 'string|not_regex:/a/',
    'integer', 'required|integer|min:1', 'nullable|integer|between:1,5', 'numeric', 'required|numeric|min:0.5', 'nullable|numeric|max:1.5', 'required|numeric|integer|min:0', 'numeric|in:1,5', 'integer|regex:/^1/', 'numeric|alpha_num',
    'boolean', 'required|boolean', 'nullable|boolean',
    'array', 'required|array', 'required|array|min:1', 'nullable|array|max:2',
    'sometimes|required|string',
]);

it('checks an infinite number and a text with invalid bytes like native', function (string $rule, mixed $value): void {
    assertColumnParity(['items' => 'required|array', 'items.*.a' => $rule], ['items' => [['a' => $value], ['a' => $value]]]);
})->with(['numeric', 'integer|min:1', 'string|max:2', 'string|min:3', 'string|alpha', 'string|regex:/^a/'])
    ->with(['infinite' => [INF], 'negative infinite' => [-INF], 'invalid bytes' => ["\xff\xfe"]]);

it('checks a number that PHP does not hold exactly like native', function (string $rule): void {
    foreach (['5.00000000000000000001', '4.99999999999999999999', '1e1001', '1e-1001', 9_007_199_254_740_993, '9007199254740993', '9223372036854775808', 1e16, "5\x0B", "5\x0C"] as $value) {
        foreach (['items.*.a' => ['a' => $value], 'items.*.rows.*.a' => ['rows' => [['a' => $value]]]] as $key => $item) {
            assertColumnParity(['items' => 'required|array', $key => $rule], ['items' => [$item, $item]]);
        }
    }
})->with([
    'numeric', 'numeric|min:1', 'numeric|max:5', 'numeric|between:1,5',
    'numeric|max:5.00000000000000000001', 'numeric|max:9223372036854775807',
    'integer|min:9007199254740993', 'integer|max:9007199254740992', 'integer|max:9007199254740993',
]);

it('does not use the pattern when no value needs it, like native', function (array $items): void {
    assertColumnParity(['items' => 'required|array', 'items.*.a' => 'nullable|string|regex:/(/'], ['items' => $items]);
})->with([
    'blank values' => [[['a' => null], ['a' => '']]],
    'absent fields' => [[[], ['b' => 1]]],
]);

it('checks a plain value of all items like native', function (string $rule): void {
    foreach (columnValues() as $value) {
        assertColumnParity(['items' => 'required|array', 'items.*' => $rule], ['items' => ['a', $value]]);
        assertColumnParity(['items' => 'required|array', 'items.*' => $rule], ['items' => [$value]]);
    }
})->with(['required|string|min:1|max:4', 'nullable|string|regex:/a/', 'required|integer|min:1', 'numeric', 'boolean']);

it('gives the validated data of native for items with other keys', function (mixed $items): void {
    foreach (['required|array|min:1', 'array', 'nullable|array', null] as $rowsRule) {
        assertColumnParity(array_filter([
            'items' => 'required|array',
            'items.*.name' => 'nullable|string',
            'items.*.rows' => $rowsRule,
            'items.*.rows.*.id' => 'nullable|integer',
        ]), ['items' => $items, 'other' => 1]);
    }
})->with([
    'only fields with a rule' => [[['name' => 'a', 'rows' => [['id' => 1], ['id' => 2]]], ['name' => 'b', 'rows' => [['id' => 3]]]]],
    'another key in an item' => [[['name' => 'a', 'rows' => [['id' => 1]], 'x' => 1], ['rows' => [['id' => 1]]]]],
    'another key in a nested item' => [[['name' => 'a', 'rows' => [['id' => 1, 'x' => 1]]]]],
    'as many other keys as absent fields' => [[['name' => 'a', 'rows' => [['id' => 1], ['x' => 1]]], ['x' => 'a', 'rows' => [['id' => 1]]]]],
    'an absent field' => [[['rows' => [['id' => 1]]], ['name' => 'a']]],
    'an empty item' => [[[], ['name' => 'a', 'rows' => [['id' => 1]]]]],
    'an empty nested item' => [[['name' => 'a', 'rows' => [['id' => 1], []]]]],
    'an empty list' => [[['name' => 'a', 'rows' => []], ['name' => 'b', 'rows' => [['id' => 1]]]]],
    'null as a list' => [[['name' => 'a', 'rows' => null], ['name' => 'b', 'rows' => [['id' => 1]]]]],
    'a text as a list' => [[['name' => 'a', 'rows' => 'x']]],
    'an item with a name' => [['k' => ['name' => 'a', 'rows' => ['l' => ['id' => 1], 'm' => ['id' => 2]]]]],
    'an item with a dot in its name' => [['k.l' => ['name' => 'a', 'rows' => ['m.n' => ['id' => 1]]]]],
    'two nested lists with the same names' => [[['rows' => ['k' => ['id' => 1]]], ['rows' => ['k' => ['id' => 'x']]]]],
    'two nested lists with the same names, a wrong value first' => [[['rows' => ['k' => ['id' => 'x']]], ['rows' => ['k' => ['id' => 1]]]]],
    'an item that is no array' => [['x', ['name' => 'a', 'rows' => [['id' => 1]]]]],
    'a nested item that is no array' => [[['name' => 'a', 'rows' => [['id' => 1], 'x', null]]]],
]);

it('keeps only the group whole whose items have no other key', function (): void {
    assertColumnParity(
        ['items.*.a' => 'required|string', 'items2.*.b' => 'required|string'],
        ['items' => [['a' => 'x']], 'items2' => [['b' => 'x', 'other' => 1]]],
    );
});

it('keeps a group whole only when no top-level rule removes a part of it', function (string $field, string $rule): void {
    assertColumnParity([
        'items' => 'required|array',
        'items.*.name' => 'required|string',
        $field => $rule,
    ], ['items' => [['name' => 'a'], ['name' => 'b']], 'type' => 'x']);
})->with([
    'an excluded item' => ['items.0', 'exclude'],
    'an excluded field' => ['items.1.name', 'exclude'],
    'an excluded group' => ['items', 'exclude_if:type,x|array'],
    'a rule on the items' => ['items.*', 'array'],
    'a second group' => ['items.*.rows.*.id', 'integer'],
]);
