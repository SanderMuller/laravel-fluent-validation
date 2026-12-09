<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\PreparedRules;

/**
 * Validates a rule set in one package validator when a custom
 * `Validator::resolver()` gives Laravel's class hooks, messages or other
 * state. The validator gets a copy of that state and keeps the fast checks,
 * as the full path of a form request does. The engine of `RuleSet` validates
 * each item in its own validator, so it cannot run an after hook once.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class ResolverStateValidator
{
    use PreparesOptimizedRules;

    /**
     * The validated data, or null when a validator with a copy of the state
     * does not act as the validator of the factory.
     *
     * @param  array<string, mixed>  $flatRules
     * @param  Closure(array<string, mixed>, array<string, mixed>): PreparedRules  $prepare  prepares the flat rules for the data
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    public static function validate(array $flatRules, Closure $prepare, array $data, array $messages, array $attributes, bool $stopOnFirstFailure, bool $excludeUnvalidatedArrayKeys): ?array
    {
        if (! ValidatorStateCopier::canReplace(ValidatorFacade::make([], []), $data)) {
            return null;
        }

        $validator = (new self())->validator($prepare($data, $flatRules), array_keys($flatRules), $data, $messages, $attributes)
            ->stopOnFirstFailure($stopOnFirstFailure);
        $validator->excludeUnvalidatedArrayKeys = $excludeUnvalidatedArrayKeys || $validator->excludeUnvalidatedArrayKeys;

        /** @var array<string, mixed> */
        return $validator->validate();
    }

    /**
     * @param  list<string>  $ruleKeys
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    private function validator(PreparedRules $prepared, array $ruleKeys, array $data, array $messages, array $attributes): OptimizedValidator
    {
        $dependents = ReferencedAttributes::withDependents($prepared->rules, $prepared->implicitAttributes);
        $preparedRules = $this->preExcludeRules($prepared->rules, $data, $dependents);
        $fastCheckMaps = $this->buildFastCheckMaps($prepared, $preparedRules, $ruleKeys, $dependents);

        // The resolver gets the messages and attribute names, as on Laravel's path.
        $base = ValidatorFacade::make([], [], $messages + $prepared->messages, $attributes + $prepared->attributes);

        $validator = new OptimizedValidator($base->getTranslator(), $data, []);
        ValidatorStateCopier::copy($base, $validator);
        OptimizedRules::set($validator, $preparedRules)
            ->withFastChecks(...$fastCheckMaps)
            ->withExcludedAttributes(array_keys(array_diff_key($prepared->rules, $preparedRules)));

        if ($prepared->implicitAttributes !== []) {
            ImplicitAttributes::set($validator, $prepared->implicitAttributes);
        }

        $this->applyBatchPresenceVerifier($validator, $prepared, $preparedRules, $data);

        return $validator;
    }
}
