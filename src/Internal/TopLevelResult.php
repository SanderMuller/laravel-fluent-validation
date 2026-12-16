<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * The result of the rules without a wildcard, see {@see TopLevelValidation}.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final readonly class TopLevelResult
{
    /**
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<string, mixed>  $validated  empty when a rule failed
     * @param  array<string, list<string>>  $errors
     * @param  array<array-key, mixed>  $failed  the failed rules, as Laravel's validator keeps them
     * @param  list<string>  $excluded  the attributes an exclude rule removed
     */
    public function __construct(
        public array $rules,
        public array $validated,
        public array $errors = [],
        public array $failed = [],
        public array $excluded = [],
    ) {}
}
