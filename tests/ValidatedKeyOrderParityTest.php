<?php declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Laravel's validated() sets the keys rule key by rule key, so its key order
// follows the rules, not the input. A fluent form request gives the same keys
// in the same order. RuleSet does too, except for the items of a list whose
// first rule key names a field, see KnownDifferencesTest. The names of the cases that Laravel up to 13.49 orders
// in another way start with `mixed`.
// =========================================================================

/** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
function validatedKeyOrderCases(): array
{
    return [
        'top-level rule order' => [['b' => 'string', 'a' => 'string'], ['a' => 'x', 'b' => 'y']],
        'field order in an item' => [['items.*.b' => 'string', 'items.*.a' => 'string'], ['items' => [['a' => 'x', 'b' => 'y']]]],
        'fields in an item with one missing' => [['items.*.c' => 'string', 'items.*.b' => 'string', 'items.*.a' => 'string'], ['items' => [['a' => 'x', 'c' => 'y'], ['a' => 'x', 'b' => 'y', 'c' => 'z'], ['c' => 'x', 'a' => 'y']]]],
        'fields in rule order in the first item only' => [['items.*.b' => 'string', 'items.*.a' => 'string'], ['items' => [['b' => 'x', 'a' => 'y'], ['a' => 'x', 'b' => 'y']]]],
        'fields of nested items' => [['o.*.n' => 'string', 'o.*.l' => 'array', 'o.*.l.*.q' => 'integer', 'o.*.l.*.p' => 'integer'], ['o' => [['l' => [['p' => 1, 'q' => 2], ['q' => 3, 'p' => 4]], 'n' => 'x'], ['n' => 'y', 'l' => [['p' => 5, 'q' => 6]]]]]],
        'fields of nested items in an ordered item' => [['o.*.n' => 'string', 'o.*.l.*.q' => 'integer', 'o.*.l.*.p' => 'integer'], ['o' => [['n' => 'x', 'l' => [['q' => 1, 'p' => 2]]], ['n' => 'y', 'l' => ['k' => ['p' => 5, 'q' => 6]]]]]],
        'fields of nested items with the same string key' => [['o.*.n' => 'string', 'o.*.l.*.q' => 'integer', 'o.*.l.*.p' => 'integer'], ['o' => [['n' => 'x', 'l' => ['k' => ['p' => 1, 'q' => 2]]], ['n' => 'y', 'l' => ['k' => ['q' => 3, 'p' => 4]]]]]],
        'fields of nested items with a rule key that names one item' => [['o.*.l.*.a' => 'integer', 'o.*.l.1.c' => 'integer', 'o.*.l.*.b' => 'integer', 'o.*.l.*.c' => 'integer'], ['o' => [['l' => [['a' => 1, 'b' => 2, 'c' => 3], ['a' => 4, 'b' => 5, 'c' => 6]]]]]],
        'nested items that a list decides the order of' => [['o.*.l.*.t.*' => 'string', 'o.*.l.*.a' => 'integer'], ['o' => [['l' => [['a' => 1], ['t' => ['x'], 'a' => 2]]]]]],
        'fields of an array in an item' => [['items.*.m.b' => 'string', 'items.*.m.a' => 'string', 'items.*.t' => 'string'], ['items' => [['t' => 'x', 'm' => ['a' => 'y', 'b' => 'z']], ['m' => ['b' => 'x', 'a' => 'y'], 't' => 'z']]]],
        'fields with a number as the name' => [['items.*.7' => 'string', 'items.*.a' => 'string', 'items.*.0' => 'string'], ['items' => [[0 => 'x', 7 => 'y', 'a' => 'z']]]],
        'a field whose rule keys do not follow each other' => [['items.*.a.x' => 'string', 'items.*.b' => 'string', 'items.*.a.y' => 'string'], ['items' => [['b' => 'x', 'a' => ['y' => 'y', 'x' => 'z']], ['b' => 'x', 'a' => ['x' => 'z']]]]],
        'a field and an unknown field' => [['items.*.b' => 'string', 'items.*.a' => 'string'], ['items' => [['z' => 1, 'a' => 'x', 'b' => 'y'], ['a' => 'x', 'z' => 1, 'b' => 'y']]]],
        'mixed items' => [['items.*' => 'nullable'], ['items' => [[1], 'x']]],
        'mixed items under an array rule' => [['items' => 'array', 'items.*' => 'nullable'], ['items' => [[1], 'x']]],
        'mixed items under a list rule' => [['items' => 'list', 'items.*' => 'nullable'], ['items' => [[1], 'x']]],
        'mixed items under a second wildcard' => [['items.*.tags.*' => 'nullable'], ['items' => [['tags' => [[1]]], ['tags' => ['b']]]]],
        'tags in one item only' => [['items.*.tags.*' => 'string', 'items.*.a' => 'integer'], ['items' => [['a' => 1], ['tags' => ['x'], 'a' => 2]]]],
        'mixed tags in one item' => [['items.*.tags.*' => 'nullable'], ['items' => [['tags' => [[1], 'a']]]]],
        'a skipped array before a later field' => [['o.r' => 'nullable|array', 'o.r.*' => 'required', 'flag' => 'nullable'], ['flag' => 0, 'o' => ['r' => [[true]]]]],
        'an array that nothing below sets' => [['r' => 'array', 'r.*.l.*.a' => 'nullable', 'flag' => 'nullable'], ['flag' => 1, 'r' => [[true]]]],
        'an explicit item key under a wildcard' => [['o.r' => 'nullable|array', 'o.r.*' => 'nullable', 'o.r.1.a' => 'required', 'flag' => 'nullable'], ['flag' => 1, 'o' => ['r' => [['f' => 1, 'a' => 0], ['b' => 7, 'a' => -1], [0]]]]],
        'an item that no deeper rule sets a value in' => [['items' => 'array', 'items.*' => 'array', 'items.*.tags.*' => 'string'], ['items' => [['k' => 'a', 'tags' => []], ['k' => 'b', 'tags' => ['x']]]]],
        'an array that no deeper rule sets a value in' => [['o' => 'array', 'o.tags.*' => 'string', 'items.*' => 'nullable'], ['o' => ['k' => 'a', 'tags' => []], 'items' => [1]]],
        'an array whose rules below are excluded' => [['r' => 'list', 'r.*.a' => 'exclude_if:flag,1|nullable', 'flag' => 'nullable'], ['flag' => 1, 'r' => [[true, 1], true]]],
        'a top-level key with an escaped dot' => [['b' => 'string', 'a\\.x' => 'string'], ['a.x' => 'v', 'b' => 'y']],
        'mixed items next to a key with an escaped dot' => [['items.*' => 'nullable', 'c\\.d' => 'nullable'], ['c.d' => 1, 'items' => [[1], 'x']]],
        'mixed items in a list with an escaped dot' => [['it\\.ems.*' => 'nullable', 'z' => 'nullable'], ['z' => 1, 'it.ems' => [[1], 'x']]],
        'mixed tags below an item rule that sets the whole item' => [['items.*' => 'required', 'items.*.tags.*' => 'nullable'], ['items' => [['tags' => [['v' => 'ab'], '']]]]],
        'mixed tags below a later item rule that sets the whole item' => [['items.*.tags.*' => 'nullable', 'items.*' => 'required'], ['items' => [['tags' => [['v' => 'ab'], '']]]]],
        'mixed tags below a top-level rule that sets the whole list' => [['items' => 'required', 'items.*.tags.*' => 'nullable'], ['items' => [['tags' => [['v' => 'ab'], '']]]]],
        'an item that an exclude rule empties' => [['items.*' => 'max:3', 'items.*.a' => 'exclude_unless:items.*.b,b|present'], ['items' => [['a' => 22, 'b' => 'b'], ['a' => 'x']]]],
        'items that an exclude rule empties under an array rule' => [['items' => 'array', 'items.*' => 'array', 'items.*.a' => 'exclude_unless:items.*.b,b|string'], ['items' => [['a' => 'y', 'b' => 'b'], ['a' => 'bad', 'b' => ''], ['a' => 'x']]]],
    ];
}

/** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
function itemOrderCases(): array
{
    return [
        'items' => [['items.*.a' => 'nullable', 'items.*.b' => 'nullable'], ['items' => [['b' => 1], ['a' => 2, 'b' => 3]]]],
        'nested items' => [['o.*.l.*.a' => 'nullable', 'o.*.l.*.b' => 'nullable'], ['o' => [['l' => [['b' => 1], ['a' => 2, 'b' => 3]]], ['l' => [['a' => 1]]]]]],
    ];
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 */
function validatedByFluentFormRequest(array $rules, array $data): mixed
{
    $request = new class extends FluentFormRequest {
        /** @var array<string, mixed> */
        public static array $orderedRules = [];

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return self::$orderedRules;
        }
    };
    $request::$orderedRules = $rules;
    $request = $request::createFrom(Request::create('/test', 'POST', $data));
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));

    $request->validateResolved();

    return $request->validated();
}

