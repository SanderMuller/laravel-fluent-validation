<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\PreparedRules;

/**
 * Validates a rule set in one package validator with the expanded rules, fast
 * checks and batched database queries, as the full path of a form request
 * does. `RuleSet` uses it when it cannot validate each item on its own:
 *
 * - A rule needs more than its item, such as `distinct`, or an exclude rule
 *   after a rule that can fail.
 * - A custom `Validator::resolver()` gives Laravel's class hooks, messages or
 *   other state. The validator gets a copy of that state, and runs an after
 *   hook once.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class FullPathValidator
{
    /**
     * The validated data, or null when a validator with a copy of the state
     * does not act as the validator of the factory.
     *
     * @param  array<string, mixed>  $flatRules
     * @param  Closure(array<array-key, mixed>, array<string, mixed>): PreparedRules  $prepare  prepares the flat rules for the data
     * @param  ConditionResults  $conditions  the results of `Rule::when()` for the data
     * @param  ConditionClosureResults  $closureResults  the results of the closures of rule objects such as `Rule::requiredIf()` for the data
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  TopLevelResult|null  $topLevel  the result of the rules without a wildcard, when the engine started the validation, see {@see ContinuedValidator}
     * @param  CustomRuleRuns  $runs  the custom rules that the engine ran
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    public static function validate(array $flatRules, Closure $prepare, ConditionResults $conditions, ConditionClosureResults $closureResults, array $data, array $messages, array $attributes, bool $stopOnFirstFailure, bool $excludeUnvalidatedArrayKeys, ?TopLevelResult $topLevel = null, CustomRuleRuns $runs = new CustomRuleRuns()): ?array
    {
        $base = ValidatorFacade::make([], []);

        if (! ValidatorStateCopier::canReplace($base, $data)) {
            return null;
        }

        // Laravel expands the wildcards before a custom rule can change the data.
        $validator = self::make($base, $conditions->prepared($prepare($data, $flatRules)), array_keys($flatRules), $topLevel->changedData ?? $data, $messages, $attributes, $closureResults, $topLevel, $runs)
            ->stopOnFirstFailure($stopOnFirstFailure);
        RulesForData::set($validator, static fn (array $data): PreparedRules => $prepare($data, $flatRules));
        $validator->excludeUnvalidatedArrayKeys = $excludeUnvalidatedArrayKeys || $validator->excludeUnvalidatedArrayKeys;

        /** @var array<string, mixed> */
        return $validator->validate();
    }

    /**
     * @param  Validator  $base  the validator of the factory to copy the setup of
     * @param  list<array-key>  $ruleKeys
     * @param  array<array-key, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    private static function make(Validator $base, PreparedRules $prepared, array $ruleKeys, array $data, array $messages, array $attributes, ConditionClosureResults $closureResults, ?TopLevelResult $topLevel, CustomRuleRuns $runs): OptimizedValidator
    {
        $messages += $prepared->messages;
        $attributes += $prepared->attributes;

        if (LaravelValidatorClass::hasResolverState($base)) {
            // The resolver gets the messages and attribute names, as on Laravel's path.
            $base = ValidatorFacade::make([], [], $messages, $attributes);
        }

        $validator = $topLevel instanceof TopLevelResult
            ? (new ContinuedValidator($base->getTranslator(), $data, [], $messages, $attributes))->continueFrom($topLevel, $runs)
            : new OptimizedValidator($base->getTranslator(), $data, [], $messages, $attributes);
        ValidatorStateCopier::copy($base, $validator);
        FullPathRules::apply($validator, $prepared, $ruleKeys, $data, $closureResults);

        return $validator;
    }
}
