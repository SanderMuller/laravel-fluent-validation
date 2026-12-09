<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationRuleParser;
use WeakMap;

/**
 * Reads a string `exists` or `unique` rule as the rule object that makes the
 * same presence verifier call. The batch uses the object only to look up the
 * values: the validator keeps the string rule.
 *
 * @internal
 */
final class StringDatabaseRule
{
    /** @var WeakMap<Exists|Unique, true>|null */
    private static ?WeakMap $made = null;

    /**
     * The rule object, or null when the batch cannot replay the query: the
     * column is empty, comes from the attribute or is a JSON path, the table
     * is a model class, the ignored id comes from the data or is falsy, or
     * the where values are not in pairs.
     */
    public static function toRule(string $rule): Exists|Unique|null
    {
        $parameters = self::parameters($rule);

        if ($parameters === null || ! isset($parameters[1], $parameters[2])) {
            return null;
        }

        [$name, $table, $column] = $parameters;

        // Laravel casts a JSON path to text on SQLite, and the batch query does not.
        if ($column === '' || $column === 'NULL' || str_contains($column, '->') || str_contains($table, '\\')) {
            return null;
        }

        $databaseRule = $name === 'exists' ? new Exists($table, $column) : new Unique($table, $column);

        if ($databaseRule instanceof Unique && ! self::ignore($databaseRule, $parameters[3] ?? null, $parameters[4] ?? null)) {
            return null;
        }

        $wheres = array_slice($parameters, $databaseRule instanceof Unique ? 5 : 3);

        if (count($wheres) % 2 !== 0) {
            return null;
        }

        foreach (array_chunk($wheres, 2) as [$whereColumn, $value]) {
            match (true) {
                $value === 'NULL' => $databaseRule->whereNull($whereColumn),
                $value === 'NOT_NULL' => $databaseRule->whereNotNull($whereColumn),
                str_starts_with($value, '!') => $databaseRule->whereNot($whereColumn, mb_substr($value, 1)),
                default => $databaseRule->where($whereColumn, $value),
            };
        }

        self::$made ??= new WeakMap();
        self::$made[$databaseRule] = true;

        return $databaseRule;
    }

    /**
     * Whether toRule() made the rule object from a string rule.
     */
    public static function isMade(Exists|Unique $rule): bool
    {
        return self::$made instanceof WeakMap && isset(self::$made[$rule]);
    }

    /**
     * The lower-case rule name and the parameters, as Laravel parses them.
     *
     * @return non-empty-list<string>|null
     */
    private static function parameters(string $rule): ?array
    {
        [$name, $parameters] = ValidationRuleParser::parse($rule) + [null, null];
        $name = is_string($name) ? strtolower($name) : null;

        if (($name !== 'exists' && $name !== 'unique') || ! is_array($parameters)) {
            return null;
        }

        $list = [$name];

        foreach ($parameters as $parameter) {
            if (! is_string($parameter)) {
                return null;
            }

            $list[] = $parameter;
        }

        return $list;
    }

    /**
     * Ignore the id as Laravel's `getUniqueIds()` and `prepareUniqueId()` do.
     */
    private static function ignore(Unique $rule, ?string $id, ?string $idColumn): bool
    {
        if ($id === null || strtolower($id) === 'null') {
            return true;
        }

        if (preg_match('/\[(.*)\]/', $id) === 1) {
            return false;
        }

        $id = stripslashes(filter_var($id, FILTER_VALIDATE_INT) !== false ? (string) (int) $id : $id);

        // Unique ignores no row for a falsy id, and Laravel excludes the row of this id.
        if ($id === '' || $id === '0') {
            return false;
        }

        $rule->ignore($id, $idColumn === null || $idColumn === '' ? 'id' : $idColumn);

        return true;
    }
}
