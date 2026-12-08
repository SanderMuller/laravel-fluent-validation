<?php declare(strict_types=1);

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;

/**
 * Laravel runs a rule of `Validator::extendImplicit()` on an absent field. The
 * package builds its own validators from a validator of the factory, so they
 * must take the factory's list of implicit rules too.
 */
final class ImplicitExtensionHookRequest extends FormRequest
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
 * The errors of the rules on the data through the entry point.
 *
 * @param  Closure(): array<string, mixed>  $makeRules
 * @param  array<string, mixed>  $data
 * @return array<array-key, mixed>
 */
function implicitExtensionErrors(string $entryPoint, Closure $makeRules, array $data): array
{
    $rules = $makeRules();
    ImplicitExtensionHookRequest::$testRules = $rules;

    try {
        match ($entryPoint) {
            'form request' => createFormRequest($rules, $data)->validateResolved(),
            'form request with a hook' => bootFormRequest(new ImplicitExtensionHookRequest(), $data)->validateResolved(),
            'rule set' => RuleSet::from($rules)->validate($data),
            default => throw new InvalidArgumentException($entryPoint),
        };
    } catch (ValidationException $validationException) {
        return $validationException->errors();
    }

    return [];
}

it('runs a custom implicit rule on an absent field like Laravel', function (Closure $rules, string $entryPoint): void {
    Validator::extendImplicit('always_fails', static fn (): bool => false, 'The :attribute always fails.');

    $native = Validator::make(['name' => 'x', 'items' => [['name' => 'x']]], [
        'name' => ['required', 'string'],
        'note' => ['always_fails'],
        'items' => ['required', 'array'],
        'items.*.name' => ['required', 'string'],
        'items.*.note' => ['always_fails'],
    ])->errors()->toArray();

    expect($native)->toBe(['note' => ['The note always fails.'], 'items.0.note' => ['The items.0.note always fails.']])
        ->and(implicitExtensionErrors($entryPoint, $rules, ['name' => 'x', 'items' => [['name' => 'x']]]))->toBe($native);
})->with([
    'string rules' => [static fn (): array => [
        'name' => 'required|string',
        'note' => 'always_fails',
        'items' => 'required|array',
        'items.*.name' => 'required|string',
        'items.*.note' => 'always_fails',
    ]],
    'each()' => [static fn (): array => [
        'name' => FluentRule::string()->required(),
        'note' => FluentRule::field()->rule('always_fails'),
        'items' => FluentRule::array()->required()->each([
            'name' => FluentRule::string()->required(),
            'note' => FluentRule::field()->rule('always_fails'),
        ]),
    ]],
])->with(['form request', 'form request with a hook', 'rule set']);
