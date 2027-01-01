<?php declare(strict_types=1);

use Brick\Math\Exception\NumberFormatException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\FastCheckCompiler;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

/**
 * Parity suite: for every fast-checkable rule, the compiled closure's
 * pass/fail verdict MUST match Laravel's validator across a grid of
 * edge values (null, '', [], scalars, type mismatches). A drift here
 * means the fast path silently accepts input Laravel would reject
 * (or the reverse) — the same class of bug as the `filled` regression.
 *
 * Only value-present cases are tested. The fast-check wrapper handles
 * absence via `array_key_exists` before the closure runs, so absence
 * isn't the closure's responsibility.
 */

/** @return list<mixed> */
function parityValues(): array
{
    return [
        null,
        '',
        '0',
        '1',
        'abc',
        'abcdef',
        'a@b.co',
        '2026-01-01',
        0,
        1,
        5,
        -1,
        true,
        false,
        [],
        ['a'],
        ['a', 'b'],
        ['a', 'b', 'c', 'd', 'e', 'f'],
    ];
}

/** @return list<string> */
function parityRules(): array
{
    return [
        'required',
        'string',
        'string|max:5',
        'string|min:2',
        'string|min:2|max:5',
        'numeric',
        'numeric|min:1',
        'numeric|max:10',
        'integer',
        'integer|min:1',
        'boolean',
        'array',
        'array|min:1',
        'array|max:2',
        'email',
        'url',
        'ip',
        'uuid',
        'ulid',
        'date',
        'in:a,b,c',
        'not_in:x,y',
        'alpha',
        'alpha_dash',
        'alpha_num',
        'accepted',
        'declined',
        'regex:/^[a-z]+$/',
        'required|string',
        'required|array|min:1',
        'required|integer|min:1|max:10',
        'nullable|string|max:5',
        'nullable|accepted',
        'nullable|declined',
        'nullable|required',
        'sometimes|string',
        'sometimes|required|string',
        'date|after:2025-01-01',
        'date|before:2030-01-01',
        'date_format:Y-m-d',
        'not_regex:/[a-z]+/',
    ];
}

/** @return list<array{0: string, 1: mixed}> */
function parityGrid(): array
{
    $grid = [];

    foreach (parityRules() as $rule) {
        foreach (parityValues() as $value) {
            $grid[] = [$rule, $value];
        }
    }

    return $grid;
}

it('fast-check closure verdict matches Laravel validator', function (string $rule, mixed $value): void {
    $closure = FastCheckCompiler::compile($rule);

    if (! $closure instanceof Closure) {
        // Rule not fast-checkable — nothing to compare.
        $this->markTestSkipped('Rule not fast-checkable — no closure to compare.');

    }

    assert($closure instanceof Closure);
    $fastResult = $closure($value);
    $laravelResult = Validator::make(['f' => $value], ['f' => $rule])->passes();

    expect($fastResult)->toBe(
        $laravelResult,
        sprintf(
            'Parity drift for rule "%s" with value %s: fast=%s, Laravel=%s',
            $rule,
            var_export($value, true),
            $fastResult ? 'pass' : 'fail',
            $laravelResult ? 'pass' : 'fail',
        ),
    );
})->with(parityGrid());

/**
 * Parity grid for item-aware date field-ref rules. The closure receives both
 * the target value and the item array (so `after:start_date` can resolve).
 *
 * @return iterable<string, array{string, mixed, array<string, mixed>}>
 */
function itemAwareDateParityGrid(): iterable
{
    $rules = [
        'required|date|after:start_date',
        'required|date|before:start_date',
        'required|date|after_or_equal:start_date',
        'required|date|before_or_equal:start_date',
        'required|date|date_equals:start_date',
        'nullable|date|after:start_date',
        'nullable|date|before:start_date',
        'nullable|date|after_or_equal:start_date',
        'nullable|date|before_or_equal:start_date',
        'nullable|date|date_equals:start_date',

        // date_format + field-ref: Laravel honors the custom format when
        // parsing both sides AND returns true when the referenced field is
        // missing/null. Our simple strtotime-based path can't match this
        // correctly, so these rules must bail to slow path (compile returns
        // null and the test trivially skips).
        'required|date_format:d/m/Y|before:start_date',
        'required|date_format:d/m/Y|after:start_date',
        'required|date_format:Y-m-d|date_equals:start_date',
    ];

    $items = [
        'both-valid-after' => ['value' => '2030-06-05', 'start_date' => '2030-06-01'],
        'both-valid-before' => ['value' => '2030-05-15', 'start_date' => '2030-06-01'],
        'both-valid-equal' => ['value' => '2030-06-01', 'start_date' => '2030-06-01'],
        'same-day-other-time' => ['value' => '2030-06-01 10:00', 'start_date' => '2030-06-01'],
        'value-invalid-date' => ['value' => 'not-a-date', 'start_date' => '2030-06-01'],
        'ref-invalid-date' => ['value' => '2030-06-01', 'start_date' => 'not-a-date'],
        'value-null' => ['value' => null, 'start_date' => '2030-06-01'],
        'value-empty' => ['value' => '', 'start_date' => '2030-06-01'],
        'ref-null' => ['value' => '2030-06-01', 'start_date' => null],
        'ref-missing' => ['value' => '2030-06-01'],
    ];

    foreach ($rules as $rule) {
        foreach ($items as $itemLabel => $item) {
            $value = $item['value'];
            yield "{$rule} :: {$itemLabel}" => [$rule, $value, $item];
        }
    }
}

it('item-aware fast-check verdict matches Laravel validator for date field-refs', function (string $rule, mixed $value, array $item): void {
    $closure = FastCheckCompiler::compileWithItemContext($rule);

    if (! $closure instanceof Closure) {
        // Rule not item-aware fast-checkable — skip.
        $this->markTestSkipped('Rule not fast-checkable — no closure to compare.');

    }

    /** @var array<string, mixed> $item */
    assert($closure instanceof Closure);
    $fastResult = $closure($value, $item);

    // Laravel needs the full item context for field-ref rules.
    $laravelResult = Validator::make($item, ['value' => $rule])->passes();

    expect($fastResult)->toBe(
        $laravelResult,
        sprintf(
            'Parity drift for rule "%s" on item %s: fast=%s, Laravel=%s',
            $rule,
            (string) json_encode($item, JSON_UNESCAPED_SLASHES),
            $fastResult ? 'pass' : 'fail',
            $laravelResult ? 'pass' : 'fail',
        ),
    );
})->with(itemAwareDateParityGrid());

