<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\DatabasePresenceVerifier;
use ReflectionClass;
use Stringable;

/**
 * The string that the database compares for a value of an `exists` or
 * `unique` rule. A batched query and its answers must key each value as
 * `DatabasePresenceVerifier` sends it.
 *
 * @internal
 */
final class PresenceValue
{
    private static ?bool $booleanAsInteger = null;

    public static function key(mixed $value): ?string
    {
        if (is_scalar($value)) {
            return self::ofScalar($value);
        }

        return $value instanceof Stringable ? (string) $value : null;
    }

    public static function ofScalar(bool|float|int|string $value): string
    {
        if (! is_bool($value)) {
            return (string) $value;
        }

        // Laravel sends a boolean as '0' or '1' since it prepares the value.
        // Before that, the connection binds it as a string: false becomes ''.
        self::$booleanAsInteger ??= (new ReflectionClass(DatabasePresenceVerifier::class))->hasMethod('prepareValue');

        return self::$booleanAsInteger ? (string) (int) $value : (string) $value;
    }
}
