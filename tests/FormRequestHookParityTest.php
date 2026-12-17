<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Exceptions\MathException;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;

// =========================================================================
// A withValidator() or after() method of a form request gets the validator.
// RuleSet's engine validates such a request first, so the validator must
// give and take the same as Laravel's validator does in the hook.
// =========================================================================

final class HookedRequests
{
    /** @var array<string, mixed> */
    public static array $rules = [];

    /** @var (Closure(Validator): mixed)|null */
    public static ?Closure $withValidator = null;

    /** @var (Closure(Validator): mixed)|null */
    public static ?Closure $after = null;

    /** What the hook returned. */
    public static mixed $seen = null;

    /** @var list<string> the attributes that the custom rule ran on */
    public static array $runs = [];
}

trait HasTestHooks
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return HookedRequests::$rules;
    }

    public function withValidator(Validator $validator): void
    {
        if (HookedRequests::$withValidator instanceof Closure) {
            HookedRequests::$seen = (HookedRequests::$withValidator)($validator);
        }
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [static function (Validator $validator): void {
            if (HookedRequests::$after instanceof Closure) {
                HookedRequests::$seen = (HookedRequests::$after)($validator);
            }
        }];
    }
}

final class NativeHookedRequest extends FormRequest
{
    use HasTestHooks;
}

final class FluentHookedRequest extends FluentFormRequest
{
    use HasTestHooks;
}

final class HookedCustomRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        HookedRequests::$runs[] = $attribute;

        if ($value === 'bad') {
            $fail('The :attribute is bad.');
        }
    }
}

/**
 * @param  class-string<FormRequest>  $class
 * @param  Closure(): array<string, mixed>  $rules  makes new rule objects for each request
 * @param  array<string, mixed>  $data
 * @param  Closure(Validator): mixed  $action
 * @return array{outcome: array<string, mixed>, seen: mixed, runs: list<string>}
 */
function hookedRequestOutcome(string $class, Closure $rules, array $data, string $hook, Closure $action): array
{
    HookedRequests::$rules = $rules();
    HookedRequests::$withValidator = $hook === 'withValidator' ? $action : null;
    HookedRequests::$after = $hook === 'after' ? $action : null;
    HookedRequests::$seen = null;
    HookedRequests::$runs = [];

    $request = bootFormRequest(new $class(), $data);

    try {
        $request->validateResolved();
        $outcome = ['validated' => $request->validated()];
    } catch (MathException $mathException) {
        $outcome = ['exception' => $mathException::class];
    } catch (ValidationException $validationException) {
        $outcome = ['errors' => $validationException->errors(), 'failed' => $validationException->validator->failed()];
    }

    return ['outcome' => $outcome, 'seen' => HookedRequests::$seen, 'runs' => HookedRequests::$runs];
}

/**
 * @param  Closure(): array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @param  Closure(Validator): mixed  $action
 */
function assertHookParity(Closure $rules, array $data, string $hook, Closure $action): void
{
    expect(hookedRequestOutcome(FluentHookedRequest::class, $rules, $data, $hook, $action))
        ->toBe(hookedRequestOutcome(NativeHookedRequest::class, $rules, $data, $hook, $action));
}

/** @return array<string, mixed> */
function hookedItemRules(): array
{
    return [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.price' => 'exclude_unless:items.*.type,a|required|numeric|max:50',
        'items.*.code' => ['required', new HookedCustomRule()],
    ];
}

/** @return array<string, array{0: array<string, mixed>}> */
function hookedItemData(): array
{
    $item = ['type' => 'a', 'price' => 10, 'code' => 'x', 'extra' => 1];

    return [
        'all items pass' => [['items' => [$item, $item]]],
        'an item has an excluded field' => [['items' => [$item, ['type' => 'b', 'price' => 'no number', 'code' => 'y']]]],
        'an item fails' => [['items' => [$item, ['type' => 'a', 'price' => 60, 'code' => 'bad']]]],
    ];
}

it('validates in RuleSet first when a hook of the request receives the validator', function (string $hook): void {
    $classes = [];
    $action = static function (Validator $validator) use (&$classes): void {
        $classes[] = $validator::class;
    };

    $result = hookedRequestOutcome(FluentHookedRequest::class, hookedItemRules(...), hookedItemData()['all items pass'][0], $hook, $action);

    expect($classes)->toBe([PrevalidatedValidator::class])
        ->and($result['outcome'])->toHaveKey('validated');
})->with(['withValidator', 'after']);

