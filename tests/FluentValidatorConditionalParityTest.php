<?php declare(strict_types=1);

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\Internal\ExcludeRulesNeedingExpansion;

// =========================================================================
// FluentValidator now extends OptimizedValidator and runs the same
// conditional pre-evaluation + fast-check path as HasFluentRules /
// RuleSet::validate. These tests pin its verdicts to native Laravel for a
// conditional-heavy wildcard ruleset — including the requiredUnless('*.type')
// case that previously diverged in the per-item reducer — so the perf win
// can't silently change behaviour.
// =========================================================================

/** Concrete FluentValidator mirroring an import-style conditional ruleset. */
final class ConditionalParityValidator extends FluentValidator
{
    /** @param array<string, mixed> $data */
    public function __construct(array $data)
    {
        parent::__construct($data, [
            'interactions.*.type' => ['required', 'string'],
            'interactions.*.start_time' => ['required', 'numeric', 'min:0'],
            // requiredUnless against the wildcard sibling path, multi-value.
            'interactions.*.end_time' => [['required_unless', 'interactions.*.type', 'pause', 'stop'], 'numeric'],
            // exclude_unless: position only validated for chapter/menu.
            'interactions.*.position' => [['exclude_unless', 'interactions.*.type', 'chapter', 'menu'], 'required', 'string'],
            // required_if: image_url required when type=image.
            'interactions.*.image_url' => [['required_if', 'interactions.*.type', 'image'], 'nullable', 'string'],
        ]);
    }
}

/**
 * @param  array<string, mixed>  $data
 * @return list<string>  sorted failing attribute keys
 */
function nativeConditionalFailures(array $data): array
{
    $errors = validator($data, [
        'interactions.*.type' => ['required', 'string'],
        'interactions.*.start_time' => ['required', 'numeric', 'min:0'],
        'interactions.*.end_time' => ['required_unless:interactions.*.type,pause,stop', 'numeric'],
        'interactions.*.position' => ['exclude_unless:interactions.*.type,chapter,menu', 'required', 'string'],
        'interactions.*.image_url' => ['required_if:interactions.*.type,image', 'nullable', 'string'],
    ])->errors()->keys();

    sort($errors);

    return $errors;
}

/**
 * @param  array<string, mixed>  $data
 * @return list<string>  sorted failing attribute keys
 */
function fluentConditionalFailures(array $data): array
{
    try {
        (new ConditionalParityValidator($data))->validate();

        return [];
    } catch (ValidationException $validationException) {
        $keys = array_keys($validationException->errors());
        sort($keys);

        return $keys;
    }
}

it('FluentValidator conditional verdicts match native Laravel', function (array $item): void {
    $data = ['interactions' => [$item]];

    expect(fluentConditionalFailures($data))
        ->toBe(nativeConditionalFailures($data), 'item: ' . json_encode($item));
})->with([
    // requiredUnless: type in (pause,stop) → end_time not required
    'pause, no end_time' => [['type' => 'pause', 'start_time' => 1.0]],
    'stop, no end_time' => [['type' => 'stop', 'start_time' => 1.0]],
    // requiredUnless: type not in list → end_time required
    'play, no end_time → error' => [['type' => 'play', 'start_time' => 1.0]],
    'play, with end_time' => [['type' => 'play', 'start_time' => 1.0, 'end_time' => 2.0]],
    // exclude_unless: position only required for chapter/menu
    'chapter, no position → error' => [['type' => 'chapter', 'start_time' => 1.0, 'end_time' => 2.0]],
    'chapter, with position' => [['type' => 'chapter', 'start_time' => 1.0, 'end_time' => 2.0, 'position' => 'top']],
    'button, no position ok' => [['type' => 'button', 'start_time' => 1.0, 'end_time' => 2.0]],
    'menu, no position → error' => [['type' => 'menu', 'start_time' => 1.0, 'end_time' => 2.0]],
    // required_if: image_url required when type=image
    'image, no url → error' => [['type' => 'image', 'start_time' => 1.0, 'end_time' => 2.0]],
    'image, with url' => [['type' => 'image', 'start_time' => 1.0, 'end_time' => 2.0, 'image_url' => 'x.png']],
    // missing start_time always fails
    'missing start_time' => [['type' => 'pause']],
]);

// =========================================================================
// exclude_* dependent-value coercion parity. The optimized pre-evaluation
// (preExcludeRules + ConditionalEvaluationPhase) must NOT pre-decide cases
// that need Laravel's own coercion — null/bool dependents compared against
// 'null'/'true'/'false', and associative (non-numeric) wildcard keys. It
// defers those to the validator so the verdict matches native Laravel.
// =========================================================================

