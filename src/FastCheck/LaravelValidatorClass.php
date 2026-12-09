<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;

/**
 * Fast checks and the validators of the package act as Laravel's validator
 * class. A subclass, such as the class of a custom `Validator::resolver()`,
 * can have rules and hooks that they do not have.
 *
 * @internal
 */
final class LaravelValidatorClass
{
    public static function is(Validator $validator): bool
    {
        return $validator::class === Validator::class;
    }

    /**
     * Laravel's factory without a resolver makes Laravel's class, so this
     * makes no validator then. A subclass of the factory can make another class.
     */
    public static function isMadeByFactory(): bool
    {
        $factory = ValidatorFacade::getFacadeRoot();

        if ($factory instanceof Factory && $factory::class === Factory::class && (fn (): mixed => $this->resolver)->call($factory) === null) {
            return true;
        }

        $validator = ValidatorFacade::make([], []);

        return $validator instanceof Validator && self::is($validator);
    }
}
