<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds the rules of an item that read a field with an exclude rule or a
 * field below it, or that the item's validator runs on the wrong side of it.
 *
 * @internal Implementation detail of `WildcardGroupPasses`.
 */
final class ExcludedParentReads
{
    /**
     * Does a rule of an item read a field below another field with an exclude
     * rule, or that other field? Laravel removes the field below when it
     * reaches it, so only Laravel gives the rule the right value. The same
     * holds for a field of one nested item (`tags.0.name`) below an exclude
     * rule for every nested item.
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

        $names = ['.', ...array_filter(array_map(strval(...), array_keys($parents)), static fn (string $parent): bool => ! str_contains($parent, '.'))];
        $fieldLocalRules = null;

        foreach ($itemRules as $field => $rule) {
            $field = (string) $field;
            $reads = self::mayName($rule, $names) ? ($fieldLocalRules ??= new FieldLocalRules())->references($rule) : [];

            if (str_contains($field, '.')) {
                $reads[] = $field;
            }

            foreach ($reads as $read) {
                $segments = explode('.', $read);

                foreach ($parents as $parent => $parentSegments) {
                    if ($field !== (string) $parent && ! str_starts_with($field, $parent . '.') && self::isAtOrBelow($segments, $parentSegments)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Can the rule name a parent or a nested field? This test leaves out most
     * rules without a parse.
     *
     * @param  list<string>  $names  a dot, and each parent without a dot in its name
     */
    private static function mayName(mixed $rule, array $names): bool
    {
        foreach (is_array($rule) ? $rule : [$rule] as $part) {
            foreach (is_array($part) ? $part : [$part] as $text) {
                if (! is_string($text)) {
                    continue;
                }

                foreach ($names as $name) {
                    if (str_contains($text, $name)) {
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
            $candidates = match (true) {
                $segments[0] === '*' => array_merge(...array_values($nested)),
                isset($nested['*']) => [...$nested[$segments[0]] ?? [], ...$nested['*']],
                default => $nested[$segments[0]] ?? [],
            };

            foreach ($candidates as $field) {
                if (count($field) > count($segments) && self::isAtOrBelow($field, $segments)) {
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
     * Can the field be the parent or below it, with a `*` for any key?
     *
     * @param  list<string>  $field
     * @param  list<string>  $parent
     */
    private static function isAtOrBelow(array $field, array $parent): bool
    {
        if (count($field) < count($parent)) {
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
