<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Internal\OutsideItemReferences;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// RuleSet validates a wildcard item with the item's data only, and reads a
// bare field name as a sibling. Laravel reads the top-level field, so the
// group goes to full expansion when the top-level data or an item has it.
// =========================================================================

/**
 * @param  array<array-key, mixed>  $array
 * @return array<string, string>
 */
function stringValues(array $array): array
{
    return array_filter(stringKeyed($array), is_string(...));
}

/**
 * @param  array<array-key, mixed>  $groupRules
 */
function readsOutsideItems(array $groupRules): bool
{
    return OutsideItemReferences::exist(stringKeyed($groupRules), 'items', ['mode' => 'strict', 'order_date' => '2025-06-01', 'items' => []]);
}

/**
 * @param  array<array-key, mixed>  $fluent
 * @param  array<array-key, mixed>  $native
 * @param  array<array-key, mixed>  $data
 */
function assertOutsideReferenceParity(array $fluent, array $native, array $data): void
{
    $data = stringKeyed($data);

    expect(RuleSet::from(stringKeyed($fluent))->check($data)->errors()->keys())
        ->toBe(validator($data, $native)->errors()->keys());
}

it('reports the same errors as native for references inside each()', function (array $fluent, array $native, array $data): void {
    assertOutsideReferenceParity($fluent, $native, $data);
})->with([
    'top-level date reference' => [
        ['order_date' => FluentRule::date()->required(), 'items' => FluentRule::array()->required()->each(['d' => FluentRule::date()->required()->after('order_date')])],
        ['order_date' => 'required|date', 'items' => 'required|array', 'items.*.d' => 'required|date|after:order_date'],
        ['order_date' => '2025-06-01', 'items' => [['d' => '2025-01-01'], ['d' => '2025-09-01']]],
    ],
    'top-level reference in a string rule' => [
        ['order_date' => 'required|date', 'items' => 'required|array', 'items.*.d' => 'required|date|after:order_date'],
        ['order_date' => 'required|date', 'items' => 'required|array', 'items.*.d' => 'required|date|after:order_date'],
        ['order_date' => '2025-06-01', 'items' => [['d' => '2025-01-01']]],
    ],
    'top-level conditional' => [
        ['mode' => FluentRule::string()->required(), 'items' => FluentRule::array()->required()->each(['x' => FluentRule::string()->requiredIf('mode', 'strict')])],
        ['mode' => 'required|string', 'items' => 'required|array', 'items.*.x' => 'required_if:mode,strict|string'],
        ['mode' => 'strict', 'items' => [['y' => 1]]],
    ],
    'bare name that is a sibling and a top-level field' => [
        ['start_date' => FluentRule::date()->required(), 'items' => FluentRule::array()->required()->each(['start_date' => FluentRule::date()->required(), 'd' => FluentRule::date()->required()->before('start_date')])],
        ['start_date' => 'required|date', 'items' => 'required|array', 'items.*.start_date' => 'required|date', 'items.*.d' => 'required|date|before:start_date'],
        ['start_date' => '2025-01-01', 'items' => [['start_date' => '2025-06-01', 'd' => '2025-03-01']]],
    ],
    // Laravel after 13.49 reads the field of the same item for `date_equals` too.
    'sibling path whose name parses as a date, date_equals' => [
        ['items' => FluentRule::array()->required()->each(['b' => FluentRule::date()->required(), 'd' => FluentRule::date()->required()->rule('date_equals:items.*.b')])],
        ['items' => 'required|array', 'items.*.b' => 'required|date', 'items.*.d' => 'required|date|date_equals:items.*.b'],
        ['items' => [['b' => '2025-01-01', 'd' => '2025-01-01'], ['b' => '2025-01-01', 'd' => '2025-01-02']]],
    ],
    'sibling path whose name parses as a date' => [
        ['items' => FluentRule::array()->required()->each(['s' => FluentRule::date()->required(), 'd' => FluentRule::date()->required()->after('items.*.s')])],
        ['items' => 'required|array', 'items.*.s' => 'required|date', 'items.*.d' => 'required|date|after:items.*.s'],
        ['items' => [['s' => '2025-01-01', 'd' => '2025-06-01']]],
    ],
    'sibling path' => [
        ['items' => FluentRule::array()->required()->each(['start' => FluentRule::date()->required(), 'end' => FluentRule::date()->required()->after('items.*.start')])],
        ['items' => 'required|array', 'items.*.start' => 'required|date', 'items.*.end' => 'required|date|after:items.*.start'],
        ['items' => [['start' => '2025-01-01', 'end' => '2025-06-01'], ['start' => '2025-06-01', 'end' => '2025-01-01']]],
    ],
    'bare name that only an item has' => [
        ['items' => FluentRule::array()->required()->each(['f' => FluentRule::string()->requiredIf('mode', 'strict')])],
        ['items' => 'required|array', 'items.*.f' => 'required_if:mode,strict|string'],
        ['items' => [['mode' => 'strict']]],
    ],
    'bare name that only some items have' => [
        ['items' => FluentRule::array()->required()->each(['f' => FluentRule::string()->requiredUnless('mode', 'loose')])],
        ['items' => 'required|array', 'items.*.f' => 'required_unless:mode,loose|string'],
        ['items' => [['a' => 1], ['mode' => 'loose'], ['mode' => 'x']]],
    ],
    'bare dotted name that only an item has' => [
        ['items' => FluentRule::array()->required()->each(['f' => FluentRule::string()->prohibitedIf('meta.mode', 'strict')])],
        ['items' => 'required|array', 'items.*.f' => 'prohibited_if:meta.mode,strict|string'],
        ['items' => [['meta' => ['mode' => 'strict'], 'f' => 'a']]],
    ],
    'bare comparison name that only an item has' => [
        ['items' => FluentRule::array()->required()->each(['f' => FluentRule::string()->same('other')])],
        ['items' => 'required|array', 'items.*.f' => 'string|same:other'],
        ['items' => [['other' => 'a', 'f' => 'a']]],
    ],
    'bare name that only an item has, flat string rule' => [
        ['items' => 'required|array', 'items.*.f' => 'required_with:mode|string'],
        ['items' => 'required|array', 'items.*.f' => 'required_with:mode|string'],
        ['items' => [['mode' => 'x']]],
    ],
    'in_array of a top-level list' => [
        ['allowed' => 'array', 'items' => FluentRule::array()->required()->each(['x' => FluentRule::string()->required()->inArray('allowed.*')])],
        ['allowed' => 'array', 'items' => 'required|array', 'items.*.x' => 'required|string|in_array:allowed.*'],
        ['allowed' => ['a', 'b'], 'items' => [['x' => 'a'], ['x' => 'z']]],
    ],
    'in_array of the other items' => [
        ['items' => FluentRule::array()->required()->each(['id' => FluentRule::string()->required(), 'parent' => FluentRule::string()->nullable()->rule('in_array:items.*.id')])],
        ['items' => 'required|array', 'items.*.id' => 'required|string', 'items.*.parent' => 'nullable|string|in_array:items.*.id'],
        ['items' => [['id' => 'a', 'parent' => null], ['id' => 'b', 'parent' => 'a'], ['id' => 'c', 'parent' => 'zz']]],
    ],
]);

