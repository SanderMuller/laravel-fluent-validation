<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

/**
 * An extension and a replacer that Laravel makes from a class name.
 */
final class ClassBasedExtension
{
    public function validate(string $attribute, mixed $value): bool
    {
        return $value === 'accepted';
    }

    public function replace(string $message): string
    {
        return $message . ' (replaced)';
    }
}
