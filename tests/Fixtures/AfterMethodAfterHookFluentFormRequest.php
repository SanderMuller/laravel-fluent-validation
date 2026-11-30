<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

/**
 * Adds the after hook through the after() method of the form request.
 */
final class AfterMethodAfterHookFluentFormRequest extends AfterHookFluentFormRequest
{
    /** @return list<callable> */
    public function after(): array
    {
        return [$this->recordInHook(...)];
    }
}
