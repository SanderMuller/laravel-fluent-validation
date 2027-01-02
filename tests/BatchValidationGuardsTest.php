<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\Factory;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\BatchDatabaseChecker;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\Internal\BatchPresenceQuery;
use SanderMuller\FluentValidation\PrecomputedPresenceVerifier;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Helper: set up in-memory SQLite with mixed integer + uuid tables
// =========================================================================

function setupGuardsDatabase(): void
{
    config(['database.default' => 'testing']);
    config(['database.connections.testing' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]]);

    Schema::connection('testing')->create('widgets', function (Blueprint $table): void {
        $table->id();
        $table->string('uuid', 36)->unique();
        $table->timestamps();
    });

    DB::connection('testing')->table('widgets')->insert([
        ['uuid' => '11111111-2222-3333-4444-555555555555', 'created_at' => now(), 'updated_at' => now()],
        ['uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', 'created_at' => now(), 'updated_at' => now()],
        ['uuid' => '01010101-0101-0101-0101-010101010101', 'created_at' => now(), 'updated_at' => now()],
    ]);
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 */
function createGuardsFormRequest(array $rules, array $data): FormRequest
{
    $formRequest = new class extends FormRequest {
        use HasFluentRules;

        /** @var array<string, mixed> */
        public static array $testRules = [];

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return self::$testRules;
        }
    };

    $formRequest::$testRules = $rules;

    $request = Request::create('/test', 'POST', $data);
    $instance = $formRequest::createFrom($request);
    $instance->setContainer(app());
    $instance->setRedirector(resolve(Redirector::class));

    return $instance;
}

// =========================================================================
// filterValuesByType — unit tests
// =========================================================================

it('filterValuesByType keeps integer-like values and drops garbage for integer rule', function (): void {
    $result = BatchDatabaseChecker::filterValuesByType(
        [1, '2', 'abc', 3.5, '4', null, ''],
        ['integer'],
    );

    // filter_var validates INT strings; 3.5 is not valid int; null/'' drop out
    expect($result)->toBe([1, '2', '4']);
});

it('filterValuesByType keeps numeric values and drops non-numeric for numeric rule', function (): void {
    $result = BatchDatabaseChecker::filterValuesByType(
        [1, '2.5', 'abc', '1e3', null],
        ['numeric'],
    );

    expect($result)->toBe([1, '2.5', '1e3']);
});

it('filterValuesByType keeps UUIDs and drops malformed for uuid rule', function (): void {
    $result = BatchDatabaseChecker::filterValuesByType(
        [
            '11111111-2222-3333-4444-555555555555',
            'not-a-uuid',
            'AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE', // case-insensitive
            'abc',
            123,
        ],
        ['required', 'uuid'],
    );

    expect($result)->toBe([
        '11111111-2222-3333-4444-555555555555',
        'AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE',
    ]);
});

it('filterValuesByType handles parameterised type tokens (uuid:4)', function (): void {
    $result = BatchDatabaseChecker::filterValuesByType(
        ['11111111-2222-3333-4444-555555555555', 'bad'],
        ['uuid:4'],
    );

    expect($result)->toBe(['11111111-2222-3333-4444-555555555555']);
});

it('filterValuesByType keeps ULIDs and drops malformed for ulid rule', function (): void {
    $result = BatchDatabaseChecker::filterValuesByType(
        ['01ARZ3NDEKTSV4RRFFQ69G5FAV', 'not-a-ulid', 'I0000000000000000000000000'],
        ['ulid'],
    );

    // ULID excludes I, L, O, U; first passes, second & third reject
    expect($result)->toBe(['01ARZ3NDEKTSV4RRFFQ69G5FAV']);
});

it('filterValuesByType preserves scalar and Stringable for string rule', function (): void {
    $stringable = new class implements Stringable {
        public function __toString(): string
        {
            return 'x';
        }
    };

    $result = BatchDatabaseChecker::filterValuesByType(
        ['a', 1, 2.5, true, $stringable, ['not-scalar']],
        ['string'],
    );

    expect($result)->toHaveCount(5); // drops the array
});

it('filterValuesByType returns values unchanged when no known type rule present', function (): void {
    $result = BatchDatabaseChecker::filterValuesByType(
        [1, 'abc', null],
        ['required', 'exists:users,id'],
    );

    expect($result)->toBe([1, 'abc', null]);
});

it('filterValuesByType accepts pipe-delimited string rule form', function (): void {
    $result = BatchDatabaseChecker::filterValuesByType(
        [1, '2', 'abc'],
        'required|integer|exists:users,id',
    );

    expect($result)->toBe([1, '2']);
});

