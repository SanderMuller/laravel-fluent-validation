<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\ValidationRuleParser;

/**
 * Puts the rules that an exclude rule removed before the validator ran back
 * among the other rules, in validation order.
 *
 * @internal Implementation detail of `OptimizedValidator`.
 */
final class ExcludedRules
{
    /**
     * @param  array<array-key, mixed>  $rules
     * @param  array<string, mixed>  $rulesBeforeExclusion  the rules before the exclusion, in validation order
     * @param  list<string>  $excludedAttributes
     * @param  array<array-key, mixed>  $data
     * @param  ConditionClosureResults|null  $closureResults  Laravel ran the closures of these rules when its validator got them, so they do not run again
     * @return array<array-key, mixed>
     */
    public static function restore(array $rules, array $rulesBeforeExclusion, array $excludedAttributes, array $data, ?ConditionClosureResults $closureResults = null): array
    {
        if ($rulesBeforeExclusion === []) {
            return $rules;
        }

        $excluded = array_intersect_key($rulesBeforeExclusion, array_flip($excludedAttributes));
        $explode = static fn (): mixed => (new ValidationRuleParser($data))
            ->explode(ValidationRuleParser::filterConditionalRules($excluded, $data))
            ->rules;
        $excluded = $closureResults instanceof ConditionClosureResults ? $closureResults->runWith($explode) : $explode();
        $excluded = \is_array($excluded) ? $excluded : [];

        $ordered = [];

        foreach (array_keys($rulesBeforeExclusion) as $attribute) {
            if (\array_key_exists($attribute, $rules)) {
                $ordered[$attribute] = $rules[$attribute];
            } elseif (\array_key_exists($attribute, $excluded)) {
                $ordered[$attribute] = $excluded[$attribute];
            }
        }

        // A rule added after the validator was made comes last, as in Laravel.
        return $ordered + $rules;
    }
}
