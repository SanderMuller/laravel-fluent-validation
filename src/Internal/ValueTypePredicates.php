<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use SanderMuller\FluentValidation\FastCheckCompiler;
use Stringable;

/**
 * Derives value-predicates from string-form rules and applies them to batched
 * values: the type rules (integer, numeric, uuid, ulid, string), and before
 * the first `exists` or `unique` rule also {@see self::VALUE_RULES} and, with a
 * numeric rule, {@see self::SIZE_RULES}. Laravel skips `exists` and `unique` for
 * a value that failed an earlier rule.
 *
 * A dropped value is safe: when Laravel does ask for it, it runs its own query.
 *
 * Extracted from `BatchDatabaseChecker` to keep that class focused on
 * query batching. See `BatchDatabaseChecker::filterValuesByType()` for
 * the public entry point.
 *
 * @internal
 */
final class ValueTypePredicates
{
    /** Rules that check only the value. */
    private const VALUE_RULES = ['digits', 'digits_between', 'regex', 'in', 'ip', 'boolean'];

    /** Rules that Laravel compares with the number itself only under a numeric rule. */
    private const SIZE_RULES = ['min', 'max', 'between'];

    private const NUMERIC_RULES = ['numeric', 'integer', 'int', 'integer:strict'];

    /**
     * @param  array<mixed>  $values
     * @param  array<mixed>|string  $itemRules
     * @return array<int, mixed>
     */
    public static function filter(array $values, array|string $itemRules): array
    {
        $predicates = self::derive($itemRules);

        if ($predicates === []) {
            return array_values($values);
        }

        return array_values(array_filter($values, static function (mixed $v) use ($predicates): bool {
            foreach ($predicates as $predicate) {
                if (! $predicate($v)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @param  array<mixed>|string  $itemRules
     * @return list<Closure(mixed): bool>
     */
    private static function derive(array|string $itemRules): array
    {
        $predicates = [];
        $rules = \is_string($itemRules) ? explode('|', $itemRules) : $itemRules;
        $isNumeric = array_intersect(self::NUMERIC_RULES, array_filter($rules, is_string(...))) !== [];
        $beforeDatabaseRule = true;

        foreach ($rules as $rule) {
            if ($rule instanceof Exists || $rule instanceof Unique) {
                $beforeDatabaseRule = false;
            }

            if (! \is_string($rule)) {
                continue;
            }

            $name = strtolower(explode(':', $rule, 2)[0]);

            if ($name === 'exists' || $name === 'unique') {
                $beforeDatabaseRule = false;
            }

            $predicate = self::predicateFor($rule)
                ?? ($beforeDatabaseRule ? self::valueRulePredicate($name, $rule, $isNumeric) : null);

            if ($predicate instanceof Closure) {
                $predicates[] = $predicate;
            }
        }

        return $predicates;
    }

    /** @return (Closure(mixed): bool)|null */
    private static function valueRulePredicate(string $name, string $rule, bool $isNumeric): ?Closure
    {
        // The compiler splits at each pipe, but a pipe in a rule of an array is part of its parameter.
        if (str_contains($rule, '|')) {
            return null;
        }

        return match (true) {
            // The fast check reads the parameter as one format, and Laravel as a CSV list of formats.
            $name === 'date_format' && strpbrk($rule, ',"') !== false => null,
            $name === 'date', $name === 'date_format' => self::stringPredicate($rule),
            \in_array($name, self::VALUE_RULES, true) => FastCheckCompiler::compile($rule),
            $isNumeric && \in_array($name, self::SIZE_RULES, true) => FastCheckCompiler::compile('numeric|' . $rule),
            default => null,
        };
    }

    /**
     * The fast checks for dates refuse each number, and Laravel accepts some of them.
     *
     * @return (Closure(mixed): bool)|null
     */
    private static function stringPredicate(string $rule): ?Closure
    {
        $check = FastCheckCompiler::compile($rule);

        return $check instanceof Closure ? static fn (mixed $v): bool => ! \is_string($v) || $check($v) : null;
    }

    private static function predicateFor(string $rule): ?Closure
    {
        // `integer:strict` requires `is_int($v)` semantics — numeric strings
        // like "42" must NOT pass the type filter so they don't enter the
        // batched whereIn group on Laravel 12.23+ (where the outer validator
        // rejects them anyway). Match the strict variant before the plain
        // `integer`/`int` branch, which collapses params via `:` split.
        if ($rule === 'integer:strict') {
            return is_int(...);
        }

        $token = str_contains($rule, ':') ? substr($rule, 0, (int) strpos($rule, ':')) : $rule;

        return match ($token) {
            'integer', 'int' => static fn (mixed $v): bool => filter_var($v, FILTER_VALIDATE_INT) !== false,
            'numeric' => is_numeric(...),
            'uuid' => static fn (mixed $v): bool => \is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1,
            'ulid' => static fn (mixed $v): bool => \is_string($v) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $v) === 1,
            'string' => static fn (mixed $v): bool => \is_scalar($v) || $v instanceof Stringable,
            default => null,
        };
    }
}
