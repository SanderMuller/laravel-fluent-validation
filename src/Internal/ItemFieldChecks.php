<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use SanderMuller\FluentValidation\FastCheckCompiler;
use SanderMuller\FluentValidation\OptimizedValidator;

/**
 * Builds fast checks for wildcard patterns whose rules compare with another
 * field of the same item, such as `gte:items.*.min` on `items.*.max`. The
 * check reads the other field from the item, where Laravel replaces the `*`
 * with the keys of the attribute.
 *
 * @internal Implementation detail of `PreparesOptimizedRules`.
 */
final class ItemFieldChecks
{
    /** The rules whose field parameter Laravel resolves per attribute, and the check reads from the item. */
    private const FIELD_RULES = ['same', 'different', 'gt', 'gte', 'lt', 'lte', 'after', 'after_or_equal', 'before', 'before_or_equal'];

    private const DATE_RULES = ['after', 'after_or_equal', 'before', 'before_or_equal'];

    /**
     * @param  array<string, mixed>  $patternRules  the rules of each wildcard pattern
     * @return array<string, array{0: Closure(mixed, array<array-key, mixed>): bool, 1: list<string>, 2: list<string>}> the check, the fields it reads and the fields it reads as dates, per pattern
     */
    public static function build(array $patternRules): array
    {
        $checks = [];

        foreach ($patternRules as $pattern => $rule) {
            $rule = OptimizedValidator::plainRuleString($rule);
            $itemRule = $rule === null ? null : self::itemRule((string) $pattern, $rule);

            if ($itemRule === null) {
                continue;
            }

            $check = FastCheckCompiler::compileWithItemContext($itemRule['rule']);

            if ($check instanceof Closure) {
                $checks[$pattern] = [$check, $itemRule['fields'], $itemRule['dates']];
            }
        }

        return $checks;
    }

    /**
     * The rule with each field parameter relative to the item, or null when a
     * parameter names a field outside the item, or the rule names no field.
     *
     * @return array{rule: string, fields: list<string>, dates: list<string>}|null
     */
    private static function itemRule(string $pattern, string $rule): ?array
    {
        $dot = strrpos($pattern, '.');

        if ($dot === false) {
            return null;
        }

        $prefix = substr($pattern, 0, $dot + 1);
        $parts = explode('|', $rule);
        $fields = [];
        $dates = [];

        foreach ($parts as $i => $part) {
            [$name, $parameter] = array_pad(explode(':', $part, 2), 2, null);

            // Laravel up to 13.49 does not resolve a field of `date_equals` per attribute.
            if ($name === 'date_equals' && ($parameter === null || strtotime($parameter) === false)) {
                return null;
            }

            if (! \in_array($name, self::FIELD_RULES, true)) {
                continue;
            }

            $field = self::fieldInItem($name, $parameter, $prefix);

            if ($field === false) {
                return null;
            }

            if ($field !== null) {
                $parts[$i] = $name . ':' . $field;
                $fields[] = $field;

                if (\in_array($name, self::DATE_RULES, true)) {
                    $dates[] = $field;
                }
            }
        }

        return $fields === [] ? null : ['rule' => implode('|', $parts), 'fields' => array_values(array_unique($fields)), 'dates' => array_values(array_unique($dates))];
    }

    /**
     * The field name in the item, null for a date that Laravel reads as a
     * date, or false for a parameter the check cannot read.
     */
    private static function fieldInItem(string $name, ?string $parameter, string $prefix): string|false|null
    {
        $isDateRule = \in_array($name, self::DATE_RULES, true);

        if ($parameter === null || $isDateRule && strtotime($parameter) !== false) {
            return $isDateRule && $parameter !== null ? null : false;
        }

        if (! str_starts_with($parameter, $prefix)) {
            return false;
        }

        $field = substr($parameter, \strlen($prefix));

        // The check reads a date-like name as a date, where Laravel reads the field.
        if (preg_match('/\A[a-zA-Z_]\w*\z/', $field) !== 1 || $isDateRule && strtotime($field) !== false) {
            return false;
        }

        return $field;
    }
}
