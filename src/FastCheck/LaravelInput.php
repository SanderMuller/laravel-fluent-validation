<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use DateTime;
use Exception;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Validator as BaseValidator;
use ReflectionClass;
use ValueError;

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
        return \is_string($value) || is_numeric($value);
    }

    /**
     * The timestamp that Laravel compares for a date, or null when it finds no
     * date. Laravel parses the value with Carbon, which reads a relative date
     * with its test clock, `1.50` as a timestamp and a lone time zone as now.
     * strtotime() is faster and gives the same answer for a full date.
     */
    public static function timestamp(string|int|float $value): ?int
    {
        if (\is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}/', $value) === 1) {
            $timestamp = strtotime($value);

            if ($timestamp !== false) {
                return $timestamp;
            }
        }

        try {
            return @Date::parse($value)->getTimestamp();
        } catch (Exception) {
            return null;
        }
    }

    /**
     * A timestamp that has the same order against each of the given timestamps
     * as the one that Laravel compares, or null when there is no date.
     *
     * @param  list<int>  $others
     */
    public static function timestampAgainst(string $value, array $others): ?int
    {
        $rough = PlainDate::roughTimestamp($value);

        if ($rough === null) {
            return self::timestamp($value);
        }

        foreach ($others as $other) {
            if (! PlainDate::areFarApart($rough, $other)) {
                return self::timestamp($value);
            }
        }

        return $rough;
    }

    /**
     * Laravel's `date` needs a string that strtotime() reads, with a real
     * year, month and day: strtotime() reads 'b' or 'now' as a time.
     */
    public static function isCalendarDate(string $value): bool
    {
        return PlainDate::isCalendarDate($value) ?? self::parsesAsCalendarDate($value);
    }

    private static function parsesAsCalendarDate(string $value): bool
    {
        $date = date_parse($value);

        return $date['error_count'] === 0
            && \is_int($date['year']) && \is_int($date['month']) && \is_int($date['day'])
            && checkdate($date['month'], $date['day'], $date['year']);
    }

    /**
     * createFromFormat() throws for a null byte; Laravel fails the value.
     */
    public static function hasDateFormat(string $value, string $format): bool
    {
        try {
            $date = DateTime::createFromFormat('!' . $format, $value);
        } catch (ValueError) {
            return false;
        }

        return $date !== false && $date->format($format) === $value;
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
            return self::anyValueListed(\is_array($value) ? $value : [$value], $notIn);
        }

        if (\is_scalar($value) || $value === null) {
            return \in_array((string) $value, $notIn, true);
        }

        if (! $isArray || ! \is_array($value)) {
            return false;
        }

        foreach ($value as $element) {
            if (\is_array($element)) {
                return false;
            }

            if ($element !== null && ! \is_scalar($element)) {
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
            if (\is_array($element)) {
                continue;
            }

            if ($element !== null && ! \is_scalar($element)) {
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
     * Laravel's regex and not_regex accept only a string or a number, and fail
     * when preg_match() returns false, for example on invalid UTF-8 with the u flag.
     */
    public static function failsRegex(mixed $value, ?string $regex, ?string $notRegex): bool
    {
        if (! \is_string($value) && ! is_numeric($value)) {
            return true;
        }

        if ($regex !== null && preg_match($regex, (string) $value) !== 1) {
            return true;
        }

        return $notRegex !== null && preg_match($notRegex, (string) $value) !== 0;
    }

    /**
     * The number that a size rule compares, or null for a value that needs
     * Laravel itself: it compares the decimal text, and a PHP number holds
     * only up to 15 digits exactly. It also limits the exponent.
     */
    public static function exactNumber(mixed $value): int|float|null
    {
        if (\is_string($value)) {
            return is_numeric($value) && \strlen($value) <= 15 && strpbrk($value, "eE\x0B\x0C") === false ? $value + 0 : null;
        }

        return \is_int($value) || (\is_float($value) && is_finite($value)) ? $value : null;
    }

    /**
     * Laravel's numeric check, which is stricter than is_numeric() for a
     * vertical tab or a form feed after the number.
     *
     * @phpstan-assert-if-true int|float|numeric-string $value
     */
    public static function isNumeric(mixed $value): bool
    {
        return is_numeric($value) && (! \is_string($value) || strpbrk($value, "\x0B\x0C") === false);
    }
}