it('reads a list that an exclude rule removes as native does in an item rule', function (array $rules, array $data): void {
    if (! laravelKeepsExcludedChildren()) {
        $this->markTestSkipped('Laravel removes the fields below an excluded field while its loop runs.');
    }

    $rules = stringKeyed($rules);
    $data = stringKeyed($data);
    $native = validator($data, $rules);
    $result = RuleSet::from($rules)->check($data);

    expect($result->errors()->toArray())->toBe($native->errors()->toArray());

    if ($native->errors()->isEmpty()) {
        expect($result->validated())->toBe($native->validated());
    }
})->with([
    'in_array of the excluded list' => [
        ['off' => 'boolean', 'allowed' => 'exclude_if:off,true|array', 'allowed.*' => 'string', 'items' => 'array', 'items.*.pick' => 'in_array:allowed.*'],
        ['off' => true, 'allowed' => ['a', 'b'], 'items' => [['pick' => 'a'], ['pick' => 'z']]],
    ],
    'required_with of a value in the excluded list' => [
        ['off' => 'boolean', 'allowed' => 'exclude_if:off,true|array', 'allowed.*' => 'string', 'items' => 'array', 'items.*.pick' => 'required_with:allowed.0'],
        ['off' => true, 'allowed' => ['a'], 'items' => [['name' => 'x'], ['pick' => 'z']]],
    ],
    'a list below the excluded field' => [
        ['off' => 'boolean', 'settings' => 'exclude_if:off,true|array', 'settings.allowed.*.id' => 'string', 'items' => 'array', 'items.*.pick' => 'in_array:settings.allowed.*.id'],
        ['off' => true, 'settings' => ['allowed' => [['id' => 'a']]], 'items' => [['pick' => 'a']]],
    ],
    'the item rule before the rule of the list' => [
        ['off' => 'boolean', 'items' => 'array', 'items.*.pick' => 'in_array:allowed.*', 'allowed' => 'exclude_if:off,true|array', 'allowed.*' => 'string'],
        ['off' => true, 'allowed' => ['a', 'b'], 'items' => [['pick' => 'a'], ['pick' => 'z']]],
    ],
    'a list that stays' => [
        ['off' => 'boolean', 'allowed' => 'exclude_if:off,true|array', 'allowed.*' => 'string', 'items' => 'array', 'items.*.pick' => 'in_array:allowed.*'],
        ['off' => false, 'allowed' => ['a', 'b'], 'items' => [['pick' => 'a']]],
    ],
]);