it('filterValuesByType applies multiple type rules as AND', function (): void {
    // integer + numeric together — both must pass. 2.5 is numeric but not int.
    $result = BatchDatabaseChecker::filterValuesByType(
        [1, '2', 2.5, 'abc'],
        ['integer', 'numeric'],
    );

    expect($result)->toBe([1, '2']);
});

it('filterValuesByType returns empty list when input is empty', function (): void {
    expect(BatchDatabaseChecker::filterValuesByType([], ['integer']))->toBeEmpty();
});

// =========================================================================
// Integration: bad-type values never reach the query log
// =========================================================================

it('FormRequest path skips bad-type integer values when batching exists', function (): void {
    setupGuardsDatabase();

    $formRequest = createGuardsFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'id' => FluentRule::integer()->required()->exists('testing.widgets', 'id'),
            ]),
        ],
        data: [
            'items' => [
                ['id' => 1],
                ['id' => 'abc'],   // hostile — would crash PG
                ['id' => 2],
                ['id' => '3.5'],   // not an int
            ],
        ],
    );

    DB::connection('testing')->enableQueryLog();

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);
    $validator->passes();

    $queryLog = DB::connection('testing')->getQueryLog();
    DB::connection('testing')->disableQueryLog();

    $widgetQueries = array_values(array_filter(
        $queryLog,
        static fn (array $q): bool => str_contains($q['query'], 'widgets'),
    ));

    // One batched whereIn; bindings only contain valid ints.
    expect($widgetQueries)->toHaveCount(1);
    $bindings = array_map(
        static fn (mixed $b): string => is_scalar($b) ? (string) $b : '',
        $widgetQueries[0]['bindings'],
    );
    expect($bindings)->toContain('1')
        ->and($bindings)->toContain('2')
        ->and($bindings)->not->toContain('abc')
        ->and($bindings)->not->toContain('3.5');
});

it('FormRequest path skips malformed UUID values when batching exists', function (): void {
    setupGuardsDatabase();

    $formRequest = createGuardsFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'uuid' => FluentRule::string()->required()->uuid()->exists('testing.widgets', 'uuid'),
            ]),
        ],
        data: [
            'items' => [
                ['uuid' => '11111111-2222-3333-4444-555555555555'],
                ['uuid' => 'not-a-uuid'],
                ['uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'],
            ],
        ],
    );

    DB::connection('testing')->enableQueryLog();

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);
    $validator->passes();

    $queryLog = DB::connection('testing')->getQueryLog();
    DB::connection('testing')->disableQueryLog();

    $widgetQueries = array_values(array_filter(
        $queryLog,
        static fn (array $q): bool => str_contains($q['query'], 'widgets'),
    ));

    expect($widgetQueries)->toHaveCount(1);
    $bindings = $widgetQueries[0]['bindings'];
    expect($bindings)->not->toContain('not-a-uuid');
});

it('FormRequest path preserves current behaviour when no type rule present', function (): void {
    setupGuardsDatabase();

    // No known type rule (integer/numeric/uuid/ulid/string) on the item — all
    // values are cast to string and passed through as before.
    $formRequest = createGuardsFormRequest(
        rules: [
            // @phpstan-ignore argument.type
            'items' => FluentRule::array()->required()->each([
                'id' => ['required', Rule::exists('testing.widgets', 'id')],
            ]),
        ],
        data: [
            'items' => [
                ['id' => 1],
                ['id' => 'abc'],
                ['id' => 2],
            ],
        ],
    );

    DB::connection('testing')->enableQueryLog();

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);
    $validator->passes();

    $queryLog = DB::connection('testing')->getQueryLog();
    DB::connection('testing')->disableQueryLog();

    $widgetQueries = array_values(array_filter(
        $queryLog,
        static fn (array $q): bool => str_contains($q['query'], 'widgets'),
    ));

    expect($widgetQueries)->toHaveCount(1);
    $bindings = array_map(
        static fn (mixed $b): string => is_scalar($b) ? (string) $b : '',
        $widgetQueries[0]['bindings'],
    );
    // Without a type rule, 'abc' reaches the query like before.
    expect($bindings)->toContain('abc');
});

