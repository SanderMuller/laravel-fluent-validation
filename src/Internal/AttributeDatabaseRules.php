<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Finds the `exists` and `unique` rules of an attribute for the batch: its
 * rule objects, and the rule objects that StringDatabaseRule reads from its
 * string rules. A `unique` rule that Laravel formats per attribute is left
 * out, see {@see FormattedParameters}.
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
            foreach (\is_array($attributeRules) ? $attributeRules : [$attributeRules] as $rule) {
                if ($rule instanceof Exists || $rule instanceof Unique || (\is_string($rule) && self::mentions($rule))) {
                    return true;
                }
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
        return self::split($attributeRules, $parsed)[0];
    }

    /**
     * @param  array<string, Exists|Unique|null>  $parsed  The rule object of each string rule read before.
     * @return array{0: list<Exists|Unique>, 1: list<mixed>}  the database rules, then the other rules
     */
    public static function split(mixed $attributeRules, array &$parsed = []): array
    {
        // Laravel splits a string of rules at each pipe, but not a string in an array of rules.
        $rules = \is_string($attributeRules) ? explode('|', $attributeRules) : (\is_array($attributeRules) ? $attributeRules : []);
        $databaseRules = [];
        $otherRules = [];

        foreach ($rules as $source) {
            $rule = $source;

            if (\is_string($rule) && self::mentions($rule)) {
                $rule = \array_key_exists($rule, $parsed) ? $parsed[$rule] : ($parsed[$rule] = StringDatabaseRule::toRule($rule));
            }

            if ($rule instanceof Exists || ($rule instanceof Unique && ! FormattedParameters::existInUnique([(string) $rule]))) {
                $databaseRules[] = $rule;
            } else {
                $otherRules[] = $source;
            }
        }

        return [$databaseRules, $otherRules];
    }

    private static function mentions(string $rules): bool
    {
        return preg_match('/exists|unique/i', $rules) === 1;
    }
}
