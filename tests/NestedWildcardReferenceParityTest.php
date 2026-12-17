<?php declare(strict_types=1);

use SanderMuller\FluentValidation\Internal\OtherKeyReads;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// A rule below a nested wildcard (`items.*.subs.*.code`) that names another
// field. Laravel reads the field by its full path, so `items.*.kind` is a
// field of the outer item, `items.*.subs.*.type` a field next to the
// attribute, and a bare name a top-level field.
// =========================================================================

it('validates a nested field against the field that Laravel reads', function (string $rule, array $item, bool $passes): void {
    assertEntryPointParity(['items.*.subs.*.code' => $rule], ['items' => [$item]], $passes);
})->with([
    'a date before the date of the outer item' => ['date|after:items.*.kind', ['kind' => '2025-06-01', 'subs' => [['code' => '2025-01-01']]], false],
    'a date after the date of the outer item' => ['date|after:items.*.kind', ['kind' => '2025-06-01', 'subs' => [['code' => '2025-07-01', 'kind' => '2025-08-01']]], true],
    'null against a value of the outer item' => ['same:items.*.kind', ['kind' => 'a', 'subs' => [['code' => null]]], false],
    'a bare name that only the nested item has' => ['same:kind', ['subs' => [['code' => 'a', 'kind' => 'a']]], false],
    'a confirmation next to the attribute' => ['confirmed', ['code_confirmation' => 'b', 'subs' => [['code' => 'a', 'code_confirmation' => 'a']]], true],
    'a confirmation of the outer item only' => ['confirmed', ['code_confirmation' => 'a', 'subs' => [['code' => 'a']]], false],
    'fields of both the outer and the nested item' => ['same:items.*.kind|different:items.*.subs.*.type', ['kind' => 'a', 'subs' => [['code' => 'a', 'type' => 'a', 'kind' => 'a']]], false],
    'a date after a field with a name that reads as a date' => ['date|after:items.*.subs.*.now', ['subs' => [['code' => '2999-01-01', 'now' => '2999-06-01']]], false],
    'an exclude rule on a field of another nested list' => ['exclude_unless:items.*.group.rows.*.type,a|date', ['subs' => [['code' => 'x']], 'group' => ['rows' => [['type' => 'a']]]], false],
    'required_if on a field of another nested list' => ['exclude_if:items.*.kind,z|nullable|string|required_if:items.*.group.rows.*.type,a', ['kind' => 'b', 'subs' => [['code' => null]], 'group' => ['rows' => [['type' => 'a']]]], false],
]);

it('runs a conditional rule on a nested field that names a field next to it', function (string $rule, array $subs): void {
    assertEntryPointParity(['items.*.subs.*.code' => $rule], ['items' => [['subs' => $subs]]], passes: false);
})->with([
    'required_if' => ['nullable|string|required_if:items.*.subs.*.type,a', [['type' => 'b'], ['type' => 'a']]],
    'required_unless' => ['nullable|string|required_unless:items.*.subs.*.type,a', [['type' => 'a'], ['type' => 'b']]],
    'prohibited_if' => ['prohibited_if:items.*.subs.*.type,a', [['type' => 'b', 'code' => 1], ['type' => 'a', 'code' => 1]]],
    'prohibited_unless' => ['prohibited_unless:items.*.subs.*.type,a', [['type' => 'a', 'code' => 1], ['type' => 'b', 'code' => 1]]],
    'required_with' => ['nullable|string|required_with:items.*.subs.*.type', [['code' => 'x'], ['type' => 'a']]],
    'required_without' => ['nullable|string|required_without:items.*.subs.*.type', [['type' => 'a'], ['code' => null]]],
    'required_with_all' => ['nullable|string|required_with_all:items.*.subs.*.type,items.*.kind', [['type' => 'a', 'code' => 'x'], ['type' => null, 'code' => 5]]],
    'required_without_all' => ['nullable|string|required_without_all:items.*.subs.*.type', [['type' => 'a'], ['code' => null]]],
]);

it('reads the boolean rule of the field next to a nested field', function (mixed $active, bool $passes): void {
    assertEntryPointParity(
        ['items.*.subs.*.active' => 'boolean', 'items.*.subs.*.code' => 'nullable|string|required_if:items.*.subs.*.active,true'],
        ['items' => [['subs' => [['active' => $active, 'code' => null]]]]],
        $passes,
    );
})->with([
    'true sent as 1' => ['1', false],
    'false sent as 0' => ['0', true],
]);