it('RuleSet path skips bad-type integer values when batching exists', function (): void {
    setupGuardsDatabase();

    DB::connection('testing')->enableQueryLog();

    $result = RuleSet::from([
        'items' => FluentRule::array()->required()->each([
            'id' => FluentRule::integer()->required()->exists('testing.widgets', 'id'),
        ]),
    ])->check([
        'items' => [
            ['id' => 1],
            ['id' => 'abc'],
            ['id' => 2],
        ],
    ]);

    $queryLog = DB::connection('testing')->getQueryLog();
    DB::connection('testing')->disableQueryLog();

    $widgetQueries = array_values(array_filter(
        $queryLog,
        static fn (array $q): bool => str_contains($q['query'], 'widgets'),
    ));

    // Batched query must not carry 'abc' as a binding.
    foreach ($widgetQueries as $query) {
        $bindings = array_map(
            static fn (mixed $b): string => is_scalar($b) ? (string) $b : '',
            $query['bindings'],
        );
        expect($bindings)->not->toContain('abc');
    }

    // Validation still fails because 'abc' violates the per-item integer rule.
    expect($result->fails())->toBeTrue();
});

// =========================================================================
// Phase 2: group-key disambiguation
// =========================================================================

it('exists and unique against same (table, column) share one lookup', function (): void {
    setupGuardsDatabase();

    // Without an ignored id, Laravel runs the same presence query for both
    // rule types, so both groups answer from one lookup.
    $existsRule = Rule::exists('testing.widgets', 'uuid');
    $uniqueRule = Rule::unique('testing.widgets', 'uuid');

    $groups = [
        'testing.widgets:uuid:exists' => [
            'rule' => $existsRule,
            'values' => ['11111111-2222-3333-4444-555555555555'],
        ],
        'testing.widgets:uuid:unique' => [
            'rule' => $uniqueRule,
            'values' => ['99999999-0000-0000-0000-000000000000'],
        ],
    ];

    $verifier = BatchDatabaseChecker::buildVerifier($groups);
    expect($verifier)->not->toBeNull();

    $verifier->setConnection('testing');
    DB::connection('testing')->enableQueryLog();

    expect($verifier->getCount('widgets', 'uuid', '11111111-2222-3333-4444-555555555555'))->toBe(1)
        ->and($verifier->getCount('widgets', 'uuid', '99999999-0000-0000-0000-000000000000', null, 'id'))->toBe(0)
        ->and(DB::connection('testing')->getQueryLog())
        ->toBeEmpty();

    DB::connection('testing')->disableQueryLog();
});

it('non-conflicting (different columns) exists and unique groups are both registered', function (): void {
    setupGuardsDatabase();

    // Same table but DIFFERENT columns — no ambiguity, both lookups register.
    $existsRule = Rule::exists('testing.widgets', 'uuid');
    $uniqueRule = Rule::unique('testing.widgets', 'id');

    $groups = [
        'widgets:uuid:exists' => [
            'rule' => $existsRule,
            'values' => ['11111111-2222-3333-4444-555555555555'],
        ],
        'widgets:id:unique' => [
            'rule' => $uniqueRule,
            'values' => ['1'],
        ],
    ];

    $verifier = BatchDatabaseChecker::buildVerifier($groups);
    expect($verifier)->not->toBeNull();

    $verifier->setConnection('testing');
    DB::connection('testing')->enableQueryLog();

    expect($verifier->getCount('widgets', 'uuid', '11111111-2222-3333-4444-555555555555'))->toBe(1)
        // id=1 exists in the table, so getCount returns 1 (unique fails, as expected).
        ->and($verifier->getCount('widgets', 'id', '1', null, 'id'))->toBe(1)
        ->and(DB::connection('testing')->getQueryLog())->toBeEmpty();

    DB::connection('testing')->disableQueryLog();
});

it('collectExpandedValues keeps exists and unique against same (table, column) in separate groups', function (): void {
    $rules = [
        // Two distinct concrete attributes, same (table, column), different rule types
        'items.0.email' => ['required', Rule::exists('users', 'email')],
        'items.1.email' => ['required', Rule::unique('users', 'email')],
    ];

    $groups = BatchDatabaseChecker::collectExpandedValues($rules, [
        'items' => [
            ['email' => 'alice@example.com'],
            ['email' => 'new@example.com'],
        ],
    ]);

    $keys = array_keys($groups);
    expect($keys)->toContain('users:email:exists')
        ->and($keys)->toContain('users:email:unique')
        ->and($groups)->toHaveCount(2)
        ->and($groups['users:email:exists']['values'])->toBe(['alice@example.com'])
        ->and($groups['users:email:unique']['values'])->toBe(['new@example.com']);
});