/**
 * Parity grid for item-aware `same:FIELD` and `different:FIELD` rules.
 * Laravel's `validateSame` / `validateDifferent` use strict `===` / `!==`
 * against the referenced field resolved via `Arr::get($data, FIELD)`.
 *
 * @return iterable<string, array{string, mixed, array<string, mixed>}>
 */
function itemAwareSameDifferentParityGrid(): iterable
{
    $rules = [
        'required|same:other',
        'required|different:other',
        'nullable|same:other',
        'nullable|different:other',
        'required|string|same:other',
        'required|string|different:other',

        // Bare rules without required/nullable/type — these should still
        // run the equality check against null values. Laravel does; our
        // fast path must too.
        'same:other',
        'different:other',
    ];

    $items = [
        'equal-strings' => ['value' => 'foo', 'other' => 'foo'],
        'different-strings' => ['value' => 'foo', 'other' => 'bar'],
        'equal-ints' => ['value' => 7, 'other' => 7],
        'int-vs-string' => ['value' => 1, 'other' => '1'],
        'string-vs-int' => ['value' => '1', 'other' => 1],
        'both-null' => ['value' => null, 'other' => null],
        'value-null-other-string' => ['value' => null, 'other' => 'foo'],
        'value-string-other-null' => ['value' => 'foo', 'other' => null],
        'value-empty' => ['value' => '', 'other' => 'foo'],
        'other-missing' => ['value' => 'foo'],
        'value-and-other-empty' => ['value' => '', 'other' => ''],
    ];

    foreach ($rules as $rule) {
        foreach ($items as $itemLabel => $item) {
            $value = $item['value'];
            yield "{$rule} :: {$itemLabel}" => [$rule, $value, $item];
        }
    }
}

it('item-aware fast-check verdict matches Laravel validator for same/different field-refs', function (string $rule, mixed $value, array $item): void {
    $closure = FastCheckCompiler::compileWithItemContext($rule);

    if (! $closure instanceof Closure) {
        // Rule not yet item-aware fast-checkable — skip (implementation pending).
        $this->markTestSkipped('Rule not fast-checkable — no closure to compare.');

    }

    /** @var array<string, mixed> $item */
    assert($closure instanceof Closure);
    $fastResult = $closure($value, $item);
    $laravelResult = Validator::make($item, ['value' => $rule])->passes();

    expect($fastResult)->toBe(
        $laravelResult,
        sprintf(
            'Parity drift for rule "%s" on item %s: fast=%s, Laravel=%s',
            $rule,
            (string) json_encode($item, JSON_UNESCAPED_SLASHES),
            $fastResult ? 'pass' : 'fail',
            $laravelResult ? 'pass' : 'fail',
        ),
    );
})->with(itemAwareSameDifferentParityGrid());

/**
 * Targeted assertion that drives the implementation: compileWithItemContext
 * MUST return a closure for `same:FIELD` / `different:FIELD` rules once
 * support lands. Until then this test fails, keeping the scope honest.
 */
it('compileWithItemContext compiles same:FIELD and different:FIELD rules', function (): void {
    expect(FastCheckCompiler::compileWithItemContext('required|same:other'))
        ->toBeInstanceOf(Closure::class)
        ->and(FastCheckCompiler::compileWithItemContext('required|different:other'))->toBeInstanceOf(Closure::class)
        ->and(FastCheckCompiler::compileWithItemContext('nullable|same:password_confirmation'))->toBeInstanceOf(Closure::class);

    // Multi-param `different:a,b` is not (yet) fast-checkable — must bail.
    expect(FastCheckCompiler::compileWithItemContext('required|different:a,b'))
        ->toBeNull();
});

it('compileWithItemContext returns null for rules that have no date comparison or same/different', function (string $rule): void {
    // Pre-filter guard: the item-aware path only triggers for rules containing
    // date-ref markers (`after:`, `before:`, `date_equals:`) or equality-ref
    // markers (`same:`, `different:`). Everything else bails early so the
    // caller (RuleSet::buildFastChecks) doesn't pay for a redundant parse.
    expect(FastCheckCompiler::compileWithItemContext($rule))->toBeNull();
})->with([
    'plain string rule' => ['required|string|max:255'],
    'numeric rule' => ['required|numeric|min:0'],
    'email rule' => ['nullable|email'],
    'in-list rule' => ['required|in:a,b,c'],
    'regex rule' => ['required|regex:/^[a-z]+$/'],
    'integer with size' => ['required|integer|min:1|max:100'],
]);

it('compileWithItemContext compiles only when a field-ref is present', function (): void {
    // Positive: contains a date field-ref → non-null closure returned.
    expect(FastCheckCompiler::compileWithItemContext('required|date|after:start_date'))
        ->toBeInstanceOf(Closure::class);

    // Positive: literal date still compiles (same path handles both).
    expect(FastCheckCompiler::compileWithItemContext('required|date|after:2025-01-01'))
        ->toBeInstanceOf(Closure::class);

    // Negative: unknown rule part still bails, even with field-ref context.
    expect(FastCheckCompiler::compileWithItemContext('required|date|after:start_date|custom_unknown_rule'))
        ->toBeNull();
});

/**
 * Parity grid for the `confirmed` rule, which rewrites to
 * `same:${attr}_confirmation` at compile time (or `same:X` when written
 * as `confirmed:X`). Without the attribute name the rule can't be
 * fast-checked.
 *
 * @return iterable<string, array{string, string, mixed, array<string, mixed>}>
 */
