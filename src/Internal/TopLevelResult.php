<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * The result of the rules without a wildcard, see {@see TopLevelValidation}.
 *
 * @internal Implementation detail of `RuleSet` and `EnginePass`.
 */
final readonly class TopLevelResult
{
    /**
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<string, mixed>  $validated  empty when a rule failed
     * @param  array<string, list<string>>  $errors
     * @param  array<array-key, mixed>  $failed  the failed rules, as Laravel's validator keeps them
     * @param  list<string>  $excluded  the attributes an exclude rule removed
     * @param  array<array-key, mixed>|null  $changedData  the data of Laravel's validator, when a custom rule changed it
     */
    public function __construct(
        public array $rules,
        public array $validated,
        public array $errors = [],
        public array $failed = [],
        public array $excluded = [],
        public ?array $changedData = null,
    ) {}

    /**
     * Did a custom rule put an error on a field of one of the lists? Laravel
     * then skips rules of that field, such as the rules after `bail`.
     *
     * @param  list<string>  $lists
     */
    public function hasErrorIn(array $lists): bool
    {
        // PHP stores a field such as '1' as an integer.
        foreach (array_map(strval(...), array_keys(array_diff_key($this->errors, $this->rules))) as $field) {
            foreach ($lists as $list) {
                if (str_starts_with($field, $list . '.')) {
                    return true;
                }
            }
        }

        return false;
    }
}