// =========================================================================
// Batch limit and parent max: validation runs as Laravel's does
// =========================================================================

it('leaves a group with more values than the batch allows out of the verifier', function (): void {
    setupGuardsDatabase();
    $limit = BatchDatabaseChecker::$maxValuesPerGroup;
    BatchDatabaseChecker::$maxValuesPerGroup = 3;

    try {
        $atLimit = BatchDatabaseChecker::buildVerifier(['ids' => ['rule' => Rule::exists('testing.widgets', 'id'), 'values' => ['1', '2', '3']]]);
        $aboveLimit = BatchDatabaseChecker::buildVerifier(['ids' => ['rule' => Rule::exists('testing.widgets', 'id'), 'values' => ['1', '2', '3', '4']]]);
    } finally {
        BatchDatabaseChecker::$maxValuesPerGroup = $limit;
    }

    expect($atLimit)->toBeInstanceOf(PrecomputedPresenceVerifier::class)
        ->and($aboveLimit)->toBeNull();
});

/**
 * @return array<string, mixed>
 */
function guardsLimitRules(string $shape, bool $parentMax): array
{
    $exists = Rule::exists('testing.widgets', 'id');

    if ($shape === 'each()') {
        $items = FluentRule::array()->required();

        return ['name' => 'required', 'items' => ($parentMax ? $items->max(2) : $items)->each(['id' => FluentRule::integer()->required()->rule($exists)])];
    }

    return ['name' => 'required', 'items' => 'required|array' . ($parentMax ? '|max:2' : ''), 'items.*.id' => ['required', 'integer', $exists]];
}

/**
 * The errors, the failed rules and the number of queries to the widgets table.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return array{array<array-key, mixed>, array<array-key, mixed>, int}
 */
function guardsLimitOutcome(string $path, array $rules, array $data): array
{
    DB::connection('testing')->flushQueryLog();
    DB::connection('testing')->enableQueryLog();

    $validator = match ($path) {
        'laravel' => ValidatorFacade::make($data, $rules),
        'form request' => (static function () use ($rules, $data): Validator {
            try {
                createGuardsFormRequest($rules, $data)->validateResolved();
            } catch (ValidationException $validationException) {
                return $validationException->validator;
            }

            throw new RuntimeException('The form request passed.');
        })(),
        'rule set' => RuleSet::from($rules)->check($data)->validator(),
        'fluent validator' => new class ($data, $rules) extends FluentValidator {},
        default => throw new InvalidArgumentException($path),
    };

    $errors = $validator->errors()->toArray();
    $queries = count(array_filter(DB::connection('testing')->getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'widgets')));
    DB::connection('testing')->disableQueryLog();
    $failed = $validator->failed();

    return [$errors, $failed, $queries];
}

it('validates like Laravel when the items go over the batch limit or the max of the parent', function (string $path, string $shape, bool $parentMax, ?int $limit, int $queries): void {
    setupGuardsDatabase();
    $rules = guardsLimitRules($shape, $parentMax);
    $data = ['name' => '', 'items' => [['id' => 1], ['id' => 2], ['id' => 7], ['id' => 8]]];
    $laravel = guardsLimitOutcome('laravel', guardsLimitRules('flat', $parentMax), $data);
    $default = BatchDatabaseChecker::$maxValuesPerGroup;
    BatchDatabaseChecker::$maxValuesPerGroup = $limit ?? $default;

    try {
        [$errors, $failed, $packageQueries] = guardsLimitOutcome($path, $rules, $data);
    } finally {
        BatchDatabaseChecker::$maxValuesPerGroup = $default;
    }

    expect(array_keys($errors))->toBe(['name', ...$parentMax ? ['items'] : [], 'items.2.id', 'items.3.id'])
        ->and($errors)->toBe($laravel[0])
        ->and($laravel[2])->toBe(4)
        ->and($packageQueries)->toBe($queries)
        ->and($failed)->toBe($laravel[1]);
})->with([
    'form request',
    'rule set',
    'fluent validator',
])->with([
    'flat rules',
    'each()',
])->with([
    'more values than the batch allows' => [false, 3, 4],
    'more items than the max of the parent' => [true, null, 1],
    'both' => [true, 3, 4],
]);

