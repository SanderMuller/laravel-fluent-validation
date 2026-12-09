<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

/**
 * Finds a number in scientific notation, such as `1e5`, in the data. Laravel
 * checks the exponent of such a value in numeric comparisons.
 *
 * @internal
 */
final class ScientificNotation
{
    /** @param  array<array-key, mixed>  $data */
    public static function in(array $data): bool
    {
        foreach ($data as $value) {
            if (is_array($value) ? self::in($value) : is_numeric($value) && stripos((string) $value, 'e') !== false) {
                return true;
            }
        }

        return false;
    }
}