it('runs each rule as often as native when a group needs full expansion', function (array $rules, array $data): void {
    $rules = stringKeyed($rules);
    $data = stringKeyed($data);
    /** @var list<string> $calls */
    $calls = [];
    $counting = static function (string $attribute) use (&$calls): void {
        $calls[] = $attribute;
    };
    $rules = ['title' => ['required', $counting], 'lines' => 'array', 'lines.*.sku' => ['required', $counting], ...$rules];
    $data += ['title' => 't', 'lines' => [['sku' => 'a'], ['sku' => 'b']]];

    validator($data, $rules)->validate();
    $native = $calls;
    $calls = [];
    RuleSet::from($rules)->validate($data);

    expect($native)->toBe(['title', 'lines.0.sku', 'lines.1.sku'])
        ->and($calls)->toBe($native);
})->with([
    'a reference outside the item' => [
        ['allowed' => 'array', 'allowed.*' => 'string', 'items' => 'array', 'items.*.pick' => 'in_array:allowed.*'],
        ['allowed' => ['a'], 'items' => [['pick' => 'a']]],
    ],
    'a rule that compares the items' => [
        ['items' => 'array', 'items.*.id' => 'distinct'],
        ['items' => [['id' => 1], ['id' => 2]]],
    ],
    'an exclude rule in a group without a rule for its parent' => [
        ['items.*.type' => 'string', 'items.*.x' => 'exclude_if:items.*.type,a|string'],
        ['items' => [['type' => 'a', 'x' => 'y']]],
    ],
    'an item key with a dot' => [
        ['items' => 'array', 'items.*.id' => 'integer'],
        ['items' => ['a.b' => ['id' => 1]]],
    ],
    'a top-level exclude rule inside an item' => [
        ['items' => 'array', 'items.0.tags.1' => 'exclude_if:title,t|array', 'items.*.tags.*.z' => 'integer'],
        ['items' => [['tags' => [['z' => 1], ['z' => 'not an integer']]]]],
    ],
    'a top-level exclude rule object inside an item' => [
        ['items' => 'array', 'items.0.tags.1' => [Rule::excludeIf(true), 'array'], 'items.*.tags.*.z' => 'integer'],
        ['items' => [['tags' => [['z' => 1], ['z' => 'not an integer']]]]],
    ],
]);

