<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\BatchDatabaseChecker;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\PrecomputedPresenceVerifier;
use SanderMuller\FluentValidation\PreparedRules;

/**
 * Shared rule-preparation steps for the optimized validation entry points.
 *
 * Both {@see HasFluentRules} (FormRequest /
 * Livewire trait) and {@see FluentValidator}
 * (standalone base) turn prepared rules into an {@see OptimizedValidator}
 * setup: pre-excluding conditional rules whose `exclude_unless`/`exclude_if`
 * conditions don't match the data, and compiling fast-check closures for
 * wildcard patterns. Kept here so the two entry points stay behaviourally
 * identical — a divergence between them was the source of a perf/correctness
 * gap (FluentValidator previously skipped this preparation entirely).
 *
 * @internal Not part of the public API.
 */
trait PreparesOptimizedRules
{
    /**
     * Pre-exclude rules whose exclude_unless/exclude_if conditions
     * don't match the actual data. Operates on expanded rules (concrete
     * paths like interactions.5.style.top) before they reach the validator.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, list<string>|false>  $referenced  the attributes whose rules a dependent rule reads, see {@see ReferencedAttributes}
     * @return array<string, mixed>
     */
    private function preExcludeRules(PreparedRules $prepared, array $data, array $referenced): array
    {
        $rules = $prepared->rules;
        $wildcards = new AttributeWildcards($prepared->implicitAttributes);
        // The expanded attributes of one pattern come in a row with the same rules: extract their conditions once.
        $previousRuleSet = null;
        $conditions = [];
        $excluded = [];
        $matches = [];
        $excludeRuleParents = new ExcludeRuleParents($rules);

        foreach ($rules as $attribute => $ruleSet) {
            // Recognise both the array-tuple and the string/pipe-joined forms of
            // exclude_unless/exclude_if — the fluent `->excludeUnless()` API and
            // plain string rules compile to the string form, which an
            // array-tuple-only check would silently skip (leaving the rule set
            // fully expanded and the validator quadratic).
            if ($ruleSet !== $previousRuleSet) {
                $previousRuleSet = $ruleSet;
                $conditions = ExcludeConditionExtractor::extractLeading($ruleSet);
            }

            // A key that still has its wildcard names no attribute, see EscapedFieldNames::canBeMisread().
            if ($conditions !== [] && ! str_contains((string) $attribute, '*') && $this->preExcludeConditionsMatch((string) $attribute, $conditions, $data, $rules, $wildcards, $excludeRuleParents, $matches)) {
                $excluded[$attribute] = true;
            }
        }

        $excluded = ExcludeRuleParents::withoutReferenced($excluded, $referenced);

        if ($excluded === []) {
            return $rules;
        }

        [$removed, $below] = ConditionalEvaluationPhase::removableExclusions($rules, $excluded);

        return array_diff_key($rules, $removed, $below);
    }

