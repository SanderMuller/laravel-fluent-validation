<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\InvokableValidationRule;

/**
 * Runs a custom rule object on a field of a wildcard item with the full path
 * of the field, such as `items.0.end`. The item's validator knows only `end`.
 * When the rule already ran on the field, it gives the errors of that run
 * instead. When code runs the validator again, the rule runs again.
 *
 * @internal Implementation detail of `CustomRuleRuns`.
 */
final class ItemFieldRule extends InvokableValidationRule
{
    /**
     * @param  string  $path  the full path of the field
     * @param  CustomRuleRuns|null  $runs  null after the first run
     */
    public function __construct(InvokableValidationRule $rule, private readonly string $path, private ?CustomRuleRuns $runs)
    {
        parent::__construct($rule->invokable());
    }

    /**
     * @param  string  $attribute
     * @param  mixed  $value
     */
    public function passes($attribute, $value): bool
    {
        if (! $this->runs instanceof CustomRuleRuns) {
            return parent::passes($this->path, $value);
        }

        $this->messages = $this->runs->messages($this->invokable, $this->path, $value);
        $this->failed = $this->messages !== [];
        $this->runs = null;

        return ! $this->failed;
    }
}