it('keeps the per-item path for references inside the item and literal values', function (array $groupRules): void {
    expect(readsOutsideItems($groupRules))->toBeFalse();
})->with([
    'sibling path' => [['end' => 'date|after:items.*.start']],
    'sibling path in a tuple' => [['x' => [['required_if', 'items.*.type', 'a']]]],
    'several sibling paths' => [['x' => 'required_with:items.*.a,items.*.b']],
    'literal date' => [['d' => 'date|after:2025-01-01|before:tomorrow']],
    'numeric size' => [['n' => 'numeric|gt:10']],
    'comparison values of a conditional' => [['x' => 'required_if:items.*.type,order_date']],
    'unique table and column' => [['email' => 'unique:users,email']],
    'rules that name no field' => [['name' => 'required|string|in:order_date']],
    'bare name in neither the top-level data nor an item' => [['x' => 'required_if:flag,admin']],
]);

it('sends a group with a field outside the item to full expansion', function (array $groupRules): void {
    expect(readsOutsideItems($groupRules))->toBeTrue();
})->with([
    'top-level date reference' => [['d' => 'date|after:order_date']],
    'top-level conditional' => [['x' => 'required_if:mode,strict']],
    'top-level conditional in a tuple' => [['x' => [['required_if', 'mode', 'strict']]]],
    'top-level field after a sibling path' => [['x' => 'required_with:items.*.a,mode']],
    'top-level field after a sibling path in a tuple' => [['x' => [['required_with', 'items.*.a', 'mode']]]],
    'reference into another group' => [['x' => 'same:other.*.x']],
    'sibling path whose name parses as a date' => [['d' => 'date|after:items.*.now']],
    'in_array' => [['x' => 'in_array:items.*.id']],
    'fluent object' => [['d' => FluentRule::date()->after('order_date')]],
    'rule list with a validator-aware object' => [['d' => ['date', 'after:order_date', new class implements ValidationRule, ValidatorAwareRule {
        public function setValidator(Validator $validator): static
        {
            return $this;
        }

        public function validate(string $attribute, mixed $value, Closure $fail): void {}
    }]]],
]);

it('sends a group to full expansion when only an item has a bare name', function (): void {
    expect(OutsideItemReferences::exist(['x' => 'required_if:flag,admin'], 'items', ['items' => [['y' => 1], ['flag' => 'admin']]]))->toBeTrue()
        ->and(OutsideItemReferences::exist(['x' => 'required_if:flag,admin'], 'items', ['items' => [['y' => 1], 'scalar']]))->toBeFalse();
});

it('keeps a field in validated() when an exclude rule names a field that only an item has', function (): void {
    $data = ['items' => [['mode' => 'strict', 'f' => 'keep']]];
    $fluent = ['items' => FluentRule::array()->required()->each(['mode' => FluentRule::string(), 'f' => FluentRule::string()->excludeIf('mode', 'strict')])];
    $native = ['items' => 'required|array', 'items.*.mode' => 'string', 'items.*.f' => 'exclude_if:mode,strict|string'];

    expect(RuleSet::from($fluent)->validate($data))->toBe(validator($data, $native)->validated());
});