function itemAwareConfirmedParityGrid(): iterable
{
    // [rule, attribute name, value, item]
    $cases = [
        'default match' => [
            'required|confirmed', 'password',
            'hunter2', ['password' => 'hunter2', 'password_confirmation' => 'hunter2'],
        ],
        'default mismatch' => [
            'required|confirmed', 'password',
            'hunter2', ['password' => 'hunter2', 'password_confirmation' => 'hunter3'],
        ],
        'default confirmation missing' => [
            'required|confirmed', 'password',
            'hunter2', ['password' => 'hunter2'],
        ],
        'default confirmation null' => [
            'required|confirmed', 'password',
            'hunter2', ['password' => 'hunter2', 'password_confirmation' => null],
        ],
        'custom name match' => [
            'required|confirmed:check', 'pwd',
            'hunter2', ['pwd' => 'hunter2', 'check' => 'hunter2'],
        ],
        'custom name mismatch' => [
            'required|confirmed:check', 'pwd',
            'hunter2', ['pwd' => 'hunter2', 'check' => 'hunter3'],
        ],
        'nullable value null' => [
            'nullable|confirmed', 'password',
            null, ['password' => null],
        ],
    ];

    foreach ($cases as $label => [$rule, $attr, $value, $item]) {
        yield "{$rule} on {$attr} :: {$label}" => [$rule, $attr, $value, $item];
    }
}

it('item-aware fast-check verdict matches Laravel validator for confirmed rule', function (string $rule, string $attr, mixed $value, array $item): void {
    $closure = FastCheckCompiler::compileWithItemContext($rule, $attr);

    if (! $closure instanceof Closure) {
        $this->markTestSkipped('Rule not fast-checkable — no closure to compare.');

    }

    /** @var array<string, mixed> $item */
    assert($closure instanceof Closure);
    $fastResult = $closure($value, $item);

    // Laravel sees the rule under the attribute name — the attribute's key
    // in $item is what drives the `${attr}_confirmation` lookup.
    $laravelResult = Validator::make($item, [$attr => $rule])->passes();

    expect($fastResult)->toBe(
        $laravelResult,
        sprintf(
            'Parity drift for rule "%s" on attr "%s" with item %s: fast=%s, Laravel=%s',
            $rule,
            $attr,
            (string) json_encode($item, JSON_UNESCAPED_SLASHES),
            $fastResult ? 'pass' : 'fail',
            $laravelResult ? 'pass' : 'fail',
        ),
    );
})->with(itemAwareConfirmedParityGrid());

/**
 * Targeted assertion for the `confirmed` compile path. Drives the
 * implementation: compileWithItemContext with an attribute name MUST
 * return a closure for `confirmed` / `confirmed:X`; without an attribute
 * name it MUST bail (the rule can't be fast-checked without knowing the
 * field it applies to).
 */
/**
 * Parity grid for presence-conditional rules (`required_with` family).
 * Codex adversarial review flagged two drift classes this grid asserts:
 *
 *   1. Whitespace-only / empty-Countable siblings: Laravel's
 *      `validateRequired` treats `'   '` and empty Countable as absent;
 *      my initial implementation treated them as present.
 *
 *   2. Whitespace-only target with active `required`: Laravel's required
 *      check fails `'   '`; mine passed until the fix.
 *
 * @return iterable<string, array{string, mixed, array<string, mixed>}>
 */
function itemAwarePresenceConditionalParityGrid(): iterable
{
    $rules = [
        'required_with:a|string|max:50',
        'required_without:a|string|max:50',
        'required_with_all:a,b|string|max:50',
        'required_without_all:a,b|string|max:50',
    ];

    $items = [
        // Basic presence shapes.
        'a-present-target-ok' => ['value' => 'label', 'a' => 'x'],
        'a-present-target-missing' => ['value' => null, 'a' => 'x', 'b' => 'y'],
        'a-absent-target-missing' => ['value' => null],

        // Whitespace-only sibling (Laravel treats as absent).
        'a-whitespace-target-ok' => ['value' => 'label', 'a' => '   '],
        'a-whitespace-target-missing' => ['value' => null, 'a' => '   '],

        // Whitespace-only target with sibling present.
        'a-present-target-whitespace' => ['value' => '   ', 'a' => 'x'],

        // Multi-param for _all variants.
        'ab-present-target-ok' => ['value' => 'label', 'a' => 'x', 'b' => 'y'],
        'ab-one-missing-target-missing' => ['value' => null, 'a' => 'x'],
        'ab-whitespace-target-missing' => ['value' => null, 'a' => '   ', 'b' => '   '],

        // Empty array sibling (Laravel treats as absent).
        'a-empty-array-target-missing' => ['value' => null, 'a' => []],

        // Zero / false siblings (Laravel treats as present).
        'a-zero-target-missing' => ['value' => null, 'a' => 0],
    ];

    foreach ($rules as $rule) {
        foreach ($items as $itemLabel => $item) {
            $value = $item['value'];
            yield "{$rule} :: {$itemLabel}" => [$rule, $value, $item];
        }
    }
}

it('presence-conditional fast-check matches Laravel for required_with family', function (string $rule, mixed $value, array $item): void {
    $closure = FastCheckCompiler::compileWithPresenceConditionals($rule);

    if (! $closure instanceof Closure) {
        $this->markTestSkipped('Rule not fast-checkable — no closure to compare.');

    }

    /** @var array<string, mixed> $item */
    assert($closure instanceof Closure);
    $fastResult = $closure($value, $item);
    $laravelResult = Validator::make($item, ['value' => $rule])->passes();

    expect($fastResult)->toBe(
        $laravelResult,
        sprintf(
            'Parity drift for rule "%s" on item %s: fast=%s, Laravel=%s',
            $rule,
            (string) json_encode($item, JSON_UNESCAPED_SLASHES),
            $fastResult ? 'pass' : 'fail',
            $laravelResult ? 'pass' : 'fail',
        ),
    );
})->with(itemAwarePresenceConditionalParityGrid());

/**
 * Composition grid: presence conditionals combined with item-aware
 * field-ref rules (same / gt / date refs). Codex flagged this as a
 * silent slow-path fallback before — compileWithPresenceConditionals
 * now delegates the stripped remainder through the item-aware path.
 *
 * @return iterable<string, array{string, mixed, array<string, mixed>}>
 */