/**
 * @param  array<string, mixed>  $rules  native rule strings keyed by wildcard path
 * @param  array<string, mixed>  $fluentRules
 * @param  array<string, mixed>  $data
 */
function assertFvExcludeParity(array $rules, array $fluentRules, array $data): void
{
    $native = validator($data, $rules)->errors()->keys();
    sort($native);

    $validator = new class ($data, $fluentRules) extends FluentValidator {};

    try {
        $validator->validate();
        $fluent = [];
    } catch (ValidationException $validationException) {
        $fluent = array_keys($validationException->errors());
    }

    sort($fluent);

    expect($fluent)->toBe($native);
}

it('exclude_unless with null dependent matches native (defers coercion)', function (): void {
    assertFvExcludeParity(
        ['items.*.detail' => ['exclude_unless:items.*.state,null', 'required', 'string']],
        ['items.*.detail' => [['exclude_unless', 'items.*.state', 'null'], 'required', 'string']],
        ['items' => [['state' => null]]], // state IS null → not excluded → required fires
    );
});

it('exclude_if with boolean dependent matches native (defers coercion)', function (): void {
    assertFvExcludeParity(
        [
            'items.*.flag' => ['boolean'],
            'items.*.name' => ['exclude_if:items.*.flag,true', 'required', 'string'],
        ],
        [
            'items.*.flag' => ['boolean'],
            'items.*.name' => [['exclude_if', 'items.*.flag', 'true'], 'required', 'string'],
        ],
        ['items' => [['flag' => true]]], // flag IS true → excluded → no error
    );
});

it('exclude_unless with associative-key wildcard matches native', function (): void {
    assertFvExcludeParity(
        ['items.*.extra' => ['exclude_unless:items.*.type,a', 'required', 'string']],
        ['items.*.extra' => [['exclude_unless', 'items.*.type', 'a'], 'required', 'string']],
        ['items' => ['foo' => ['type' => 'a']]], // type matches → not excluded → required fires
    );
});

it('exclude_unless on nested associative+numeric wildcard matches native', function (): void {
    // items is associative-keyed ('foo'); the dep items.*.type must resolve to
    // items.foo.type (the associative parent), not a numeric descendant. type
    // mismatches 'keep' → not excluded → required fires on the missing detail.
    assertFvExcludeParity(
        ['items.*.rows.*.detail' => ['exclude_unless:items.*.type,keep', 'required', 'string']],
        ['items.*.rows.*.detail' => [['exclude_unless', 'items.*.type', 'keep'], 'required', 'string']],
        ['items' => ['foo' => ['type' => 'drop', 'rows' => [['x' => 1]]]]],
    );
});

it('deferred exclude_if does not leak the excluded field into validated()', function (): void {
    // flag=true (a bool dependent → deferred to Laravel) AND name is present and
    // valid. The sibling `label` carries a plain fast-checkable rule so the
    // validator builds fast-checks — without which the fast-check path that
    // could re-add the excluded field never runs. Native excludes name from the
    // payload; the optimizer must not fast-check it back in. Asserts validated()
    // output, not just error keys.
    $data = ['items' => [['flag' => true, 'name' => 'present', 'label' => 'ok']]];

    $rules = static fn (mixed $excludeIf): array => [
        'items.*.flag' => ['boolean'],
        'items.*.label' => ['string'],
        'items.*.name' => [$excludeIf, 'string'],
    ];

    $native = validator($data, $rules('exclude_if:items.*.flag,true'))->validate();

    $validator = new class ($data, $rules(['exclude_if', 'items.*.flag', 'true'])) extends FluentValidator {};

    expect($validator->validate())->toBe($native)
        ->and($native)->toBe(['items' => [['flag' => true, 'label' => 'ok']]]); // name excluded, not leaked
});

it('compares a boolean field in an exclude rule as Laravel does', function (string $fieldRule, string $value, string $rule, bool $keeps): void {
    $rules = [
        'on' => $fieldRule,
        'code' => str_replace('items.*.', '', $rule),
        'items.*.on' => $fieldRule,
        'items.*.code' => $rule,
    ];
    $item = ['on' => $value, 'code' => 'x'];
    $expected = $keeps ? $item : ['on' => $value];
    $data = [...$item, 'items' => [$item]];

    expect(validator($data, $rules)->validated())->toEqual([...$expected, 'items' => [$expected]]);
    assertEntryPointParity($rules, $data, passes: true);
})->with([
    '1 is true, so exclude_unless keeps the field' => ['boolean', '1', 'exclude_unless:items.*.on,true|string', true],
    '1 is true, so exclude_if drops the field' => ['boolean', '1', 'exclude_if:items.*.on,true|string', false],
    '1 is true, so exclude_if after another rule drops the field' => ['boolean', '1', 'string|exclude_if:items.*.on,true', false],
    '0 is false, so exclude_if drops the field' => ['boolean', '0', 'exclude_if:items.*.on,false|string', false],
    '0 is not true, so exclude_unless drops the field' => ['boolean', '0', 'exclude_unless:items.*.on,true|string', false],
    '1 is not true without a boolean rule' => ['string', '1', 'exclude_unless:items.*.on,true|string', false],
]);

