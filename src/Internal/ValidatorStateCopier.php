<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator;
use ReflectionFunction;
use ReflectionObject;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;

/**
 * Copies factory-applied state from a base {@see Validator} (built through the
 * ValidationFactory) onto a target subclass built with `new`.
 *
 * This lets the package instantiate its own validator subclasses
 * (OptimizedValidator, MemoizingValidator) directly —
 * bypassing the factory's resolver — while still inheriting the exact setup the
 * factory applies: the pre-exploded rules, the container (so `exists`/`unique`
 * can lazily resolve a presence verifier), any eagerly-set presence verifier,
 * registered extensions/replacers, `excludeUnvalidatedArrayKeys`, and fallback
 * messages.
 *
 * Not mutating the shared factory resolver is deliberate — it keeps the swap
 * Octane-safe, where a resolver rebind would leak across requests.
 *
 * @internal
 */
final class ValidatorStateCopier
{
    /**
     * Properties declared on {@see Validator} that carry factory-applied setup.
     * The pre-exploded `rules`/`initialRules` are copied so the target skips
     * re-parsing (and `setData()` re-explodes from the copied `initialRules`).
     * `implicitAttributes` is the wildcard-expansion metadata that pairs with
     * those rules — dropping it would break `:attribute` naming and column
     * derivation for a base built from an unexpanded (nested-wildcard) rule set.
     * The factory adds the names of its implicit and dependent extensions to
     * `implicitRules` and `dependentRules`: without them a rule of
     * `Validator::extendImplicit()` does not run on an absent field.
     * A custom `Validator::resolver()` can give Laravel's class after hooks,
     * messages, attribute names, custom values, an attribute formatter, an
     * exception class and an exponent check.
     *
     * @var list<string>
     */
    private const COPIED_PROPERTIES = [
        'rules',
        'initialRules',
        'implicitAttributes',
        'container',
        'presenceVerifier',
        'excludeUnvalidatedArrayKeys',
        'extensions',
        'implicitRules',
        'dependentRules',
        'replacers',
        'fallbackMessages',
        'after',
        'customMessages',
        'customAttributes',
        'customValues',
        'implicitAttributesFormatter',
        'exception',
        'ensureExponentWithinAllowedRangeUsing',
    ];

    /**
     * Whether a package validator with a copy of the setup of `$base` acts
     * as `$base` does on the data, see {@see LaravelValidatorClass::canCopy()}.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function canReplace(Validator $base, array $data): bool
    {
        return LaravelValidatorClass::canCopy($base, $data);
    }

    public static function copy(Validator $from, Validator $to): void
    {
        $reflection = new ReflectionObject($from);

        foreach (self::COPIED_PROPERTIES as $property) {
            if (! $reflection->hasProperty($property)) {
                continue;
            }

            $reflected = $reflection->getProperty($property);
            $value = $reflected->getValue($from);

            if ($property === 'after' && \is_array($value)) {
                $value = self::hooksOf($from, $to, $value);
            }

            // Skip empty defaults so the target keeps its own (identical)
            // initial value rather than being handed an equivalent blank.
            if (! \in_array($value, [null, [], false], true)) {
                $reflected->setValue($to, $value);
            }
        }
    }

    /**
     * Gives a validator that the application makes with `new` the container,
     * and the extensions, replacers and fallback messages of the factory, as
     * the factory does for the validators it makes. The ones that the class of
     * the validator declares win. A custom resolver does not run: it makes
     * another validator.
     */
    public static function addFactorySetup(Validator $validator): void
    {
        $validator->setContainer(Container::getInstance());

        $factory = ValidatorFacade::getFacadeRoot();

        if (! $factory instanceof Factory) {
            return;
        }

        [$extensions, $replacers, $messages] = [$validator->extensions, $validator->replacers, $validator->fallbackMessages];

        (function () use ($validator): void {
            $this->addExtensions($validator);
        })->call($factory);

        $validator->extensions = $extensions + $validator->extensions;
        $validator->replacers = $replacers + $validator->replacers;
        $validator->fallbackMessages = $messages + $validator->fallbackMessages;
    }

    /**
     * Laravel stores each after hook as a closure that passes the validator
     * to the callback. The copy passes the target.
     *
     * @param  array<array-key, mixed>  $hooks
     * @return array<array-key, mixed>
     */
    private static function hooksOf(Validator $from, Validator $to, array $hooks): array
    {
        foreach ($hooks as $key => $hook) {
            if ($hook instanceof Closure && (new ReflectionFunction($hook))->getClosureThis() === $from) {
                $hooks[$key] = $hook->bindTo($to) ?? $hook;
            }
        }

        return $hooks;
    }
}
