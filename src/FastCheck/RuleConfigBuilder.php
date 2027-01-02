<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Closure;

/**
 * Single source of truth for fast-check rule parsing and value-closure
 * construction. Both {@see CoreValueCompiler} and {@see ItemContextCompiler}
 * delegate here so that adding or changing a rule touches one file.
 *
 * Owns the merged config shape (value-only keys + item-context field-ref
 * keys), the value-only `parseValuePart()` parser, and the value-only
 * `buildValueClosure()` constructor (with type/format/date/digit helpers
 * kept private — formerly leaked as `public` on `CoreValueCompiler`).
 *
 * @internal
 */
final class RuleConfigBuilder
{
    /** Per config key, the pattern of the rule. */
    public const ALPHA_PATTERNS = [
        'alpha' => '/\A[a-zA-Z]+\z/u',
        'alphaDash' => '/\A[a-zA-Z0-9_-]+\z/u',
        'alphaNum' => '/\A[a-zA-Z0-9]+\z/u',
    ];

    /**
     * Initial config with every recognised key pre-populated. Contains both
     * the value-only keys (consumed by `buildValueClosure`) and the
     * field-reference keys consumed by `ItemContextCompiler`. The latter are
     * harmless to value-only callers — `buildValueClosure` ignores them.
     *
     * @return array<string, mixed>
     */
    public static function initialConfig(): array
    {
        return [
            'required' => false, 'filled' => false,
            'nullable' => false, 'sometimes' => false,
            'string' => false, 'numeric' => false, 'integer' => false, 'integer.strict' => false,
            'boolean' => false, 'array' => false, 'email' => false, 'date' => false,
            'url' => false, 'ip' => false, 'uuid' => false, 'ulid' => false,
            'accepted' => false, 'declined' => false,
            'alpha' => false, 'alphaDash' => false, 'alphaNum' => false,
            'min' => null, 'max' => null,
            'digits' => null, 'digitsMin' => null, 'digitsMax' => null,
            'in' => null, 'notIn' => null,
            'regex' => null, 'notRegex' => null,
            'dateFormat' => null,
            'after' => null, 'before' => null,
            'afterOrEqual' => null, 'beforeOrEqual' => null,
            'dateEquals' => null,
            // Item-context field-reference keys — populated by ItemContextCompiler.
            'afterField' => null, 'beforeField' => null,
            'afterOrEqualField' => null, 'beforeOrEqualField' => null,
            'dateEqualsField' => null,
            'sameField' => null, 'differentField' => null,
            'gtField' => null, 'gteField' => null,
            'ltField' => null, 'lteField' => null,
            // Checks that call Laravel, see LaravelValueRules.
            'laravelChecks' => [], 'measuresNumber' => false,
        ];
    }