it('reads the rule that another key gives to the named field', function (array $rules, array $data, bool $passes): void {
    assertEntryPointParity(stringKeyed($rules), stringKeyed($data), $passes);
})->with([
    'required_if below a wildcard key' => [
        ['items.*.flags.*' => 'boolean', 'items.*.code' => 'required_if:items.*.flags.active,true'],
        ['items' => [['flags' => ['active' => '1']]]],
        false,
    ],
    'required_unless below a wildcard key' => [
        ['items.*.flags.*' => 'boolean', 'items.*.code' => 'required_unless:items.*.flags.active,true'],
        ['items' => [['flags' => ['active' => '1']]]],
        true,
    ],
    'exclude_if below a wildcard key' => [
        ['items' => 'array', 'items.*.flags.*' => 'boolean', 'items.*.code' => 'exclude_if:items.*.flags.active,true|integer'],
        ['items' => [['flags' => ['active' => '1'], 'code' => 'x']]],
        true,
    ],
    'accepted_if on one item of a nested list' => [
        ['items.*.subs.*.active' => 'boolean', 'items.*.code' => 'accepted_if:items.*.subs.0.active,true'],
        ['items' => [['subs' => [['active' => '1']], 'code' => 'no']]],
        false,
    ],
    'a top-level rule below a wildcard key' => [
        ['flags.*' => 'boolean', 'code' => 'required_if:flags.active,true'],
        ['flags' => ['active' => '1']],
        false,
    ],
    'a top-level date below a wildcard key with a date_format' => [
        ['dates.*' => 'date_format:d/m/Y', 'end' => 'date_format:Y-m-d|after:dates.start'],
        ['dates' => ['start' => '02/01/2024'], 'end' => '2024-01-15'],
        true,
    ],
    'a wildcard rule and a key for one item' => [
        ['subs.0.active' => 'boolean', 'subs.*.code' => 'required_if:subs.*.active,true'],
        ['subs' => [['active' => '1']]],
        false,
    ],
    'a wildcard rule and a key for the second item' => [
        ['subs.*.active' => 'sometimes', 'subs.1.active' => 'boolean', 'subs.*.code' => 'required_if:subs.*.active,true'],
        ['subs' => [['active' => '0'], ['active' => '1']]],
        false,
    ],
]);

it('keeps the per-item path when no other key gives the named field a rule that Laravel reads', function (string $key, string $rule): void {
    $rules = [$key => $rule, 'code' => 'required_if:items.*.flags.active,true'];

    expect(OtherKeyReads::fromGroup($rules, 'items', []))->toBeFalse();
})->with([
    'a boolean under its own key' => ['flags.active', 'boolean'],
    'a string under a wildcard key' => ['flags.*', 'string'],
    'a boolean under the key of another field' => ['options.*', 'boolean'],
]);

it('validates a nested field when its exclude rule names a list that the item does not have', function (): void {
    assertEntryPointParity(
        ['items' => 'array', 'items.*.subs.*.code' => 'exclude_if:items.*.group.rows.*.type,a|integer'],
        ['items' => [['subs' => [['code' => 'x']]]]],
        passes: false,
    );
});

it('drops a nested field when its exclude rule names a list that the item does not have', function (): void {
    $rules = ['items' => 'array', 'items.*.subs.*.code' => 'integer', 'items.*.subs.*.parts.*.code' => 'exclude_unless:items.*.group.rows.*.type,a|integer'];
    $data = ['items' => [['subs' => [['code' => 1, 'parts' => [['code' => 2]]]]]]];

    expect(RuleSet::from($rules)->validate($data))
        ->toBe(validator($data, $rules)->validated())
        ->toBe(['items' => [['subs' => [['code' => 1]]]]]);
});

it('names a missing field next to a nested field by its full path', function (): void {
    $rules = ['items.*.subs.*.code' => 'same:items.*.subs.*.other_code'];
    $data = ['items' => [['subs' => [['code' => 'a', 'other_code' => 'a']]], ['subs' => [['code' => 'a', 'other_code' => 'a'], ['code' => 'b']]]]];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())
        ->toBe(validator($data, $rules)->errors()->toArray())
        ->toBe(['items.1.subs.1.code' => ['The items.1.subs.1.code field must match items.1.subs.1.other code.']]);
});

