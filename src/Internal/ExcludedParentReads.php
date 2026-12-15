<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds the rules of an item that read a field below another field with an
 * exclude rule.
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
