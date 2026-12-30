<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

/**
 * Compares a date with another field of the item. Two dates that are far
 * apart need no exact timestamps, see {@see PlainDate}.
 *
 * @internal
 */
final class DateComparison
{
    /**
     * Whether the comparison with a referenced date holds, as in Laravel's
     * compare(). A reference that is no date compares as null: any date but
     * 1970-01-01 is after it, and none is before it.
     */
    public static function holds(string $value, string $operator, mixed $reference): bool
    {
        $timestamp = PlainDate::roughTimestamp($value);
        $date = $timestamp !== null && \is_string($reference) ? PlainDate::roughTimestamp($reference) : null;

        if ($timestamp === null || $date === null || ! PlainDate::areFarApart($timestamp, $date)) {
            $timestamp = LaravelInput::timestamp($value);
            $date = \is_string($reference) || \is_int($reference) || \is_float($reference) ? LaravelInput::timestamp($reference) : null;
        }

        if ($timestamp === null) {
            return false;
        }

        return match ($operator) {
            '>' => $timestamp > $date,
            '>=' => $timestamp >= $date,
            '<' => $timestamp < $date,
            '<=' => $timestamp <= $date,
            default => $timestamp === $date,
        };
    }
}