it('orders the validated keys like native Laravel in RuleSet', function (string $case): void {
    if (str_starts_with($case, 'mixed ') && ! laravelKeepsArraysInDataOrder()) {
        $this->markTestSkipped('Laravel lists the items that hold an array last.');
    }

    [$rules, $data] = validatedKeyOrderCases()[$case];

    expect(RuleSet::from($rules)->check($data)->validated())->toBe(validator($data, $rules)->validated());
})->with(array_keys(validatedKeyOrderCases()));

it('orders the validated keys like native Laravel in a fluent form request', function (string $case): void {
    if (str_starts_with($case, 'mixed ') && ! laravelKeepsArraysInDataOrder()) {
        $this->markTestSkipped('Laravel lists the items that hold an array last.');
    }

    [$rules, $data] = validatedKeyOrderCases()[$case];
    expect(validatedByFluentFormRequest($rules, $data))->toBe(validator($data, $rules)->validated());
})->with(array_keys(validatedKeyOrderCases()));

it('puts the items without the first field last in a fluent form request, as native Laravel does', function (string $case): void {
    [$rules, $data] = itemOrderCases()[$case];

    expect(validatedByFluentFormRequest($rules, $data))->toBe(validator($data, $rules)->validated());
})->with(array_keys(itemOrderCases()));