it('does not expand the wildcard rules when a hook only adds an error or reads the validated data', function (Closure $action): void {
    $count = null;

    hookedRequestOutcome(FluentHookedRequest::class, hookedItemRules(...), hookedItemData()['all items pass'][0], 'after', static function (Validator $validator) use ($action, &$count): void {
        $action($validator);
        $count = (fn (): int => count($this->rules))->call($validator);
    });

    expect($count)->toBe(0);
})->with([
    'adds an error' => [static fn (Validator $validator): MessageBag => $validator->errors()->add('items', 'No.')],
    'reads the validated data' => [static fn (Validator $validator): array => $validator->validated()],
]);

it('gives a hook what the validator of Laravel gives it', function (bool $ruleSetFirst, array $data, string $hook, Closure $action): void {
    // A closure that takes the validator keeps the request from validating in RuleSet first.
    $fullPath = ['note' => static function (string $attribute, mixed $value, Closure $fail, Validator $validator): void {}];

    assertHookParity(static fn (): array => [...hookedItemRules(), ...($ruleSetFirst ? [] : $fullPath)], stringKeyed($data), $hook, $action);
})->with(['RuleSet first' => [true], 'the full path' => [false]])->with(hookedItemData())->with(['withValidator', 'after'])->with([
    'nothing' => [static function (Validator $validator): void {}],
    'errors()' => [static fn (Validator $validator): array => $validator->errors()->toArray()],
    'an added error' => [static fn (Validator $validator): array => $validator->errors()->add('items', 'No.')->toArray()],
    'addFailure()' => [static function (Validator $validator): void {
        $validator->addFailure('items.0.price', 'Max', ['50']);
    }],
    'failed()' => [static fn (Validator $validator): array => $validator->failed()],
    'getData()' => [static fn (Validator $validator): array => $validator->getData()],
    'getValue()' => [static fn (Validator $validator): array => [$validator->getValue('items.0.price'), $validator->getValue('items.1.price')]],
    'getRules()' => [static fn (Validator $validator): array => array_map(strval(...), array_keys($validator->getRules()))],
    'hasRule()' => [static fn (Validator $validator): array => [
        $validator->hasRule('items.0.type', 'In'),
        $validator->hasRule('items.0.price', ['Numeric', 'Integer']),
        $validator->hasRule('items.1.price', 'Numeric'),
        $validator->hasRule('items.1.price', 'Integer'),
        $validator->hasRule('items.5.price', 'Numeric'),
    ]],
    'validated()' => [static function (Validator $validator): array {
        try {
            return $validator->validated();
        } catch (ValidationException $validationException) {
            return $validationException->errors();
        }
    }],
    'valid()' => [static fn (Validator $validator): array => $validator->valid()],
    'invalid()' => [static fn (Validator $validator): array => $validator->invalid()],
    'attributes()' => [static fn (Validator $validator): array => $validator->attributes()],
]);

it('counts a change that a hook makes before the validation', function (array $data, Closure $change): void {
    assertHookParity(hookedItemRules(...), stringKeyed($data), 'withValidator', static function (Validator $validator) use ($change): void {
        $change($validator);
    });
})->with(hookedItemData())->with([
    'setData()' => [static fn (Validator $validator): Validator => $validator->setData(['items' => [['type' => 'a', 'price' => 70, 'code' => 'z']]])],
    'setValue()' => [static function (Validator $validator): void {
        $validator->setValue('items.0.price', 80);
    }],
    'setRules()' => [static fn (Validator $validator): Validator => $validator->setRules(['items.*.type' => 'in:b'])],
    'sometimes()' => [static fn (Validator $validator): Validator => $validator->sometimes('items.*.price', 'max:5', static fn (): bool => true)],
    'stopOnFirstFailure()' => [static fn (Validator $validator): Validator => $validator->stopOnFirstFailure()],
    'setCustomMessages()' => [static fn (Validator $validator): Validator => $validator->setCustomMessages(['items.*.price.max' => 'Too much for :attribute.'])],
    'addCustomAttributes()' => [static fn (Validator $validator): Validator => $validator->addCustomAttributes(['items.*.price' => 'the price', 'items.*.code' => 'the code'])],
    'addImplicitExtension()' => [static function (Validator $validator): void {
        $validator->addImplicitExtension('max', static fn (): bool => true);
    }],
    'excludeUnvalidatedArrayKeys' => [static function (Validator $validator): void {
        $validator->excludeUnvalidatedArrayKeys = false;
    }],
    'an after() callback' => [static fn (Validator $validator): Validator => $validator->after(static function (Validator $validator): void {
        $validator->errors()->add('items', 'Late.');
    })],
]);

