<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\InvokableValidationRule;

/**
 * Runs a custom rule object on a field of a wildcard item with the full path
 * of the field, such as `items.0.end`. The item's validator knows only `end`.
 * When a fast check already ran the rule on the field, it gives the errors
 * of that run instead, once.
 *
 * @internal Implementation detail of `MemoizingValidator` and `TopLevelValidation`.
 *
 * @phpstan-import-type RuleErrors from ItemPath
 */
final class ItemFieldRule extends InvokableValidationRule
{
    /**
     * @param  string  $path  the full path of the field
     * @param  RuleErrors|null  $errors  {@see ItemPath::errors()}
     */
    public function __construct(InvokableValidationRule $rule, private readonly string $path, private ?array $errors = null)
    {
        parent::__construct($rule->invokable());
    }

    /**
     * @param  string  $attribute
     * @param  mixed  $value
     */
    public function passes($attribute, $value): bool
    {
        if ($this->errors === null) {
            return parent::passes($this->path, $value);
        }

        $this->failed = $this->errors !== [];

        foreach ($this->errors as [$key, $message]) {
            if ($key === null) {
                $this->messages[] = $message->toString();
            } else {
                $this->messages[$key] = $message->toString();
            }
        }

        $this->errors = null;

        return ! $this->failed;
    }
}
