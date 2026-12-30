<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Stringable;

/**
 * The string that the database compares for a value of an `exists` or
 * `unique` rule: Laravel sends a boolean as 0 or 1. A batched query and its
 * answers must key each value the same way.
 *
 * @internal
 */
final class PresenceValue
{
    public static function key(mixed $value): ?string
    {
        if (\is_scalar($value)) {
            return self::ofScalar($value);
        }

        return $value instanceof Stringable ? (string) $value : null;
    }

    public static function ofScalar(bool|float|int|string $value): string
    {
        return \is_bool($value) ? (string) (int) $value : (string) $value;
    }
}
