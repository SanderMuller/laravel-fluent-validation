<?php declare(strict_types=1);

use SanderMuller\FluentValidation\Internal\AttributeWildcards;
use SanderMuller\FluentValidation\Internal\ConditionalEvaluationPhase;
use SanderMuller\FluentValidation\Internal\ConditionalVerdict;

/**
 * Direct unit coverage for {@see ConditionalEvaluationPhase}. Previously
 * exercised only transitively via OptimizedValidator integration tests;
 * extracting the class made these branches reachable in isolation.
 */
it('indexes exclude_unless tuples', function (): void {
    $phase = new ConditionalEvaluationPhase();

    $rules = [
        'name' => [['exclude_unless', 'type', 'A', 'B'], 'string'],
        'age' => ['integer'],
    ];

    expect($phase->indexConditionalAttrs($rules))->toBe([
        'name' => [
            ['action' => 'exclude_unless', 'field' => 'type', 'values' => ['A', 'B']],
        ],
    ]);
});

it('indexes exclude_if tuples', function (): void {
    $phase = new ConditionalEvaluationPhase();

    $rules = [
        'name' => [['exclude_if', 'type', 'X']],
    ];

    expect($phase->indexConditionalAttrs($rules))->toBe([
        'name' => [
            ['action' => 'exclude_if', 'field' => 'type', 'values' => ['X']],
        ],
    ]);
});

it('skips non-conditional tuples', function (): void {
    $phase = new ConditionalEvaluationPhase();

    $rules = [
        'name' => [['required_if', 'other', 'Y']],
        'age' => 'integer',
    ];

    expect($phase->indexConditionalAttrs($rules))
        ->toBeEmpty();
});

it('skips malformed tuples (under 3 elements)', function (): void {
    $phase = new ConditionalEvaluationPhase();

    $rules = [
        'name' => [['exclude_unless', 'type']],
    ];

    expect($phase->indexConditionalAttrs($rules))
        ->toBeEmpty();
});

it('skips tuples with non-string field', function (): void {
    $phase = new ConditionalEvaluationPhase();

    $rules = [
        'name' => [['exclude_unless', 123, 'A']],
    ];

    expect($phase->indexConditionalAttrs($rules))
        ->toBeEmpty();
});

it('exclude_unless excludes when value not in list', function (): void {
    $phase = new ConditionalEvaluationPhase();
    $tuples = [
        ['action' => 'exclude_unless', 'field' => 'type', 'values' => ['A', 'B']],
    ];

    $excluded = $phase->evaluate('name', $tuples, fn (): string => 'C');

    expect($excluded)->toBe(ConditionalVerdict::Exclude);
});

it('exclude_unless does not exclude when value in list', function (): void {
    $phase = new ConditionalEvaluationPhase();
    $tuples = [
        ['action' => 'exclude_unless', 'field' => 'type', 'values' => ['A', 'B']],
    ];

    $excluded = $phase->evaluate('name', $tuples, fn (): string => 'A');

    expect($excluded)->toBe(ConditionalVerdict::NotExcluded);
});

it('exclude_if excludes when value in list', function (): void {
    $phase = new ConditionalEvaluationPhase();
    $tuples = [
        ['action' => 'exclude_if', 'field' => 'type', 'values' => ['X']],
    ];

    $excluded = $phase->evaluate('name', $tuples, fn (): string => 'X');

    expect($excluded)->toBe(ConditionalVerdict::Exclude);
});

it('exclude_if does not exclude when value not in list', function (): void {
    $phase = new ConditionalEvaluationPhase();
    $tuples = [
        ['action' => 'exclude_if', 'field' => 'type', 'values' => ['X']],
    ];

    $excluded = $phase->evaluate('name', $tuples, fn (): string => 'Y');

    expect($excluded)->toBe(ConditionalVerdict::NotExcluded);
});

