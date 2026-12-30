<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Accepts each code once, as a rule that uses up a token does. A second run
 * on the same value fails.
 */
final class OneTimeCode implements ValidationRule
{
    /** @var array<array-key, true> */
    private array $used = [];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $code = \is_scalar($value) ? (string) $value : '';

        if (isset($this->used[$code])) {
            $fail("The code {$code} in :attribute is already used.");
        }

        $this->used[$code] = true;
    }
}