it('names the field that a rule on the item itself names', function (string $rule, array $attributes, array $messages): void {
    $rules = ['items' => 'array', 'items.*' => $rule];
    $data = ['items' => [['first_name' => 'a', 'kind' => 'x', 'meta' => ['code' => 'c']], ['first_name' => 'b', 'kind' => 'y']]];

    /** @var array<string, string> $attributes */
    expect(RuleSet::from($rules)->check($data, attributes: $attributes)->errors()->toArray())
        ->toBe(validator($data, $rules, [], $attributes)->errors()->toArray())
        ->toBe($messages);
})->with([
    'a field without a name' => ['same:items.*.first_name', [], [
        'items.0' => ['The items.0 field must match items.0.first name.'],
        'items.1' => ['The items.1 field must match items.1.first name.'],
    ]],
    'a field below the item' => ['same:items.*.meta.code', [], [
        'items.0' => ['The items.0 field must match items.0.meta.code.'],
        'items.1' => ['The items.1 field must match items.1.meta.code.'],
    ]],
    'a field with a name' => ['same:items.*.first_name', ['items.*' => 'row', 'items.*.first_name' => 'name'], [
        'items.0' => ['The row field must match name.'],
        'items.1' => ['The row field must match name.'],
    ]],
    'a field with a name in one item' => ['same:items.*.first_name', ['items.0' => 'first row', 'items.1.first_name' => 'second name'], [
        'items.0' => ['The first row field must match items.0.first name.'],
        'items.1' => ['The items.1 field must match second name.'],
    ]],
    'the field of a condition' => ['prohibited_if:items.*.kind,x', [], [
        'items.0' => ['The items.0 field is prohibited when items.0.kind is x.'],
    ]],
]);

it('throws as Laravel does when a rule names a field below more wildcards than its key has', function (array $rules, string $message): void {
    $rules = stringKeyed($rules);
    $data = ['items' => [['code' => 'a', 'subs' => [['code' => 'a', 'type' => 'a', 'parts' => [['code' => 'a']]]]]]];

    expect(static fn (): array => validator($data, $rules)->validate())->toThrow(ValueError::class, $message)
        ->and(static fn (): array => RuleSet::from($rules)->validate($data))->toThrow(ValueError::class, $message)
        ->and(static fn () => createFormRequest($rules, $data)->validateResolved())->toThrow(ValueError::class, $message);
})->with([
    'a rule on the item' => [['items.*' => 'same:items.*.subs.*.code'], 'must contain 2 items, 1 given'],
    'a rule on an item field' => [['items.*.code' => 'same:items.*.subs.*.code'], 'must contain 2 items, 1 given'],
    'a rule on an item field, and the named field has a rule' => [['items.*.code' => 'same:items.*.subs.*.code', 'items.*.subs.*.code' => 'string'], 'must contain 2 items, 1 given'],
    'a rule on a nested field' => [['items.*.subs.*.code' => 'same:items.*.subs.*.parts.*.code'], 'must contain 3 items, 2 given'],
    'a wildcard directly below the item' => [['items.*.code' => 'same:items.*.*', 'items.*' => 'array'], 'must contain 2 items, 1 given'],
    'the field of a condition' => [['items.*.code' => [['required_if', 'items.*.subs.*.type', 'a']]], 'must contain 2 items, 1 given'],
    'the second field of a rule' => [['items.*.code' => 'required_with:items.*.code,items.*.subs.*.code'], 'must contain 2 items, 1 given'],
    'a date rule' => [['items.*.code' => 'before:items.*.subs.*.code'], 'must contain 2 items, 1 given'],
    'an exclude rule before an exclude rule that reads a field outside the items' => [['items.*.code' => 'exclude_unless:items.*.subs.*.type,y|exclude_unless:kind,y|string'], 'must contain 2 items, 1 given'],
    'an exclude rule before an exclude rule that reads a field of the item' => [['items.*.code' => 'exclude_if:items.*.subs.*.type,a|exclude_if:items.*.code,a|string'], 'must contain 2 items, 1 given'],
]);

it('does not throw when Laravel does not reach the rule with too many wildcards', function (string $rule, array $data, bool $passes): void {
    assertEntryPointParity(['items' => 'array', 'items.*.code' => $rule], stringKeyed($data), $passes);
})->with([
    'no items' => ['same:items.*.subs.*.code', ['items' => []], true],
    'an earlier rule with bail fails' => ['bail|integer|same:items.*.subs.*.code', ['items' => [['code' => 'a']]], false],
    'an earlier exclude rule excludes the field' => ['exclude_unless:kind,y|exclude_unless:items.*.subs.*.code,y|integer', ['items' => [['code' => 'a']]], true],
]);
