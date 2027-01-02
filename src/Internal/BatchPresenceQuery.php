<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\DatabasePresenceVerifier;
use ReflectionClass;
use Throwable;

/**
 * Runs the batched whereIn query for exists/unique presence verification,
 * replaying the rule's where conditions (normalized to explicit operators by
 * DatabaseRuleWheres) and the unique-rule ignore clause.
 *
 * A collation or a type coercion can match a stored value that differs from
 * the input ('ALICE' and 'alice', '05' and 5). So the database decides which
 * input values match, with one `MAX(CASE WHEN column = ? ...)` column per
 * value. That costs the number of values times the number of rows, so a
 * larger batch first reads the stored values. An input that equals one of them
 * matches, and only the other inputs need the query with the columns.
 *
 * @phpstan-import-type NormalizedWhere from DatabaseRuleWheres
 *
 * @internal
 */
final class BatchPresenceQuery
{
    /** Each value is bound twice; SQL Server allows 2100 parameters per query. */
    private const CHUNK_SIZE = 500;

    /** Up to this number of values, one query with a column per value is the fastest. */
    private const FLAGS_MAX = 25;

    /** The drivers that give a stored value back as PHP reads it here, see {@see equalsInput()}. */
    private const COMPARABLE_DRIVERS = ['sqlite', 'mysql', 'mariadb', 'pgsql'];

    /** MySQL compares a larger integer with a string as floats, so two of them can be equal. */
    private const EXACT_DIGITS = 15;

    /** A lock wait timeout and a deadlock. */
    private const MYSQL_LOCK_ERRORS = [1205, 1213];

    private const SAVEPOINT = 'fluent_validation_batch';

    /** @var array<string, bool> */
    private static array $verifierMethods = [];

    /**
     * @param  array<int, mixed>  $values
     * @param  list<NormalizedWhere>  $wheres
     * @return list<mixed>  The input values that match a row
     */
    public static function run(
        ?string $connection,
        string $table,
        string $column,
        array $values,
        array $wheres,
        mixed $ignore = null,
        string $idColumn = 'id',
    ): array {
        $matched = [];

        $newQuery = static function () use ($connection, $table, $wheres, $ignore, $idColumn): Builder {
            $query = ($connection !== null
                ? DB::connection($connection)->table($table)
                : DB::table($table)
            )->useWritePdo();

            // Replay where conditions (matches DatabasePresenceVerifier::addWhere()).
            foreach ($wheres as $where) {
                self::applyWhere($query, $where);
            }

            if ($ignore !== null && $ignore !== 'NULL') {
                $query->where($idColumn, '<>', $ignore);
            }

            return $query;
        };

        foreach (array_chunk($values, self::CHUNK_SIZE) as $chunk) {
            if (\count($chunk) > self::FLAGS_MAX && \in_array(DB::connection($connection)->getDriverName(), self::COMPARABLE_DRIVERS, true)) {
                [$equal, $chunk] = self::splitByStoredValues($newQuery(), $column, $chunk);
                $matched = [...$matched, ...$equal];

                if ($equal !== [] && \count($chunk) > self::FLAGS_MAX) {
                    // Mostly no row is left without the values that are equal.
                    [, $chunk] = self::splitByStoredValues($newQuery(), $column, $chunk);
                }
            }

            if ($chunk !== []) {
                $matched = [...$matched, ...self::matchedByDatabase($newQuery(), $column, $chunk)];
            }
        }

        return $matched;
    }

    /**
     * @param  non-empty-list<mixed>  $values
     * @return list<mixed>  the values that match a row
     */
    private static function matchedByDatabase(Builder $query, string $column, array $values): array
    {
        $comparedColumn = self::comparedColumn($query, $column);
        $wrappedColumn = $query->getGrammar()->wrap($comparedColumn);
        $selects = [];

        foreach (array_keys($values) as $index) {
            $selects[] = "MAX(CASE WHEN {$wrappedColumn} = ? THEN 1 ELSE 0 END) AS m{$index}";
        }

        // The column is quoted by the grammar and every value is bound.
        $query->selectRaw(implode(', ', $selects), $values); // @phpstan-ignore argument.type
        $row = (array) self::whereAnyOf($query, $comparedColumn, $values)->first();
        $matched = [];

        foreach ($values as $index => $value) {
            $flag = $row['m' . $index] ?? 0;

            // Drivers return the flag as an int or as a string.
            if ($flag === 1 || $flag === '1') {
                $matched[] = $value;
            }
        }

        return $matched;
    }

    /**
     * Reads the stored values that match an input, and splits the inputs.
     *
     * @param  list<mixed>  $values
     * @return array{0: list<mixed>, 1: list<mixed>}  the values that match a row, and those that only the database can decide
     */
    private static function splitByStoredValues(Builder $query, string $column, array $values): array
    {
        $comparedColumn = self::comparedColumn($query, $column);
        $query->selectRaw($query->getGrammar()->wrap($comparedColumn) . ' AS v') // @phpstan-ignore argument.type
            ->distinct();
        $stored = self::whereAnyOf($query, $comparedColumn, $values)->pluck('v')->all();

        if ($stored === []) {
            return [[], []];
        }

        $equal = [];
        $onlyIntegers = true;

        foreach ($stored as $value) {
            $onlyIntegers = $onlyIntegers && \is_int($value);

            if (self::equalsInput($value)) {
                $equal[$value] = true;
            }
        }

        $matched = [];
        $undecided = [];

        foreach ($values as $value) {
            if (\is_string($value) && isset($equal[$value])) {
                $matched[] = $value;
            } elseif (! $onlyIntegers || ! self::isPlainInteger($value)) {
                $undecided[] = $value;
            }
        }

        return [$matched, $undecided];
    }