it('runs the hooks of a form request when the items go over the max of the parent', function (): void {
    setupGuardsDatabase();

    $formRequest = new class extends FormRequest {
        use HasFluentRules;

        /** @var list<string> */
        public static array $hooks = [];

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return [
                'items' => FluentRule::array()->required()->max(2)->each([
                    'id' => FluentRule::integer()->required()->exists('testing.widgets', 'id'),
                ]),
            ];
        }

        public function withValidator(Validator $validator): void
        {
            self::$hooks[] = 'withValidator';
            $validator->after(static function (): void {
                self::$hooks[] = 'after';
            });
        }

        protected function failedValidation(Validator $validator): void
        {
            self::$hooks[] = 'failedValidation';

            parent::failedValidation($validator);
        }
    };

    $instance = $formRequest::createFrom(Request::create('/test', 'POST', ['items' => [['id' => 1], ['id' => 2], ['id' => 3]]]));
    $instance->setContainer(app());
    $instance->setRedirector(resolve(Redirector::class));

    expect(static fn () => $instance->validateResolved())->toThrow(ValidationException::class)
        ->and($formRequest::$hooks)->toBe(['withValidator', 'after', 'failedValidation']);
});

it('batches 10,001 equal values as one value when the batch allows 10', function (): void {
    setupGuardsDatabase();

    $items = array_fill(0, 10_001, ['id' => 1]);

    $previous = BatchDatabaseChecker::$maxValuesPerGroup;
    BatchDatabaseChecker::$maxValuesPerGroup = 10;
    DB::connection('testing')->enableQueryLog();

    try {
        $result = RuleSet::from([
            'items' => FluentRule::array()->required()->each([
                'id' => FluentRule::integer()->required()->exists('testing.widgets', 'id'),
            ]),
        ])->check(['items' => $items]);
    } finally {
        BatchDatabaseChecker::$maxValuesPerGroup = $previous;
    }

    $queries = array_filter(DB::connection('testing')->getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'widgets'));
    DB::connection('testing')->disableQueryLog();

    expect($result->passes())->toBeTrue()
        ->and($queries)->toHaveCount(1);
});

it('leaves values of the wrong type out of the batch limit', function (): void {
    setupGuardsDatabase();

    // 2 integers and 9 values of the wrong type: only the integers count.
    $items = [
        ['id' => 1],
        ['id' => 'bad1'], ['id' => 'bad2'], ['id' => 'bad3'],
        ['id' => 'bad4'], ['id' => 'bad5'], ['id' => 'bad6'],
        ['id' => 'bad7'], ['id' => 'bad8'], ['id' => 'bad9'],
        ['id' => 2],
    ];

    $previous = BatchDatabaseChecker::$maxValuesPerGroup;
    BatchDatabaseChecker::$maxValuesPerGroup = 2;
    DB::connection('testing')->enableQueryLog();

    try {
        $result = RuleSet::from([
            'items' => FluentRule::array()->required()->each([
                'id' => FluentRule::integer()->required()->exists('testing.widgets', 'id'),
            ]),
        ])->check(['items' => $items]);
    } finally {
        BatchDatabaseChecker::$maxValuesPerGroup = $previous;
    }

    $queries = array_filter(DB::connection('testing')->getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'widgets'));
    DB::connection('testing')->disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and(array_keys($result->errors()->toArray()))->toBe(['items.1.id', 'items.2.id', 'items.3.id', 'items.4.id', 'items.5.id', 'items.6.id', 'items.7.id', 'items.8.id', 'items.9.id']);
});

// =========================================================================
// Phase 4: RuleSet-path invariants
// =========================================================================

it('RuleSet validates the items of a parent that fails max:N like native, in one batched query', function (): void {
    setupGuardsDatabase();

    // Native Laravel validates the items after a failed parent `max`, so
    // RuleSet does too. Batching keeps that to one widget query.
    $items = [];
    for ($i = 1; $i <= 20; ++$i) {
        $items[] = ['id' => $i];
    }

    $rules = [
        'items' => FluentRule::array()->required()->max(5)->each([
            'id' => FluentRule::integer()->required()->exists('testing.widgets', 'id'),
        ]),
    ];
    $native = validator(['items' => $items], RuleSet::compile(RuleSet::from($rules)->flattenRules()))->errors()->toArray();

    DB::connection('testing')->enableQueryLog();
    $errors = RuleSet::from($rules)->check(['items' => $items])->errors()->toArray();
    $queryLog = DB::connection('testing')->getQueryLog();
    DB::connection('testing')->disableQueryLog();

    $widgetQueries = array_filter(
        $queryLog,
        static fn (array $q): bool => str_contains($q['query'], 'widgets'),
    );

    expect($errors)->toBe($native)
        ->and(array_keys($errors))->toContain('items', 'items.3.id', 'items.19.id')
        ->and($widgetQueries)->toHaveCount(1);
});

/** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: list<string>}> the rules, the data and the error keys */
function guardsItemPathCases(): array
{
    $exists = 'integer|exists:testing.widgets,id';

    return [
        'a field below a field' => [['items.*.widget.id' => $exists], ['items' => [['widget' => ['id' => 1]], ['widget' => ['id' => 9]], ['widget' => 'x'], []]], ['items.1.widget.id']],
        'a field in a nested list' => [['orders.*.items.*.id' => $exists], ['orders' => [['items' => [['id' => 1], ['id' => 2]]], ['items' => [['id' => 3], ['id' => 9], ['id' => 'x']]]]], ['orders.1.items.1.id', 'orders.1.items.2.id']],
        'a nested list of values' => [['orders.*.ids.*' => $exists], ['orders' => [['ids' => [1, 2]], ['ids' => [3, 9]]]], ['orders.1.ids.1']],
        'a field in two nested lists' => [['a.*.b.*.c.*.id' => $exists], ['a' => [['b' => [['c' => [['id' => 1], ['id' => 9]]]]]]], ['a.0.b.0.c.1.id']],
        'a presence condition' => [['items.*.id' => 'required_without:items.*.other|' . $exists], ['items' => [['id' => 1], ['id' => 9], ['other' => 1], []]], ['items.1.id', 'items.3.id']],
        'a value condition' => [['items.*.type' => 'string', 'items.*.id' => 'required_if:items.*.type,a|' . $exists], ['items' => [['type' => 'a', 'id' => 1], ['type' => 'b', 'id' => 9], ['type' => 'a'], ['type' => 'b']]], ['items.1.id', 'items.2.id']],
    ];
}

it('runs one query for the values of all items', function (string $case): void {
    setupGuardsDatabase();
    [$rules, $data, $expected] = guardsItemPathCases()[$case];

    DB::connection('testing')->enableQueryLog();
    $errors = validationOutcome(static fn (): array => RuleSet::from($rules)->validate($data));
    $queries = DB::connection('testing')->getQueryLog();
    DB::connection('testing')->disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and(array_keys($errors))->toBe($expected);

    assertEntryPointParity($rules, $data, passes: false);
})->with(array_keys(guardsItemPathCases()));

it('does not batch a nested list above the limit', function (): void {
    setupGuardsDatabase();
    BatchDatabaseChecker::$maxValuesPerGroup = 2;

    try {
        DB::connection('testing')->enableQueryLog();
        RuleSet::from(['orders.*.ids.*' => 'integer|exists:testing.widgets,id'])->validate(['orders' => [['ids' => [1, 2]], ['ids' => [3]]]]);

        expect(DB::connection('testing')->getQueryLog())->toHaveCount(3);
    } finally {
        BatchDatabaseChecker::$maxValuesPerGroup = 10_000;
    }
});

it('filterValuesByType drops numeric strings for integer:strict rule', function (): void {
    // Strict mode rejects "2"/"4" so they don't enter the batched whereIn
    // group; this avoids unnecessary DB work and prevents the hard-cap remap
    // from firing on values Laravel 12.23+ would reject anyway.
    $result = BatchDatabaseChecker::filterValuesByType(
        [1, '2', 'abc', 3.5, '4', null, ''],
        ['integer:strict'],
    );

    expect($result)->toBe([1]);
});

// =========================================================================
// Values that a rule before exists/unique rejects (issue #46)
// =========================================================================

/** @param  list<string>  $badValues */
function rejectQueriesLikePostgres(array $badValues): void
{
    DB::connection('testing')->beforeExecuting(static function (string $query, array $bindings) use ($badValues): void {
        if (array_intersect($badValues, array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $bindings)) !== []) {
            throw new QueryException('testing', $query, $bindings, new PDOException('invalid input syntax'));
        }
    });
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return array{array<string, mixed>, int}  the errors and the number of logged queries
 */
function guardsErrors(string $path, array $rules, array $data): array
{
    DB::connection('testing')->flushQueryLog();
    DB::connection('testing')->enableQueryLog();

    $errors = $path === 'RuleSet'
        ? RuleSet::from($rules)->check($data)->errors()->toArray()
        : (fn (): Validator => $this->createDefaultValidator(resolve(Factory::class)))->call(createGuardsFormRequest($rules, $data))->errors()->toArray();

    return [$errors, count(DB::connection('testing')->getQueryLog())];
}

