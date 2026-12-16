<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The full path of the wildcard item under validation, such as `items.0`, for
 * the fast checks that run a custom rule. A check gets only the item. Without
 * a parent, the fields are top-level fields.
 *
 * @internal Implementation detail of `ItemRulePlan`, `ItemValidator`, `TopLevelValidation` and `CustomRuleFastCheck`.
 */
final class ItemPath
{
    public string $parent = '';

    public int|string $index = '';

    /**
     * @param  CustomRuleRuns  $runs  gets the runs of the custom rules
     */
    public function __construct(private readonly bool $isScalar = false, private readonly CustomRuleRuns $runs = new CustomRuleRuns()) {}

    /** The full path of a field of the item, or of the item itself when it is a scalar. */
    public function of(string $field): string
    {
        if ($this->parent === '') {
            return $field;
        }

        $item = $this->parent . '.' . $this->index;

        return $this->isScalar ? $item : $item . '.' . $field;
    }

    /** Does a value pass a custom rule? The rule runs once for a field of the item. */
    public function passes(Closure|ValidationRule $rule, string $field, mixed $value): bool
    {
        return $this->runs->messages($rule, $this->of($field), $value) === [];
    }
}
