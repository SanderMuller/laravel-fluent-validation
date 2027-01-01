<?php declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\Internal\ItemFieldChecks;
use SanderMuller\FluentValidation\Internal\ReferencedAttributes;
use SanderMuller\FluentValidation\Internal\WildcardFastChecks;

/**
 * @return array<string, mixed>
 */
function itemFieldResult(Illuminate\Validation\Validator $validator): array
{
    return $validator->fails() ? ['errors' => $validator->errors()->toArray()] : ['validated' => $validator->validated()];
}

/** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
function itemFieldCases(): array
{
    return iterator_to_array(itemFieldCaseList());
}

/** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
function itemFieldCaseList(): iterable
{
    $items = [['min' => 1, 'max' => 5], ['min' => 4, 'max' => 3], ['min' => '2', 'max' => 2.5]];

    yield 'gte on a field of the item' => [
        ['items' => $items],
        ['items.*.min' => 'required|numeric', 'items.*.max' => 'required|numeric|gte:items.*.min'],
    ];
    yield 'a referenced field that fails its own rules' => [
        ['items' => $items],
        ['items.*.min' => 'numeric|min:3', 'items.*.max' => 'numeric|gte:items.*.min'],
    ];
    yield 'a chain of comparisons' => [
        ['items' => [['a' => 1, 'b' => 2, 'c' => 3], ['a' => 3, 'b' => 2, 'c' => 1]]],
        ['items.*.a' => 'numeric', 'items.*.b' => 'numeric|gt:items.*.a', 'items.*.c' => 'numeric|gt:items.*.b'],
    ];
    yield 'same and different' => [
        ['items' => [['a' => 'x', 'b' => 'x', 'c' => 'y'], ['a' => 'x', 'b' => 'z', 'c' => 'x']]],
        ['items.*.a' => 'string', 'items.*.b' => 'string|same:items.*.a', 'items.*.c' => 'string|different:items.*.a'],
    ];
    yield 'a date after a field of the item and a literal date' => [
        ['items' => [['from' => '2025-01-01', 'to' => '2025-02-01'], ['from' => '2025-03-01', 'to' => '2025-02-01']]],
        ['items.*.from' => 'date|after:2024-01-01', 'items.*.to' => 'date|after:items.*.from'],
    ];
    yield 'a missing field and a scalar item' => [
        ['items' => [['max' => 5], 'text', ['min' => null, 'max' => 1]]],
        ['items.*.min' => 'nullable|numeric', 'items.*.max' => 'numeric|gte:items.*.min'],
    ];
    yield 'a reference outside the item' => [
        ['limit' => 3, 'items' => $items],
        ['limit' => 'numeric', 'items.*.max' => 'numeric|gte:limit'],
    ];
    yield 'date_equals on a field of the item' => [
        ['items' => [['a' => '2025-01-01', 'b' => '2025-01-01']]],
        ['items.*.a' => 'date', 'items.*.b' => 'date|date_equals:items.*.a'],
    ];
    yield 'a pattern that ends in a wildcard, compared with a key of its array' => [
        ['items' => ['min' => 2, 0 => 3, 1 => 1]],
        ['items' => 'array', 'items.*' => 'numeric|gte:items.min'],
    ];
    yield 'a date field below two wildcards, whose full path reads as a date' => [
        ['x' => [1 => [2 => ['from' => '2020-01-01', 'to' => '2025-01-01']]]],
        ['x.*.*.from' => 'date', 'x.*.*.to' => 'date|after:x.*.*.from'],
    ];
    yield 'a date field below a numeric key, whose full path reads as a date' => [
        ['x' => [1 => [2 => ['from' => '2020-01-01', 'to' => '2025-01-01']]]],
        ['x.1.*.from' => 'date', 'x.1.*.to' => 'date|after:x.1.*.from'],
    ];
    yield 'a date field whose full path reads as a date for a four-digit key' => [
        ['x' => [1000 => ['from' => '2020-01-01', 'to' => '2025-01-01']]],
        ['x.*.from' => 'date', 'x.*.to' => 'date|after:x.*.from'],
    ];
    yield 'a date field whose full path reads as a date for a word key' => [
        ['apr' => ['utc' => ['from' => '2020-01-01', 'to' => '2021-01-01']]],
        ['apr.*.from' => 'date', 'apr.*.to' => 'date|after:apr.*.from'],
    ];
    yield 'a date field whose full path Carbon reads as a date' => [
        ['x' => ['just now' => ['from' => '2020-01-01', 'to' => '2021-01-01']]],
        ['x.*.from' => 'date', 'x.*.to' => 'date|after:x.*.from'],
    ];
    yield 'a size comparison without a numeric rule elsewhere' => [
        ['other' => '12', 'top' => '5', 'items' => $items],
        ['top' => 'string|gte:other', 'other' => 'string', 'items.*.min' => 'numeric', 'items.*.max' => 'numeric|gte:items.*.min'],
    ];
    yield 'size comparisons of text, numbers and arrays in one item' => [
        ['items' => [
            ['a' => '20', 'b' => '10', 'c' => [1], 'd' => [1, 2], 'e' => 1, 'f' => 2],
            ['a' => 'abc', 'b' => '20', 'c' => [1, 2], 'd' => [1], 'e' => '3', 'f' => '2'],
            ['a' => '5', 'b' => 'abc', 'c' => [], 'd' => 'x', 'e' => null, 'f' => 'x'],
            ['a' => 'ab', 'b' => 'abc', 'c' => [1], 'd' => [1, 2], 'e' => '10', 'f' => '9'],
        ]],
        ['items.*.a' => 'string|lte:items.*.b', 'items.*.b' => 'string', 'items.*.c' => 'array', 'items.*.d' => 'array|gt:items.*.c', 'items.*.e' => 'nullable|numeric', 'items.*.f' => 'numeric|gte:items.*.e'],
    ];
    yield 'a comparison of numeric text before one of text' => [
        ['items' => [['a' => '20', 'b' => '100', 'c' => 'abc', 'd' => '12'], ['a' => '9', 'b' => '10', 'c' => 'ab', 'd' => '5']]],
        ['items.*.a' => 'string|lt:items.*.b', 'items.*.b' => 'string', 'items.*.c' => 'string|gt:items.*.d', 'items.*.d' => 'string|lt:items.*.b'],
    ];
}

/**
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $rules
 */
