<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;

/**
 * Validates the rules of a form request with the engine of `RuleSet`, as long
 * as every rule passes. It runs no custom rule that Laravel does not reach,
 * and runs them in Laravel's order. After a failure it gives no result, and
 * Laravel's loop validates the request.
 *
 * @internal Implementation detail of `HasFluentRules`.
 */
final class EnginePass
{
    /**
     * The validated data, or null when Laravel must run the rules.
     *
     * @param  array<string, mixed>  $flatRules
     * @param  array<string, mixed>  $compiledRules
     * @param  array<string, mixed>  $data
     * @param  CustomRuleRuns  $runs  gets the errors of the custom rules that ran, in Laravel's order
     * @param  bool  $stopOnFirstFailure  whether Laravel's loop stops at the first failure
     * @return array<array-key, mixed>|null
     */
    public static function validated(array $flatRules, array $compiledRules, array $data, CustomRuleRuns $runs, bool $stopOnFirstFailure): ?array
    {
        [$topRules, $wildcardGroups, $wildcardKeys] = EngineRules::separate($flatRules);
        $engineRules = LaravelValidatorClass::isMadeByFactory()
            ? EngineRules::of($compiledRules, $topRules, $wildcardGroups, $wildcardKeys, $data, [], [], stopOnFirstFailure: false, dropUnknownFields: false)
            : null;

        if (! $engineRules instanceof EngineRules) {
            return null;
        }

        $compiler = new ItemRuleCompiler();
        $runs->wait();
        [$topValidated, $laravelRules] = TopLevelValidation::fastValidated($compiler, $data, $engineRules->topRules, $runs);
        $topLevel = $topValidated === null
            ? TopLevelValidation::passing($data, $laravelRules, $runs)
            : new TopLevelResult($engineRules->topRules, $topValidated);

        if (! $topLevel instanceof TopLevelResult || ! $runs->waitingPass()) {
            return null;
        }

        if (CustomRuleOrder::canDiffer($engineRules->itemRuleObjects, $stopOnFirstFailure)) {
            $runs->wait();
        }

        $excludedFields = [];
        $wholeGroups = new WholeGroups();
        $errors = (new WildcardGroupsValidator($compiler, $runs, stopOnFirstFailure: true, needsErrors: false, wholeGroups: $wholeGroups))->validate($engineRules->groupPasses, $data, $excludedFields, $wildcardKeys, $topLevel);

        if ($errors !== []) {
            return null;
        }

        // The validated data can be a copy of a large array, so the rules of the groups go first.
        $engineRules->groupPasses = [];

        return ValidatedKeyOrder::of($engineRules->validatedData($topLevel, $excludedFields, $data, $wholeGroups), $compiledRules, dropsUnknownFields: false);
    }
}
