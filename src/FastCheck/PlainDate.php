<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

/**
 * Answers date checks for `2025-06-14`, `2025-06-14 10:30` and
 * `2025-06-14T10:30:00` without PHP's date parser, which costs more than all
 * other work of a fast check. Any other text goes to the parser.
 *
 * @internal
 */
final class PlainDate
{
    /** gmmktime() reads a year below 101 as a short year, so the year has no leading zero. */
    private const SHAPE = '/\A[1-9]\d{3}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])(?:[ T](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?)?\z/';

    private const THREE_DAYS = 259_200;

    private const CACHE_MAX = 256;

    /**
     * The rough timestamps of the last dates: the rules of an item often read
     * one date several times. The answer depends on the text alone.
     *
     * @var array<string, int>
     */
    private static array $roughTimestamps = [];

    /**
     * Whether the day exists in its month, or null when the text has another shape.
     */
    public static function isCalendarDate(string $value): ?bool
    {
        if (self::roughTimestamp($value) === null) {
            return null;
        }

        $day = (int) substr($value, 8, 2);

        return $day < 29 || checkdate((int) substr($value, 5, 2), $day, (int) substr($value, 0, 4));
    }

    /**
     * The start of the day in UTC, or null when the text has another shape.
     * The real timestamp is less than two days away: a time zone moves it by
     * at most 16 hours, and the time of the day by at most 24.
     */
    public static function roughTimestamp(string $value): ?int
    {
        if (isset(self::$roughTimestamps[$value])) {
            return self::$roughTimestamps[$value];
        }

        if (preg_match(self::SHAPE, $value) !== 1) {
            return null;
        }

        if (\count(self::$roughTimestamps) >= self::CACHE_MAX) {
            self::$roughTimestamps = [];
        }

        return self::$roughTimestamps[$value] = (int) gmmktime(0, 0, 0, (int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    /**
     * Whether two timestamps, rough or real, are so far apart that the real
     * ones have the same order.
     */
    public static function areFarApart(int $first, int $second): bool
    {
        return abs($first - $second) > self::THREE_DAYS;
    }
}
