<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentRules;

/**
 * A validator of a custom `Validator::resolver()` can declare its own rules
 * as methods. The form request must validate with that validator, as Laravel
 * does: a validator of the package does not have those methods.
 */
final class UpperRuleValidator extends BaseValidator
{
    public function validateUpper(string $attribute, mixed $value): bool
    {
        return is_string($value) && strtoupper($value) === $value;
    }
}

final class CustomResolverMessagesRequest extends FormRequest
{
    use HasFluentRules;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => FluentRule::string()->label('Product code')->required()->min(5)->rule('upper'),
            'items' => FluentRule::array()->required()->each([
                'code' => FluentRule::string()->required()->min(5)->rule('upper'),
            ]),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.upper' => 'Use capitals.'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['items.*.code' => 'item code'];
    }
}

/**
 * @param  Closure(): array<string, mixed>  $makeRules
 * @param  array<array-key, mixed>  $data
 * @return array{0: mixed, 1: array<array-key, mixed>, 2: array<array-key, mixed>}
 */
function customResolverRequest(Closure $makeRules, array $data): array
{
    return validateCustomResolverRequest(createFormRequest($makeRules(), $data));
}

/** @return array{0: mixed, 1: array<array-key, mixed>, 2: array<array-key, mixed>} */
function validateCustomResolverRequest(FormRequest $request): array
{
    try {
        $request->validateResolved();
    } catch (ValidationException $validationException) {
        return [(fn () => $this->validator)->call($request), $validationException->errors(), []];
    }

    return [(fn () => $this->validator)->call($request), [], $request->validated()];
}

/** @return array<string, array{0: Closure(): array<string, mixed>, 1: array<string, mixed>}> */
function customResolverRuleSets(): array
{
    return [
        'string rules' => [static fn (): array => [
            'name' => 'required|string',
            'code' => 'required|upper',
            'items' => 'required|array',
            'items.*.name' => 'required|string',
            'items.*.code' => 'required|upper',
        ], [
            'name' => ['required', 'string'],
            'code' => ['required', 'upper'],
            'items' => ['required', 'array'],
            'items.*.name' => ['required', 'string'],
            'items.*.code' => ['required', 'upper'],
        ]],
        'each()' => [static fn (): array => [
            'name' => FluentRule::string()->required(),
            'code' => FluentRule::string()->required()->rule('upper'),
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required(),
                'code' => FluentRule::string()->required()->rule('upper'),
            ]),
        ], [
            'name' => ['required', 'string'],
            'code' => ['required', 'string', 'upper'],
            'items' => ['required', 'array'],
            'items.*.name' => ['required', 'string'],
            'items.*.code' => ['required', 'string', 'upper'],
        ]],
    ];
}

beforeEach(function (): void {
    Validator::resolver(static fn (Translator $translator, array $data, array $rules, array $messages, array $attributes): BaseValidator => new UpperRuleValidator($translator, $data, $rules, $messages, $attributes));
});

it('validates a form request with the validator of a custom resolver like Laravel', function (Closure $rules, array $nativeRules, string $code): void {
    $data = ['name' => 'x', 'code' => $code, 'items' => [['name' => 'x', 'code' => $code]]];
    $native = Validator::make($data, $nativeRules);

    [$validator, $errors, $validated] = customResolverRequest($rules, $data);

    expect($native->fails())->toBe($code === 'abc')
        ->and($validator)->toBeInstanceOf(UpperRuleValidator::class)
        ->and($errors)->toBe($native->errors()->toArray())
        ->and($validated)->toBe($native->fails() ? [] : $native->validated());
})->with(customResolverRuleSets())->with([
    'passing' => ['ABC'],
    'failing' => ['abc'],
]);