function itemAwarePresenceComposedParityGrid(): iterable
{
    $cases = [
        'required_with + same: match' => [
            'required_with:trigger|same:other',
            ['value' => 'foo', 'trigger' => 'x', 'other' => 'foo'],
        ],
        'required_with + same: mismatch' => [
            'required_with:trigger|same:other',
            ['value' => 'foo', 'trigger' => 'x', 'other' => 'bar'],
        ],
        // "inactive + value absent" not tested here — the closure receives
        // null both for missing key and key-present-null; distinguishing
        // them requires the RuleSet wrapper's array_key_exists pre-check.
        'required_with + same: inactive both present' => [
            'required_with:trigger|same:other',
            ['value' => 'bar', 'other' => 'bar'],
        ],
        'required_without + after: active valid order' => [
            'required_without:trigger|date|after:start',
            ['value' => '2030-06-10', 'start' => '2030-06-01'],
        ],
        'required_without + after: active invalid order' => [
            'required_without:trigger|date|after:start',
            ['value' => '2030-05-01', 'start' => '2030-06-01'],
        ],
        'required_with_all + gt: active valid' => [
            'required_with_all:a,b|numeric|gt:min',
            ['value' => 10, 'a' => 'x', 'b' => 'y', 'min' => 5],
        ],
        'required_with_all + gt: active invalid' => [
            'required_with_all:a,b|numeric|gt:min',
            ['value' => 3, 'a' => 'x', 'b' => 'y', 'min' => 5],
        ],
        'required_with_all + gt: inactive (b missing, value present)' => [
            'required_with_all:a,b|numeric|gt:min',
            ['value' => 10, 'a' => 'x', 'min' => 5],
        ],
    ];

    foreach ($cases as $label => [$rule, $item]) {
        $value = $item['value'];
        yield $label => [$rule, $value, $item];
    }
}

it('presence-conditional composes with item-aware field-ref rules', function (string $rule, mixed $value, array $item): void {
    $closure = FastCheckCompiler::compileWithPresenceConditionals($rule);

    if (! $closure instanceof Closure) {
        // Still slow-path — assert skip silently. The targeted test below
        // enforces that specific combinations DO compose.
        $this->markTestSkipped('Rule not fast-checkable — no closure to compare.');

    }

    /** @var array<string, mixed> $item */
    assert($closure instanceof Closure);
    $fastResult = $closure($value, $item);
    $laravelResult = Validator::make($item, ['value' => $rule])->passes();

    expect($fastResult)->toBe(
        $laravelResult,
        sprintf(
            'Parity drift for rule "%s" on item %s: fast=%s, Laravel=%s',
            $rule,
            (string) json_encode($item, JSON_UNESCAPED_SLASHES),
            $fastResult ? 'pass' : 'fail',
            $laravelResult ? 'pass' : 'fail',
        ),
    );
})->with(itemAwarePresenceComposedParityGrid());

it('compileWithPresenceConditionals composes with item-aware remainder rules', function (): void {
    // Positive: presence + same / after / gt — all must now return a closure.
    expect(FastCheckCompiler::compileWithPresenceConditionals('required_with:trigger|same:other'))
        ->toBeInstanceOf(Closure::class);
    expect(FastCheckCompiler::compileWithPresenceConditionals('required_without:trigger|date|after:start'))
        ->toBeInstanceOf(Closure::class)
        ->and(FastCheckCompiler::compileWithPresenceConditionals('required_with_all:a,b|numeric|gt:min'))->toBeInstanceOf(Closure::class);
});

it('compileWithItemContext compiles confirmed rule only when attribute name is provided', function (): void {
    // Positive: with attribute name → closure.
    expect(FastCheckCompiler::compileWithItemContext('required|confirmed', 'password'))
        ->toBeInstanceOf(Closure::class);

    expect(FastCheckCompiler::compileWithItemContext('required|confirmed:pwd_check', 'pwd'))
        ->toBeInstanceOf(Closure::class);

    // Negative: without attribute name → null.
    expect(FastCheckCompiler::compileWithItemContext('required|confirmed'))
        ->toBeNull();
});

/**
 * Parity grid for `gt:FIELD` / `gte:FIELD` / `lt:FIELD` / `lte:FIELD`.
 * Laravel compares via `getSize($attribute, $value)`, which:
 *   - for `numeric`/`integer` rule + numeric value: uses the numeric value
 *   - for `array` value: uses count()
 *   - else: falls through to `mb_strlen((string) $value)`
 *
 * Our closure must mirror that coercion exactly for the ref side, since
 * the value side is already guaranteed type-valid by the type rule that
 * runs before `gt:` (otherwise the type rule fails and the whole closure
 * returns false).
 *
 * @return iterable<string, array{string, mixed, array<string, mixed>}>
 */
function itemAwareSizeComparisonParityGrid(): iterable
{
    $rules = [
        // Numeric family
        'required|numeric|gt:other',
        'required|numeric|gte:other',
        'required|numeric|lt:other',
        'required|numeric|lte:other',
        'required|integer|gt:other',
        'required|integer|lte:other',

        // String family — compares lengths
        'required|string|gt:other',
        'required|string|gte:other',
        'required|string|lt:other',
        'required|string|lte:other',

        // Array family — compares counts
        'required|array|gt:other',
        'required|array|gte:other',
        'required|array|lt:other',
        'required|array|lte:other',

        // Nullable combos
        'nullable|numeric|gt:other',
        'nullable|string|lte:other',
    ];

    $items = [
        // Numeric shapes
        'num:5-vs-3' => ['value' => 5, 'other' => 3],
        'num:3-vs-5' => ['value' => 3, 'other' => 5],
        'num:5-vs-5' => ['value' => 5, 'other' => 5],
        'num:5-vs-str5' => ['value' => 5, 'other' => '5'],
        'num:5-vs-abc' => ['value' => 5, 'other' => 'abc'],  // ref falls through to mb_strlen
        'num:5-vs-null' => ['value' => 5, 'other' => null],
        'num:5-vs-missing' => ['value' => 5],

        // String shapes (lengths)
        'str:hello-vs-hi' => ['value' => 'hello', 'other' => 'hi'],      // 5 vs 2
        'str:hi-vs-hello' => ['value' => 'hi', 'other' => 'hello'],      // 2 vs 5
        'str:same-vs-same' => ['value' => 'same', 'other' => 'same'],    // 4 vs 4
        'str:hi-vs-null' => ['value' => 'hi', 'other' => null],          // 2 vs 0
        'str:hi-vs-array' => ['value' => 'hi', 'other' => ['a', 'b']],   // 2 vs count=2

        // Array shapes (counts)
        'arr:3-vs-1' => ['value' => [1, 2, 3], 'other' => [1]],
        'arr:empty-vs-1' => ['value' => [], 'other' => [1]],
        'arr:1-vs-1' => ['value' => [1], 'other' => [1]],
        'arr:2-vs-str3' => ['value' => [1, 2], 'other' => 'abc'],        // count 2 vs mb_strlen 3

        // Nullable-value-null (should skip on nullable + non-implicit).
        'null-value' => ['value' => null, 'other' => 3],
    ];

    foreach ($rules as $rule) {
        foreach ($items as $itemLabel => $item) {
            $value = $item['value'];
            yield "{$rule} :: {$itemLabel}" => [$rule, $value, $item];
        }
    }
}

