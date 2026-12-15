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

        $fieldLocalRules = new FieldLocalRules();

        foreach ($itemRules as $field => $rule) {
            $field = (string) $field;
            $others = array_filter($parents, static fn (string $parent): bool => $field !== $parent && ! str_starts_with($field, $parent . '.'));
            $reads = $others === [] ? [] : [$field, ...$fieldLocalRules->references($rule)];

            foreach ($others as $parent) {
                foreach ($reads as $read) {
                    if (self::isBelow($read, $parent)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The fields with an exclude rule and another field below them.
     *
     * @param  array<string, mixed>  $itemRules
     * @return list<string>
     */
    private static function parentsWithRulesBelow(array $itemRules): array
    {
        $nested = array_filter(array_map(strval(...), array_keys($itemRules)), static fn (string $field): bool => str_contains($field, '.'));
        $parents = [];

        foreach ($nested === [] ? [] : $itemRules as $parent => $rule) {
            // The quick test leaves out most rules without a parse.
            if ((is_string($rule) && stripos($rule, 'exclude') === false) || ! ExcludeRuleFinder::canExclude([$rule])) {
                continue;
            }

            foreach ($nested as $field) {
                if (self::isBelow($field, (string) $parent)) {
                    $parents[] = (string) $parent;

                    break;
                }
            }
        }

        return $parents;
    }

    /** Can the field be below the parent, with a `*` for any key? */
    private static function isBelow(string $field, string $parent): bool
    {
        $fieldSegments = explode('.', $field);
        $parentSegments = explode('.', $parent);

        if (count($fieldSegments) <= count($parentSegments)) {
            return false;
        }

        foreach ($parentSegments as $i => $segment) {
            if ($segment !== $fieldSegments[$i] && $segment !== '*' && $fieldSegments[$i] !== '*') {
                return false;
            }
        }

        return true;
    }
}