    /**
     * Adds the condition that the column equals one of the values. MySQL
     * compares a `TIME` column with a list as text, so `10:00` in a list does
     * not match a stored `10:00:00`. It gets each time on its own, as Laravel
     * sends it.
     *
     * @param  list<mixed>  $values
     */
    private static function whereAnyOf(Builder $query, Expression|string $column, array $values): Builder
    {
        // The grammar of MariaDB extends that of MySQL.
        $times = $query->getGrammar() instanceof MySqlGrammar ? array_values(array_filter($values, self::isLikeTime(...))) : [];

        if ($times === []) {
            return $query->whereIn($column, $values);
        }

        return $query->where(static function (Builder $query) use ($column, $values, $times): void {
            $query->whereIn($column, array_values(array_filter($values, static fn (mixed $value): bool => ! self::isLikeTime($value))));

            foreach ($times as $time) {
                $query->orWhere($column, '=', $time);
            }
        });
    }

    /** Whether the value can be a time with a colon, such as `10:00` or `2025-01-01T10:00:00Z`. */
    private static function isLikeTime(mixed $value): bool
    {
        return \is_string($value) && str_contains($value, ':') && preg_match('/\A[\s\d.:TZ+-]+[a-z]*\z/i', $value) === 1;
    }

    /**
     * Whether the database finds a stored value equal to an input with the
     * same text. The text of a fraction can be rounded, and that of a boolean
     * differs per driver.
     *
     * @phpstan-assert-if-true int|string $stored
     */
    private static function equalsInput(mixed $stored): bool
    {
        return \is_int($stored) || (\is_string($stored) && (! is_numeric($stored) || ctype_digit($stored)));
    }

    /** Whether an integer column holds the value only as the integer with the same text. */
    private static function isPlainInteger(mixed $value): bool
    {
        return \is_string($value) && preg_match('/\A(?:0|-?[1-9]\d{0,' . (self::EXACT_DIGITS - 1) . '})\z/', $value) === 1;
    }

    /**
     * Runs the batch so that a query that fails leaves an open transaction
     * usable. PostgreSQL aborts the transaction for a failed query, and only a
     * rollback to a savepoint restores it.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function keepTransaction(?string $connection, Closure $run): mixed
    {
        $database = DB::connection($connection);

        // A dry run sends no query, so it must not open the connection.
        if ($database->getDriverName() !== 'pgsql' || $database->pretending()) {
            return $run();
        }

        $pdo = $database->getPdo();

        if (! $pdo->inTransaction()) {
            return $run();
        }

        // Laravel's nested transaction never releases its savepoint, so each batch would add one.
        $pdo->exec('SAVEPOINT ' . self::SAVEPOINT);

        try {
            $result = $run();
        } catch (Throwable $throwable) {
            $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);

            throw $throwable;
        }

        $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);

        return $result;
    }

    /**
     * Whether a failed batch can have ended the open transaction on the
     * server, so that a next query would run outside it. The error code tells
     * a deadlock from an error whose message quotes a value of the request.
     */
    public static function endedTransaction(?string $connection, QueryException $exception): bool
    {
        $database = DB::connection($connection);

        if ($database->transactionLevel() === 0) {
            return false;
        }

        return match ($database->getDriverName()) {
            'sqlsrv' => true,
            'mysql', 'mariadb' => \in_array($exception->errorInfo[1] ?? null, self::MYSQL_LOCK_ERRORS, true),
            default => false,
        };
    }

    /**
     * Whether the batch compares the values of the column as Laravel's
     * verifier does. The batch sends each value as a string. On SQLite, a
     * JSON path gives JSON-typed values, and Laravel sends an integer as a
     * string only since it has `prepareValue()`.
     */
    public static function comparesLikeLaravel(string $column): bool
    {
        return ! str_contains($column, '->') || self::verifierHas('prepareValue');
    }

    /**
     * The column as Laravel's verifier compares it. Since Laravel 13.44, it
     * casts a JSON path to text on SQLite.
     */
    private static function comparedColumn(Builder $query, string $column): Expression|string
    {
        if (! str_contains($column, '->') || ! self::verifierHas('prepareColumn')) {
            return $column;
        }

        /** @var Expression|string */
        return (fn (): mixed => $this->prepareColumn($query, $column))->call(resolve(DatabasePresenceVerifier::class));
    }

    /** @param  NormalizedWhere  $where */
    private static function applyWhere(Builder $query, array $where): void
    {
        match ($where['operator']) {
            'NULL' => $query->whereNull($where['column']),
            'NOT_NULL' => $query->whereNotNull($where['column']),
            '!=' => $query->where($where['column'], '!=', $where['value']),
            '=' => $query->where($where['column'], $where['value']),
        };
    }

    private static function verifierHas(string $method): bool
    {
        return self::$verifierMethods[$method] ??= (new ReflectionClass(DatabasePresenceVerifier::class))->hasMethod($method);
    }
}
