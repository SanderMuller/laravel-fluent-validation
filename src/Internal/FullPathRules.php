<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\PreparedRules;

/**
 * Sets the rules of the full path on a validator of `RuleSet`: the expanded
 * rules without those it can decide before Laravel runs, with fast checks
 * and batched database queries, as the full path of a form request does.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class FullPathRules
{
    use PreparesOptimizedRules;

    /**
     * @param  list<array-key>  $ruleKeys  the keys of the rule set before wildcard expansion
     * @param  array<string, mixed>  $data
     */
    public static function apply(OptimizedValidator $validator, PreparedRules $prepared, array $ruleKeys, array $data): void
    {
        (new self())->applyTo($validator, $prepared, $ruleKeys, $data);
    }

    /**
     * @param  list<array-key>  $ruleKeys
     * @param  array<string, mixed>  $data
     */
    private function applyTo(OptimizedValidator $validator, PreparedRules $prepared, array $ruleKeys, array $data): void
    {
        $dependents = ReferencedAttributes::withDependents($prepared->rules, $prepared->implicitAttributes);
        $preparedRules = $this->preExcludeRules($prepared->rules, $data, $dependents);
        $fastCheckMaps = $this->buildFastCheckMaps($prepared, $preparedRules, $ruleKeys, $dependents);

        // The messages and attribute names of the caller come first.
        $validator->customMessages += $prepared->messages;
        $validator->customAttributes += $prepared->attributes;

        OptimizedRules::set($validator, $preparedRules)
            ->withFastChecks(...$fastCheckMaps)
            ->withExcludedAttributes(array_keys(array_diff_key($prepared->rules, $preparedRules)));

        if ($prepared->implicitAttributes !== []) {
            ImplicitAttributes::set($validator, $prepared->implicitAttributes);
        }

        $this->applyBatchPresenceVerifier($validator, $prepared, $preparedRules, $data);
    }
}
