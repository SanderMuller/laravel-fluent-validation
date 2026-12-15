<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds the rules of an item that read a field below another field with an
 * exclude rule, or that the item's validator runs on the wrong side of it.
 *
 * @internal Implementation detail of `WildcardGroupPasses`.
 */
final class ExcludedParentReads
{
    /**
     * Does a rule of an item read a field below another field with an exclude
     * rule? Laravel removes that field when it reaches it, so only Laravel
     * gives the rule the right value. The same holds for a field of one nested
     * item (`tags.0.name`) below an exclude rule for every nested item.
     *
     * @param  array<string, mixed>  $itemRules
     */
    public static function existIn(array $itemRules): bool
    {
        $parents = self::parentsWithRulesBelow($itemRules);

        if ($parents === []) {
            return false;
        }

        foreach (array_keys($parents) as $parent) {
            if (self::comesAfterWildcardBelow($itemRules, (string) $parent)) {
                return true;
            }
        }

        $fieldLocalRules = null;

        foreach ($itemRules as $field => $rule) {
            $field = (string) $field;
            $reads = self::namesNestedField($rule) ? ($fieldLocalRules ??= new FieldLocalRules())->references($rule) : [];

            if (str_contains($field, '.')) {
                $reads[] = $field;
            }

            foreach ($reads as $read) {
                $segments = explode('.', $read);

                foreach ($parents as $parent => $parentSegments) {
                    if ($field !== (string) $parent && ! str_starts_with($field, $parent . '.') && self::isBelow($segments, $parentSegments)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Does a wildcard field below the parent come before it, such as `meta.*`
     * before `meta`? Laravel runs the rules of `items.*.meta.*` first then,
     * so they still see the field. In an item's validator `meta` is no
     * wildcard field, and Laravel runs those before the wildcard fields. An
     * exclude rule that {@see ItemRuleCompiler} decides keeps the rule order.
     *
     * @param  array<string, mixed>  $itemRules
     */
    private static function comesAfterWildcardBelow(array $itemRules, string $parent): bool
    {
        if (str_contains($parent, '*')) {
            return false;
        }

        foreach (array_keys($itemRules) as $field) {
            $field = (string) $field;

            if ($field === $parent) {
                return false;
            }

            if (str_starts_with($field, $parent . '.') && str_contains($field, '*')) {
                return self::leavesExcludeToLaravel($parent, $itemRules);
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

    /** Can the rule name a field below another field? This test leaves out most rules without a parse. */
    private static function namesNestedField(mixed $rule): bool
    {
        foreach (is_array($rule) ? $rule : [$rule] as $part) {
            if (is_array($part) ? self::namesNestedField($part) : is_string($part) && str_contains($part, '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The path segments of each field with an exclude rule and another field
     * below it.
     *
     * @param  array<string, mixed>  $itemRules
     * @return array<array-key, list<string>>
     */
    private static function parentsWithRulesBelow(array $itemRules): array
    {
        $nested = [];

        // By first segment, so that most fields have no nested field to compare with.
        foreach (array_keys($itemRules) as $field) {
            $segments = explode('.', (string) $field);

            if (count($segments) > 1) {
                $nested[$segments[0]][] = $segments;
            }
        }

        $parents = [];

        foreach ($nested === [] ? [] : $itemRules as $parent => $rule) {
            $segments = explode('.', (string) $parent);
            $candidates = $segments[0] === '*' ? array_merge(...array_values($nested)) : [...$nested[$segments[0]] ?? [], ...$nested['*'] ?? []];

            foreach ($candidates as $field) {
                if (self::isBelow($field, $segments)) {
                    if (ExcludeRuleFinder::canExclude([$rule])) {
                        $parents[$parent] = $segments;
                    }

                    break;
                }
            }
        }

        return $parents;
    }

    /**
     * Can the field be below the parent, with a `*` for any key?
     *
     * @param  list<string>  $field
     * @param  list<string>  $parent
     */
    private static function isBelow(array $field, array $parent): bool
    {
        if (count($field) <= count($parent)) {
            return false;
        }

        foreach ($parent as $i => $segment) {
            if ($segment !== $field[$i] && $segment !== '*' && $field[$i] !== '*') {
                return false;
            }
        }

        return true;
    }
}
