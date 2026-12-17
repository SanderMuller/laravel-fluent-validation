<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Validation\Validator;
use ReflectionProperty;
use SanderMuller\FluentValidation\MemoizingValidator;
use SanderMuller\FluentValidation\PreparedRules;

/**
 * Gives a validator the rules of a rule set for new data. Laravel's
 * setData() explodes the initial rules again for the new data, but the rules
 * of a rule set are expanded for the data the validator was built with.
 *
 * @internal
 */
final class RulesForData
{
    /**
     * @param  Closure(array<string, mixed>): PreparedRules  $prepare  prepares the rules of the rule set for data
     */
    public static function set(MemoizingValidator $validator, Closure $prepare): void
    {
        $validator->withRulesForData(static function (MemoizingValidator $validator, array $data, bool $withRuleNames) use ($prepare): void {
            /** @var array<string, mixed> $data */
            $prepared = (new ConditionResults($validator->getData(...)))->prepared($prepare($data));
            // The messages and attribute names of the caller come first.
            $validator->customMessages += $prepared->messages;

            if ($withRuleNames) {
                $validator->customAttributes += $prepared->attributes;
            }

            $validator->setRules($prepared->rules);
            ImplicitAttributes::set($validator, $prepared->implicitAttributes);
        });
    }

    /**
     * @param  Closure(array<string, mixed>): PreparedRules  $prepare  prepares the rules of the rule set for data
     * @param  Closure(): PreparedRules  $native  gives the compiled rules of the rule set before the wildcard expansion
     */
    public static function setFor(Validator $validator, Closure $prepare, Closure $native): void
    {
        if ($validator instanceof MemoizingValidator) {
            self::set($validator, $prepare);

            return;
        }

        self::setNative($validator, $native());
    }

    /**
     * Gives a validator of another class, such as the class of a resolver,
     * the rules before the wildcard expansion as its initial rules, with
     * their messages and attribute names. Laravel's setData() then expands
     * them for the new data.
     *
     * @param  PreparedRules  $rules  the compiled rules of the rule set before the wildcard expansion
     */
    public static function setNative(Validator $validator, PreparedRules $rules): void
    {
        // The messages and attribute names of the caller come first.
        $validator->customMessages += $rules->messages;
        $validator->customAttributes += $rules->attributes;
        (new ReflectionProperty(Validator::class, 'initialRules'))->setValue($validator, $rules->rules);
    }
}
