<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;

/**
 * The rules of {@see ExplicitKeyInExcludedItemFluentFormRequest}, read in an
 * after hook. Laravel excludes an item in its own loop, so the rule below
 * that item must stay out of validated() in the hook.
 */
final class ExcludedItemAfterHookFluentFormRequest extends FluentFormRequest
{
    /** @var array<array-key, mixed>|null */
    public ?array $safeInHook = null;

    /** @var array<array-key, mixed>|null */
    public ?array $validatedInHook = null;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ExplicitKeyInExcludedItemFluentFormRequest::fluentRules();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (): void {
            $this->safeInHook = $this->safe()->all();
            $this->validatedInHook = $this->validated();
        });
    }
}
