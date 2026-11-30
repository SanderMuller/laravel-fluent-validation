<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Illuminate\Validation\Validator;

/**
 * Adds the after hook through withValidator().
 */
final class WithValidatorAfterHookFluentFormRequest extends AfterHookFluentFormRequest
{
    public function withValidator(Validator $validator): void
    {
        $validator->after(fn () => $this->recordInHook());
    }
}
