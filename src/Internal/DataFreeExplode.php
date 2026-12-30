<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\NotIn;
use Illuminate\Validation\Rules\Unique;

/**
 * Decides whether Laravel explodes rules to the same rules for any data, so
 * that a validator can keep them when it gets the data of the next item.
 *
 * @internal Implementation detail of `MemoizingValidator`.
 */
final class DataFreeExplode
{
    /** Rule objects of Laravel with a text or a rule that does not change. */
    private const FIXED_RULES = [Enum::class => true, Exists::class => true, In::class => true, NotIn::class => true, Unique::class => true];

    /**
     * @param  array<array-key, mixed>  $rules
     * @param  bool  $wrapsCustomRules  whether the validator wraps a closure or a rule object again on each run. Laravel
     *                                  wraps it here, in an object that keeps the messages of earlier runs.
     */
    public static function isPossible(array $rules, bool $wrapsCustomRules): bool
    {
        foreach ($rules as $attribute => $rule) {
            if (str_contains((string) $attribute, '*')) {
                return false;
            }

            foreach (\is_array($rule) ? $rule : [$rule] as $part) {
                if (! \is_string($part) && ! self::isFixed($part, $wrapsCustomRules)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isFixed(mixed $part, bool $wrapsCustomRules): bool
    {
        if (! \is_object($part)) {
            return \is_array($part);
        }

        return isset(self::FIXED_RULES[$part::class])
            || ($wrapsCustomRules && ($part instanceof Closure || $part instanceof ValidationRule));
    }
}