it('excludes a field of a form request with the validator of a custom resolver like Laravel', function (): void {
    $rules = [
        'type' => ['required', 'string'],
        'code' => ['exclude_unless:type,a', 'required', 'upper'],
        'items' => ['required', 'array'],
        'items.*.code' => ['exclude_unless:type,a', 'required', 'upper'],
    ];
    $data = ['type' => 'b', 'code' => 'abc', 'items' => [['code' => 'abc']]];

    [$validator, $errors, $validated] = customResolverRequest(static fn (): array => $rules, $data);

    expect($validator)->toBeInstanceOf(UpperRuleValidator::class)
        ->and($errors)
        ->toBeEmpty()
        ->and($validated)->toBe(Validator::make($data, $rules)->validated());
});

it('resolves the item references of a form request with the validator of a custom resolver like Laravel', function (array $data, array $nativeErrors): void {
    $rules = [
        'items' => ['required', 'array'],
        'items.*.type' => ['required', 'string'],
        'items.*.code' => ['exclude_unless:items.*.type,a', 'required_if:items.*.type,a', 'upper'],
        'items.*.ref' => ['distinct'],
    ];
    $native = Validator::make($data, $rules);

    [$validator, $errors, $validated] = customResolverRequest(static fn (): array => $rules, $data);

    expect($native->errors()->keys())->toBe($nativeErrors)
        ->and($validator)->toBeInstanceOf(UpperRuleValidator::class)
        ->and($errors)->toBe($native->errors()->toArray())
        ->and($validated)->toBe($native->fails() ? [] : $native->validated());
})->with([
    'failing' => [['items' => [['type' => 'a', 'ref' => 1], ['type' => 'b', 'code' => 'abc', 'ref' => 1]]], ['items.0.code', 'items.0.ref', 'items.1.ref']],
    'passing' => [['items' => [['type' => 'a', 'code' => 'ABC', 'ref' => 1], ['type' => 'b', 'code' => 'abc', 'ref' => 2]]], []],
]);

it('uses the messages, attributes and labels of a form request with the validator of a custom resolver like Laravel', function (): void {
    $data = ['code' => 'abc', 'items' => [['code' => 'abc']]];
    $native = Validator::make($data, [
        'code' => ['required', 'string', 'min:5', 'upper'],
        'items' => ['required', 'array'],
        'items.*.code' => ['required', 'string', 'min:5', 'upper'],
    ], ['code.upper' => 'Use capitals.'], ['code' => 'Product code', 'items.*.code' => 'item code']);

    [$validator, $errors] = validateCustomResolverRequest(bootFormRequest(new CustomResolverMessagesRequest(), $data));

    expect($native->errors()->get('code'))->toContain('Use capitals.', 'The Product code field must be at least 5 characters.')
        ->and($native->errors()->first('items.0.code'))->toBe('The item code field must be at least 5 characters.')
        ->and($validator)->toBeInstanceOf(UpperRuleValidator::class)
        ->and($errors)->toBe($native->errors()->toArray());
});

it('stops on the first failure of a form request with the validator of a custom resolver like Laravel', function (): void {
    $rules = ['name' => ['required', 'string'], 'code' => ['required', 'upper']];
    $request = createFormRequest($rules, []);
    (fn () => $this->stopOnFirstFailure = true)->call($request);

    [$validator, $errors] = validateCustomResolverRequest($request);

    expect($validator)->toBeInstanceOf(UpperRuleValidator::class)
        ->and($errors)->toBe(Validator::make([], $rules)->stopOnFirstFailure()->errors()->toArray())
        ->and($errors)->toHaveCount(1);
});

it('validates only the requested fields of a precognitive form request with the validator of a custom resolver', function (): void {
    $request = createFormRequest(['name' => ['required', 'min:2'], 'code' => ['required', 'upper']], ['name' => 'J', 'code' => 'abc']);
    $request->attributes->set('precognitive', true);
    $request->headers->set('Precognition-Validate-Only', 'name');

    [$validator, $errors] = validateCustomResolverRequest($request);

    expect($validator)->toBeInstanceOf(UpperRuleValidator::class)
        ->and(array_keys($errors))->toBe(['name']);
});