it('names a field as native does when a top-level field and an item field share the name', function (array $fluent, array $native, array $messages, array $attributes, array $data): void {
    $data = stringKeyed($data);
    $messages = stringValues($messages);
    $attributes = stringValues($attributes);

    expect(RuleSet::from(stringKeyed($fluent))->check($data, $messages, $attributes)->errors()->toArray())
        ->not->toBeEmpty()
        ->toBe(validator($data, $native, $messages, $attributes)->errors()->toArray());
})->with([
    'bare name with a label on the item field' => [
        ['items' => FluentRule::array()->each(['mode' => FluentRule::string()->nullable()->label('Item mode'), 'f' => FluentRule::string()->requiredWithout('mode')])],
        ['items' => 'array', 'items.*.mode' => 'nullable|string', 'items.*.f' => 'required_without:mode|string'],
        [], ['items.*.mode' => 'Item mode'],
        ['items' => [['f' => null]]],
    ],
    'bare comparison name with a label on the item field' => [
        ['items' => FluentRule::array()->each(['code' => FluentRule::string()->nullable()->label('Item code'), 'f' => FluentRule::string()->same('code')])],
        ['items' => 'array', 'items.*.code' => 'nullable|string', 'items.*.f' => 'string|same:code'],
        [], ['items.*.code' => 'Item code'],
        ['items' => [['f' => 'x']]],
    ],
    'bare name of an item field without labels' => [
        ['items' => FluentRule::array()->each(['mode' => FluentRule::string()->nullable(), 'f' => FluentRule::string()->requiredWithout('mode')])],
        ['items' => 'array', 'items.*.mode' => 'nullable|string', 'items.*.f' => 'required_without:mode|string'],
        [], [],
        ['items' => [['f' => null]]],
    ],
    'bare name with a label on both fields' => [
        ['mode' => FluentRule::string()->nullable()->label('Top mode'), 'items' => FluentRule::array()->each(['mode' => FluentRule::string()->nullable()->label('Item mode'), 'f' => FluentRule::string()->requiredWithout('mode')])],
        ['mode' => 'nullable|string', 'items' => 'array', 'items.*.mode' => 'nullable|string', 'items.*.f' => 'required_without:mode|string'],
        [], ['mode' => 'Top mode', 'items.*.mode' => 'Item mode'],
        ['items' => [['f' => null]]],
    ],
    'item field with a label on both fields' => [
        ['mode' => FluentRule::string()->nullable()->label('Top mode'), 'items' => FluentRule::array()->each(['mode' => FluentRule::string()->required()->label('Item mode')])],
        ['mode' => 'nullable|string', 'items' => 'array', 'items.*.mode' => 'required|string'],
        [], ['mode' => 'Top mode', 'items.*.mode' => 'Item mode'],
        ['items' => [['x' => 1]]],
    ],
    'item field with a label on the top-level field' => [
        ['mode' => FluentRule::string()->nullable()->label('Top mode'), 'items' => FluentRule::array()->each(['mode' => FluentRule::string()->required()])],
        ['mode' => 'nullable|string', 'items' => 'array', 'items.*.mode' => 'required|string'],
        [], ['mode' => 'Top mode'],
        ['items' => [['x' => 1]]],
    ],
    'full path with a label on both fields' => [
        ['mode' => FluentRule::string()->nullable()->label('Top mode'), 'items' => FluentRule::array()->each(['mode' => FluentRule::string()->nullable()->label('Item mode'), 'f' => FluentRule::string()->requiredWithout('items.*.mode')])],
        ['mode' => 'nullable|string', 'items' => 'array', 'items.*.mode' => 'nullable|string', 'items.*.f' => 'required_without:items.*.mode|string'],
        [], ['mode' => 'Top mode', 'items.*.mode' => 'Item mode'],
        ['items' => [['f' => null]]],
    ],
    'item field with a message for the top-level field' => [
        ['mode' => FluentRule::string()->required()->message('Top message'), 'items' => FluentRule::array()->each(['mode' => FluentRule::string()->required()])],
        ['mode' => 'required|string', 'items' => 'array', 'items.*.mode' => 'required|string'],
        ['mode.required' => 'Top message'], [],
        ['mode' => 'a', 'items' => [['x' => 1]]],
    ],
    'item field with a wildcard message for a top-level list' => [
        ['tags' => 'nullable|array', 'tags.*' => 'string', 'items' => 'array', 'items.*.tags' => 'array', 'items.*.tags.*' => 'string'],
        ['tags' => 'nullable|array', 'tags.*' => 'string', 'items' => 'array', 'items.*.tags' => 'array', 'items.*.tags.*' => 'string'],
        ['tags.*.string' => 'Top tag message'], [],
        ['items' => [['tags' => [1]]]],
    ],
    'item field with a wildcard label for a top-level list' => [
        ['tags' => 'nullable|array', 'tags.*' => 'string', 'items' => 'array', 'items.*.tags' => 'array', 'items.*.tags.*' => 'string'],
        ['tags' => 'nullable|array', 'tags.*' => 'string', 'items' => 'array', 'items.*.tags' => 'array', 'items.*.tags.*' => 'string'],
        [], ['tags.*' => 'Top tag'],
        ['items' => [['tags' => [1]]]],
    ],
    'item field with a message for the whole top-level field' => [
        ['mode' => 'nullable|string', 'items' => 'array', 'items.*.mode' => 'required|string'],
        ['mode' => 'nullable|string', 'items' => 'array', 'items.*.mode' => 'required|string'],
        ['mode' => 'Top whole message'], [],
        ['items' => [['x' => 1]]],
    ],
    'item field with a leading wildcard message and label' => [
        ['items' => 'array', 'items.*.mode' => 'required|string'],
        ['items' => 'array', 'items.*.mode' => 'required|string'],
        ['*.required' => 'Any required'], ['*' => 'Any field'],
        ['items' => [['x' => 1]]],
    ],
    'item field with a message for the full item path' => [
        ['items' => 'array', 'items.*.mode' => 'required|string'],
        ['items' => 'array', 'items.*.mode' => 'required|string'],
        ['*.*.mode.required' => 'Deep wildcard', 'items.*.mode' => ['string' => 'Whole item field']], ['items.*.mode' => 'Item mode'],
        ['items' => [['x' => 1], ['mode' => 5]]],
    ],
    'item field with a label and a message from the rule object' => [
        ['items' => FluentRule::array()->each(['mode' => FluentRule::string()->required()->label('Item mode')->message('Item required')])],
        ['items' => 'array', 'items.*.mode' => 'required|string'],
        ['items.*.mode.required' => 'Item required'], ['items.*.mode' => 'Item mode'],
        ['items' => [['x' => 1]]],
    ],
    'string item keys with a message for one item' => [
        ['items' => 'array', 'items.*.name' => 'required'],
        ['items' => 'array', 'items.*.name' => 'required'],
        ['items.b.name.required' => 'B message'], ['items.a.name' => 'A name'],
        ['items' => ['a' => ['x' => 1], 'b' => ['x' => 1]]],
    ],
    'bare name with a label on the top-level field' => [
        ['mode' => FluentRule::string()->nullable()->label('Top mode'), 'items' => FluentRule::array()->each(['f' => FluentRule::string()->requiredWithout('mode')])],
        ['mode' => 'nullable|string', 'items' => 'array', 'items.*.f' => 'required_without:mode|string'],
        [], ['mode' => 'Top mode'],
        ['items' => [['f' => null]]],
    ],
]);

it('keeps the per-item path for a top-level label on a field no item names', function (): void {
    $rules = ['title' => FluentRule::string()->nullable()->label('Title'), 'items' => FluentRule::array()->each(['name' => FluentRule::string()->required()])];

    expect(OutsideItemReferences::exist(['name' => 'required|string'], 'items', ['items' => [['x' => 1]]]))->toBeFalse()
        ->and(RuleSet::from($rules)->check(['items' => [['x' => 1]]])->errors()->toArray())
        ->toBe(['items.0.name' => ['The items.0.name field is required.']]);
});

it('keeps the per-item path for a bare name in a scalar each() or an item rule', function (array $groupRules): void {
    expect(OutsideItemReferences::exist(stringKeyed($groupRules), 'tags', ['tags' => ['a', 'b']]))->toBeFalse();
})->with([
    'scalar each()' => [['*' => 'required_with:mode|string']],
    'item rule and field rules' => [['*' => 'array', 'f' => 'required_with:mode']],
]);