it('replaces a wildcard in a condition only with the wildcard keys of the rule key, as Laravel does', function (array $rules, array $item, bool $passes): void {
    assertEntryPointParity(stringKeyed(['items' => 'array', ...$rules]), ['items' => ['k' => $item]], $passes);
})->with([
    'exclude_if on a rule key without a wildcard' => [['items.k.b' => 'exclude_if:items.*.a,1|string'], ['a' => 1, 'b' => 'x'], true],
    'exclude_unless on a rule key without a wildcard' => [['items.k.b' => 'exclude_unless:items.*.a,1|string'], ['a' => 1, 'b' => 'x'], true],
    'required_unless after an exclude rule that does not match' => [['items.k.b' => 'exclude_if:items.k.a,2|required_unless:items.*.a,1|nullable|string'], ['a' => 1], false],
    'a condition with a key where the rule key has a wildcard' => [['items.*.rows.*.b' => 'exclude_if:items.k.rows.*.a,1|string'], ['rows' => [['a' => 1, 'b' => 'x']]], true],
]);

it('gives the errors that Laravel gives when a boolean field in an exclude rule holds an array', function (array $on, string $rule): void {
    $rules = ['on' => 'boolean', 'code' => $rule, 'items.*.on' => 'boolean', 'items.*.code' => str_replace(':on', ':items.*.on', $rule)];
    $item = ['on' => $on, 'code' => 1];
    $data = [...$item, 'items' => [$item]];

    expect(validator($data, $rules)->errors()->keys())->toBe(['on', 'code', 'items.0.on', 'items.0.code']);
    assertEntryPointParity($rules, $data, passes: false);
})->with([
    'an empty array is false' => [[], 'exclude_unless:on,false|string'],
    'a filled array is true' => [['x'], 'exclude_unless:on,true|string'],
]);

it('reads a field below an excluded field as Laravel does', function (string $order, string $sameRule, string $billingRule, ?string $billing, string $outcome): void {
    $all = ['address' => 'exclude_if:item.pickup,1|array', 'address.same' => $sameRule, 'billing' => $billingRule];
    $rules = ['items' => 'array'];

    foreach (['', 'items.*.'] as $prefix) {
        foreach (explode(', ', $order) as $field) {
            $rules[$prefix . $field] = str_replace('item.', $prefix, $all[$field]);
        }
    }

    $item = ['pickup' => '1', 'address' => ['same' => '1'], ...($billing === null ? [] : ['billing' => $billing])];
    $data = [...$item, 'items' => [$item]];

    if ($outcome !== 'fails') {
        expect(data_get(validator($data, $rules)->validated(), 'items.0.billing'))->toBe($outcome === 'keeps' ? $billing : null);
    }

    assertEntryPointParity($rules, $data, passes: $outcome !== 'fails');
})->skip(fn (): bool => ! laravelKeepsExcludedChildren(), 'Laravel removes the fields below an excluded field while its loop runs.')->with([
    // Laravel removes the field below after its loop, so each rule reads it in each order.
    'required_if before the field' => ['address, billing, address.same', 'boolean', 'required_if:item.address.same,true', null, 'fails'],
    'required_if before both' => ['billing, address, address.same', 'boolean', 'required_if:item.address.same,true', null, 'fails'],
    'required_if after the field' => ['address, address.same, billing', 'boolean', 'required_if:item.address.same,true', null, 'fails'],
    'exclude_unless before the field' => ['address, billing, address.same', 'boolean', 'exclude_unless:item.address.same,true|string', 'x', 'keeps'],
    'exclude_unless after the field' => ['address, address.same, billing', 'boolean', 'exclude_unless:item.address.same,true|string', 'x', 'keeps'],
    'exclude_if before the field' => ['address, billing, address.same', 'boolean', 'exclude_if:item.address.same,true|string', 'x', 'drops'],
    'exclude_if after the field' => ['address, address.same, billing', 'boolean', 'exclude_if:item.address.same,true|string', 'x', 'drops'],
    'exclude_if after a field without a boolean rule' => ['address, address.same, billing', 'string', 'exclude_if:item.address.same,1|string', 'x', 'drops'],
    'exclude_if after the field, where the address comes last' => ['address.same, billing, address', 'boolean', 'exclude_if:item.address.same,true|string', 'x', 'drops'],
]);

