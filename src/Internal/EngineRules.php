<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use InvalidArgumentException;

/**
 * The rules of a rule set with wildcards, as the engine of `RuleSet` validates
 * them: first the rules without a wildcard, and then each item on its own.
 *
 * @internal Implementation detail of `RuleSet` and `EnginePass`.
 *
 * @phpstan-import-type ExcludedItem from WildcardValidatedData
 * @phpstan-import-type GroupPass from WildcardGroupPasses
 */
final class EngineRules
{
    /**
     * @param  array<string, mixed>  $topRules  the rules without a wildcard
     * @param  array<string, mixed>  $rules  all rules
     * @param  array<string, array<string, mixed>>  $uncoveredGroups  {@see WildcardValidatedData::uncovered()}
     * @param  array<string, list<GroupPass>>  $groupPasses
     * @param  array<string, non-empty-list<object>>  $itemRuleObjects  {@see CustomRuleOrder::ruleObjects()}
     */
    private function __construct(
        public readonly array $topRules,
        private readonly array $rules,
        private readonly array $uncoveredGroups,
        public array $groupPasses,
        public readonly array $itemRuleObjects,
    ) {}

    /**
     * Null when the rules need the validator of the expanded rules.
     *
     * @param  array<string, mixed>  $compiledRules
     * @param  array<string, mixed>  $topRules  {@see separate()}
     * @param  array<string, array<string, mixed>>  $wildcardGroups
     * @param  list<string>  $wildcardKeys
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    public static function of(array $compiledRules, array $topRules, array $wildcardGroups, array $wildcardKeys, array $data, array $messages, array $attributes, bool $stopOnFirstFailure, bool $dropUnknownFields): ?self
    {
        if (WildcardShape::needsFullExpansion(array_map(strval(...), array_keys($topRules)), $wildcardKeys)) {
            return null;
        }

        $compiledRules = DistinctValues::withoutPassingRules($compiledRules, $data);
        $objectRules = ReadableRules::of(ReadableRules::withObjects($compiledRules), $data);

        // Not array_replace(), because it copies the whole list.
        foreach ($objectRules as $field => $rule) {
            $compiledRules[$field] = $rule;
        }

        [$topCompiled, $compiledGroups] = self::separate($compiledRules);
        $uncoveredGroups = WildcardValidatedData::uncovered($topCompiled, $compiledGroups);
        $groupPasses = WildcardGroupPasses::forGroups($compiledGroups, $wildcardGroups, $topCompiled, $uncoveredGroups, $data, $messages, $attributes, $stopOnFirstFailure, $dropUnknownFields);

        if ($groupPasses === null) {
            return null;
        }

        $itemRuleObjects = CustomRuleOrder::ruleObjects($objectRules);

        if ($itemRuleObjects !== [] && (new WholeDataRules())->changeOrder($itemRuleObjects)) {
            return null;
        }

        return new self($topCompiled, $compiledRules, $uncoveredGroups, $groupPasses, $itemRuleObjects);
    }

    /**
     * @param  array<string, array<int|string, ExcludedItem>>  $excludedFields  {@see WildcardValidatedData::withoutExcluded()}
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function validatedData(TopLevelResult $topLevel, array $excludedFields, array $data, WholeGroups $wholeGroups): array
    {
        // The top-level validator returns a group's parent whole, so it
        // cannot leave out the keys no wildcard rule validates.
        return NativeValidatedData::of($this->topRules + $this->rules, $data, $topLevel->excluded, $excludedFields, $wholeGroups->parents)
            ?? WildcardValidatedData::add(WildcardValidatedData::withoutExcluded($topLevel->validated, $excludedFields), $this->uncoveredGroups, $data);
    }

    /**
     * Split flattened rules into top-level rules and wildcard groups, and
     * list the wildcard rule keys in rule order.
     *
     * @param  array<string, mixed>  $flatRules  without `each()` and `children()`
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: list<string>}
     */
    public static function separate(array $flatRules): array
    {
        $topRules = [];
        /** @var array<string, array<string, mixed>> $wildcardGroups */
        $wildcardGroups = [];
        $wildcardKeys = [];

        foreach ($flatRules as $field => $rule) {
            $field = \strval($field);

            if (! str_contains($field, '*')) {
                $topRules[$field] = $rule;

                continue;
            }

            // Laravel reads the text before the first '*' as a whole name, so
            // a rule on 'items*' or 'meta.foo_*' does not reach the items or
            // the fields. Throw instead of skipping the rule.
            if ($field !== '*' && ! str_starts_with($field, '*.') && ! str_contains($field, '.*')) {
                throw new InvalidArgumentException(
                    "Malformed wildcard rule key [{$field}]: a wildcard segment must be written as '.*' "
                    . "(e.g. 'items.*.name'). Did you mean '" . str_replace('*', '.*', $field) . "'?"
                );
            }

            // A key such as '*.name' has no parent, see WildcardShape.
            $starPos = (int) strpos($field, '.*');
            $parent = substr($field, 0, $starPos);
            $child = substr($field, $starPos + 2);
            $child = $child === '' ? '*' : ltrim($child, '.');
            $wildcardGroups[$parent][$child] = $rule;
            $wildcardKeys[] = $field;
        }

        return [$topRules, $wildcardGroups, $wildcardKeys];
    }
}