it('caches getValue lookups across tuples in one evaluate call', function (): void {
    $phase = new ConditionalEvaluationPhase();
    $callCount = 0;
    $getValue = function () use (&$callCount): string {
        ++$callCount;

        return 'A';
    };

    $tuples = [
        ['action' => 'exclude_unless', 'field' => 'type', 'values' => ['A']],
    ];

    $phase->evaluate('first', $tuples, $getValue);
    $phase->evaluate('second', $tuples, $getValue);

    expect($callCount)->toBe(1);
});

it('decides a non-scalar dependent like native (array never matches a string value)', function (): void {
    // A non-scalar dependent (array) is compared strictly against the value
    // list, mirroring Laravel's in_array: an array is never equal to ''. So
    // exclude_if does not fire → NotExcluded (not Defer). The matcher decides
    // null/bool/non-scalar correctly now; Defer is reserved for an unresolved
    // wildcard whose position has no matching attribute segment.
    $phase = new ConditionalEvaluationPhase();
    $tuples = [
        ['action' => 'exclude_if', 'field' => 'type', 'values' => ['']],
    ];

    $excluded = $phase->evaluate('name', $tuples, fn (): array => ['array', 'is', 'not', 'scalar']);

    expect($excluded)->toBe(ConditionalVerdict::NotExcluded);
});

it('defers only when a wildcard position has no matching attribute segment', function (): void {
    // attribute 'name' has one segment (index 0); the dep 'a.*.type' wildcard
    // sits at index 1 with no attribute segment to map to → stays a wildcard → Defer.
    $phase = new ConditionalEvaluationPhase();
    $tuples = [
        ['action' => 'exclude_unless', 'field' => 'a.*.type', 'values' => ['a']],
    ];

    expect($phase->evaluate('name', $tuples, fn (): string => 'x'))
        ->toBe(ConditionalVerdict::Defer);
});

it('replaces a wildcard in a condition with the wildcard key of the attribute', function (string $pattern, string $attribute, string $field, string $resolved): void {
    $wildcards = new AttributeWildcards([$pattern => [$attribute]]);

    expect($wildcards->resolve($attribute, $field))->toBe($resolved);
})->with([
    'an index' => ['interactions.*.style.top', 'interactions.5.style.top', 'interactions.*.type', 'interactions.5.type'],
    'a string key' => ['items.*.rows.*.extra', 'items.foo.rows.0.extra', 'items.*.type', 'items.foo.type'],
    'two wildcards' => ['a.*.b.*.c', 'a.3.b.7.c', 'a.*.b.*.flag', 'a.3.b.7.flag'],
    'a wildcard after another path' => ['items.*.subs.*.code', 'items.0.subs.1.code', 'items.*.group.rows.*.type', 'items.0.group.rows.*.type'],
    'a wildcard below another field' => ['items.*.x', 'items.0.x', 'other.*.type', 'other.*.type'],
    'a wildcard where the rule key has a key' => ['items.*.rows.0.x', 'items.5.rows.0.x', 'items.*.rows.*.type', 'items.5.rows.*.type'],
    'a key where the rule key has a wildcard' => ['items.*.rows.*.x', 'items.5.rows.0.x', 'items.5.rows.*.type', 'items.5.rows.*.type'],
    'an escaped dot in a key' => ['items.*.x', 'items.a\\.b.x', 'items.*.type', 'items.*.type'],
]);

it('leaves a wildcard in a condition of a rule key without a wildcard', function (): void {
    expect((new AttributeWildcards(['items.*.x' => ['items.0.x']]))->resolve('items.0.y', 'items.*.type'))->toBe('items.*.type');
});

it('evaluate resolves wildcard before lookup', function (): void {
    $phase = new ConditionalEvaluationPhase(wildcards: new AttributeWildcards(['items.*.name' => ['items.2.name']]));
    $captured = null;
    $getValue = function (string $field) use (&$captured): string {
        $captured = $field;

        return 'X';
    };

    $tuples = [
        ['action' => 'exclude_if', 'field' => 'items.*.flag', 'values' => ['X']],
    ];

    $phase->evaluate('items.2.name', $tuples, $getValue);

    expect($captured)->toBe('items.2.flag');
});