it('reads an excluded field with the data of the fields below it, as Laravel does', function (array $rules, array $item, bool $passes): void {
    $order = ['type' => 'pickup', 'address' => ['street' => 'Main St'], ...$item];
    $rules = stringKeyed(['orders' => 'array', 'orders.*.type' => 'required|string', ...$rules]);

    assertEntryPointParity($rules, ['orders' => [$order]], $passes);
})->skip(fn (): bool => ! laravelKeepsExcludedChildren(), 'Laravel removes the fields below an excluded field while its loop runs.')->with(static function (): iterable {
    $address = ['orders.*.address' => 'exclude_unless:orders.*.type,delivery|array', 'orders.*.address.street' => 'required|string'];

    yield 'required_without, and no value' => [[...$address, 'orders.*.pickup_point' => 'required_without:orders.*.address|string'], [], true];
    yield 'required_without, and a value' => [[...$address, 'orders.*.pickup_point' => 'required_without:orders.*.address|string'], ['pickup_point' => 'A1'], true];
    yield 'required_with' => [[...$address, 'orders.*.note' => 'required_with:orders.*.address'], [], false];
    yield 'exclude_without' => [[...$address, 'orders.*.note' => 'exclude_without:orders.*.address|string'], ['note' => 'x'], true];
    yield 'a rule in a tuple' => [[...$address, 'orders.*.note' => [['required_with', 'orders.*.address'], 'string']], [], false];
    yield 'an exclude rule that Laravel decides' => [['orders.*.address' => 'exclude_with:orders.*.type', 'orders.*.address.street' => 'string', 'orders.*.note' => 'required_with:orders.*.address'], [], false];
    yield 'a nested field' => [['orders.*.to.address' => 'exclude', 'orders.*.to.address.street' => 'string', 'orders.*.note' => 'required_with:orders.*.to.address'], ['to' => ['address' => ['street' => 'Main St']]], false];
    yield 'a field of one nested item' => [['orders.*.parts.*' => 'exclude', 'orders.*.parts.*.size' => 'integer', 'orders.*.note' => 'required_with:orders.*.parts.0'], ['parts' => [['size' => 1]]], false];
    yield 'a data key without a rule stays' => [[...$address, 'orders.*.note' => 'required_with:orders.*.address'], ['address' => ['street' => 'Main St', 'city' => 'Utrecht']], false];
    yield 'the rule comes before the address' => [['orders.*.note' => 'required_with:orders.*.address', ...$address], [], false];
    yield 'the rule comes before the street' => [['orders.*.address' => $address['orders.*.address'], 'orders.*.note' => 'required_with:orders.*.address', 'orders.*.address.street' => 'required|string'], [], false];
});

it('keeps the per-item path for a rule that reads an excluded field', function (array $rules): void {
    expect(ExcludeRulesNeedingExpansion::existIn(stringKeyed($rules)))->toBeFalse();
})->with([
    // Laravel skips these rules when it excludes the address.
    'only a field below it reads it' => [['address' => 'exclude_unless:type,delivery|array', 'address.street' => 'required_with:address|string', 'tags.*' => 'string']],
    'another field reads it' => [['address' => 'exclude_unless:type,delivery|array', 'address.street' => 'string', 'note' => 'required_with:address', 'tags.*' => 'string']],
]);

it('reads an item field with a number as its name next to an excluded field as Laravel does', function (mixed $value, bool $passes): void {
    $rules = ['items' => 'array', 'items.*.box' => 'exclude_if:items.*.type,a|array', 'items.*.box.size' => 'integer', 'items.*.0' => 'string'];

    assertEntryPointParity($rules, ['items' => [['type' => 'a', 'box' => ['size' => 'x'], 0 => $value]]], $passes);
})->with([
    'valid' => ['b', true],
    'invalid' => [5, false],
]);

