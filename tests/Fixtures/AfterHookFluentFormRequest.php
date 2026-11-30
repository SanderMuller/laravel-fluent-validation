<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;
use SanderMuller\FluentValidation\FluentSchema;
use SanderMuller\FluentValidation\HasFluentRules;

/**
 * A form request that reads safe() and validated() in an after hook. It has
 * flat and array fields that pass a fast check, a wildcard item field, and a
 * field that an exclude rule drops. A subclass adds the hook.
 */
abstract class AfterHookFluentFormRequest extends FormRequest
{
    use HasFluentRules;

    /** @var array<array-key, mixed>|null */
    public ?array $safeInHook = null;

    /** @var array<array-key, mixed>|null */
    public ?array $validatedInHook = null;

    /** @return array<string, mixed> */
    public function schema(FluentSchema $rules): array
    {
        return [
            'interactions' => $rules->array()->max(400)->each($rules->field()->filled()),
            'questions' => $rules->array()->max(400)->each($rules->field()->filled()),
            'items' => $rules->array()->each([
                'n' => $rules->integer()->required(),
            ]),
            'timeShift' => $rules->numeric()->nullable(),
            'note' => $rules->string()->excludeIf('mode', 'skip'),
            'mode' => $rules->string()->nullable(),
            'translate_content' => $rules->boolean()->nullable(),
        ];
    }

    protected function recordInHook(): void
    {
        $this->safeInHook = $this->safe()->all();
        $this->validatedInHook = $this->validated();
    }
}
