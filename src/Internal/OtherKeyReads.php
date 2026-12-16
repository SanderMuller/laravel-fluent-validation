<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds a rule that names a field which gets its `boolean` or `date_format`
 * from another key: `required_if:items.*.flags.active,true` reads the
 * `boolean` of `items.*.flags.*`. The per-item validator finds the rules of a
 * named field by its own key only, and the validators of the top-level rules
 * and of a group do not see each other's rules.
 *
 * @internal Implementation detail of `WildcardGroupPasses` and `OutsideItemReferences`.
 */
final class OtherKeyReads
{
    /**
     * Does a rule of the group read a rule of the group, or of a top-level
     * key for one item, through another key?
     *
     * @param  array<string, mixed>  $groupRules
     * @param  array<string, mixed>  $topRules  compiled
     */
    public static function fromGroup(array $groupRules, string $parent, array $topRules): bool
    {
        $rules = self::withFullKeys($groupRules, $parent);
        $topRulesBelow = array_filter($topRules, static fn (string $field): bool => str_starts_with($field, $parent . '.'), ARRAY_FILTER_USE_KEY);

        return self::readAnotherKey($rules, $rules + $topRulesBelow);
    }

    /**
     * Does a top-level rule name a field that a key of the group gives a rule?
     *
     * @param  array<string, mixed>  $topRules  compiled
     * @param  array<string, mixed>  $groupRules
     */
    public static function fromTopRules(array $topRules, array $groupRules, string $parent): bool
    {
        $readers = array_filter($topRules, FieldLocalRules::namesNestedField(...));

        return $readers !== [] && self::readAnotherKey($readers, self::withFullKeys($groupRules, $parent));
    }

    /**
     * @param  array<string, mixed>  $groupRules
     * @return array<string, mixed>
     */
    private static function withFullKeys(array $groupRules, string $parent): array
    {
        $rules = [];

        foreach ($groupRules as $field => $rule) {
            $field = (string) $field;
            $rules[$parent . ($field === '*' ? '.*' : '.*.' . $field)] = $rule;
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $readers
     * @param  array<string, mixed>  $rules
     */
    private static function readAnotherKey(array $readers, array $rules): bool
    {
        $fieldLocalRules = new FieldLocalRules();

        foreach ($readers as $reader) {
            foreach ($fieldLocalRules->references($reader) as $field) {
                // A field with its own key has no second one: RuleSet expands overlapping keys, see WildcardShape.
                foreach (isset($rules[$field]) ? [] : $rules as $key => $rule) {
                    if (WildcardShape::keysOverlap($field, $key) && FieldLocalRules::hasRuleReadByDependents($rule)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