    /**
     * Does one of the exclude conditions exclude the attribute? A condition
     * the data cannot decide is left to the validator.
     *
     * @param  list<array{action: string, field: string, values: list<string>}>  $conditions
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @param  array<string, bool>  $matches  the match of each field and value list, shared between the attributes
     */
    private function preExcludeConditionsMatch(string $attribute, array $conditions, array $data, array $rules, AttributeWildcards $wildcards, ExcludeRuleParents $excludeRuleParents, array &$matches): bool
    {
        foreach ($conditions as $condition) {
            // Laravel throws on this rule, before it reaches a later exclude rule.
            if ($wildcards->hasTooFewKeys($attribute, $condition['field'])) {
                return false;
            }

            $conditionField = $wildcards->resolve($attribute, $condition['field']);

            // Unresolved wildcard (the dep position has no matching wildcard), or
            // a data key with an escaped dot — leave the rule for the validator
            // to resolve rather than guess.
            // Laravel can remove a field below an excluded attribute first.
            if (strpbrk($conditionField, '*\\') !== false || $excludeRuleParents->areAbove($conditionField)) {
                continue;
            }

            // exclude_if is inactive when the dependent field is absent
            // (mirrors Laravel's Arr::has short-circuit), regardless of value.
            if ($condition['action'] === 'exclude_if' && ! Arr::has($data, $conditionField)) {
                continue;
            }

            // Pass the full rule set so a `boolean`-declared dependent sent as
            // raw '0'/'1' coerces like Laravel.
            $match = $matches[$conditionField . "\0" . implode("\0", $condition['values'])] ??= ConditionalValueMatcher::matches($conditionField, $condition['values'], $data, $rules);

            if ($condition['action'] === 'exclude_unless' ? ! $match : $match) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build fast-check closures and the attribute-to-pattern lookup map.
     *
     * Attributes whose rules another attribute's dependent rule reads keep
     * their rules while a dependent attribute is still validated: removing
     * them would change Laravel's verdict.
     *
     * @param  array<string, mixed>  $preparedRules  Rules after pre-exclusion
     * @param  list<array-key>  $ruleKeys  the keys of the rule set before wildcard expansion
     * @param  array<string, list<string>|false>  $dependents  the referenced attributes with their dependents, see {@see ReferencedAttributes}
     * @return array{0: array<string, Closure(mixed): bool>, 1: array<string, string>, 2: array<string, true>, 3: array<string, array{0: Closure(mixed, array<string, mixed>): bool, 1: list<string>, 2: list<string>}>, 4: array<string, list<string>|false>} value checks, attribute patterns, referenced attributes, item checks, dependents of the referenced attributes
     */
    private function buildFastCheckMaps(PreparedRules $prepared, array $preparedRules, array $ruleKeys, array $dependents): array
    {
        $patterns = $prepared->implicitAttributes + $this->flatAttributePatterns($ruleKeys, $preparedRules);
        $patternRules = [];
        foreach ($patterns as $pattern => $expandedPaths) {
            if (isset($preparedRules[$expandedPaths[0] ?? ''])) {
                $patternRules[$pattern] = $preparedRules[$expandedPaths[0]];
            }
        }

        $fastChecks = OptimizedValidator::buildFastChecks($patternRules);
        $itemChecks = ItemFieldChecks::build(array_diff_key($patternRules, $fastChecks), $preparedRules);
        $attributePatternMap = $this->buildAttributePatternMap($fastChecks + $itemChecks, $patterns, $preparedRules);

        return [$fastChecks, $attributePatternMap, array_fill_keys(array_keys($dependents), true), $itemChecks, $dependents];
    }

    /**
     * Each rule key without a wildcard, as a pattern of its own, so it gets a
     * fast check too. Its check is built from its own rule, also when a
     * wildcard pattern covers it. A key with an escaped dot is left out.
     *
     * @param  list<array-key>  $ruleKeys
     * @param  array<string, mixed>  $preparedRules
     * @return array<string, list<string>>
     */
    private function flatAttributePatterns(array $ruleKeys, array $preparedRules): array
    {
        $patterns = [];

        foreach ($ruleKeys as $attribute) {
            $attribute = (string) $attribute;

            if (isset($preparedRules[$attribute]) && strpbrk($attribute, '*\\') === false) {
                $patterns[$attribute] = [$attribute];
            }
        }

        return $patterns;
    }

    /**
     * @param  array<string, mixed>  $fastChecks  only the keys, the patterns that have a check, are read
     * @param  array<string, list<string>>  $implicitAttributes
     * @param  array<string, mixed>  $preparedRules
     * @return array<string, string>
     */
    private function buildAttributePatternMap(array $fastChecks, array $implicitAttributes, array $preparedRules): array
    {
        $map = [];

        foreach ($implicitAttributes as $pattern => $expandedPaths) {
            if (isset($fastChecks[$pattern])) {
                // The check is compiled from the first path's rule. An explicit
                // key such as `items.1.a` can give another path its own rule.
                $rule = $preparedRules[$expandedPaths[0]];

                foreach ($expandedPaths as $path) {
                    if (isset($preparedRules[$path]) && $preparedRules[$path] === $rule) {
                        $map[$path] = $pattern;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * Batch exists/unique queries for wildcard-expanded attributes only, then
     * install the resulting verifier on the validator. Non-wildcard rules are
     * left to the original verifier to avoid interfering with scoped
     * exists/unique checks on single fields. No-op when there are no wildcard
     * attributes or the batch checker isn't available (no DB bound).
     *
     * @param  array<string, mixed>  $preparedRules
     * @param  array<string, mixed>  $data
     */
    private function applyBatchPresenceVerifier(Validator $validator, PreparedRules $prepared, array $preparedRules, array $data): void
    {
        if ($prepared->implicitAttributes === [] || ! BatchDatabaseChecker::isAvailable() || ! AttributeDatabaseRules::mayBeIn($preparedRules)) {
            return;
        }

        $wildcardAttributes = array_merge(...array_values($prepared->implicitAttributes));

        $batchVerifier = $this->buildWildcardBatchVerifier($preparedRules, $data, $wildcardAttributes);

        if ($batchVerifier !== null) {
            $validator->setPresenceVerifier($batchVerifier);
        }
    }

    /**
     * Build a PrecomputedPresenceVerifier by scanning prepared rules for
     * batchable Exists/Unique rules and collecting their values from the
     * expanded attribute paths.
     *
     * @param  array<string, mixed>  $preparedRules  Full prepared rules (NOT pre-intersected).
     * @param  array<string, mixed>  $data
     * @param  list<string>  $wildcardAttributes  Concrete expanded wildcard paths (e.g. `items.0.id`).
     */
    private function buildWildcardBatchVerifier(array $preparedRules, array $data, array $wildcardAttributes): ?PrecomputedPresenceVerifier
    {
        $wildcardRules = array_intersect_key($preparedRules, array_flip($wildcardAttributes));

        $groups = BatchDatabaseChecker::collectExpandedValues($wildcardRules, $data);

        if ($groups === []) {
            return null;
        }

        return BatchDatabaseChecker::buildVerifier($groups);
    }
}
