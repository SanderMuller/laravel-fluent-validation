<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\MessageBag;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;

/**
 * Validates the rules of a form request with the engine of `RuleSet`, which
 * also gives the errors. With a closure or a custom rule it only tells that
 * the request passes: it runs no custom rule that Laravel does not reach, and
 * runs them in Laravel's order. After a failure, Laravel's loop then validates
 * the request, and takes the errors of the custom rules that ran.
 *
 * @internal Implementation detail of `HasFluentRules`.
 */
final class EnginePass
{
    /**
     * The validated data in the order of the input, the errors, or null when Laravel must run the rules.
     *
     * @param  array<string, mixed>  $flatRules
     * @param  array<string, mixed>  $compiledRules
     * @param  array<string, mixed>  $data
     * @param  CustomRuleRuns  $runs  gets the errors of the custom rules that ran, in Laravel's order
     * @param  bool  $stopOnFirstFailure  whether Laravel's loop stops at the first failure
     * @param  array{0: array<array-key, mixed>, 1: array<array-key, mixed>}|null  $names  the messages and attribute names for the errors, or null when Laravel must give the errors
     * @return array<array-key, mixed>|MessageBag|null
     */
    public static function validate(array $flatRules, array $compiledRules, array $data, CustomRuleRuns $runs, bool $stopOnFirstFailure, ?array $names): array|MessageBag|null
    {
        // Code that reads the failed rules runs the rules again, and a custom rule can give another result then.
        $givesErrors = $names !== null && ! self::holdCustomRule($compiledRules);
        [$topRules, $wildcardGroups, $wildcardKeys] = EngineRules::separate($flatRules);
        [$messages, $attributes] = $givesErrors ? self::withMetadata($names, $topRules) : [[], []];
        $engineRules = LaravelValidatorClass::isMadeByFactory()
            ? EngineRules::of($compiledRules, $topRules, $wildcardGroups, $wildcardKeys, $data, $messages, $attributes, stopOnFirstFailure: false, dropUnknownFields: false)
            : null;

        if (! $engineRules instanceof EngineRules) {
            return null;
        }

        $compiler = new ItemRuleCompiler();
        $runs->wait();
        [$topValidated, $laravelRules] = TopLevelValidation::fastValidated($compiler, $data, $engineRules->topRules, $runs);
        $topLevel = match (true) {
            $topValidated !== null => new TopLevelResult($engineRules->topRules, $topValidated),
            $givesErrors => TopLevelValidation::run($data, $laravelRules, $messages, $attributes),
            default => TopLevelValidation::passing($data, $laravelRules, $runs),
        };

        if (! $topLevel instanceof TopLevelResult || ! $runs->waitingPass()) {
            return null;
        }

        if (CustomRuleOrder::canDiffer($engineRules->itemRuleObjects, $stopOnFirstFailure)) {
            $runs->wait();
        }

        $excludedFields = [];
        $wholeGroups = new WholeGroups();
        $errors = (new WildcardGroupsValidator($compiler, $runs, stopOnFirstFailure: ! $givesErrors, needsErrors: $givesErrors, wholeGroups: $wholeGroups))->validate($engineRules->groupPasses, $data, $excludedFields, $wildcardKeys, $topLevel);

        if ($errors === null) {
            return null;
        }

        $errors = WildcardErrorOrder::merge($topLevel->errors, $errors, $wildcardKeys, stopOnFirstFailure: false);

        if ($errors !== []) {
            return $givesErrors ? new MessageBag($errors) : null;
        }

        // The validated data can be a copy of a large array, so the rules of the groups go first.
        $engineRules->groupPasses = [];

        return $engineRules->validatedData($topLevel, $excludedFields, $data, $wholeGroups);
    }

    /**
     * {@see RuleSetFirstGate} allows no other code of the application.
     *
     * @param  array<string, mixed>  $compiledRules
     */
    private static function holdCustomRule(array $compiledRules): bool
    {
        foreach ($compiledRules as $rule) {
            if (\is_string($rule)) {
                continue;
            }

            foreach (\is_array($rule) ? $rule : [$rule] as $part) {
                if ($part instanceof Closure || $part instanceof ValidationRule) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The messages and attribute names of the request, then those of the
     * rules, as `RuleSet` does.
     *
     * @param  array{0: array<array-key, mixed>, 1: array<array-key, mixed>}  $names
     * @param  array<string, mixed>  $topRules
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private static function withMetadata(array $names, array $topRules): array
    {
        /** @var array<string, string> $messages */
        /** @var array<string, string> $attributes */
        [$messages, $attributes] = $names;
        [$ruleMessages, $ruleAttributes] = RuleMetadata::extract($topRules);

        return [$messages + $ruleMessages, $attributes + $ruleAttributes];
    }
}
