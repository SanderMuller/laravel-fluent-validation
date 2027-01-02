<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation;

use Illuminate\Database\QueryException;
use Illuminate\Validation\DatabasePresenceVerifier;
use Illuminate\Validation\PresenceVerifierInterface;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use SanderMuller\FluentValidation\Internal\AttributeDatabaseRules;
use SanderMuller\FluentValidation\Internal\BatchPresenceQuery;
use SanderMuller\FluentValidation\Internal\DatabaseRuleMeta;
use SanderMuller\FluentValidation\Internal\ItemPathValues;
use SanderMuller\FluentValidation\Internal\PresenceValue;
use SanderMuller\FluentValidation\Internal\ValueTypePredicates;
use Throwable;

/**
 * Batches exists/unique database validation queries for wildcard arrays.
 *
 * Instead of N queries (one per item), collects all values and runs a single
 * whereIn query. Returns a PrecomputedPresenceVerifier that can be set on
 * per-item validators, keeping original rule objects intact for correct
 * error message resolution.
 *
 * A rule is batched only when its query can be replayed exactly (see
 * isBatchable()). Other rules fall through to per-item validation.
 */
final class BatchDatabaseChecker
{
    /**
     * Per-group cap on distinct values in one batched whereIn. Above the cap,
     * the group is not batched: the validator runs one query per item, as
     * Laravel does.
     *
     * Override once during boot (e.g. in AppServiceProvider::boot()) —
     * mutation at request time is NOT safe under Octane / Swoole.
     */
    public static int $maxValuesPerGroup = 10_000;

