<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Closure;
use DateTime;
use DateTimeInterface;
use Exception;
use Illuminate\Support\Facades\Date;
use SanderMuller\FluentValidation\FastCheckCompiler;

/**
 * The fast check of a date comparison on a field with `date_format`, such as
 * `date_format:Y-m-d|after:starts`. Laravel then parses both dates in the
 * format of their fields, and passes when the other field is null. A date
 * that is not in its format goes to Laravel.
 *
 * @internal
 */
final class DateFormatComparison
{
    private const OPERATORS = ['after' => '>', 'after_or_equal' => '>=', 'before' => '<', 'before_or_equal' => '<=', 'date_equals' => '='];

    /**
     * @param  array<string, mixed>  $itemRules  the rules of the other fields of the item
     * @return (Closure(mixed, array<array-key, mixed>): bool)|null
     */
    public static function compile(string $rule, array $itemRules): ?Closure
    {
        if (! str_contains($rule, 'date_format:') || ! ClockRules::canHoldDateRule($rule)) {
            return null;
        }

        $valueRules = [];
        $comparisons = [];

        foreach (explode('|', $rule) as $part) {
            [$name, $parameter] = explode(':', $part, 2) + [1 => ''];

            if (isset(self::OPERATORS[$name])) {
                $comparisons[] = [self::OPERATORS[$name], $parameter];
            } else {
                $valueRules[] = $part;
            }
        }

        $valueCheck = FastCheckCompiler::compile(implode('|', $valueRules));
        $format = self::formatOf($valueRules);

        if (! $valueCheck instanceof Closure || $format === null || $comparisons === []) {
            return null;
        }

        $checks = [];

        foreach ($comparisons as [$operator, $parameter]) {
            $other = self::other($parameter, $format, $itemRules);

            if (! $other instanceof Closure) {
                return null;
            }

            $checks[] = [$operator, $other];
        }

        return self::check($valueCheck, $format, $checks, \in_array('nullable', $valueRules, true));
    }

    /**
     * @param  Closure(mixed): bool  $valueCheck
     * @param  list<array{0: string, 1: Closure(array<array-key, mixed>): (DateTimeInterface|bool)}>  $checks  {@see other()}
     * @return Closure(mixed, array<array-key, mixed>): bool
     */
    private static function check(Closure $valueCheck, string $format, array $checks, bool $isNullable): Closure
    {
        return static function (mixed $value, array $item) use ($valueCheck, $format, $checks, $isNullable): bool {
            if (! $valueCheck($value)) {
                return false;
            }

            if ($value === '' || ($value === null && $isNullable)) {
                return true;
            }

            $date = self::parse($format, $value);

            if (! $date instanceof DateTime) {
                return false;
            }

            foreach ($checks as [$operator, $other]) {
                $second = $other($item);

                if ($second === false || ($second !== true && ! self::holds($date, $operator, $second))) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * Gives the date to compare with: true when the rule passes without one,
     * and false when only Laravel can tell. Null when only Laravel can read
     * the parameter.
     *
     * @param  array<string, mixed>  $itemRules
     * @return (Closure(array<array-key, mixed>): (DateTimeInterface|bool))|null
     */
    private static function other(string $parameter, string $format, array $itemRules): ?Closure
    {
        // Laravel reads the parameter as CSV.
        if ($parameter === '' || strpbrk($parameter, ",\"\0") !== false) {
            return null;
        }

        if (isset($itemRules[$parameter])) {
            $rules = \is_string($itemRules[$parameter]) ? explode('|', $itemRules[$parameter]) : $itemRules[$parameter];

            if (! \is_array($rules) || array_filter($rules, is_string(...)) !== $rules) {
                return null;
            }

            if (preg_match('/(?:\A|\|)date_format:/i', implode('|', $rules)) === 1) {
                $format = self::formatOf($rules);
            }
        }

        if ($format === null) {
            return null;
        }

        $isFieldName = preg_match('/\A[a-zA-Z_]\w*\z/', $parameter) === 1;

        if (self::parse($format, $parameter) instanceof DateTime) {
            // A name such as `mon` can be a field of the item and a date in the format `D`.
            if ($isFieldName) {
                return null;
            }

            // The time zone can change while the check is kept.
            return static fn (array $item): DateTimeInterface|bool => self::parse($format, $parameter);
        }

        if (strtotime($parameter) !== false) {
            return self::literal($parameter);
        }

        // Another rule can have excluded a field without rules, and Laravel still reads its format.
        if (! $isFieldName || ! isset($itemRules[$parameter])) {
            return null;
        }

        return static function (array $item) use ($format, $parameter): DateTimeInterface|bool {
            $value = $item[$parameter] ?? null;

            return $value === null ? true : self::parse($format, $value);
        };
    }

    /** @return (Closure(array<array-key, mixed>): DateTimeInterface)|null */
    private static function literal(string $parameter): ?Closure
    {
        try {
            // {@see ClockRules} keeps no check with a date that depends on the time.
            $date = Date::parse($parameter);
        } catch (Exception) {
            return null;
        }

        return static fn (array $item): DateTimeInterface => $date;
    }

    private static function parse(string $format, mixed $value): DateTime|false
    {
        return \is_string($value) && ! str_contains($value, "\0") ? DateTime::createFromFormat('!' . $format, $value) : false;
    }

    /**
     * The one format of a field, or null. A second `date_format` or a list
     * of formats goes to Laravel.
     *
     * @param  array<array-key, string>  $rules
     */
    private static function formatOf(array $rules): ?string
    {
        $formats = array_values(array_filter($rules, static fn (string $rule): bool => stripos($rule, 'date_format:') === 0));
        $format = \count($formats) === 1 ? substr($formats[0], 12) : '';

        return $format === '' || strpbrk($format, ",\"\0") !== false ? null : $format;
    }

    private static function holds(DateTimeInterface $date, string $operator, DateTimeInterface $other): bool
    {
        return match ($operator) {
            '>' => $date > $other,
            '>=' => $date >= $other,
            '<' => $date < $other,
            '<=' => $date <= $other,
            default => $date == $other, // @phpstan-ignore equal.notAllowed
        };
    }
}