it('leaves a value that an earlier rule rejects out of the batch', function (string $path, string $databaseRule, string $rule, string $bad): void {
    setupGuardsDatabase();
    rejectQueriesLikePostgres([$bad]);

    $data = ['items' => [['id' => '7'], ['id' => $bad], ['id' => '8']]];
    $rules = ['items' => 'required|array', 'items.*.id' => $rule . '|' . $databaseRule . ':testing.widgets,id'];

    $expected = ValidatorFacade::make($data, $rules)->errors()->toArray();

    [$errors, $queries] = guardsErrors($path, $rules, $data);

    expect($errors)->toBe($expected)->toHaveKey('items.1.id')
        ->and($queries)->toBe(1);
})->with(['RuleSet', 'form request'])->with(['exists', 'unique'])->with([
    'digits' => ['digits:1', 'abc'],
    'digits_between' => ['digits_between:1,2', 'abc'],
    'regex' => ['regex:/^\d+$/', 'abc'],
    'in' => ['in:7,8', 'abc'],
    'integer with max' => ['integer|max:100', '70000'],
    'max before integer' => ['max:100|integer', '70000'],
    'numeric with between' => ['numeric|between:1,10', '70000'],
]);

it('leaves a value that an earlier date rule rejects out of the batch', function (string $path, string $rule): void {
    setupGuardsDatabase();
    rejectQueriesLikePostgres(['abc']);

    $data = ['items' => [['on' => '2024-01-01'], ['on' => 'abc']]];
    $rules = ['items' => 'required|array', 'items.*.on' => $rule . '|exists:testing.widgets,created_at'];

    $expected = ValidatorFacade::make($data, $rules)->errors()->toArray();

    [$errors, $queries] = guardsErrors($path, $rules, $data);

    expect($errors)->toBe($expected)->toHaveKey('items.1.on')
        ->and($queries)->toBe(1);
})->with(['RuleSet', 'form request'])->with(['date', 'date_format:Y-m-d']);

it('queries per item when the database rejects the batch for a value that Laravel does not query', function (string $path): void {
    setupGuardsDatabase();
    rejectQueriesLikePostgres(['abc']);
    ValidatorFacade::extend('one_character', static fn (string $attribute, mixed $value): bool => is_string($value) && strlen($value) === 1);

    $data = ['items' => [['id' => '1'], ['id' => 'abc'], ['id' => '9']]];
    $rules = ['items' => 'required|array', 'items.*.id' => 'one_character|exists:testing.widgets,id'];

    $expected = ValidatorFacade::make($data, $rules)->errors()->toArray();

    expect(guardsErrors($path, $rules, $data)[0])->toBe($expected)->toHaveKeys(['items.1.id', 'items.2.id']);
})->with(['RuleSet', 'form request']);

it('gives the errors of Laravel for a form request with fluent rules on a strict database', function (): void {
    setupGuardsDatabase();
    createStrictProductsTable();
    rejectQueriesLikePostgres(['abc', '70000']);

    assertRejectedBeforeExistsParity();
});

it('throws the database error that Laravel throws', function (string $path): void {
    setupGuardsDatabase();

    guardsErrors($path, ['items' => 'required|array', 'items.*.id' => 'exists:testing.missing,id'], ['items' => [['id' => '1']]]);
})->with(['RuleSet', 'form request'])->throws(QueryException::class);

it('does not drop a value for a rule after the database rule', function (): void {
    expect(BatchDatabaseChecker::filterValuesByType(['1', 'abc'], 'exists:widgets,id|digits:1'))->toBe(['1', 'abc'])
        ->and(BatchDatabaseChecker::filterValuesByType(['1', 'abc'], [Rule::unique('widgets', 'id'), 'digits:1']))->toBe(['1', 'abc']);
});

it('keeps a value for each format of a date_format rule', function (string $rule): void {
    expect(BatchDatabaseChecker::filterValuesByType(['2024-01-01'], $rule . '|exists:widgets,created_at'))->toBe(['2024-01-01']);
})->with(['date_format:Y-m-d,Y-m', 'date_format:"Y-m-d"']);

it('does not compare a value with a size as a number without a numeric rule', function (): void {
    expect(BatchDatabaseChecker::filterValuesByType(['70000'], 'max:100|exists:widgets,id'))->toBe(['70000']);
});