    /**
     * Check if the current environment supports batching
     * (default DatabasePresenceVerifier is registered).
     */
    public static function isAvailable(): bool
    {
        try {
            $verifier = resolve(DatabasePresenceVerifier::class);

            return $verifier instanceof DatabasePresenceVerifier;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Check if a database rule can be batched: it has an explicit column, no
     * closure callbacks, and where clauses and an ignored id that can be
     * replayed exactly.
     */
    public static function isBatchable(Exists|Unique $rule): bool
    {
        if ($rule->queryCallbacks() !== []) {
            return false;
        }

        // A rule stays per-item when its where clauses or ignored id cannot be
        // replayed exactly, when Laravel infers its column from the attribute
        // name (column 'NULL'), or when the batch cannot compare its column as
        // Laravel does.
        $meta = DatabaseRuleMeta::extract($rule);

        return $meta !== null && $meta['column'] !== '' && BatchPresenceQuery::comparesLikeLaravel($meta['column']);
    }

    /**
     * Batch-query which values exist in the database for an Exists rule.
     *
     * @param  array<int, mixed>  $values  Deduplicated, non-null values to check
     * @return array<int, mixed>  The given values that match a row, as the database compares them
     */
    public static function fetchExisting(array $values, Exists $rule): array
    {
        if ($values === []) {
            return [];
        }

        $meta = DatabaseRuleMeta::extract($rule);

        if ($meta === null) {
            return $values; // Not batchable (see isBatchable()) — assume all exist
        }

        return BatchPresenceQuery::run($meta['connection'], $meta['table'], $meta['column'], $values, $meta['wheres']);
    }

    /**
     * Batch-query which values are already taken for a Unique rule.
     *
     * @param  array<int, mixed>  $values  Deduplicated, non-null values to check
     * @return array<int, mixed>  The given values that are taken, as the database compares them
     */
    public static function fetchTaken(array $values, Unique $rule): array
    {
        if ($values === []) {
            return [];
        }

        $meta = DatabaseRuleMeta::extract($rule);

        if ($meta === null) {
            return []; // Not batchable (see isBatchable()) — assume none taken
        }

        return BatchPresenceQuery::run(
            $meta['connection'],
            $meta['table'],
            $meta['column'],
            $values,
            $meta['wheres'],
            $meta['ignore'],
            $meta['idColumn'],
        );
    }

    /**
     * Create an empty PrecomputedPresenceVerifier with an optional fallback
     * for rules that weren't pre-computed (e.g., closure-callback rules).
     */
    public static function makeVerifier(?PresenceVerifierInterface $fallback = null): PrecomputedPresenceVerifier
    {
        return new PrecomputedPresenceVerifier($fallback);
    }

    /**
     * Get the verifier table name (connection-stripped) from a database rule.
     */
    public static function getVerifierTable(Exists|Unique $rule): ?string
    {
        return DatabaseRuleMeta::extract($rule)['table'] ?? null;
    }

    /**
     * Get the column name from a database rule.
     */
    public static function getVerifierColumn(Exists|Unique $rule): ?string
    {
        return DatabaseRuleMeta::extract($rule)['column'] ?? null;
    }

    /**
     * Find batchable Exists/Unique rules in a set of compiled rules: the first
     * one of each field.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, Exists|Unique>  Field name → rule object
     */
    public static function findBatchableRules(array $rules): array
    {
        $batchable = [];

        foreach ($rules as $field => $fieldRules) {
            foreach (AttributeDatabaseRules::of($fieldRules) as $rule) {
                if (! self::isBatchable($rule)) {
                    continue;
                }

                $batchable[$field] = $rule;

                break;
            }
        }

        return $batchable;
    }

    /**
     * Collect values from items for batchable rules and group them by groupKey().
     *
     * @param  array<string, Exists|Unique>  $batchableFields
     * @param  array<int|string, mixed>  $items
     * @param  array<string, mixed>  $fieldRules  Per-field rule array that filters the values, see filterValuesByType().
     * @return array<string, array{rule: Exists|Unique, values: list<mixed>}>
     */
    public static function collectValues(array $batchableFields, array $items, bool $isScalar, array $fieldRules = []): array
    {
        /** @var array<string, array{rule: Exists|Unique, values: list<mixed>}> $groups */
        $groups = [];

        foreach ($batchableFields as $field => $rule) {
            $raw = self::valuesOf($items, (string) $field, $isScalar);
            $rulesForField = $fieldRules[$field] ?? null;
            $filtered = (\is_array($rulesForField) || \is_string($rulesForField))
                ? self::filterValuesByType($raw, $rulesForField)
                : $raw;
            $key = self::groupKey($rule);

            if ($filtered === [] || $key === null) {
                continue;
            }

            // Fields with the same group key run one query on all their values.
            $groups[$key] = [
                'rule' => $groups[$key]['rule'] ?? $rule,
                'values' => [...$groups[$key]['values'] ?? [], ...$filtered],
            ];
        }

        return self::uniqueGroupValues($groups);
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @return list<mixed>  the values that an item has for the field
     */
    private static function valuesOf(array $items, string $field, bool $isScalar): array
    {
        $values = [];

        foreach ($items as $item) {
            $itemValues = match (true) {
                $isScalar => $field === '_v' ? [$item] : [],
                \is_array($item) => ItemPathValues::of($item, $field),
                default => [],
            };

            foreach ($itemValues as $value) {
                if ($value !== null && $value !== '') {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }

    /**
     * Collect values from expanded attribute paths (FormRequest path).
     * Unlike collectValues() which iterates items, this iterates expanded
     * rules like 'items.0.email', 'items.1.email' and uses data_get().
     *
     * @param  array<string, mixed>  $preparedRules  Expanded rules with concrete paths
     * @param  array<array-key, mixed>  $data
     * @return array<string, array{rule: Exists|Unique, values: list<mixed>}>
     */
    public static function collectExpandedValues(array $preparedRules, array $data): array
    {
        /** @var array<string, array{rule: Exists|Unique, values: list<mixed>}> $groups */
        $groups = [];

        // The expanded paths of one wildcard have the same rules: read each string once.
        /** @var array<string, list<Exists|Unique>> $stringRules */
        $stringRules = [];
        /** @var array<string, Exists|Unique|null> $parsed */
        $parsed = [];

        foreach ($preparedRules as $attribute => $attributeRules) {
            if (! \is_array($attributeRules) && ! \is_string($attributeRules)) {
                continue;
            }

            $databaseRules = \is_string($attributeRules)
                ? $stringRules[$attributeRules] ??= AttributeDatabaseRules::of($attributeRules, $parsed)
                : AttributeDatabaseRules::of($attributeRules, $parsed);

            foreach ($databaseRules as $rule) {
                if (! self::isBatchable($rule)) {
                    continue;
                }

                $key = self::groupKey($rule);

                if ($key === null) {
                    continue;
                }

                $groups[$key] ??= ['rule' => $rule, 'values' => []];

                $value = data_get($data, $attribute);

                if ($value === null || $value === '') {
                    continue;
                }

                // Filter with this attribute's own rules: attributes that
                // share a group can carry different ones.
                array_push($groups[$key]['values'], ...self::filterValuesByType([$value], $attributeRules));
            }
        }

        return self::uniqueGroupValues(array_filter($groups, static fn (array $group): bool => $group['values'] !== []));
    }

    /**
     * @param  array<string, array{rule: Exists|Unique, values: list<mixed>}>  $groups
     * @return array<string, array{rule: Exists|Unique, values: list<mixed>}>
     */
    private static function uniqueGroupValues(array $groups): array
    {
        foreach ($groups as $key => $group) {
            $groups[$key]['values'] = self::uniqueStringValues($group['values']);
        }

        return $groups;
    }

    /**
     * Rules share a group only when they run the same query and have the
     * same rule type.
     */
    private static function groupKey(Exists|Unique $rule): ?string
    {
        $meta = DatabaseRuleMeta::extract($rule);

        if ($meta === null) {
            return null;
        }

        $key = ($meta['connection'] !== null ? $meta['connection'] . '.' : '')
            . $meta['table'] . ':' . $meta['column'] . ':' . ($rule instanceof Unique ? 'unique' : 'exists');

        if ($meta['conditions'] === [] && $meta['ignore'] === null) {
            return $key;
        }

        $conditions = $meta['conditions'];
        ksort($conditions, SORT_STRING);

        // serialize() cannot fail on strings; json_encode() fails on invalid UTF-8.
        return $key . ' ' . serialize([$conditions, $meta['ignore'], $meta['idColumn']]);
    }

    /**
     * Drop the values that the string-form rules reject, so that a strict
     * database does not reject the batch (PostgreSQL: `invalid input syntax for
     * type integer`). Applies the type rules (integer, numeric, uuid, ulid,
     * string), and the value rules before `exists` or `unique`, such as
     * `digits`, `regex`, `date`, and `max` with a numeric rule. Other rules drop
     * nothing. A dropped value that Laravel does accept gets its own query.
     *
     * @param  array<mixed>  $values
     * @param  array<mixed>|string  $itemRules  Either a pipe-delimited string or an array of rules.
     * @return array<int, mixed>
     */
    public static function filterValuesByType(array $values, array|string $itemRules): array
    {
        return ValueTypePredicates::filter($values, $itemRules);
    }

    /**
     * Build a PrecomputedPresenceVerifier from grouped rules.
     *
     * Groups arrive already filtered (Phase 1) and deduplicated (collectors
     * own the dedup). Canonical order is filter → dedup → cap check → query.
     *
     * @param  array<string, array{rule: Exists|Unique, values: list<mixed>}>  $groups
     */
    public static function buildVerifier(array $groups): ?PrecomputedPresenceVerifier
    {
        $groups = self::withinCap($groups);

        $fallback = null;

        try {
            $fallback = resolve(DatabasePresenceVerifier::class);
        } catch (Throwable) {
            // No verifier bound
        }

        $verifier = self::makeVerifier($fallback instanceof PresenceVerifierInterface ? $fallback : null);
        self::registerLookups($verifier, $groups);

        return $verifier->hasLookups() ? $verifier : null;
    }

    /**
     * Leave out each group above the cap. Called after filter/dedup so the
     * cap sees the same normalised set the query will.
     *
     * @param  array<string, array{rule: Exists|Unique, values: list<mixed>}>  $groups
     * @return array<string, array{rule: Exists|Unique, values: list<mixed>}>
     */
    private static function withinCap(array $groups): array
    {
        return array_filter($groups, static fn (array $group): bool => \count($group['values']) <= self::$maxValuesPerGroup);
    }

    /**
     * Batch-query and register lookups on a verifier for a set of grouped rules.
     *
     * Groups are already filtered + deduped by the collector — no further
     * normalisation here.
     *
     * Lookups are keyed by the exact verifier call, so a rule never reads
     * another query's result. Exists and unique without an ignored id run the
     * same query and share one lookup.
     *
     * A strict database can reject the batch for a value that Laravel never
     * queries, because an earlier rule that the filter does not know fails it.
     * Such a group gets no lookup, so the fallback verifier runs one query per item.
     *
     * @param  array<string, array{rule: Exists|Unique, values: list<mixed>}>  $groups
     */
    public static function registerLookups(PrecomputedPresenceVerifier $verifier, array $groups): void
    {
        foreach ($groups as $group) {
            $values = $group['values'];
            $meta = DatabaseRuleMeta::extract($group['rule']);

            if ($values === [] || $meta === null) {
                continue;
            }

            try {
                $fetched = BatchPresenceQuery::keepTransaction($meta['connection'], static fn (): array => $group['rule'] instanceof Unique
                    ? self::fetchTaken($values, $group['rule'])
                    : self::fetchExisting($values, $group['rule']));
            } catch (QueryException $exception) {
                if (! $verifier->hasFallback() || BatchPresenceQuery::endedTransaction($meta['connection'], $exception)) {
                    throw $exception;
                }

                continue;
            }

            $verifier->addQueryLookup(
                $meta['connection'],
                $meta['table'],
                $meta['column'],
                $meta['conditions'],
                $meta['ignore'],
                $meta['idColumn'],
                $values,
                $fetched,
            );
        }
    }

    /**
     * Deduplicate and cast values to strings for batch queries.
     *
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function uniqueStringValues(array $values): array
    {
        return array_values(array_unique(
            array_map(
                static fn (mixed $v): string => PresenceValue::key($v) ?? '',
                $values,
            ),
            SORT_STRING,
        ));
    }
}
