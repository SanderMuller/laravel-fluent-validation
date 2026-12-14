<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Validator;

/**
 * Records the attributes that are still in the rules of Laravel's loop when
 * the loop reaches the field of this rule. Put it on a field after the
 * others: a fast-checked attribute has left those rules by then. It reads
 * the validator's own property, because getRules() gives a rule the rules
 * that Laravel holds. As a validator-aware rule, it also keeps a form
 * request from validating in RuleSet first.
 */
final class RemainingRulesProbe implements ValidationRule, ValidatorAwareRule
{
    /** @var list<string> */
    public static array $seen = [];

    private ?Validator $validator = null;

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $rules = $this->validator instanceof Validator ? (fn (): array => $this->rules)->call($this->validator) : [];

        self::$seen = array_map(strval(...), array_keys($rules));
    }
}
