<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\InvokableValidationRule;

/**
 * Runs a custom rule object on a field of a wildcard item with the full path
 * of the field, such as `items.0.end`. The item's validator knows only `end`.
 *
 * @internal Implementation detail of `MemoizingValidator`.
 */
final class ItemFieldRule extends InvokableValidationRule
{
    /** @param  string  $path  the full path of the field */
    public function __construct(InvokableValidationRule $rule, private readonly string $path)
    {
        parent::__construct($rule->invokable());
    }

    /**
     * @param  string  $attribute
     * @param  mixed  $value
     */
    public function passes($attribute, $value): bool
    {
        return parent::passes($this->path, $value);
    }
}
