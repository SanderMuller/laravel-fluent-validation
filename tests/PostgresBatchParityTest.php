<?php declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// PostgreSQL rejects a whole batched query for one value that it cannot
// compare with the column, and aborts the open transaction. SQLite does not,
// so these tests need a PostgreSQL server:
//
//     TEST_PGSQL_URL=pgsql://user:password@127.0.0.1:5432/database vendor/bin/pest tests/PostgresBatchParityTest.php
// =========================================================================

function postgresUrl(): ?string
{
    $url = getenv('TEST_PGSQL_URL');

    return $url === false || $url === '' ? null : $url;
}

function setupPostgresDatabase(): void
{
    config([
        'database.default' => 'pgsql_parity',
        'database.connections.pgsql_parity' => ['driver' => 'pgsql', 'url' => postgresUrl()],
    ]);

    createStrictProductsTable();
}

/**
 * Runs the assertion in a transaction when asked, and then a query: PostgreSQL
 * refuses it when the assertion left the transaction aborted.
 *
 * @param  Closure(): void  $assertion
 */
function assertOnPostgres(bool $inTransaction, Closure $assertion): void
{
    setupPostgresDatabase();

    if ($inTransaction) {
        DB::beginTransaction();
    }

    $assertion();

    expect(DB::table('strict_products')->count())->toBe(1)
        ->and(DB::transactionLevel())->toBe($inTransaction ? 1 : 0);
}

beforeEach(function (): void {
    if (postgresUrl() === null) {
        $this->markTestSkipped('TEST_PGSQL_URL is not set.');
    }
});

afterEach(function (): void {
    DB::purge('pgsql_parity');
});

it('gives the errors of Laravel for a value that an earlier rule rejects', function (string $rule, string $good, string $bad, bool $inTransaction): void {
    Validator::extend('digits_only', static fn (string $attribute, mixed $value): bool => is_string($value) && ctype_digit($value));
    Validator::extend('has_dash', static fn (string $attribute, mixed $value): bool => is_string($value) && str_contains($value, '-'));

    assertOnPostgres($inTransaction, static fn () => assertEntryPointParity(
        ['items' => 'required|array', 'items.*.value' => $rule],
        ['items' => [['value' => $good], ['value' => $bad]]],
        passes: false,
    ));
})->with([
    'digits' => ['digits:1|exists:strict_products,id', '1', 'abc'],
    'digits before unique' => ['digits:1|unique:strict_products,id', '2', 'abc'],
    'regex' => ['regex:/^\d+$/|exists:strict_products,id', '1', 'abc'],
    'date' => ['date|exists:strict_products,released_on', '2024-01-01', 'abc'],
    'date_format' => ['date_format:Y-m-d|exists:strict_products,released_on', '2024-01-01', 'abc'],
    'date_format with two formats' => ['date_format:Y-m-d,Y|exists:strict_products,released_on', '2024-01-01', 'abc'],
    'integer with max' => ['integer|max:100|exists:strict_products,level', '5', '70000'],
    'max_digits' => ['max_digits:2|exists:strict_products,id', '1', 'abc'],
    'custom rule on an integer column' => ['digits_only|exists:strict_products,id', '1', 'abc'],
    'custom rule on a date column' => ['has_dash|exists:strict_products,released_on', '2024-01-01', 'abc'],
])->with(['without a transaction' => false, 'in a transaction' => true]);

it('gives the errors of Laravel for a form request with fluent rules', function (bool $inTransaction): void {
    assertOnPostgres($inTransaction, static fn () => assertRejectedBeforeExistsParity());
})->with(['without a transaction' => false, 'in a transaction' => true]);

it('matches the values of a large batch like Laravel', function (string $rule, array $values, bool $inTransaction): void {
    assertOnPostgres($inTransaction, static fn () => assertEntryPointParity(
        ['items' => 'required|array', 'items.*.value' => $rule],
        ['items' => array_map(static fn (mixed $value): array => ['value' => $value], [...$values, ...range(100, 130)])],
        passes: false,
    ));
})->with([
    'an integer column' => ['integer|exists:strict_products,id', [1, '1', '01', 2]],
    'an integer column with unique' => ['integer|unique:strict_products,id', ['01', 1, 2]],
    'a date column' => ['date|exists:strict_products,released_on', ['2024-01-01', '1 January 2024', '2024-1-1', '2024-01-02']],
])->with(['without a transaction' => false, 'in a transaction' => true]);

it('throws like Laravel for a value that no rule rejects', function (): void {
    setupPostgresDatabase();

    $data = ['items' => [['value' => '1'], ['value' => 'abc']]];
    $rules = ['items' => 'required|array', 'items.*.value' => 'exists:strict_products,id'];

    expect(static fn (): array => Validator::make($data, $rules)->validate())->toThrow(QueryException::class)
        ->and(static fn (): array => RuleSet::from($rules)->validate($data))->toThrow(QueryException::class)
        ->and(static fn () => createFormRequest($rules, $data)->validateResolved())->toThrow(QueryException::class);
});
