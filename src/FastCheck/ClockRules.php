<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

/**
 * Finds the date rules whose fast check holds the time of the compilation,
 * such as `after:today`. Such a check must not outlive the validation.
 *
 * @internal
 */
final class ClockRules
{
    /**
     * What a cache key needs besides the rule text: nothing for a rule
     * without a date, and the time zone for a rule with a date such as
     * `after:2025-01-01`. Null for a rule whose check must not be kept.
     */
    public static function cacheSuffix(string $rule): ?string
    {
        if (! self::canHoldDateRule($rule)) {
            return '';
        }

        $suffix = '';

        foreach (explode('|', $rule) as $part) {
            [$name, $parameter] = explode(':', $part, 2) + [1 => ''];

            if (! \in_array($name, ['after', 'after_or_equal', 'before', 'before_or_equal', 'date_equals'], true)) {
                continue;
            }

            // A date with a time is often now() in the rules, which gives a new text each second.
            if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $parameter) === 1) {
                $suffix = '@' . date_default_timezone_get();
            } elseif (strtotime($parameter) !== false) {
                return null;
            }
        }

        return $suffix;
    }

    /** A false match only costs speed. */
    public static function canHoldDateRule(string $text): bool
    {
        return str_contains($text, 'after') || str_contains($text, 'before') || str_contains($text, 'date_equals');
    }
}
