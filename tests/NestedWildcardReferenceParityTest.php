<?php declare(strict_types=1);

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