it('item-aware fast-check verdict matches Laravel validator for size comparisons', function (string $rule, mixed $value, array $item): void {
    $closure = FastCheckCompiler::compileWithItemContext($rule);

    if (! $closure instanceof Closure) {
        $this->markTestSkipped('Rule not fast-checkable — no closure to compare.');

    }

    /** @var array<string, mixed> $item */
    assert($closure instanceof Closure);
    $fastResult = $closure($value, $item);
    $laravelResult = Validator::make($item, ['value' => $rule])->passes();

    expect($fastResult)->toBe(
        $laravelResult,
        sprintf(
            'Parity drift for rule "%s" on item %s: fast=%s, Laravel=%s',
            $rule,
            (string) json_encode($item, JSON_UNESCAPED_SLASHES),
            $fastResult ? 'pass' : 'fail',
            $laravelResult ? 'pass' : 'fail',
        ),
    );
})->with(itemAwareSizeComparisonParityGrid());

it('compares a numeric text with a string rule as a number, as Laravel does', function (string $operator, string $value, mixed $other, bool $passes): void {
    assertEntryPointParity(
        ['items.*.value' => "string|{$operator}:items.*.other"],
        ['items' => [['value' => $value, 'other' => $other]]],
        $passes,
    );
    assertEntryPointParity(['value' => "string|{$operator}:other"], ['value' => $value, 'other' => $other], $passes);
})->with([
    'same length, lte' => ['lte', '20', '10', false],
    'same length, gte' => ['gte', '10', '20', false],
    'longer but smaller, gt' => ['gt', '1.5', '20', false],
    'shorter but larger, lt' => ['lt', '20', '1.5', false],
    'same length, gt' => ['gt', '20', '10', true],
    'integer in the other field' => ['lte', '5', 10, true],
    'number above the length of a text' => ['lte', '5', 'abc', false],
    'number below the length of a text' => ['lte', '2', 'abc', true],
    'text above the length of a number' => ['lte', 'abc', '20', false],
    'text within the length of a number' => ['lte', 'ab', '10', true],
    'number with more digits than PHP holds' => ['lt', '99999999999999999999', '99999999999999999998', false],
]);

/**
 * Targeted assertion that drives the implementation. Size comparison rules
 * (gt/gte/lt/lte with field-ref params) must fast-check when an explicit
 * type flag is present, and bail when the type is ambiguous — matching how
 * min/max are already handled by compile().
 */
it('compileWithItemContext compiles gt/gte/lt/lte with a type flag', function (): void {
    // Positive: explicit type flag → closure.
    expect(FastCheckCompiler::compileWithItemContext('required|numeric|gt:other'))
        ->toBeInstanceOf(Closure::class);
    expect(FastCheckCompiler::compileWithItemContext('required|string|lte:other'))
        ->toBeInstanceOf(Closure::class)
        ->and(FastCheckCompiler::compileWithItemContext('required|array|gte:other'))->toBeInstanceOf(Closure::class);

    // Negative: no type flag → can't decide how to size-compare → null.
    expect(FastCheckCompiler::compileWithItemContext('required|gt:other'))
        ->toBeNull();

    // Negative: multi-param `gt:a,b` is not valid Laravel syntax → bail.
    expect(FastCheckCompiler::compileWithItemContext('required|numeric|gt:a,b'))
        ->toBeNull();
});

it('fast-check reads quoted in and not_in values like Laravel', function (string $rule, string $value): void {
    $closure = FastCheckCompiler::compile($rule);

    expect($closure)->toBeInstanceOf(Closure::class);
    assert($closure instanceof Closure);
    expect($closure($value))->toBe(Validator::make(['f' => $value], ['f' => $rule])->passes());
})->with([
    'in, part of a quoted value' => ['in:"a,b"', 'a'],
    'in, the whole quoted value' => ['in:"a,b"', 'a,b'],
    'in, escaped quote' => ['in:"say ""hi"""', 'say "hi"'],
    'not_in, part of a quoted value' => ['not_in:"a,b"', 'a'],
    'not_in, the whole quoted value' => ['not_in:"a,b"', 'a,b'],
]);

it('applies every repeated rule and Laravel size order like Laravel', function (string $rule, mixed $value): void {
    $closure = FastCheckCompiler::compile($rule);
    $laravel = Validator::make(['f' => $value], ['f' => $rule])->passes();

    // A rule left to Laravel has no closure; a compiled one must agree with Laravel.
    expect($closure instanceof Closure ? $closure($value) : $laravel)->toBe($laravel);
})->with([
    'in twice, value in the first only' => ['in:a,b|in:b,c', 'a'],
    'in twice, value in the second only' => ['in:a,b|in:b,c', 'c'],
    'in twice, value in both' => ['in:a,b|in:b,c', 'b'],
    'not_in twice, first value' => ['not_in:a|not_in:b', 'a'],
    'regex twice' => ['regex:/^a/|regex:/b$/', 'ax'],
    'string and numeric, between, large number' => ['string|numeric|between:1,10', '99'],
    'string and numeric, max, large number' => ['string|numeric|max:10', '99'],
    'string and numeric, min, small number' => ['string|numeric|min:5', '12345'],
    'string and integer, between, in range' => ['string|integer|between:1,10', '5'],
]);

