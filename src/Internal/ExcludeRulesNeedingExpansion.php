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

        $parents = [];

        foreach ($fields as $field) {
            if (self::mayHoldExclude($itemRules[$field])) {
                $parents[$field] = explode('.', $field);
            }
        }

        if ($parents === []) {
            return false;
        }

        foreach ($fields as $field) {
            if (str_contains($field, '.') && self::isBelowByWildcard(explode('.', $field), $parents, $itemRules)) {
                return true;
            }

            if (isset($parents[$field]) && self::comesAfterWildcardBelow($field, $fields) && ExcludeRuleFinder::canExclude([$itemRules[$field]]) && self::leavesExcludeToLaravel($field, $itemRules)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A fast test for the rules that {@see ExcludeRuleFinder::canExclude()}
     * has to read. It is true for each rule that can exclude its field.
     */
    private static function mayHoldExclude(mixed $rule): bool
    {
        foreach (\is_array($rule) ? $rule : [$rule] as $part) {
            // The first value of a tuple is the rule name.
            $part = \is_array($part) ? $part[0] ?? null : $part;

            if (! \is_string($part) || str_contains($part, 'xclude')) {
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
     * @param  array<array-key, non-empty-list<string>>  $parents  the fields that may have an exclude rule
     * @param  array<string, mixed>  $itemRules
     */
    private static function isBelowByWildcard(array $field, array $parents, array $itemRules): bool
    {
        foreach ($parents as $parent => $segments) {
            if (\count($segments) >= \count($field)) {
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
     * before the wildcard fields.
     *
     * @param  list<string>  $fields
     */
    private static function comesAfterWildcardBelow(string $field, array $fields): bool
    {
        if (str_contains($field, '*')) {
            return false;
        }

        foreach ($fields as $other) {
            if ($other === $field) {
                return false;
            }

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
     * that has a rule in {@see ExcludedFieldRules}.
     *
     * @param  array<string, mixed>  $itemRules
     */
    private static function leavesExcludeToLaravel(string $field, array $itemRules): bool
    {
        $below = array_filter(array_keys($itemRules), static fn (int|string $other): bool => str_starts_with($other . '.', $field . '.'));

        if (ExcludedFieldRules::of(array_values($below), $itemRules) !== []) {
            return true;
        }

        $rule = $itemRules[$field];
        $parts = \is_string($rule) ? explode('|', $rule) : (\is_array($rule) ? $rule : [$rule]);

        return ExcludeRuleFinder::canExclude([array_filter($parts, static fn (mixed $part): bool => ! ExcludeConditionExtractor::isSingleExcludeRule($part))]);
    }
}