it('orders the validated keys like native Laravel in RuleSet when the factory keeps unvalidated keys', function (string $case): void {
    if (str_starts_with($case, 'mixed ') && ! laravelKeepsArraysInDataOrder()) {
        $this->markTestSkipped('Laravel lists the items that hold an array last.');
    }

    [$rules, $data] = validatedKeyOrderCases()[$case];
    Validator::includeUnvalidatedArrayKeys();

    try {
        expect(RuleSet::from($rules)->check($data)->validated())->toBe(validator($data, $rules)->validated());
    } finally {
        Validator::excludeUnvalidatedArrayKeys();
    }
})->with(array_keys(validatedKeyOrderCases()));

it('orders the validated keys like native Laravel in RuleSet with dropUnknownFields when the factory keeps unvalidated keys', function (string $case): void {
    if (str_starts_with($case, 'mixed ') && ! laravelKeepsArraysInDataOrder()) {
        $this->markTestSkipped('Laravel lists the items that hold an array last.');
    }

    [$rules, $data] = validatedKeyOrderCases()[$case];
    Validator::includeUnvalidatedArrayKeys();

    try {
        $native = validator($data, $rules);
        $native->excludeUnvalidatedArrayKeys = true;

        expect(RuleSet::from($rules)->dropUnknownFields()->check($data)->validated())->toBe($native->validated());
    } finally {
        Validator::excludeUnvalidatedArrayKeys();
    }
})->with(array_keys(validatedKeyOrderCases()));
