<?php declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SanderMuller\FluentValidation\Internal\BatchPresenceQuery;

// =========================================================================
// MySQL compares a `TIME` column with a list as text, and with one value as
// a time. The tests that compare with Laravel need a MySQL server:
//
//     TEST_MYSQL_URL=mysql://user:password@127.0.0.1:3306/database vendor/bin/pest tests/MysqlBatchParityTest.php
// =========================================================================

function mysqlUrl(): ?string
{
    $url = getenv('TEST_MYSQL_URL');

    return $url === false || $url === '' ? null : $url;
}

it('sends each time on its own, and the other values in one list', function (string $driver, array $values, string $where): void {
    config(['database.connections.dry_run' => ['driver' => $driver, 'host' => '127.0.0.1', 'database' => 'x', 'username' => 'x', 'password' => 'x', 'prefix' => '']]);
    DB::connection('dry_run')->setPdo(new PDO('sqlite::memory:'));

    $queries = DB::connection('dry_run')->pretend(static fn (): array => BatchPresenceQuery::run('dry_run', 'slots', 'opens', array_values($values), []));

    expect(data_get($queries, '0.query'))->toBeString()->toContain(" {$where} limit 1");
})->with([
    'times' => ['mysql', ['10:00', 'x', '5'], "where (`opens` in ('x', '5') or `opens` = '10:00')"],
    'times on MariaDB' => ['mariadb', ['10:00', 'x', '5'], "where (`opens` in ('x', '5') or `opens` = '10:00')"],
    'no times' => ['mysql', ['abc', '5', 'a:b', '2025-01-01'], "where `opens` in ('abc', '5', 'a:b', '2025-01-01')"],
    'another database' => ['sqlite', ['10:00', 'x'], "where \"opens\" in ('10:00', 'x')"],
]);

it('matches the times that Laravel matches', function (string $rule, array $values, bool $passes): void {
    if (mysqlUrl() === null) {
        $this->markTestSkipped('TEST_MYSQL_URL is not set.');
    }

    config([
        'database.default' => 'mysql_parity',
        'database.connections.mysql_parity' => ['driver' => 'mysql', 'url' => mysqlUrl(), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true],
    ]);
    Schema::dropIfExists('batch_slots');
    Schema::create('batch_slots', static function (Blueprint $table): void {
        $table->id();
        $table->time('opens');
        $table->dateTime('starts');
    });
    DB::table('batch_slots')->insert([['opens' => '10:00:00', 'starts' => '2025-01-01 10:00:00'], ['opens' => '09:30:00', 'starts' => '2025-01-02 09:30:00']]);

    try {
        assertEntryPointParity(['items.*.v' => $rule], ['items' => array_map(static fn (mixed $value): array => ['v' => $value], $values)], $passes);
    } finally {
        Schema::dropIfExists('batch_slots');
        DB::purge('mysql_parity');
    }
})->with([
    'times without seconds' => ['exists:batch_slots,opens', ['10:00', '9:30', '09:30:00', '10:00:00'], true],
    'one invalid time' => ['exists:batch_slots,opens', ['10:00', 'abc', '99:99'], false],
    'a taken time' => ['unique:batch_slots,opens', ['10:00', '11:00'], false],
    'free times' => ['unique:batch_slots,opens', ['10:01', '11:00'], true],
    'many times' => ['exists:batch_slots,opens', [...array_map(static fn (int $minute): string => sprintf('12:%02d', $minute), range(0, 40)), '10:00', '09:30'], false],
    'a date and time' => ['exists:batch_slots,starts', ['2025-01-01 10:00', '2025-01-02 09:30:00'], true],
]);
