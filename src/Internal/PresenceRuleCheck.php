<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;

/**
 * The fast check of a field with one of `filled`, `present` and `missing`,
 * which tell an absent field from a null. An absent field passes `filled` and
 * `missing` when no other rule runs on it, and a present one needs `filled` as
 * it needs `required`.
 *
 * @internal Implementation detail of `ItemRuleCompiler`.
 */
final class PresenceRuleCheck
{
    private const RULES = ['filled', 'present', 'missing'];

    public static function isIn(string $rule): bool
    {
        return preg_match('/(?:\A|\|)(?:filled|present|missing)(?:\||\z)/', $rule) === 1;
    }

    /**
     * @param  list<string>  $parts  the rules of the field
     * @param  Closure(string): ((Closure(array<array-key, mixed>): bool)|null)  $compile  gives the check of the field for other rules
     * @return (Closure(array<array-key, mixed>): bool)|null
     */
    public static function for(string $field, array $parts, Closure $compile): ?Closure
    {
        $presenceRules = array_values(array_intersect($parts, self::RULES));
        $others = array_diff($parts, $presenceRules);

        // Laravel runs the rules with these names on an absent field too.
        if (\count($presenceRules) !== 1 || strpbrk($field, '.*') !== false || preg_grep('/\A(?:required|accepted|declined|prohibit|exclude)/', $others) !== []) {
            return null;
        }

        return match ($presenceRules[0]) {
            'missing' => static fn (array $data): bool => ! \array_key_exists($field, $data),
            'filled' => self::whenPresent($field, $compile(implode('|', ['required', ...$others])), absentPasses: true),
            default => self::whenPresent($field, $others === [] ? static fn (array $data): bool => true : $compile(implode('|', $others)), absentPasses: false),
        };
    }

    /**
     * @param  (Closure(array<array-key, mixed>): bool)|null  $check
     * @return (Closure(array<array-key, mixed>): bool)|null
     */
    private static function whenPresent(string $field, ?Closure $check, bool $absentPasses): ?Closure
    {
        return $check instanceof Closure
            ? static fn (array $data): bool => \array_key_exists($field, $data) ? $check($data) : $absentPasses
            : null;
    }
}
