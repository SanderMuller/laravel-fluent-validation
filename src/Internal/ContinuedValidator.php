<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\MessageBag;
use SanderMuller\FluentValidation\OptimizedValidator;

/**
 * Takes over a validation of the engine of `RuleSet` that needs the validator
 * of the expanded rules after all, see {@see ErrorOutsideItem}. It takes the
 * results of the rules without a wildcard, and the errors of the custom rules
 * that ran on the items, so no custom rule runs twice for a field. When code
 * runs the validator again, all rules run.
 *
 * @internal Implementation detail of `FullPathValidator`.
 */
final class ContinuedValidator extends OptimizedValidator
{
    private ?TopLevelResult $topLevel = null;

    private ?CustomRuleRuns $runs = null;

    /** @var array<string, true> the attributes whose result the validator takes */
    private array $validatedAttributes = [];

    private bool $tookResult = false;

    public function continueFrom(TopLevelResult $topLevel, CustomRuleRuns $runs): static
    {
        $this->topLevel = $topLevel;
        $this->validatedAttributes = array_fill_keys(str_replace('\.', '.', array_map(strval(...), array_keys($topLevel->rules))), true);
        $this->runs = $runs;

        return $this;
    }

    public function passes(): bool
    {
        try {
            return parent::passes();
        } finally {
            $this->topLevel = null;
            $this->runs = null;
        }
    }

    /**
     * Laravel's loop starts with the rules without a wildcard. The first one
     * that it reaches gives the result of all of them.
     *
     * @param  string  $attribute
     * @param  string  $rule
     */
    protected function validateAttribute($attribute, $rule): void
    {
        $topLevel = $this->topLevel;

        if (! $topLevel instanceof TopLevelResult || ! isset($this->validatedAttributes[$this->replacePlaceholderInString((string) $attribute)])) {
            parent::validateAttribute($attribute, $rule);

            return;
        }

        if (! $this->tookResult) {
            $this->tookResult = true;
            $this->messages = new MessageBag($topLevel->errors);
            $this->failedRules = $topLevel->failed;
        }

        if (in_array($attribute, $topLevel->excluded, true)) {
            $this->excludeAttribute($attribute);
        }
    }

    /**
     * Laravel calls this right before it runs a rule, with the parsed rule. A
     * custom rule that ran on the attribute gives its errors here, and
     * Laravel does not run it.
     *
     * @param  object|string  $rule
     * @param  string  $attribute
     * @param  mixed  $value
     */
    protected function isValidatable($rule, $attribute, $value): bool
    {
        if (! parent::isValidatable($rule, $attribute, $value)) {
            return false;
        }

        $kept = is_object($rule) ? $this->runs?->kept($rule, $this->replacePlaceholderInString($attribute)) : null;

        if ($kept === null) {
            return true;
        }

        $this->validateUsingCustomRule($attribute, $value, $kept);

        return false;
    }
}