it('compares date_equals with the exact time, as Laravel does', function (string $rule, string $value, bool $passes): void {
    assertEntryPointParity(['day' => $rule, 'items.*.day' => $rule], ['day' => $value, 'items' => [['day' => $value]]], $passes);
})->with([
    'a time on the day' => ['date_equals:2024-01-01', '2024-01-01 10:00', false],
    'a time on the day, with a date rule' => ['date|date_equals:2024-01-01', '2024-01-01 10:00', false],
    'the day in another notation' => ['date|date_equals:2024-01-01', '1 January 2024', true],
    'the day for a rule with a time' => ['date|date_equals:2024-01-01 10:00', '2024-01-01', false],
    'the time of the rule' => ['date|date_equals:2024-01-01 10:00', '2024-01-01 10:00:00', true],
]);

it('fast-checks date and digits input like Laravel', function (string $rule, mixed $value, bool $fastPasses): void {
    $closure = FastCheckCompiler::compile($rule);

    expect($closure)->toBeInstanceOf(Closure::class);
    assert($closure instanceof Closure);

    // A value that fails the fast check goes to Laravel, so only a pass must agree.
    // Laravel 12 passes true for digits_between; Laravel 13 fails it.
    expect($closure($value))->toBe($fastPasses);

    if ($fastPasses) {
        expect(Validator::make(['f' => $value], ['f' => $rule])->passes())->toBeTrue();
    }
})->with([
    'date, a letter strtotime reads as a time zone' => ['date', 'b', false],
    'date, now' => ['date', 'now', false],
    'date, a calendar date' => ['date', '2025-06-01', true],
    'digits_between, true' => ['digits_between:1,3', true, false],
    'digits, true' => ['digits:1', true, false],
    'digits, a digit string' => ['digits:2', '12', true],
]);

it('fast-checks decimal size bounds like Laravel', function (string $rule, mixed $value): void {
    $closure = FastCheckCompiler::compile($rule);
    $laravel = Validator::make(['f' => $value], ['f' => $rule])->passes();

    expect($closure instanceof Closure ? $closure($value) : $laravel)->toBe($laravel);
})->with([
    'numeric min below a decimal bound' => ['numeric|min:0.01', 0.005],
    'numeric min above a decimal bound' => ['numeric|min:0.01', 0.02],
    'string min with a decimal bound' => ['string|min:2.5', 'ab'],
    'numeric max above a decimal bound' => ['numeric|max:1.5', 1.7],
]);

it('fast-checks plain number rules like Laravel', function (string $rule, mixed $value): void {
    $closure = FastCheckCompiler::compile($rule);

    expect($closure)->toBeInstanceOf(Closure::class);
    assert($closure instanceof Closure);
    expect($closure($value))->toBe(Validator::make(['f' => $value], ['f' => $rule])->passes());
})->with([
    'integer in bounds' => ['required|integer|min:1|max:10', 5],
    'integer below' => ['required|integer|min:1', 0],
    'integer rule, float value' => ['required|integer|min:1', 5.5],
    'integer rule, whole float' => ['required|integer|min:1', 5.0],
    'numeric, float in bounds' => ['required|numeric|min:0.01', 0.5],
    'numeric, float below' => ['required|numeric|min:0.01', 0.001],
    'numeric, negative int' => ['numeric|min:-5', -6],
    'numeric, numeric string' => ['required|numeric|max:10', '11'],
    'numeric, infinite float' => ['numeric', INF],
    'numeric, NaN' => ['numeric', NAN],
    'nullable numeric, null' => ['nullable|numeric|min:1', null],
    'required numeric, null' => ['required|numeric', null],
    'integer strict, int' => ['integer:strict|min:2', 3],
]);

it('fast-checks plain string and array size rules like Laravel', function (string $rule, mixed $value): void {
    $closure = FastCheckCompiler::compile($rule);

    expect($closure)->toBeInstanceOf(Closure::class);
    assert($closure instanceof Closure);
    expect($closure($value))->toBe(Validator::make(['f' => $value], ['f' => $rule])->passes());
})->with([
    'string in bounds' => ['required|string|min:2|max:5', 'abc'],
    'string too long' => ['required|string|max:2', 'abc'],
    'multibyte string length' => ['string|max:2', 'éé'],
    'empty string, required' => ['required|string|min:1', ''],
    'empty string, not required' => ['string|min:1', ''],
    'string rule, int value' => ['string|max:5', 5],
    'array in bounds' => ['required|array|min:1', ['x']],
    'empty array, required' => ['required|array|min:1', []],
    'empty array, not required' => ['array|min:1', []],
    'array too big' => ['array|max:1', ['x', 'y']],
    'numeric and integer, int' => ['numeric|integer|min:1', 3],
    'numeric and integer, whole float' => ['numeric|integer|min:1', 3.0],
]);

it('fast-checks plain string in and boolean rules like Laravel', function (string $rule, mixed $value): void {
    $closure = FastCheckCompiler::compile($rule);

    expect($closure)->toBeInstanceOf(Closure::class);
    assert($closure instanceof Closure);
    expect($closure($value))->toBe(Validator::make(['f' => $value], ['f' => $rule])->passes());
})->with([
    'in, listed' => ['required|string|in:a,b', 'a'],
    'in, not listed' => ['required|string|in:a,b', 'c'],
    'in, numeric string listed' => ['string|in:1,2', '1'],
    'in, padded numeric string' => ['string|in:1,2', '01'],
    'in, int value' => ['string|in:1,2', 1],
    'in, empty string' => ['string|in:a,', ''],
    'in, empty string required' => ['required|string|in:a,', ''],
    'in, length out of bounds' => ['string|max:1|in:a,bb', 'bb'],
    'in, quoted value with comma' => ['string|in:"a,b",c', 'a,b'],
    'in, null nullable' => ['nullable|string|in:a', null],
    'boolean, true' => ['required|boolean', true],
    'boolean, string 0' => ['required|boolean', '0'],
    'boolean, string true' => ['required|boolean', 'true'],
    'boolean, int 2' => ['boolean', 2],
    'boolean, null nullable' => ['nullable|boolean', null],
    'boolean, null required' => ['required|boolean', null],
    'boolean, empty string' => ['boolean', ''],
    'boolean, float 1.0' => ['boolean', 1.0],
]);

