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
    /**
     * Whether Laravel can call the callback of
     * `ensureExponentWithinAllowedRangeUsing()` for the data. The fast checks
     * do not call it.
     *
     * @param  mixed  $check  the callback, or null
     * @param  array<array-key, mixed>  $data
     */
    public static function isCheckedBy(mixed $check, array $data): bool
    {
        return $check !== null && self::in($data);
    }

    /** @param  array<array-key, mixed>  $data */
    private static function in(array $data): bool
    {
        foreach ($data as $value) {
            if (\is_array($value) ? self::in($value) : is_numeric($value) && stripos((string) $value, 'e') !== false) {
                return true;
            }
        }

        return false;
    }
}
