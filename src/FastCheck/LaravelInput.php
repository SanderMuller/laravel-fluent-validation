<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Illuminate\Validation\Validator as BaseValidator;
use ReflectionClass;

/**
 * Input checks that copy Laravel's ValidatesAttributes, for the fast-check
 * closures.
 *
 * @internal
 */
final class LaravelInput
{
    private static ?bool $notInMatchesEachValue = null;

    /**
     * Laravel's digits and digits_between accept only a string or a number.
     *
     * @phpstan-assert-if-true string|int|float $value
     */
    public static function isDigitsInput(mixed $value): bool
    {
        return is_string($value) || is_numeric($value);
    }

    /**
     * The timestamp for a date check, or false. With the `date` rule Laravel
     * also requires a real calendar date: strtotime() reads 'b' or 'now' as
     * a time, but date_parse() finds no year, month and day in them.
     */
    public static function timestamp(string $value, bool $isDate): int|false
    {
        $timestamp = strtotime($value);

        if ($timestamp === false || ! $isDate) {
            return $timestamp;
        }

        $date = date_parse($value);

        return is_int($date['year']) && is_int($date['month']) && is_int($date['day'])
            && checkdate($date['month'], $date['day'], $date['year']) ? $timestamp : false;
    }

    /**
     * Since Laravel 12.75 and 13.45, not_in fails when any value is listed,
     * as a string or as an equal number, with or without `array`. A nested
     * array never matches. An element that cannot be cast to a string fails
     * here, so Laravel decides.
     *
     * Before, not_in negated `in`: a scalar failed when it was listed as a
     * string, and under `array` an array failed when every value was listed,
     * so an empty array failed too and one with a nested array passed. Null
     * reads as `''` in both, as Laravel casts it.
     *
     * @param  list<string>  $notIn
     */
    public static function failsNotIn(mixed $value, array $notIn, bool $isArray): bool
    {
        if (self::$notInMatchesEachValue ??= (new ReflectionClass(BaseValidator::class))->hasMethod('valueMatchesAnyParameter')) {
            return self::anyValueListed(is_array($value) ? $value : [$value], $notIn);
        }

        if (is_scalar($value) || $value === null) {
            return in_array((string) $value, $notIn, true);
        }

        if (! $isArray || ! is_array($value)) {
            return false;
        }

        foreach ($value as $element) {
            if (is_array($element)) {
                return false;
            }

            if ($element !== null && ! is_scalar($element)) {
                return true;
            }
        }

        return array_diff($value, $notIn) === [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $notIn
     */
    private static function anyValueListed(array $values, array $notIn): bool
    {
        foreach ($values as $element) {
            if (is_array($element)) {
                continue;
            }

            if ($element !== null && ! is_scalar($element)) {
                return true;
            }

            $element = (string) $element;

            foreach ($notIn as $listed) {
                if ($element === $listed || (is_numeric($element) && is_numeric($listed) && ($element <=> $listed) === 0)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Laravel's regex and not_regex accept only a string or a number.
     */
    public static function failsRegex(mixed $value, ?string $regex, ?string $notRegex): bool
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return true;
        }

        if ($regex !== null && preg_match($regex, (string) $value) === 0) {
            return true;
        }

        return $notRegex !== null && preg_match($notRegex, (string) $value) === 1;
    }
}