it('fast-checks not_in on an array value like Laravel', function (string $rule, mixed $value): void {
    $closure = FastCheckCompiler::compile($rule);

    expect($closure)->toBeInstanceOf(Closure::class);
    assert($closure instanceof Closure);
    expect($closure($value))->toBe(Validator::make(['f' => $value], ['f' => $rule])->passes());
})->with([
    'array rule, empty array' => ['array|not_in:a', []],
    'array rule, listed value' => ['array|not_in:a', ['a']],
    'array rule, other value' => ['array|not_in:a', ['x']],
    'array rule, mixed values' => ['array|not_in:a', ['a', 'x']],
    'no array rule, empty array' => ['not_in:a', []],
    'no array rule, listed value' => ['not_in:a', ['a']],
    'array rule, nested array' => ['array|not_in:a', ['a', ['b']]],
    'array rule, null element' => ['array|not_in:,a', [null]],
    'numeric string of a listed number' => ['not_in:1', '1.0'],
    'float of a listed number' => ['not_in:1', 1.0],
    'zero-padded listed number' => ['not_in:1,2', '01'],
    'true for a listed 1' => ['not_in:1', true],
    'array rule, numeric element' => ['array|not_in:1', ['1.0', 'x']],
    'no array rule, other values' => ['not_in:a', ['x', 'y']],
    'large integers that differ in the last digit' => ['not_in:9007199254740992', '9007199254740993'],
]);

it('compares a date with a referenced field like Laravel', function (string $rule, mixed $other): void {
    $rules = ['items.*.date' => $rule];
    $data = ['items' => [['date' => '2020-01-01', 'other' => $other]]];

    expect(RuleSet::from($rules)->check($data)->errors()->keys())
        ->toBe(Validator::make($data, $rules)->errors()->keys());
})->with(function (): iterable {
    foreach (['after', 'after_or_equal', 'before', 'before_or_equal', 'date_equals'] as $operator) {
        foreach (['empty string' => '', 'null' => null, 'date' => '2021-01-01', 'unparseable' => 'x', 'true' => true] as $label => $other) {
            yield "{$operator}, {$label}" => ["{$operator}:items.*.other", $other];
        }
    }
});

it('fast-checks blank strings and explicit null like Laravel', function (string $rule, mixed $value): void {
    $closure = FastCheckCompiler::compile($rule);

    expect($closure)->toBeInstanceOf(Closure::class);
    assert($closure instanceof Closure);
    expect($closure($value))->toBe(Validator::make(['f' => $value], ['f' => $rule])->passes());
})->with([
    'required, blank string' => ['required|string', '   '],
    'required, tab and newline' => ['required|string', "\t\n"],
    'required, padded value' => ['required|string', ' a '],
    'not_in empty string, null' => ['not_in:""', null],
    'not_in empty string, empty string' => ['string|not_in:,a', ''],
    'not_in empty string, value' => ['not_in:"",a', 'b'],
]);

it('reports blank required values and not_in null per item like Laravel', function (string $rule, mixed $value): void {
    $rules = ['items' => 'array', 'items.*.f' => $rule];
    $data = ['items' => [['f' => $value]]];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())
        ->toBe(Validator::make($data, $rules)->errors()->toArray());
})->with([
    'required, blank string' => ['required|string', '   '],
    'not_in empty string, null' => ['not_in:""', null],
]);

it('reports a null byte in a date_format value, as Laravel does', function (): void {
    $rules = ['day' => 'date_format:Y-m-d', 'items.*.day' => 'date_format:Y-m-d'];

    assertEntryPointParity($rules, ['day' => "2024-01-01\0", 'items' => [['day' => "a\0b"]]], false);
});

it('rejects an infinite number for alpha, as Laravel does', function (string $rule): void {
    // JSON turns a number that is too large, such as 1e999, into INF.
    assertEntryPointParity(['name' => $rule, 'items.*.name' => $rule], ['name' => INF, 'items' => [['name' => INF]]], false);
})->with(['alpha', 'alpha:ascii']);

it('checks a value that a pattern cannot read like Laravel', function (string $rule, string $value): void {
    // Older Laravel versions accept such a value for not_regex.
    $passes = Validator::make(['name' => $value], ['name' => $rule])->passes();

    assertEntryPointParity(['name' => $rule, 'items.*.name' => $rule], ['name' => $value, 'items' => [['name' => $value]]], $passes);
})->with([
    'regex, invalid UTF-8' => ['string|regex:/^\pL+$/u', "<b>\xff"],
    'regex, UTF-8 that stops in a character' => ['string|regex:/^\pL+$/u', "caf\xc3"],
    'regex, match limit' => ['string|regex:/(*NO_JIT)(*LIMIT_MATCH=1)a+b/', 'aaab'],
    'not_regex, invalid UTF-8' => ['string|not_regex:/<b>/u', "<b>\xff"],
    'not_regex, match limit' => ['string|not_regex:/(*NO_JIT)(*LIMIT_MATCH=1)a+b/', 'aaab'],
]);

it('accepts invalid UTF-8 for a pattern without the u flag, as Laravel does', function (string $rule): void {
    assertEntryPointParity(['name' => $rule, 'items.*.name' => $rule], ['name' => "ab\xff", 'items' => [['name' => "ab\xff"]]], true);
})->with(['string|regex:/^ab/', 'string|not_regex:/c/']);

/**
 * Laravel 12 does not catch the exception of brick/math in its size rules.
 */
function laravelThrowsOnNumber(string $rule, int|float|string $value): bool
{
    try {
        Validator::make(['price' => $value, 'limit' => 5], ['price' => $rule])->passes();
    } catch (NumberFormatException) {
        return true;
    }

    return false;
}