function connectionWithDriverName(string $driver, ?PDO $pdo = null): Connection
{
    DB::extend('named_driver', static fn (): SQLiteConnection => new class ($pdo ?? new PDO('sqlite::memory:'), $driver) extends SQLiteConnection {
        public function __construct(PDO $pdo, private readonly string $driver)
        {
            parent::__construct($pdo);
        }

        public function getDriverName(): string
        {
            return $this->driver;
        }
    });
    config(['database.connections.named_driver' => ['driver' => 'sqlite']]);

    return DB::connection('named_driver');
}

it('runs the batch in a savepoint only in an open PostgreSQL transaction', function (string $driver, bool $inTransaction, bool $rejected, array $expected): void {
    $pdo = new class ('sqlite::memory:') extends PDO {
        /** @var list<string> */
        public array $statements = [];

        public function exec(string $statement): int|false
        {
            $this->statements[] = $statement;

            return parent::exec($statement);
        }
    };
    connectionWithDriverName($driver, $pdo);

    if ($inTransaction) {
        $pdo->beginTransaction();
    }

    $pdo->statements = [];
    $run = static fn (): string => $rejected ? throw new RuntimeException('rejected') : 'result';
    $batch = static fn (): string => BatchPresenceQuery::keepTransaction('named_driver', $run);

    $rejected ? expect($batch)->toThrow(RuntimeException::class, 'rejected') : expect($batch())->toBe('result');
    expect($pdo->statements)->toBe($expected);
})->with([
    'accepted, PostgreSQL in a transaction' => ['pgsql', true, false, ['SAVEPOINT fluent_validation_batch', 'RELEASE SAVEPOINT fluent_validation_batch']],
    'rejected, PostgreSQL in a transaction' => ['pgsql', true, true, ['SAVEPOINT fluent_validation_batch', 'ROLLBACK TO SAVEPOINT fluent_validation_batch', 'RELEASE SAVEPOINT fluent_validation_batch']],
    'PostgreSQL without a transaction' => ['pgsql', false, true, []],
    'MySQL in a transaction' => ['mysql', true, true, []],
]);

it('does not open a PostgreSQL connection for the savepoint of a dry run', function (): void {
    $connection = connectionWithDriverName('pgsql');
    $connection->setPdo(static fn (): never => throw new RuntimeException('opened'));

    $result = null;
    $connection->pretend(static function () use (&$result): void {
        $result = BatchPresenceQuery::keepTransaction('named_driver', static fn (): string => 'result');
    });

    expect($result)->toBe('result');
});

it('throws when a rejected batch can have ended the transaction', function (string $driver, int $code, string $message, bool $inTransaction, bool $throws): void {
    $connection = connectionWithDriverName($driver);
    $connection->getSchemaBuilder()->create('widgets', static fn (Blueprint $table) => $table->id());
    $connection->table('widgets')->insert([['id' => 1], ['id' => 2]]);
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($code, $message): void {
        if (str_contains($query, 'CASE WHEN')) {
            $exception = new PDOException($message);
            $exception->errorInfo = ['HY000', $code, $message];

            throw new QueryException('named_driver', $query, $bindings, $exception);
        }
    });

    if ($inTransaction) {
        $connection->beginTransaction();
    }

    $check = static fn (): bool => RuleSet::from(['items' => 'required|array', 'items.*.id' => 'exists:named_driver.widgets,id'])
        ->check(['items' => [['id' => '1'], ['id' => '2']]])->passes();

    $throws ? expect($check)->toThrow(QueryException::class) : expect($check())->toBeTrue();
})->with([
    'MySQL deadlock' => ['mysql', 1213, 'Deadlock found', true, true],
    'MySQL lock timeout' => ['mysql', 1205, 'Lock wait timeout exceeded', true, true],
    'MySQL deadlock without a transaction' => ['mysql', 1213, 'Deadlock found', false, false],
    'MySQL error that quotes a value' => ['mysql', 1525, "Incorrect DATE value: 'Deadlock found'", true, false],
    'PostgreSQL error that quotes a value' => ['pgsql', 7, 'invalid input syntax for type bigint: "database is locked"', true, false],
    'SQL Server' => ['sqlsrv', 8114, 'Error converting data type', true, true],
    'SQL Server without a transaction' => ['sqlsrv', 8114, 'Error converting data type', false, false],
]);

it('throws a rejected batch when the verifier has no fallback to query with', function (): void {
    setupGuardsDatabase();
    rejectQueriesLikePostgres(['abc']);
    $groups = ['widgets' => ['rule' => Rule::unique('testing.widgets', 'id'), 'values' => ['abc']]];

    BatchDatabaseChecker::registerLookups(BatchDatabaseChecker::makeVerifier(), $groups);
})->throws(QueryException::class);
