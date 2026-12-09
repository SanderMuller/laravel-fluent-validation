<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Finds the `exists` and `unique` rules of an attribute for the batch: its
 * rule objects, and the rule objects that StringDatabaseRule reads from its
 * string rules.
 *
 * @internal
 */
final class AttributeDatabaseRules
{
    /**
     * Whether a set of rules can hold an `exists` or `unique` rule.
     *
     * @param  array<array-key, mixed>  $rules
     */
    public static function mayBeIn(array $rules): bool
    {
        foreach ($rules as $attributeRules) {
            if (is_array($attributeRules) || (is_string($attributeRules) && self::mentions($attributeRules))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, Exists|Unique|null>  $parsed  The rule object of each string rule read before.
     * @return list<Exists|Unique>
     */
    public static function of(mixed $attributeRules, array &$parsed = []): array
    {
        // Laravel splits a string of rules at each pipe, but not a string in an array of rules.
        $rules = is_string($attributeRules) ? explode('|', $attributeRules) : (is_array($attributeRules) ? $attributeRules : []);
        $databaseRules = [];

        foreach ($rules as $rule) {
            if (is_string($rule) && self::mentions($rule)) {
                $rule = array_key_exists($rule, $parsed) ? $parsed[$rule] : ($parsed[$rule] = StringDatabaseRule::toRule($rule));
            }

            if ($rule instanceof Exists || $rule instanceof Unique) {
                $databaseRules[] = $rule;
            }
        }

        return $databaseRules;
    }

    /**
     * The rule that stands for a field or a group of the batch: a rule object
     * before a string rule, because only rule objects have the batch limits.
     */
    public static function preferred(Exists|Unique|null $current, Exists|Unique $rule): Exists|Unique
    {
        return $current === null || (StringDatabaseRule::isMade($current) && ! StringDatabaseRule::isMade($rule)) ? $rule : $current;
    }

    private static function mentions(string $rules): bool
    {
        return stripos($rules, 'exists') !== false || stripos($rules, 'unique') !== false;
    }
}
