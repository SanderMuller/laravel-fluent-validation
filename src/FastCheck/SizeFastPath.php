<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Closure;
use WeakMap;

/**
 * A shortcut for plain size rules such as `required|integer|min:1`,
 * `string|max:255` or `array|min:1`. When the rule has no checks beyond
 * presence, one type and size bounds, a value of that type passes every
 * type check and only its size is left to compare: the number itself, the
 * string length or the element count. Empty strings and arrays, and every
 * other value, go to the full check. So does a whitespace-only string.
 *
 * A string rule may also have `in` and one pattern, and a plain `boolean`
 * rule passes its six accepted values.
 *
 * @phpstan-type Shape array{type: 'integer'|'numeric'|'string'|'boolean'|'array', min: int|float, max: int|float, in: array<int|string, int>|null, pattern: string|null}
 *
 * @internal
 */
final class SizeFastPath
{
    private const ALLOWED_KEYS = ['required', 'nullable', 'numeric', 'integer', 'integer.strict', 'string', 'array', 'boolean', 'min', 'max', 'in', 'regex', 'alpha', 'alphaDash', 'alphaNum'];

    /** @var WeakMap<Closure, Shape>|null */
    private static ?WeakMap $shapes = null;

    /**
     * The type, bounds, `in` values and pattern of a check that {@see wrap()}
     * made. A blank string, an empty array and an infinite number still need
     * the check itself.
     *
     * @return Shape|null
     */
    public static function shape(Closure $check): ?array
    {
        return self::$shapes[$check] ?? null;
    }

    /**
     * The bounds of a check that {@see wrap()} made for an `integer` or
     * `numeric` rule: whether a finite float is a number too, the minimum
     * and the maximum. A number in the bounds passes the check, a number
     * outside fails it. Any other value needs the check itself.
     *
     * @return array{bool, int|float, int|float}|null
     */
    public static function numberBounds(Closure $check): ?array
    {
        $shape = self::shape($check);

        return $shape !== null && \in_array($shape['type'], ['integer', 'numeric'], true) ? [$shape['type'] === 'numeric', $shape['min'], $shape['max']] : null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  Closure(mixed): bool  $check  the full check for the config
     * @return Closure(mixed): bool
     */
    public static function wrap(array $config, Closure $check): Closure
    {
        $type = self::type($config);
        $patterns = self::patterns($config);

        if ($type === null || (($config['in'] !== null || $patterns !== []) && $type !== 'string') || \count($patterns) > 1 || ($type === 'boolean' && ($config['min'] !== null || $config['max'] !== null))) {
            return $check;
        }

        $min = \is_int($config['min']) || \is_float($config['min']) ? $config['min'] : -INF;
        $max = \is_int($config['max']) || \is_float($config['max']) ? $config['max'] : INF;
        $in = \is_array($config['in']) ? array_flip(array_values(array_filter($config['in'], is_string(...)))) : null;
        $pattern = $patterns[0] ?? null;

        $wrapped = match ($type) {
            'integer' => static fn (mixed $value): bool => \is_int($value) ? $value >= $min && $value <= $max : $check($value),
            'numeric' => self::numeric($min, $max, $check),
            'string' => self::string($min, $max, $in, $pattern, $check),
            'boolean' => static fn (mixed $value): bool => \in_array($value, [true, false, 1, 0, '1', '0'], true) || $check($value),
            'array' => self::array($min, $max, $check),
        };

        self::$shapes ??= new WeakMap();
        self::$shapes[$wrapped] = ['type' => $type, 'min' => $min, 'max' => $max, 'in' => $in, 'pattern' => $pattern];

        return $wrapped;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private static function patterns(array $config): array
    {
        $patterns = array_values(array_intersect_key(RuleConfigBuilder::ALPHA_PATTERNS, array_filter($config, static fn (mixed $value): bool => $value === true)));

        return \is_string($config['regex']) ? [...$patterns, $config['regex']] : $patterns;
    }

    /**
     * @param  Closure(mixed): bool  $check
     * @return Closure(mixed): bool
     */
    private static function numeric(int|float $min, int|float $max, Closure $check): Closure
    {
        return static fn (mixed $value): bool => \is_int($value) || (\is_float($value) && is_finite($value))
            ? $value >= $min && $value <= $max
            : $check($value);
    }

    /**
     * Laravel compares `in` values as strings, strictly. A flipped list holds
     * the same strings as keys, so `isset` gives the same answer.
     *
     * @param  array<int|string, int>|null  $in
     * @param  Closure(mixed): bool  $check
     * @return Closure(mixed): bool
     */
    private static function string(int|float $min, int|float $max, ?array $in, ?string $pattern, Closure $check): Closure
    {
        return static function (mixed $value) use ($min, $max, $in, $pattern, $check): bool {
            if (! \is_string($value) || trim($value) === '') {
                return $check($value);
            }

            if ($in !== null && ! isset($in[$value])) {
                return false;
            }

            $length = mb_strlen($value);

            return $length >= $min && $length <= $max && ($pattern === null || preg_match($pattern, $value) === 1);
        };
    }

    /**
     * @param  Closure(mixed): bool  $check
     * @return Closure(mixed): bool
     */
    private static function array(int|float $min, int|float $max, Closure $check): Closure
    {
        return static function (mixed $value) use ($min, $max, $check): bool {
            if (! \is_array($value) || $value === []) {
                return $check($value);
            }

            $count = \count($value);

            return $count >= $min && $count <= $max;
        };
    }

    /**
     * The one type the rule checks, or null when the shortcut does not apply.
     *
     * @param  array<string, mixed>  $config
     * @return 'integer'|'numeric'|'string'|'boolean'|'array'|null
     */
    private static function type(array $config): ?string
    {
        $initial = RuleConfigBuilder::initialConfig();

        foreach ($config as $key => $value) {
            if (! \in_array($key, self::ALLOWED_KEYS, true) && $value !== ($initial[$key] ?? null)) {
                return null;
            }
        }

        $types = array_keys(array_filter([
            'integer' => $config['integer'] === true,
            'numeric' => $config['numeric'] === true && $config['integer'] !== true,
            'string' => $config['string'] === true,
            'array' => $config['array'] === true,
            'boolean' => $config['boolean'] === true,
        ]));

        return \count($types) === 1 ? $types[0] : null;
    }
}