it('skips the rules below an excluded field as Laravel does', function (string $parentField, string $otherField, string $otherRule, bool $passes): void {
    $parentRule = [$parentField => 'exclude_if:items.*.type,bag|array'];
    $otherRules = [$otherField => $otherRule];
    $meta = ['size' => 'x', 'box' => ['size' => 'x']];
    // The second item keeps the field, so its rules run.
    $data = ['items' => [['type' => 'bag', 'meta' => $meta, 'meta_size' => 'x', 'parts' => [$meta]], ['type' => 'box', 'meta' => [], 'meta_size' => 1]]];

    assertEntryPointParity(['items' => 'array', ...$parentRule, ...$otherRules], $data, $passes);
    assertEntryPointParity(['items' => 'array', ...$otherRules, ...$parentRule], $data, passes: false);
})->with([
    'a field' => ['items.*.meta', 'items.*.meta.size', 'integer', true],
    'a required field' => ['items.*.meta', 'items.*.meta.missing', 'required_if:items.*.type,bag', true],
    'a field with an exclude rule of its own' => ['items.*.meta', 'items.*.meta.size', 'exclude_if:items.*.type,box|integer', true],
    'a field two levels below' => ['items.*.meta', 'items.*.meta.box.size', 'integer', true],
    'a wildcard field' => ['items.*.meta', 'items.*.meta.*', 'integer', true],
    'a field of nested items' => ['items.*.parts.*', 'items.*.parts.*.size', 'integer', true],
    'a field of one nested item' => ['items.*.parts.*', 'items.*.parts.0.size', 'integer', true],
    'another field with the same start' => ['items.*.meta', 'items.*.meta_size', 'integer', false],
]);

it('runs a wildcard rule listed before the exclude rule of the field above it as Laravel does', function (array $excludeRules, string $child = 'items.*.meta.*'): void {
    $parentRule = ['items.*.meta' => [...$excludeRules, 'array']];
    $childRule = [$child => 'integer'];
    $data = ['items' => [['type' => 'bag', 'meta' => ['box' => ['size' => 'x']]], ['type' => 'box']]];

    assertEntryPointParity(['items' => 'array', ...$parentRule, ...$childRule], $data, passes: true);
    assertEntryPointParity(['items' => 'array', ...$childRule, ...$parentRule], $data, passes: false);
})->with([
    'exclude' => [['exclude']],
    'exclude_with' => [['exclude_with:items.*.type']],
    'exclude_with in a tuple' => [[['exclude_with', 'items.*.type']]],
    'exclude_without' => [['exclude_without:items.*.missing']],
    'an exclude rule object' => [[Rule::excludeIf(true)]],
    'exclude_if in camel case' => [['excludeIf:items.*.type,bag']],
    'exclude_with after an exclude_if that does not match' => [['exclude_if:items.*.type,box', 'exclude_with:items.*.meta']],
    'exclude_if' => [['exclude_if:items.*.type,bag']],
    'exclude_if on a field with a boolean rule' => [['exclude_if:items.*.type,bag', 'boolean']],
    'exclude_with and a field of nested items' => [['exclude_with:items.*.type'], 'items.*.meta.*.size'],
]);

it('keeps the per-item path when the item validator runs the rules around an excluded field in rule order', function (string $first, string $second): void {
    $rules = ['meta' => 'exclude_with:type|array', 'parts.*' => 'exclude_with:type|array'];

    expect(ExcludeRulesNeedingExpansion::existIn([$first => $rules[$first] ?? 'integer', $second => $rules[$second] ?? 'integer']))->toBeFalse();
})->with([
    'the field before the wildcard field' => ['meta', 'meta.*'],
    'a named field before the field above it' => ['meta.size', 'meta'],
    'two wildcard fields' => ['parts.*.size', 'parts.*'],
]);

it('runs a wildcard rule before the exclude rule of a field above a boolean field as Laravel does', function (): void {
    assertEntryPointParity(
        [
            'items' => 'array',
            'items.*.type' => 'required|string',
            'items.*.a.b.*' => 'integer',
            'items.*.a' => 'exclude_if:items.*.type,x|array',
            'items.*.a.b' => 'boolean',
        ],
        ['items' => [['type' => 'x', 'a' => ['b' => ['bad']]]]],
        passes: false,
    );
});

it('keeps the per-item path for an exclude_if listed after a wildcard field below it, which the item validator does not run', function (): void {
    expect(ExcludeRulesNeedingExpansion::existIn(['meta.*' => 'integer', 'meta' => 'exclude_if:type,bag|array']))->toBeFalse();
});

it('FluentValidator validates a mixed multi-item array like native', function (): void {
    $data = ['interactions' => [
        ['type' => 'pause', 'start_time' => 1.0],                                  // ok
        ['type' => 'chapter', 'start_time' => 2.0, 'end_time' => 3.0, 'position' => 'top'], // ok
        ['type' => 'image', 'start_time' => 4.0, 'end_time' => 5.0],               // image_url missing → error
        ['type' => 'play', 'start_time' => 6.0],                                   // end_time missing → error
    ]];

    expect(fluentConditionalFailures($data))->toBe(nativeConditionalFailures($data));
});
