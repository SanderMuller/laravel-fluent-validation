<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Illuminate\Validation\Validator;

final class WithValidatorAfterHookFluentFormRequest extends AfterHookFluentFormRequest
{
    public function withValidator(Validator $validator): void
    {
        $validator->after(fn () => $this->recordInHook());
    }
}
