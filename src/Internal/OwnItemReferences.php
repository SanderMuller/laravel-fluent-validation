<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Str;

/**
 * A quick test before the exact one of {@see OutsideItemReferences}. It
 * settles most groups, because their rules name a field of the item by its
 * wildcard path, such as `items.*.type`, or name no field.
 *
 * @internal Implementation detail of `OutsideItemReferences`.
 */
final class OwnItemReferences
{
    /**
     * Does each rule name no field, or one field by the wildcard path of the
     * item, with a rule key of its own? False also when only the exact test
     * can tell: for a date rule, a rule with more fields, and a rule object
     * without a rule list.
     *
     * @param  array<string, mixed>  $groupRules  the group's rules before the per-item rewrite
     * @param  array<string, int>  $fieldRules  studly names of the rules whose parameters name fields
     */
    public static function only(array $groupRules, string $prefix, array $fieldRules): bool
    {
        foreach ($groupRules as $rule) {
            if (! is_array($rule) && ! is_string($rule)) {
                return false;
            }

            foreach (is_array($rule) ? $rule : explode('|', $rule) as $part) {
                // A rule without parameters names no field.
                if ((is_string($part) ? str_contains($part, ':') : is_array($part)) && ! self::staysInItem($part, $prefix, $fieldRules, $groupRules)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  string|array<array-key, mixed>  $part  a rule with parameters, as a string or a tuple
     * @param  array<string, int>  $fieldRules
     * @param  array<string, mixed>  $groupRules
     */
    private static function staysInItem(string|array $part, string $prefix, array $fieldRules, array $groupRules): bool
    {
        [$name, $field] = is_string($part) ? explode(':', $part, 2) : [$part[0] ?? null, $part[1] ?? null];

        if (! is_string($name)) {
            return false;
        }

        $name = Str::studly(trim($name));

        if (! isset($fieldRules[$name])) {
            return $name !== 'InArray';
        }

        if (! is_string($field) || ! str_starts_with($field, $prefix) || isset(OutsideItemReferences::DATE_RULES[$name])) {
            return false;
        }

        $start = strlen($prefix);

        return isset($groupRules[substr($field, $start, is_string($part) ? strcspn($field, ',', $start) : null)])
            && (isset(WildcardReferenceRewriter::VALUE_CONDITIONALS[$name])
                || (is_string($part) ? ! str_contains($field, ',') : count($part) === 2));
    }
}