function expectItemFieldParity(array $data, array $rules): void
{
    $validator = new class ($data, $rules) extends FluentValidator {};
    $validator->excludeUnvalidatedArrayKeys = true;

    expect(itemFieldResult($validator))->toBe(itemFieldResult(Validator::make($data, $rules)));
}

it('matches Laravel for rules that compare with another field of the item', function (string $case): void {
    expectItemFieldParity(...itemFieldCases()[$case]);
})->with(array_keys(itemFieldCases()));

it('leaves to Laravel only the item attributes that fail or that a failing attribute reads', function (): void {
    $data = ['items' => [['min' => 1, 'max' => 5], ['min' => 4, 'max' => 3], ['min' => 2, 'max' => 2]]];
    $validator = new class ($data, ['items.*.min' => 'required|numeric', 'items.*.max' => 'required|numeric|gte:items.*.min']) extends FluentValidator {
        /** @var list<string> */
        public array $validatedByLaravel = [];

        protected function validateAttribute($attribute, $rule): void
        {
            $this->validatedByLaravel[] = $attribute;
            parent::validateAttribute($attribute, $rule);
        }
    };

    expect($validator->fails())->toBeTrue()
        ->and(array_values(array_unique($validator->validatedByLaravel)))->toBe(['items.1.min', 'items.1.max']);
});

it('builds an item check only for fields of the item that Laravel resolves per attribute', function (string $rule, ?array $fields, string $pattern = 'items.*.b'): void {
    $checks = ItemFieldChecks::build([$pattern => $rule]);

    expect(isset($checks[$pattern]) ? $checks[$pattern][1] : null)->toBe($fields);
})->with([
    'gte' => ['numeric|gte:items.*.a', ['a']],
    'two fields' => ['numeric|gte:items.*.a|lt:items.*.c', ['a', 'c']],
    'a literal date next to a field' => ['date|after:2024-01-01|before:items.*.from', ['from']],
    'a field outside the item' => ['numeric|gte:a', null],
    'a field of another pattern' => ['numeric|gte:other.*.a', null],
    'date_equals' => ['date|date_equals:items.*.a', null],
    'confirmed' => ['string|confirmed|same:items.*.a', null],
    'date_equals with a field outside the item' => ['date|date_equals:start|after:items.*.from', null],
    'a field name that reads as a date' => ['date|after:items.*.today', null],
    'a one-letter field name that reads as a time zone' => ['date|after:items.*.a', null],
    'a date field below two wildcards' => ['date|after:items.*.*.to', ['to'], 'items.*.*.b'],
    'a date field below a numeric key' => ['date|after:items.1.*.to', ['to'], 'items.1.*.b'],
    'a date field whose full path reads as a date for some keys' => ['date|after:x.*.to', ['to'], 'x.*.b'],
    'a size comparison below two wildcards' => ['numeric|gte:items.*.*.to', ['to'], 'items.*.*.b'],
    'a size comparison of text' => ['string|lte:items.*.a', ['a']],
    'a size comparison of arrays' => ['array|gt:items.*.a', ['a']],
    'a size comparison without a type rule' => ['gte:items.*.a', null],
    'no field' => ['numeric|min:1', null],
]);

