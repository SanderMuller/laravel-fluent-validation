<?php declare(strict_types=1);

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\MemoizingValidator;

/**
 * A form request whose rules have no fast check, and that a hook keeps off the
 * path in RuleSet first, validates with the plain fallback validator.
 */
final class PlainFallbackRequest extends FormRequest
{
    use HasFluentRules;

    /** @var array<string, mixed> */
    public static array $testRules = [];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::$testRules;
    }

    public function withValidator(BaseValidator $validator): void {}
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<array-key, mixed>  $data
 * @return array{0: mixed, 1: array<array-key, mixed>}
 */
function plainFallbackValidate(array $rules, array $data): array
{
    PlainFallbackRequest::$testRules = $rules;
    $request = bootFormRequest(new PlainFallbackRequest(), $data);

    try {
        $request->validateResolved();
        $errors = [];
    } catch (ValidationException $validationException) {
        $errors = $validationException->errors();
    }

    return [(fn () => $this->validator)->call($request), $errors];
}

/** @return array<string, mixed> */
function plainFallbackRules(): array
{
    $check = static function (string $attribute, mixed $value, Closure $fail): void {};

    return [
        'name' => ['required', 'string', 'min:2', $check],
        'email' => ['required', 'email', $check],
    ];
}

it('validates rules without a fast check with a memoizing validator', function (array $data): void {
    [$validator, $errors] = plainFallbackValidate(plainFallbackRules(), $data);

    expect($validator)->toBeInstanceOf(MemoizingValidator::class)
        ->and($errors)->toBe(Validator::make($data, plainFallbackRules())->errors()->toArray());
})->with([
    'passing' => [['name' => 'Jane', 'email' => 'jane@example.com']],
    'failing' => [['name' => 'J', 'email' => 'jane']],
]);

it('runs a custom implicit rule on an absent field with the memoizing validator', function (): void {
    Validator::extendImplicit('always_fails', static fn (): bool => false, 'The :attribute always fails.');

    [$validator, $errors] = plainFallbackValidate(['note' => 'always_fails'], []);

    expect($validator)->toBeInstanceOf(MemoizingValidator::class)
        ->and($errors)->toBe(['note' => ['The note always fails.']]);
});
