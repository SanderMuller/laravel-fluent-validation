<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Closure;

/**
 * A value check for a list of values, such as one field of each item. For a
 * check with a {@see SizeFastPath::shape()}, the loop accepts a plain value of
 * the rule's type without a call. The check decides for each other value.
 *
 * @internal
 */
final class ColumnCheck
{
    /**
     * @param  Closure(mixed): bool  $check  a check that `FastCheckCompiler::compile()` made
     * @return Closure(array<array-key, mixed>): bool
     */
    public static function for(Closure $check): Closure
    {
        $shape = SizeFastPath::shape($check);

        if ($shape === null) {
            return static fn (array $values): bool => self::each($values, $check);
        }

        ['type' => $type, 'min' => $min, 'max' => $max, 'in' => $in, 'pattern' => $pattern] = $shape;

        return match ($type) {
            'integer', 'numeric' => static fn (array $values): bool => self::numbers($values, $check, $type === 'numeric', max($min, -PHP_FLOAT_MAX), min($max, PHP_FLOAT_MAX)),
            'string' => static fn (array $values): bool => self::strings($values, $check, $min, $max, $in, $pattern),
            'boolean' => static fn (array $values): bool => self::booleans($values, $check),
            'array' => static fn (array $values): bool => self::arrays($values, $check, $min, $max),
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  Closure(mixed): bool  $check
     */
    private static function each(array $values, Closure $check): bool
    {
        foreach ($values as $value) {
            if (! $check($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  Closure(mixed): bool  $check
     */
    private static function numbers(array $values, Closure $check, bool $acceptsFloat, int|float $min, int|float $max): bool
    {
        foreach ($values as $value) {
            if ((\is_int($value) || ($acceptsFloat && \is_float($value))) && $value >= $min && $value <= $max) {
                continue;
            }

            if (! $check($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A character has one to four bytes, so most strings need no count of
     * their characters. One preg_grep() matches the pattern for all strings
     * of a valid length.
     *
     * @param  array<array-key, mixed>  $values
     * @param  Closure(mixed): bool  $check
     * @param  array<int|string, int>|null  $in
     */
    private static function strings(array $values, Closure $check, int|float $min, int|float $max, ?array $in, ?string $pattern): bool
    {
        $minBytes = 4 * $min;
        $strings = [];

        foreach ($values as $value) {
            if (\is_string($value)
                && trim($value) !== ''
                && ($in === null || isset($in[$value]))
                && ((\strlen($value) <= $max && \strlen($value) >= $minBytes) || (($length = mb_strlen($value)) >= $min && $length <= $max))
            ) {
                if ($pattern !== null) {
                    $strings[] = $value;
                }

                continue;
            }

            if (! $check($value)) {
                return false;
            }
        }

        // An invalid pattern gives an error, but in Laravel only when a value needs it.
        if ($pattern === null || $strings === []) {
            return true;
        }

        $matches = preg_grep($pattern, $strings);

        return $matches !== false && \count($matches) === \count($strings);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  Closure(mixed): bool  $check
     */
    private static function booleans(array $values, Closure $check): bool
    {
        foreach ($values as $value) {
            if (! \is_bool($value) && ! $check($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  Closure(mixed): bool  $check
     */
    private static function arrays(array $values, Closure $check, int|float $min, int|float $max): bool
    {
        foreach ($values as $value) {
            if (\is_array($value) && $value !== [] && \count($value) >= $min && \count($value) <= $max) {
                continue;
            }

            if (! $check($value)) {
                return false;
            }
        }

        return true;
    }
}
