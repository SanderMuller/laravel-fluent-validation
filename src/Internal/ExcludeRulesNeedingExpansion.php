<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds the exclude rules of an item for which the item's validator does not
 * treat the rules below the excluded field as Laravel does. Each case needs a
 * wildcard field.
 *
 * @internal Implementation detail of `WildcardGroupPasses`.
 */
final class ExcludeRulesNeedingExpansion
{
    /**
     * @param  array<string, mixed>  $itemRules
     */
    public static function existIn(array $itemRules): bool
    {
        $fields = array_map(strval(...), array_keys($itemRules));

        if (! str_contains(implode("\n", $fields), '*')) {
            return false;
        }

        $excluding = array_filter($fields, static fn (string $field): bool => ExcludeRuleFinder::canExclude([$itemRules[$field]]));

        if ($excluding === []) {
            return false;
        }

        $parents = array_map(static fn (string $field): array => explode('.', $field), $excluding);

        foreach ($fields as $position => $field) {
            if (self::isBelowByWildcard(explode('.', $field), $parents)) {
                return true;
            }

            if (isset($excluding[$position]) && self::comesAfterWildcardBelow($field, array_slice($fields, 0, $position)) && self::leavesExcludeToLaravel($field, $itemRules)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is the field below a field with an exclude rule only because a `*`
     * matches any key, such as `tags.0.name` below `tags.*`?
     *
     * @param  non-empty-list<string>  $field
     * @param  array<int, non-empty-list<string>>  $parents  the fields with an exclude rule
     */
    private static function isBelowByWildcard(array $field, array $parents): bool
    {
        foreach ($parents as $segments) {
            if (count($segments) >= count($field)) {
                continue;
            }

            $differs = false;

            foreach ($segments as $i => $segment) {
                if ($segment === $field[$i]) {
                    continue;
                }

                if ($segment !== '*' && $field[$i] !== '*') {
                    continue 2;
                }

                $differs = true;
            }

            if ($differs) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does a wildcard field below the field come before it, such as `meta.*`
     * before `meta`? Laravel runs the rules of `items.*.meta.*` first then. In
     * an item's validator `meta` is no wildcard field, and Laravel runs those
     * before the wildcard fields.
     *
     * @param  list<string>  $earlier
     */
    private static function comesAfterWildcardBelow(string $field, array $earlier): bool
    {
        if (str_contains($field, '*')) {
            return false;
        }

        foreach ($earlier as $other) {
            if (str_starts_with($other, $field . '.') && str_contains($other, '*')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does Laravel run an exclude rule of the field? {@see ItemRuleCompiler}
     * decides `exclude_if` and `exclude_unless` itself, but it gives Laravel
     * an exclude rule for the excluded field, and for each field below it,
     * that has a `boolean` rule.
     *
     * @param  array<string, mixed>  $itemRules
     */
    private static function leavesExcludeToLaravel(string $field, array $itemRules): bool
    {
        foreach (array_keys($itemRules) as $other) {
            if (str_starts_with($other . '.', $field . '.') && ConditionalValueMatcher::hasBooleanRule((string) $other, $itemRules)) {
                return true;
            }
        }

        $rule = $itemRules[$field];
        $parts = is_string($rule) ? explode('|', $rule) : (is_array($rule) ? $rule : [$rule]);

        return ExcludeRuleFinder::canExclude([array_filter($parts, static fn (mixed $part): bool => ! ExcludeConditionExtractor::isSingleExcludeRule($part))]);
    }
}
