<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

final class AfterMethodAfterHookFluentFormRequest extends AfterHookFluentFormRequest
{
    /** @return list<callable> */
    public function after(): array
    {
        return [$this->recordInHook(...)];
    }
}