it('compares a number that PHP does not hold exactly, as Laravel does', function (string $rule, int|float|string $value, bool $passes): void {
    $rules = ['price' => $rule, 'items.*.price' => str_replace(':limit', ':items.*.limit', $rule)];
    $data = ['price' => $value, 'limit' => 5, 'items' => [['price' => $value, 'limit' => 5]]];

    if (laravelThrowsOnNumber($rule, $value)) {
        expect(static fn (): array => RuleSet::from($rules)->validate($data))->toThrow(NumberFormatException::class);

        return;
    }

    assertEntryPointParity($rules, $data, $passes);
})->with([
    'infinite, min' => ['numeric|min:1', INF, false],
    'negative infinite, max' => ['numeric|max:5', -INF, false],
    'infinite, required min' => ['required|numeric|min:1', INF, false],
    'infinite, gt a field' => ['numeric|gt:limit', INF, false],
    'infinite, no size' => ['numeric', INF, true],
    'exponent above the limit of Laravel, min' => ['numeric|min:1', '1e1001', false],
    'exponent below the limit of Laravel, max' => ['numeric|max:5', '1e-1001', false],
    'exponent above the limit of Laravel, gte a field' => ['numeric|gte:limit', '1e1001', false],
    'exponent, min' => ['numeric|min:1', '1e3', true],
    'decimal just above max' => ['numeric|max:5', '5.00000000000000000001', false],
    'decimal just above between' => ['numeric|between:1,5', '5.00000000000000000001', false],
    'decimal just above a field' => ['numeric|lte:limit', '5.00000000000000000001', false],
    'decimal just below max' => ['numeric|max:5', '4.99999999999999999999', true],
    'numeric string above the largest integer' => ['numeric|max:9223372036854775807', '9223372036854775808', false],
    'integer above a large max' => ['integer|max:9007199254740992', 9_007_199_254_740_993, false],
    'integer string above a large max' => ['integer|max:9007199254740992', '9007199254740993', false],
    'integer below a large min' => ['integer|min:9007199254740993', 9_007_199_254_740_992, false],
    'integer at a large max' => ['integer|max:9007199254740993', 9_007_199_254_740_993, true],
]);

it('reads a control character after a number like Laravel', function (string $rule, string $value): void {
    $rules = ['price' => $rule, 'items.*.price' => $rule];
    $data = ['price' => $value, 'items' => [['price' => $value]]];

    if (laravelThrowsOnNumber($rule, $value)) {
        expect(static fn (): array => RuleSet::from($rules)->validate($data))->toThrow(NumberFormatException::class);

        return;
    }

    // Older Laravel versions accept it.
    assertEntryPointParity($rules, $data, Validator::make(['price' => $value], ['price' => $rule])->passes());
})->with(['numeric', 'numeric|min:1'])->with(['vertical tab' => "5\x0B", 'form feed' => "5\x0C"]);

it('applies date next to date_format, as Laravel does', function (): void {
    $rules = ['time' => 'date|date_format:H:i', 'items.*.time' => 'date|date_format:H:i'];

    assertEntryPointParity($rules, ['time' => '10:00', 'items' => [['time' => '10:00']]], false);
});

it('measures a boolean with an integer size rule like Laravel', function (string $rule, bool $passes): void {
    assertEntryPointParity(['count' => $rule, 'items.*.count' => $rule], ['count' => true, 'items' => [['count' => true]]], $passes);
})->with([
    'min above its length' => ['integer|min:2', false],
    'between above its length' => ['integer|between:2,5', false],
    'max below its length' => ['integer|max:0', false],
    'min of its length' => ['integer|min:1', true],
]);

it('compares a relative date with the test clock, as Laravel does', function (string $now, string $rule, string $value, bool $passes): void {
    Date::setTestNow($now);

    assertEntryPointParity(['day' => $rule, 'items.*.day' => $rule], ['day' => $value, 'items' => [['day' => $value]]], $passes);
})->with([
    'past clock, before now, value after the clock' => ['2020-06-15 12:00', 'date|before:now', '2020-06-20', false],
    'past clock, before now, value before the clock' => ['2020-06-15 12:00', 'date|before:now', '2020-06-10', true],
    'past clock, after today, value after the clock' => ['2020-06-15 12:00', 'date|after:today', '2020-06-20', true],
    'past clock, date_equals today' => ['2020-06-15 12:00', 'date|date_equals:today', '2020-06-15', true],
    'past clock, a relative value' => ['2020-06-15 12:00', 'after:2024-01-01', 'tomorrow', false],
    'far clock, after now, value before the clock' => ['2131-06-15 12:00', 'date|after:now', '2100-01-01', false],
]);

it('compares a relative date with the test clock when a fluent rule validates itself', function (): void {
    Date::setTestNow('2020-06-15 12:00');

    $errors = static fn (string $day): array => validator(['day' => $day], ['day' => FluentRule::date()->past()])->errors()->keys();

    expect($errors('2020-06-20'))->toBe(['day'])
        ->and($errors('2020-06-10'))
        ->toBeEmpty();
});

it('reads a moved test clock on the next run of the same rule set', function (): void {
    $ruleSet = RuleSet::from(['day' => 'date|before:now', 'items.*.day' => 'date|before:now']);
    $data = ['day' => '2020-06-20', 'items' => [['day' => '2020-06-20']]];

    Date::setTestNow('2020-06-25');
    $later = $ruleSet->check($data)->errors()->keys();

    Date::setTestNow('2020-06-15');

    expect($later)
        ->toBeEmpty()
        ->and($ruleSet->check($data)->errors()->keys())->toBe(['day', 'items.0.day']);
});

it('reads a date that strtotime() and Carbon read in a different way like Laravel', function (string $rule, string $value): void {
    assertEntryPointParity(['day' => $rule, 'items.*.day' => $rule], ['day' => $value, 'items' => [['day' => $value]]], false);
})->with([
    'a decimal number' => ['after:2024-01-01', '1.50'],
    'a negative number' => ['after_or_equal:2024-01-01', '-1'],
    'a number with a plus sign' => ['after:2024-01-01', '+1'],
    'a time zone only' => ['before:now', 'Europe/Amsterdam'],
    'a number in the rule' => ['before:1.0', '2000-01-01'],
]);

it('reads a referenced date like Laravel', function (string $rule, string $value, mixed $other): void {
    $rules = ['day' => $rule . ':other', 'other' => 'nullable', 'items.*.day' => $rule . ':items.*.other', 'items.*.other' => 'nullable'];

    assertEntryPointParity($rules, ['day' => $value, 'other' => $other, 'items' => [['day' => $value, 'other' => $other]]], false);
})->with([
    'a decimal number' => ['before', '2000-01-01', '1.0'],
    'a string that only Carbon reads' => ['after', '2000-01-01', 'just now'],
    'null, and a date before 1970' => ['before', '1960-05-05', null],
    'no date, and a date before 1970' => ['before', '1960-05-05', 'unreadable'],
]);
