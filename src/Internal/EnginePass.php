<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;

/**
 * Validates the rules of a form request with the engine of `RuleSet`, as long
 * as every rule passes. It runs no custom rule that Laravel does not reach,
 * and runs them in Laravel's order. The first failure stops the engine, and
 * Laravel's loop then validates the request.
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
        $topLevel = self::topLevel($compiler, $engineRules->topRules, $data, $runs);

        if (! $topLevel instanceof TopLevelResult || ! $runs->waitingPass()) {
            return null;
        }

        if (CustomRuleOrder::canDiffer($engineRules->itemRuleObjects, $stopOnFirstFailure)) {
            $runs->wait();
        }

        $excludedFields = [];
        $errors = (new WildcardGroupsValidator($compiler, $runs, stopOnFirstFailure: true))->validate($engineRules->groupPasses, $data, $excludedFields, $wildcardKeys, $topLevel);

        if ($errors !== []) {
            return null;
        }

        // The validated data can be a copy of a large array, so the rules of the groups go first.
        $engineRules->groupPasses = [];

        return ValidatedKeyOrder::of($engineRules->validatedData($topLevel, $excludedFields, $data), $compiledRules, dropsUnknownFields: false);
    }

    /**
     * @param  array<string, mixed>  $topRules  compiled
     * @param  array<string, mixed>  $data
     */
    private static function topLevel(ItemRuleCompiler $compiler, array $topRules, array $data, CustomRuleRuns $runs): ?TopLevelResult
    {
        [$validated, $laravelRules] = TopLevelValidation::fastValidated($compiler, $data, $topRules, $runs);

        return $validated === null
            ? TopLevelValidation::passing($data, $laravelRules, $runs)
            : new TopLevelResult($topRules, $validated);
    }
}