it('runs a rule of an extension that a hook adds', function (Closure $add, bool $passes): void {
    $rules = static fn (): array => ['items' => 'array', 'items.*.code' => 'string|known_code'];
    $add = static function (Validator $validator) use ($add, $passes): void {
        $add($validator, static fn (): bool => $passes);
    };

    assertHookParity($rules, ['items' => [['code' => 'x']]], 'withValidator', $add);
})->with([
    'addExtension()' => [static function (Validator $validator, Closure $extension): void {
        $validator->addExtension('known_code', $extension);
    }],
    'the public property' => [static function (Validator $validator, Closure $extension): void {
        $validator->extensions['known_code'] = $extension;
    }],
])->with(['the rule passes' => [true], 'the rule fails' => [false]]);

it('leaves the keys without a rule in validated() when an after hook asks for them', function (array $data): void {
    assertHookParity(hookedItemRules(...), stringKeyed($data), 'after', static function (Validator $validator): void {
        $validator->excludeUnvalidatedArrayKeys = false;
    });
})->with(array_slice(hookedItemData(), 0, 2));

it('calls the exponent check of a hook', function (array $rules, array $data): void {
    $check = static function (Validator $validator): void {
        $validator->ensureExponentWithinAllowedRangeUsing(static fn (int $scale): bool => $scale <= 2);
    };

    assertHookParity(static fn (): array => stringKeyed($rules), stringKeyed($data), 'withValidator', $check);
})->with([
    'an exponent out of range' => [['items' => 'array', 'items.*.size' => 'numeric|max:5000000'], ['items' => [['size' => '1e5'], ['size' => '1e1'], ['size' => '3']]]],
    'an exponent in range' => [['items' => 'array', 'items.*.size' => 'numeric|max:5000000'], ['items' => [['size' => '1e2'], ['size' => '3']]]],
    'a field without a wildcard' => [['size' => 'numeric|max:5000000'], ['size' => '1e5']],
    'a compared value' => [['items' => 'array', 'items.*.size' => 'numeric|gt:items.*.low', 'items.*.low' => 'numeric'], ['items' => [['size' => '2000000', 'low' => '1e5'], ['size' => '3', 'low' => '1e0']]]],
    'a field after an exclude rule' => [['items' => 'array', 'items.*.type' => 'string', 'items.*.size' => 'exclude_unless:items.*.type,a|numeric|max:5000000'], ['items' => [['type' => 'a', 'size' => '1e5'], ['type' => 'b', 'size' => '1e5']]]],
]);

it('calls the exponent check that code gives to a FluentValidator', function (array $data): void {
    $rules = ['size' => 'numeric|max:5000000', 'items' => 'array', 'items.*.size' => 'numeric|max:5000000'];
    $check = static fn (int $scale): bool => $scale <= 2;
    $fluent = new class (stringKeyed($data), $rules) extends FluentValidator {};

    expect($fluent->ensureExponentWithinAllowedRangeUsing($check)->errors()->toArray())
        ->toBe(validator($data, $rules)->ensureExponentWithinAllowedRangeUsing($check)->errors()->toArray());
})->with([
    'out of range' => [['size' => '1e5', 'items' => [['size' => '1e5'], ['size' => '1']]]],
    'in range' => [['size' => '1e2', 'items' => [['size' => '1e1']]]],
]);

it('tells which rules a FluentValidator has for a field that an exclude rule removes', function (): void {
    $data = ['items' => [['type' => 'b', 'price' => 5]]];
    $rules = ['items' => 'array', 'items.*.type' => 'string', 'items.*.price' => 'exclude_unless:items.*.type,a|numeric'];
    $fluent = new class ($data, $rules) extends FluentValidator {};

    expect($fluent->hasRule('items.0.price', 'Numeric'))->toBe(validator($data, $rules)->hasRule('items.0.price', 'Numeric'))->toBeTrue()
        ->and($fluent->validated())->toBe(['items' => [['type' => 'b']]]);
});