it('pairs each referenced attribute with the attributes that name it', function (): void {
    $rules = ['items.0.a' => 'numeric', 'items.1.a' => 'numeric', 'items.0.b' => 'numeric|gte:items.*.a', 'items.1.b' => 'numeric|gte:items.*.a', 'top' => 'numeric', 'items.0.c' => 'numeric|gte:top', 'items.1.c' => 'numeric|gte:top'];
    $implicit = ['items.*.a' => ['items.0.a', 'items.1.a'], 'items.*.b' => ['items.0.b', 'items.1.b'], 'items.*.c' => ['items.0.c', 'items.1.c']];

    expect(ReferencedAttributes::withDependents($rules, $implicit, []))->toBe([
        'items.0.a' => ['items.0.b'],
        'items.1.a' => ['items.1.b'],
        'top' => ['items.0.c', 'items.1.c'],
    ]);
});

it('marks the dependents unknown when Laravel would not resolve a reference per attribute', function (): void {
    $rules = ['flat' => 'numeric|gte:items.*.a', 'items.0.a' => 'numeric', 'items.0.l.0' => 'numeric|gte:items.*.l.*.x', 'items.0.l.0.x' => 'numeric', 'items.0.y' => 'numeric|gte:items.*.l.*.x'];
    $implicit = ['items.*.a' => ['items.0.a'], 'items.*.l.*' => ['items.0.l.0'], 'items.*.l.*.x' => ['items.0.l.0.x'], 'items.*.y' => ['items.0.y']];

    expect(ReferencedAttributes::withDependents($rules, $implicit, []))->toBe(['items.0.l.0.x' => false, 'items.0.a' => false]);
});

it('removes a referenced attribute only when no attribute left in the rules reads it', function (): void {
    $passes = static fn (mixed $value): bool => is_int($value);
    $checks = WildcardFastChecks::of(['items.*.a' => $passes, 'items.*.b' => $passes], ['items.0.a' => 'items.*.a', 'items.1.a' => 'items.*.a', 'items.0.b' => 'items.*.b', 'items.1.b' => 'items.*.b'], ['items.0.a' => true, 'items.1.a' => true], [], ['items.0.a' => ['items.0.b'], 'items.1.a' => ['items.1.b']]);
    $data = ['items' => [['a' => 1, 'b' => 2], ['a' => 1, 'b' => 'x']]];
    $rules = ['items.0.a' => ['integer'], 'items.1.a' => ['integer'], 'items.0.b' => ['integer'], 'items.1.b' => ['integer']];
    $getValue = static fn (int|string $attribute): mixed => data_get($data, (string) $attribute);

    $removed = $checks->removePassing($rules, $rules, $data, $getValue);

    expect(array_keys($rules))->toBe(['items.0.a', 'items.1.a', 'items.1.b']);

    $checks->removePassingReferenced($rules, $rules, $removed, $getValue);

    expect(array_keys($rules))->toBe(['items.1.a', 'items.1.b'])
        ->and(array_keys($removed))->toBe(['items.0.b', 'items.0.a']);
});

it('removes a chain of referenced attributes from the end', function (): void {
    $passes = static fn (mixed $value): bool => is_int($value);
    $checks = WildcardFastChecks::of(['a.*.x' => $passes, 'a.*.y' => $passes], ['a.0.x' => 'a.*.x', 'a.0.y' => 'a.*.y'], ['a.0.x' => true, 'a.0.y' => true], [], ['a.0.x' => ['a.0.y'], 'a.0.y' => ['a.0.z']]);
    $rules = ['a.0.x' => ['integer'], 'a.0.y' => ['integer']];
    $removed = [];

    $checks->removePassingReferenced($rules, $rules, $removed, static fn (int|string $attribute): int => 1);

    expect($rules)
        ->toBeEmpty();
});

it('keeps a referenced attribute whose dependents are not known', function (): void {
    $checks = WildcardFastChecks::of(['a.*.x' => static fn (): bool => true], ['a.0.x' => 'a.*.x'], ['a.0.x' => true], [], ['a.0.x' => false]);
    $rules = ['a.0.x' => ['integer']];
    $removed = [];

    $checks->removePassingReferenced($rules, $rules, $removed, static fn (int|string $attribute): int => 1);

    expect($rules)->toHaveKey('a.0.x');
});

it('checks several fields of one parent like Laravel', function (array $item, bool $passes): void {
    $rules = [
        'items' => 'array',
        'items.*.style.top' => 'nullable|string',
        'items.*.style.width' => 'required|integer',
        'items.*.style.0' => 'nullable|integer',
        'items.*.style.border.width' => 'nullable|integer',
    ];

    assertEntryPointParity($rules, ['items' => [$item]], $passes);
})->with([
    'valid' => [['style' => ['top' => 'a', 'width' => 1, 0 => 2, 'border' => ['width' => 1]]], true],
    'invalid first field' => [['style' => ['top' => 1, 'width' => 1]], false],
    'invalid numbered field' => [['style' => ['width' => 1, 0 => 'x']], false],
    'invalid deeper field' => [['style' => ['width' => 1, 'border' => ['width' => 'x']]], false],
    'no required field' => [['style' => ['top' => 'a']], false],
    'no parent' => [[], false],
    'parent null' => [['style' => null], false],
    'parent a string' => [['style' => 'top'], false],
]);
