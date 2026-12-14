<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Validator;

/**
 * Records the attributes that are still in the rules when Laravel's loop
 * reaches the field of this rule. Put it on a field after the others: a
 * fast-checked attribute has left the rules by then. As a validator-aware
 * rule, it also keeps a form request from validating in RuleSet first.
 *
 * Reading the rules gives the excluded rules back to the validator, which
 * then keeps the excluded data. Without `$record`, the probe reads nothing.
 */
final class RemainingRulesProbe implements ValidationRule, ValidatorAwareRule
{
    /** @var list<string> */
    public static array $seen = [];

    private ?Validator $validator = null;

    public function __construct(private readonly bool $record = true) {}

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->record) {
            return;
        }

        self::$seen = array_map(strval(...), array_keys($this->validator?->getRules() ?? []));
    }
}
