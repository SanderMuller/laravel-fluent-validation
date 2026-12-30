<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Validates the items of all wildcard groups with {@see ItemGroupValidator}.
 * Custom rules that wait run after the other rules, in Laravel's order, see
 * {@see CustomRuleOrder}. An item that fails one then validates again, with
 * the errors of that run.
 *
 * @internal Implementation detail of `RuleSet` and `EnginePass`.
 *
 * @phpstan-import-type ExcludedItem from WildcardValidatedData
 * @phpstan-import-type GroupPass from WildcardGroupPasses
 */
final readonly class WildcardGroupsValidator
{
    private ItemErrorCollector $errorCollector;

    /** @param  bool  $needsErrors  false for a caller that only asks whether the items pass: the first item that fails gives null */
    public function __construct(
        private ItemRuleCompiler $compiler,
        private CustomRuleRuns $runs,
        private bool $stopOnFirstFailure,
        bool $needsErrors = true,
        private WholeGroups $wholeGroups = new WholeGroups(),
    ) {
        $this->errorCollector = new ItemErrorCollector($needsErrors);
    }

    /**
     * The errors of the items, or null when the expanded rules must give them.
     *
     * @param  array<string, list<GroupPass>>  $groupPasses
     * @param  array<array-key, mixed>  $data
     * @param  array<string, array<int|string, ExcludedItem>>  $excludedFields  {@see WildcardValidatedData::withoutExcluded()}
     * @param  list<string>  $wildcardKeys  the wildcard rule keys, in rule order
     * @return array<string, list<string>>|null
     */
    public function validate(array $groupPasses, array $data, array &$excludedFields, array $wildcardKeys, TopLevelResult $topLevel): ?array
    {
        if ($topLevel->hasErrorIn(array_keys($groupPasses))) {
            return null;
        }

        try {
            $errors = $this->validateGroups($groupPasses, $data, $excludedFields, $wildcardKeys, $topLevel->excluded);
            $failed = CustomRuleOrder::run($this->runs, $errors, $wildcardKeys, $this->stopOnFirstFailure, $data);

            $errors = match ($failed) {
                null => null,
                [] => $errors,
                default => DataOrder::sort($this->validateGroups($groupPasses, $data, $excludedFields, $wildcardKeys, $topLevel->excluded, $failed) + $errors, $data),
            };
        } catch (ExpandedRulesNeeded) {
            return null;
        }

        return $errors === null || $errors === [] || ! $this->mayMisnameField($wildcardKeys, $data) ? $errors : null;
    }

    /**
     * The validator of an item leaves the item out of the name of a field
     * below a nested key with a dot or an asterisk, and orders its errors in
     * another way than Laravel.
     *
     * @param  list<string>  $wildcardKeys
     * @param  array<array-key, mixed>  $data
     */
    private function mayMisnameField(array $wildcardKeys, array $data): bool
    {
        foreach ($wildcardKeys as $key) {
            if (substr_count($key, '*') > 1) {
                return ValidatedRuleKeys::holdsKey($data, ['.', '*']);
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<GroupPass>>  $groupPasses
     * @param  array<array-key, mixed>  $data
     * @param  array<string, array<int|string, ExcludedItem>>  $excludedFields
     * @param  list<string>  $wildcardKeys
     * @param  list<string>  $topExcluded  the attributes the top-level validator excluded
     * @param  list<string>|null  $only  validate only the items that hold one of these fields
     * @return array<string, list<string>>
     */
    private function validateGroups(array $groupPasses, array $data, array &$excludedFields, array $wildcardKeys, array $topExcluded, ?array $only = null): array
    {
        /** @var array<string, list<string>> $allErrors */
        $allErrors = [];

        // Laravel also drops the rules below an attribute an exclude rule removed.
        foreach (TopLevelValidation::groupsToValidate($groupPasses, $topExcluded) as $parent => $passes) {
            $items = TopLevelValidation::withoutExcludedItems((array) data_get($data, $parent), $parent, $topExcluded);
            $items = $only === null ? $items : $this->itemsWith($only, $items, $parent);

            if ($items === []) {
                continue;
            }

            // Only the last pass can exclude a field, see WildcardGroupPasses.
            $excluded = [];

            foreach ($passes as [$itemRules, $itemMessages, $itemAttributes, $isScalar, $references, $sources]) {
                $excluded = [];
                // With stopOnFirstFailure a group stops at an error on its first rule key.
                $stopAt = $this->stopOnFirstFailure ? (string) array_key_first($itemRules) : null;
                $allErrors += (new ItemGroupValidator($this->compiler, $this->errorCollector, $stopAt, $references, $sources, $this->runs, $this->wholeGroups))
                    ->validate($items, $itemRules, $itemMessages, $itemAttributes, $parent, $isScalar, $excluded);
            }

            $excludedFields[$parent] = $excluded;

            if ($this->stopOnFirstFailure && WildcardErrorOrder::holdsFirstRule($allErrors, $wildcardKeys)) {
                break;
            }
        }

        return $allErrors;
    }

    /**
     * The items of a list that hold one of the fields.
     *
     * @param  list<string>  $paths  the full paths of the fields
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    private function itemsWith(array $paths, array $items, string $parent): array
    {
        $indexes = [];

        foreach ($paths as $path) {
            if (str_starts_with($path, $parent . '.')) {
                $indexes[explode('.', substr($path, \strlen($parent) + 1), 2)[0]] = true;
            }
        }

        return array_intersect_key($items, $indexes);
    }
}
