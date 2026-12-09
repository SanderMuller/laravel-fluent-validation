<?php declare(strict_types=1);

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\MemoizingValidator;

/**
 * A form request whose rules have no fast check, and that a hook keeps off the
 * path in RuleSet first, validates with a MemoizingValidator.
 */
final class PlainFallbackRequest extends FormRequest
{
    use HasFluentRules;

    /** @var array<string, mixed> */
    public static array $testRules = [];

    /** @var array<string, string> */
    public static array $testMessages = [];

    /** @var array<string, string> */
    public static array $testAttributes = [];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::$testRules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::$testMessages;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::$testAttributes;
    }

    public function withValidator(BaseValidator $validator): void {}
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<array-key, mixed>  $data
 * @param  array<string, string>  $messages
 * @param  array<string, string>  $attributes
 * @param  (Closure(FormRequest): void)|null  $prepare
 * @return array{0: mixed, 1: array<array-key, mixed>}
 */
function plainFallbackValidate(array $rules, array $data, array $messages = [], array $attributes = [], ?Closure $prepare = null): array
{
    PlainFallbackRequest::$testRules = $rules;
    PlainFallbackRequest::$testMessages = $messages;
    PlainFallbackRequest::$testAttributes = $attributes;
    $request = bootFormRequest(new PlainFallbackRequest(), $data);

    if ($prepare instanceof Closure) {
        $prepare($request);
    }

    try {
        $request->validateResolved();
        $errors = [];
    } catch (ValidationException $validationException) {
        $errors = $validationException->errors();
    }

    return [(fn () => $this->validator)->call($request), $errors];
}

it('validates rules without a fast check with a memoizing validator', function (array $data): void {
    $check = static function (string $attribute, mixed $value, Closure $fail): void {};
    $rules = [
        'name' => ['required', 'string', 'min:2', $check],
        'email' => ['required', 'email', $check],
    ];

    [$validator, $errors] = plainFallbackValidate($rules, $data);

    expect($validator)->toBeInstanceOf(MemoizingValidator::class)
        ->and($errors)->toBe(Validator::make($data, $rules)->errors()->toArray());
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

it('uses the messages, attributes and labels of the form request with the memoizing validator like Laravel', function (): void {
    $check = static function (string $attribute, mixed $value, Closure $fail): void {};
    $data = ['name' => 'J', 'items' => [['code' => 'a']]];
    $messages = ['name.min' => 'Too short.'];
    $attributes = ['items.*.code' => 'item code'];
    $native = Validator::make($data, [
        'name' => ['required', 'string', 'min:2', $check],
        'items' => ['required', 'array', $check],
        'items.*.code' => ['required', 'string', 'min:2', $check],
        'title' => ['required', 'string', $check],
    ], $messages, ['title' => 'Page title'] + $attributes);

    [$validator, $errors] = plainFallbackValidate([
        'name' => ['required', 'string', 'min:2', $check],
        'items' => ['required', 'array', $check],
        'items.*.code' => ['required', 'string', 'min:2', $check],
        'title' => FluentRule::string()->label('Page title')->required()->rule($check),
    ], $data, $messages, $attributes);

    expect($native->errors()->all())->toBe(['Too short.', 'The Page title field is required.', 'The item code field must be at least 2 characters.'])
        ->and($validator)->toBeInstanceOf(MemoizingValidator::class)
        ->and($errors)->toBe($native->errors()->toArray());
});

it('validates only the requested fields of a precognitive form request with the memoizing validator', function (): void {
    $check = static function (string $attribute, mixed $value, Closure $fail): void {};
    $rules = [
        'name' => ['required', 'string', 'min:2', $check],
        'email' => ['required', 'email', $check],
    ];

    [$validator, $errors] = plainFallbackValidate($rules, ['name' => 'J', 'email' => 'jane'], prepare: static function (FormRequest $request): void {
        $request->attributes->set('precognitive', true);
        $request->headers->set('Precognition-Validate-Only', 'name');
    });

    expect($validator)->toBeInstanceOf(MemoizingValidator::class)
        ->and(array_keys($errors))->toBe(['name']);
});
