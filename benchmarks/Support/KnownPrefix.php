<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks\Support;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A custom rule as an application writes it. */
final readonly class KnownPrefix implements ValidationRule
{
    public function __construct(private string $prefix) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! str_starts_with($value, $this->prefix)) {
            $fail('The :attribute must start with a known prefix.');
        }
    }
}
