<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use SanderMuller\FluentValidation\MemoizingValidator;

/**
 * The rules that code in Laravel's loop reads through the optimized
 * validator, which takes fast-checked and excluded attributes out of that
 * loop. The validator keeps every rule until its loop ends, see
 * {@see MemoizingValidator::removeAttribute()}.
 *
 * @internal Implementation detail of `OptimizedValidator`.
 */
final class LoopRules
{
    /** @var array<array-key, mixed>|null */
    private ?array $rules = null;

    /**
     * @param  array<array-key, mixed>  $rulesBeforeFastChecks
     * @param  array<string, mixed>  $rulesBeforeExclusion
     * @param  list<string>  $excludedAttributes  the attributes an exclude rule removed before the loop
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(
        private readonly array $rulesBeforeFastChecks,
        private readonly array $rulesBeforeExclusion,
        private readonly array $excludedAttributes,
        private readonly array $data,
        private readonly ?ConditionClosureResults $closureResults,
    ) {}

    /**
     * @return array<array-key, mixed>
     */
    public function read(): array
    {
        return $this->rules ??= ExcludedRules::restore($this->rulesBeforeFastChecks, $this->rulesBeforeExclusion, $this->excludedAttributes, $this->data, $this->closureResults);
    }
}
