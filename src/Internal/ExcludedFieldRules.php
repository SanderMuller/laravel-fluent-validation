<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Str;

/**
 * Laravel removes the rules of an excluded field only after its loop. So a
 * rule that reads the field still sees its `boolean` rule, such as
 * `required_if:flag,true`, and its `date_format` rule, such as `after:starts`.
 *
 * @internal Implementation detail of `ItemRulePlan`.
 */
final class ExcludedFieldRules
{
    /**
     * Rules that let Laravel exclude each given field that has such a rule,
     * and still see that rule.
     *
     * @param  list<array-key>  $fields  the fields that an exclude rule can remove, and those below them
     * @param  array<string, mixed>  $itemRules
     * @return array<string, list<mixed>>
     */
    public static function of(array $fields, array $itemRules): array
    {
        $rules = [];

        foreach ($fields as $field) {
            $rule = $itemRules[$field] ?? null;
            $parts = \is_string($rule) ? explode('|', $rule) : (\is_array($rule) ? array_values($rule) : []);
            $readRules = array_values(array_filter($parts, self::isReadByOtherField(...)));

            if ($readRules !== []) {
                $rules[(string) $field] = ['exclude', ...$readRules];
            }
        }

        return $rules;
    }

    private static function isReadByOtherField(mixed $rule): bool
    {
        if ($rule === 'boolean') {
            return true;
        }

        $name = \is_array($rule) ? $rule[0] ?? null : $rule;

        // The search is much cheaper than Str::studly(), and most rules have no date.
        return \is_string($name) && stripos($name, 'date') !== false && Str::studly(explode(':', $name, 2)[0]) === 'DateFormat';
    }
}