    /**
     * Parse a single value-only rule part and return the updated config, or
     * null if the part isn't fast-checkable. Item-context field-reference
     * rules (`same:FIELD`, `gt:FIELD`, etc.) are NOT handled here — see
     * `ItemContextCompiler::parsePartWithItemContext` for that path.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    public static function parseValuePart(string $part, array $config): ?array
    {
        // Simple boolean flags. `prohibited` intentionally excluded here —
        // ProhibitedCompiler owns that family. `filled`, `present` and
        // `missing` tell an absent field from a null, which the closure
        // cannot: see ItemRuleCompiler.
        $boolFlags = [
            'required', 'string', 'numeric', 'boolean',
            'array', 'email', 'date', 'url', 'ip', 'uuid', 'ulid',
            'accepted', 'declined',
        ];

        if (\in_array($part, $boolFlags, true)) {
            return [...$config, $part => true];
        }

        return match (true) {
            $part === 'integer' => [...$config, 'integer' => true],
            $part === 'integer:strict' => [...$config, 'integer' => true, 'integer.strict' => true],
            $part === 'alpha', $part === 'alpha:ascii' => [...$config, 'alpha' => true],
            $part === 'alpha_dash', $part === 'alpha_dash:ascii' => [...$config, 'alphaDash' => true],
            $part === 'alpha_num', $part === 'alpha_num:ascii' => [...$config, 'alphaNum' => true],
            $part === 'nullable' => [...$config, 'nullable' => true],
            // 'sometimes' not fast-checkable: distinguishing absent from
            // present-null requires presence info the closure doesn't have.
            $part === 'sometimes' => null,
            $part === 'bail' => $config,
            // Size bounds intersect: Laravel applies every min/max/between rule.
            // Plain decimal bounds only: Laravel compares the size with the bound as numbers.
            // At most 15 characters, because a float does not hold a longer number exactly.
            preg_match('/^min:(?!-?[\d.]{16})(-?\d+(?:\.\d+)?)$/', $part, $bound) === 1 => [...$config, 'min' => max((float) $bound[1], $config['min'] ?? PHP_INT_MIN)],
            preg_match('/^max:(?!-?[\d.]{16})(-?\d+(?:\.\d+)?)$/', $part, $bound) === 1 => [...$config, 'max' => min((float) $bound[1], $config['max'] ?? PHP_INT_MAX)],
            preg_match('/^between:(?![\d.]{16})(\d+(?:\.\d+)?),(?![\d.]{16})(\d+(?:\.\d+)?)$/', $part, $bounds) === 1 => self::withBounds($config, (float) $bounds[1], (float) $bounds[2]),
            preg_match('/^size:(?![\d.]{16})(\d+(?:\.\d+)?)$/', $part, $bound) === 1 => self::withBounds($config, (float) $bound[1], (float) $bound[1]),
            str_starts_with($part, 'array:') => self::parseLaravelRule($part, [...$config, 'array' => true]),
            str_starts_with($part, 'digits:') => [...$config, 'digits' => (int) substr($part, 7)],
            str_starts_with($part, 'digits_between:') => self::parseDigitsBetween($config, substr($part, 15)),
            str_starts_with($part, 'in:') => [...$config, 'in' => self::parseInValues(substr($part, 3))],
            str_starts_with($part, 'not_in:') => [...$config, 'notIn' => self::parseInValues(substr($part, 7))],
            str_starts_with($part, 'regex:') => [...$config, 'regex' => substr($part, 6)],
            str_starts_with($part, 'not_regex:') => [...$config, 'notRegex' => substr($part, 10)],
            str_starts_with($part, 'date_format:') => [...$config, 'dateFormat' => substr($part, 12)],
            str_starts_with($part, 'date_equals:') => self::parseDateLiteral($config, 'dateEquals', substr($part, 12)),
            str_starts_with($part, 'after_or_equal:') => self::parseDateLiteral($config, 'afterOrEqual', substr($part, 15)),
            str_starts_with($part, 'before_or_equal:') => self::parseDateLiteral($config, 'beforeOrEqual', substr($part, 16)),
            str_starts_with($part, 'after:') => self::parseDateLiteral($config, 'after', substr($part, 6)),
            str_starts_with($part, 'before:') => self::parseDateLiteral($config, 'before', substr($part, 7)),
            default => self::parseLaravelRule($part, $config),
        };
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function withBounds(array $config, float $min, float $max): array
    {
        return [...$config, 'min' => max($min, $config['min'] ?? PHP_INT_MIN), 'max' => min($max, $config['max'] ?? PHP_INT_MAX)];
    }

    /**
     * Does a size rule measure a number by its value, because of `numeric` or
     * `decimal`?
     *
     * @param  array<string, mixed>  $config
     */
    public static function measuresNumber(array $config): bool
    {
        return $config['numeric'] === true || ($config['measuresNumber'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private static function parseLaravelRule(string $part, array $config): ?array
    {
        $check = LaravelValueRules::check($part);

        if (! $check instanceof Closure) {
            return null;
        }

        /** @var list<Closure(mixed): bool> $checks */
        $checks = $config['laravelChecks'] ?? [];

        return [
            ...$config,
            'laravelChecks' => [...$checks, $check],
            'measuresNumber' => self::measuresNumber($config) || LaravelValueRules::isNumericRule($part),
        ];
    }

    /**
     * Build the value-only closure from a parsed config. ItemContextCompiler
     * wraps the result in an item-aware closure for cross-field comparisons.
     *
     * @param  array<string, mixed>  $c
     * @return Closure(mixed): bool
     */
    public static function buildValueClosure(array $c): Closure
    {
        $required = (bool) $c['required'];
        $nullable = (bool) $c['nullable'];
        $accepted = (bool) $c['accepted'];
        $declined = (bool) $c['declined'];
        $isNumeric = self::measuresNumber($c);
        $isInteger = (bool) $c['integer'];
        $isArray = (bool) $c['array'];
        /** @var int|float|null $min */ $min = $c['min'];
        /** @var int|float|null $max */ $max = $c['max'];
        /** @var ?list<string> $in */ $in = $c['in'];
        /** @var ?list<string> $notIn */ $notIn = $c['notIn'];
        /** @var ?string $regex */ $regex = $c['regex'];
        /** @var ?string $notRegex */ $notRegex = $c['notRegex'];

        $hasImplicit = $required || $accepted || $declined;

        /** @var list<Closure(mixed): bool> $checks */
        $checks = [];
        self::addTypeChecks($c, $checks);
        self::addFormatChecks($c, $checks);
        self::addDateChecks($c, $checks);
        self::addDigitChecks($c, $checks);
        /** @var list<Closure(mixed): bool> $laravelChecks */
        $laravelChecks = $c['laravelChecks'] ?? [];
        $checks = [...$checks, ...$laravelChecks];

        $hasSize = $min !== null || $max !== null;
        $hasInRegex = $in !== null || $notIn !== null || $regex !== null || $notRegex !== null;

        return SizeFastPath::wrap($c, static function (mixed $value) use (
            $required, $nullable, $hasImplicit,
            $isNumeric, $isInteger, $isArray,
            $min, $max, $hasSize,
            $in, $notIn, $regex, $notRegex, $hasInRegex,
            $checks
        ): bool {
            // Inline for the hot path: a static call here costs more than the
            // whole gate. Laravel's `required` trims a string.
            if ($required && (\is_string($value) ? trim($value) === '' : \in_array($value, [null, []], true))) {
                return false;
            }

            if ($value === null) {
                if ($nullable && ! $hasImplicit) {
                    return true;
                }
            } elseif ($value === '' && ! $hasImplicit) {
                return true;
            } elseif (\is_object($value)) {
                // Laravel also rejects a file that failed to upload.
                return false;
            }

            foreach ($checks as $check) {
                if (! $check($value)) {
                    return false;
                }
            }

            if ($hasSize) {
                // Laravel's getSize(): a numeric rule measures a number, and any other value is
                // measured by its own type.
                if (($isNumeric || $isInteger) && is_numeric($value)) {
                    $size = LaravelInput::exactNumber($value);
                } elseif (\is_scalar($value)) {
                    // Also true, which passes `integer`.
                    $size = mb_strlen((string) $value);
                } elseif (\is_array($value)) {
                    $size = \count($value);
                } else {
                    $size = null;
                }

                if ($size === null || ($min !== null && $size < $min) || ($max !== null && $size > $max)) {
                    return false;
                }
            }

            if ($hasInRegex) {
                $isScalar = \is_scalar($value);

                if ($in !== null && (! $isScalar || ! \in_array((string) $value, $in, true))) {
                    return false;
                }

                if ($notIn !== null && LaravelInput::failsNotIn($value, $notIn, $isArray)) {
                    return false;
                }

                if (($regex !== null || $notRegex !== null) && LaravelInput::failsRegex($value, $regex, $notRegex)) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function parseDigitsBetween(array $config, string $value): array
    {
        $parts = explode(',', $value);

        return [...$config, 'digitsMin' => (int) $parts[0], 'digitsMax' => (int) ($parts[1] ?? $parts[0])];
    }

    /** @return list<string> */
    private static function parseInValues(string $values): array
    {
        // Laravel's ValidationRuleParser reads parameters as CSV.
        return array_map(
            static fn (?string $v): string => $v ?? '',
            str_getcsv($values, escape: '\\'),
        );
    }

    /**
     * Parse a date comparison rule. Only compiles when the parameter is a
     * date literal, not a field reference.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private static function parseDateLiteral(array $config, string $key, string $param): ?array
    {
        // Field references (e.g., "start_date") can't be resolved at compile time.
        // Only date literals ("2030-01-01", "today", "now", "+1 week") are supported.
        $timestamp = strtotime($param) === false ? null : LaravelInput::timestamp($param);

        if ($timestamp === null) {
            return null;
        }

        return [...$config, $key => $timestamp];
    }

    /**
     * Append type-check closures to `$checks` based on `$c`'s type flags.
     * Mutates `$checks` in place; closures capture the type literals they
     * compare against.
     *
     * @param  array<string, mixed>  $c
     * @param list<Closure(mixed): bool> $checks
     */
    private static function addTypeChecks(array $c, array &$checks): void
    {
        if (($c['accepted'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \in_array($v, ['yes', 'on', '1', 1, true, 'true'], true);
        }

        if (($c['declined'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \in_array($v, ['no', 'off', '0', 0, false, 'false'], true);
        }

        if (($c['boolean'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \in_array($v, [true, false, 0, 1, '0', '1'], true);
        }

        if (($c['string'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \is_string($v);
        }

        if (($c['array'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \is_array($v);
        }

        if (($c['numeric'] ?? false) === true) {
            $checks[] = LaravelInput::isNumeric(...);
        }

        if (($c['integer'] ?? false) === true) {
            $checks[] = ($c['integer.strict'] ?? false) === true
                ? is_int(...)
                : static fn (mixed $v): bool => filter_var($v, FILTER_VALIDATE_INT) !== false;
        }
    }

    /**
     * Append format-check closures (email, url, ip, uuid, ulid, alpha-family).
     *
     * @param  array<string, mixed>  $c
     * @param list<Closure(mixed): bool> $checks
     */
    private static function addFormatChecks(array $c, array &$checks): void
    {
        if (($c['email'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
        }

        if (($c['url'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \is_string($v) && filter_var($v, FILTER_VALIDATE_URL) !== false;
        }

        if (($c['ip'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \is_string($v) && filter_var($v, FILTER_VALIDATE_IP) !== false;
        }

        if (($c['uuid'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \is_string($v) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $v);
        }

        if (($c['ulid'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \is_string($v) && (bool) preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $v);
        }

        if (($c['alpha'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => \is_string($v) && (bool) preg_match(self::ALPHA_PATTERNS['alpha'], $v);
        }

        if (($c['alphaDash'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => (\is_string($v) || \is_int($v) || \is_float($v)) && (bool) preg_match(self::ALPHA_PATTERNS['alphaDash'], (string) $v);
        }

        if (($c['alphaNum'] ?? false) === true) {
            $checks[] = static fn (mixed $v): bool => (\is_string($v) || \is_int($v) || \is_float($v)) && (bool) preg_match(self::ALPHA_PATTERNS['alphaNum'], (string) $v);
        }
    }

    /**
     * Append one closure each for `date_format`, `date` and the date literals.
     *
     * @param  array<string, mixed>  $c
     * @param list<Closure(mixed): bool> $checks
     */
    private static function addDateChecks(array $c, array &$checks): void
    {
        $isDate = ($c['date'] ?? false) === true;
        /** @var ?string $dateFormat */
        $dateFormat = $c['dateFormat'] ?? null;
        /** @var ?int $after */
        $after = $c['after'] ?? null;
        /** @var ?int $afterOrEqual */
        $afterOrEqual = $c['afterOrEqual'] ?? null;
        /** @var ?int $before */
        $before = $c['before'] ?? null;
        /** @var ?int $beforeOrEqual */
        $beforeOrEqual = $c['beforeOrEqual'] ?? null;
        /** @var ?int $dateEquals */
        $dateEquals = $c['dateEquals'] ?? null;

        if ($dateFormat !== null) {
            $checks[] = static fn (mixed $v): bool => \is_string($v) && LaravelInput::hasDateFormat($v, $dateFormat);
        }

        if ($isDate) {
            $checks[] = static fn (mixed $v): bool => \is_string($v) && LaravelInput::isCalendarDate($v);
        }

        $limits = array_values(array_filter([$after, $afterOrEqual, $before, $beforeOrEqual, $dateEquals], is_int(...)));

        if ($limits !== []) {
            $checks[] = static function (mixed $v) use ($after, $afterOrEqual, $before, $beforeOrEqual, $dateEquals, $limits): bool {
                $ts = \is_string($v) ? LaravelInput::timestampAgainst($v, $limits) : null;

                return $ts !== null
                    && ($after === null || $ts > $after)
                    && ($afterOrEqual === null || $ts >= $afterOrEqual)
                    && ($before === null || $ts < $before)
                    && ($beforeOrEqual === null || $ts <= $beforeOrEqual)
                    && ($dateEquals === null || $ts === $dateEquals);
            };
        }
    }

    /**
     * Append digit-check closure(s) when `digits:` or `digits_between:` is set.
     *
     * @param  array<string, mixed>  $c
     * @param list<Closure(mixed): bool> $checks
     */
    private static function addDigitChecks(array $c, array &$checks): void
    {
        /** @var ?int $digits */
        $digits = $c['digits'];
        /** @var ?int $digitsMin */
        $digitsMin = $c['digitsMin'];
        /** @var ?int $digitsMax */
        $digitsMax = $c['digitsMax'];

        if ($digits !== null) {
            $checks[] = static function (mixed $v) use ($digits): bool {
                if (! LaravelInput::isDigitsInput($v)) {
                    return false;
                }

                $s = (string) $v;

                return ctype_digit($s) && \strlen($s) === $digits;
            };
        }

        if ($digitsMin !== null || $digitsMax !== null) {
            $checks[] = static function (mixed $v) use ($digitsMin, $digitsMax): bool {
                if (! LaravelInput::isDigitsInput($v)) {
                    return false;
                }

                $s = (string) $v;

                return ctype_digit($s)
                    && ($digitsMin === null || \strlen($s) >= $digitsMin)
                    && ($digitsMax === null || \strlen($s) <= $digitsMax);
            };
        }
    }
}
