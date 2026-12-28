<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds the exclude rules of an item whose rules below the item's validator
 * runs or skips in another way than Laravel. Each case needs a wildcard field.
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
        $segments = [];
        $holdsWildcard = false;

        foreach (array_keys($itemRules) as $field) {
            $segments[$field] = explode('.', (string) $field);
            $holdsWildcard = $holdsWildcard || str_contains((string) $field, '*');
        }

        if (! $holdsWildcard) {
            return false;
        }

        $earlier = [];

        foreach ($segments as $field => $fieldSegments) {
            if (count($fieldSegments) > 1 && self::isBelowByWildcard($fieldSegments, $segments, $itemRules)) {
                return true;
            }

            if (self::comesAfterWildcardBelow((string) $field, $earlier) && ExcludeRuleFinder::canExclude([$itemRules[$field]]) && self::leavesExcludeToLaravel((string) $field, $itemRules)) {
                return true;
            }

            $earlier[] = (string) $field;
        }

        return false;
    }

    /**
     * Is the field below a field with an exclude rule only because a `*`
     * matches any key, such as `tags.0.name` below `tags.*`?
     *
     * @param  non-empty-list<string>  $field
     * @param  array<array-key, non-empty-list<string>>  $parents
     * @param  array<string, mixed>  $itemRules
     */
    private static function isBelowByWildcard(array $field, array $parents, array $itemRules): bool
    {
        foreach ($parents as $parent => $segments) {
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

            if ($differs && ExcludeRuleFinder::canExclude([$itemRules[$parent]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does a wildcard field below the field come before it, such as `meta.*`
     * before `meta`? Laravel runs the rules of `items.*.meta.*` first then. In
     * an item's validator `meta` is no wildcard field, and Laravel runs those
     * before the wildcard fields. An exclude rule that
     * {@see ItemRuleCompiler} decides keeps the rule order.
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
     * decides `exclude_if` and `exclude_unless` itself, but it gives an
     * excluded field with a `boolean` rule to Laravel again.
     *
     * @param  array<string, mixed>  $itemRules
     */
    private static function leavesExcludeToLaravel(string $field, array $itemRules): bool
    {
        $rule = $itemRules[$field];
        $parts = is_string($rule) ? explode('|', $rule) : (is_array($rule) ? $rule : [$rule]);

        return ConditionalValueMatcher::hasBooleanRule($field, $itemRules)
            || ExcludeRuleFinder::canExclude([array_filter($parts, static fn (mixed $part): bool => ! ExcludeConditionExtractor::isSingleExcludeRule($part))]);
    }
}
