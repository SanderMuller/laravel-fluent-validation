<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use ReflectionProperty;

/**
 * Fast checks and the validators of the package act as Laravel's validator
 * class. A subclass, such as the class of a custom `Validator::resolver()`,
 * can have rules and hooks that they do not have. A resolver can also give
 * Laravel's class hooks, messages or other state, which form requests and
 * `RuleSet` copy to the validators of the package.
 *
 * @internal
 */
final class LaravelValidatorClass
{
    /**
     * Whether a validator that the factory made without messages or
     * attribute names acts as one the package makes.
     */
    public static function is(Validator $validator): bool
    {
        return $validator::class === Validator::class && ! self::hasResolverState($validator);
    }

    /**
     * Whether a package validator with a copy of the state of `$validator`
     * acts as `$validator` does on the data. A subclass can have rules and
     * hooks that a copy does not have. Laravel calls the exponent check of a
     * resolver only for a value in scientific notation, and the fast checks
     * do not call it.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function canCopy(Validator $validator, array $data): bool
    {
        return $validator::class === Validator::class
            && ((fn (): mixed => $this->ensureExponentWithinAllowedRangeUsing)->call($validator) === null || ! ScientificNotation::in($data));
    }

    /**
     * Whether a resolver gave Laravel's class state that a validator of the
     * factory does not have by default. The factory sets the container, the
     * presence verifier and the exclusion of unvalidated array keys after the
     * resolver, and the package copies the extensions and the fallback
     * messages.
     */
    public static function hasResolverState(Validator $validator): bool
    {
        return (fn (): bool => $this->after !== []
            || $this->customMessages !== []
            || $this->customAttributes !== []
            || $this->customValues !== []
            || $this->implicitAttributesFormatter !== null
            || $this->exception !== ValidationException::class
            || $this->ensureExponentWithinAllowedRangeUsing !== null)->call($validator);
    }

    /**
     * Laravel's factory without a resolver makes Laravel's class, so this
     * makes no validator then. A subclass of the factory can make another class.
     */
    public static function isMadeByFactory(): bool
    {
        $factory = ValidatorFacade::getFacadeRoot();

        if ($factory instanceof Factory && self::hasNoResolver($factory)) {
            return true;
        }

        $validator = ValidatorFacade::make([], []);

        return $validator instanceof Validator && self::is($validator);
    }

    /**
     * The names of the rules that `Validator::extend()`, `extendImplicit()`
     * and `extendDependent()` added, as the application wrote them. A
     * resolver can add more to the validator.
     *
     * @return list<string>
     */
    public static function extensionNames(): array
    {
        $factory = ValidatorFacade::getFacadeRoot();

        if ($factory instanceof Factory && self::hasNoResolver($factory)) {
            return (fn (): array => array_map(strval(...), array_keys($this->extensions + $this->implicitExtensions + $this->dependentExtensions)))->call($factory);
        }

        $validator = ValidatorFacade::make([], []);

        return $validator instanceof Validator ? array_map(strval(...), array_keys($validator->extensions)) : [];
    }

    private static function hasNoResolver(Factory $factory): bool
    {
        return $factory::class === Factory::class && (new ReflectionProperty(Factory::class, 'resolver'))->getValue($factory) === null;
    }
}
