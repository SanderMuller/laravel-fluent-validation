<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Validation\Rule;
use Stringable;

/**
 * A rule class with Laravel's older contract, which applications still use.
 */
final class OlderRule implements Rule, Stringable // @phpstan-ignore class.implementsDeprecatedInterface (tests the deprecated interface)
{
    private string $attribute = '';

    /** @param  Closure(string): bool  $accepts */
    public function __construct(private readonly Closure $accepts) {}

    /** A rule that the value can pass, so a lost object shows. */
    public function __toString(): string
    {
        return 'string';
    }

    public function passes($attribute, $value): bool
    {
        $this->attribute = $attribute;

        return ($this->accepts)($attribute);
    }

    /** @return list<string> */
    public function message(): array
    {
        return ["{$this->attribute} is not allowed.", 'Not :attribute.'];
    }
}
