<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Exceptions\MathException;
use Illuminate\Support\MessageBag;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentRules;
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

    /** @var array<string, string> the messages of the request */
    public static array $messages = [];
}

trait HasTestHooks
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return HookedRequests::$rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return HookedRequests::$messages;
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

/** The trait is on this class, so that the class can replace a private method of it. */
final class FullPathHookedRequest extends FormRequest
{
    use HasFluentRules;
    use HasTestHooks {
        HasTestHooks::rules insteadof HasFluentRules;
    }

    protected function prevalidatedValidator(mixed ...$arguments): null
    {
        return null;
    }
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
 * @param  array<string, string>  $messages  the messages of the request
 * @return array{outcome: array<string, mixed>, seen: mixed, runs: list<string>}
 */
function hookedRequestOutcome(string $class, Closure $rules, array $data, string $hook, Closure $action, array $messages = []): array
{
    HookedRequests::$rules = $rules();
    HookedRequests::$messages = $messages;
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

/**
 * Without a custom rule, the engine of RuleSet gives the errors. Without an
 * exclude rule, code can read the data after a failure without another run.
 *
 * @return array<string, Closure(): array<string, mixed>>
 */
function hookedItemRuleSets(): array
{
    return [
        'a custom rule' => hookedItemRules(...),
        'no custom rule' => static fn (): array => [...hookedItemRules(), 'items.*.code' => 'required|in:x,y,z'],
        'no custom rule and no exclude rule' => static fn (): array => [...hookedItemRules(), 'items.*.price' => 'required|numeric|max:50', 'items.*.code' => 'required|in:x,y,z'],
    ];
}

/** @return array<string, array{0: array<string, mixed>}> */
function hookedItemData(): array
{
    $item = ['type' => 'a', 'price' => 10, 'code' => 'x', 'extra' => 1];

    return [
        'all items pass' => [['items' => [$item, $item]]],
        'an item has an excluded field' => [['items' => [$item, ['type' => 'b', 'price' => 'no number', 'code' => 'y']]]],
        'an item fails and another has an excluded field' => [['items' => [['type' => 'b', 'price' => 'no number', 'code' => 'y'], ['type' => 'a', 'price' => 60, 'code' => 'x']]]],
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

it('gives a hook what the validator of Laravel gives it', function (bool $ruleSetFirst, string $ruleSet, array $data, string $hook, Closure $action): void {
    // A closure that takes the validator keeps the request from validating in RuleSet first.
    $fullPath = ['note' => static function (string $attribute, mixed $value, Closure $fail, Validator $validator): void {}];

    assertHookParity(static fn (): array => [...hookedItemRuleSets()[$ruleSet](), ...($ruleSetFirst ? [] : $fullPath)], stringKeyed($data), $hook, $action);
})->with(['RuleSet first' => [true], 'the full path' => [false]])->with(array_keys(hookedItemRuleSets()))->with(hookedItemData())->with(['withValidator', 'after'])->with([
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
    'the validated data after it removes the errors' => [static function (Validator $validator): array {
        foreach ($validator->errors()->keys() as $key) {
            $validator->errors()->forget($key);
        }

        return $validator->validated();
    }],
    'an added error and the failed rules' => [static function (Validator $validator): array {
        $validator->errors()->add('items', 'No.');

        return [$validator->failed(), $validator->errors()->toArray()];
    }],
    'attributes()' => [static fn (Validator $validator): array => $validator->attributes()],
]);

it('gives a hook the name that Laravel shows for an item field', function (string $hook, Closure $action): void {
    assertHookParity(static fn (): array => ['items.*.first_name' => 'required|string'], ['items' => [['first_name' => 'x']]], $hook, $action);
})->with(['withValidator', 'after'])->with([
    'getDisplayableAttribute()' => [static fn (Validator $validator): string => $validator->getDisplayableAttribute('items.0.first_name')],
    'makeReplacements()' => [static fn (Validator $validator): string => $validator->makeReplacements('No :attribute.', 'items.0.first_name', 'String', [])],
]);

it('counts a change that a hook makes before the validation', function (string $ruleSet, array $data, Closure $change): void {
    assertHookParity(hookedItemRuleSets()[$ruleSet], stringKeyed($data), 'withValidator', static function (Validator $validator) use ($change): void {
        $change($validator);
    });
})->with(array_keys(hookedItemRuleSets()))->with(hookedItemData())->with([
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

it('gives a hook the labels and messages of the rules', function (string $hook, Closure $action, mixed $expected): void {
    $rules = static fn (): array => ['items' => FluentRule::array()->each([
        'size' => FluentRule::integer('The size')->message('Give :attribute as a number.')->max(5),
        'code' => FluentRule::string('The code')->nullable(),
    ])];

    expect(hookedRequestOutcome(FluentHookedRequest::class, $rules, ['items' => [['size' => 3, 'code' => 'x']]], $hook, $action)['seen'])->toBe($expected);
})->with(['withValidator', 'after'])->with([
    'getDisplayableAttribute()' => [static fn (Validator $validator): string => $validator->getDisplayableAttribute('items.0.code'), 'The code'],
    'makeReplacements()' => [static fn (Validator $validator): string => $validator->makeReplacements('No :attribute.', 'items.0.code', 'String', []), 'No The code.'],
    'addFailure() with the message of the rule' => [static function (Validator $validator): array {
        $validator->addFailure('items.0.size', 'Integer');

        return $validator->errors()->all();
    }, ['Give The size as a number.']],
    'addFailure() with the message of Laravel' => [static function (Validator $validator): array {
        $validator->addFailure('items.0.code', 'String');

        return $validator->errors()->all();
    }, ['The The code field must be a string.']],
    'setAttributeNames()' => [static function (Validator $validator): array {
        $validator->setAttributeNames(['items.0.code' => 'own name']);

        return [$validator->getDisplayableAttribute('items.0.code'), $validator->getDisplayableAttribute('items.0.size')];
    }, ['own name', 'items.0.size']],
]);

it('does not bring back the labels of the rules that a hook replaces', function (string $hook, int $size, Closure $action, string $name): void {
    $rules = static fn (): array => ['items' => FluentRule::array()->each(['size' => FluentRule::integer('The size')->max(5)])];

    $result = hookedRequestOutcome(FluentHookedRequest::class, $rules, ['items' => [['size' => $size]]], $hook, static function (Validator $validator) use ($action): void {
        $validator->setAttributeNames(['items.0.code' => 'own name']);
        $action($validator);
    });

    expect($result['outcome']['errors'] ?? null)->toBe(['items.0.size' => ["The {$name} field must not be greater than 5."]]);
})->with([
    'before a failure of the rules' => ['withValidator', 9, static function (): void {}, 'items.0.size'],
    'before a failure that the hook adds' => ['after', 3, static function (Validator $validator): void {
        $validator->addFailure('items.0.size', 'Max', ['5']);
    }, 'items.0.size'],
    'and adds a name' => ['withValidator', 9, static function (Validator $validator): void {
        $validator->addCustomAttributes(['items.0.size' => 'late size']);
    }, 'late size'],
]);

it('gives the messages that a hook adds the place they have on the full path', function (string $hook): void {
    $rules = static fn (): array => ['items' => FluentRule::array()->each([
        'a' => FluentRule::string('Label A')->message('Rule message for :attribute.'),
        'b' => FluentRule::string(),
    ])];
    $data = ['items' => [['a' => 1, 'b' => 'x'], ['a' => 'x', 'b' => 2]]];
    $action = static function (Validator $validator): void {
        $validator->setCustomMessages(['items.*.a.string' => 'Hook message for :attribute.']);
    };

    expect(hookedRequestOutcome(FluentHookedRequest::class, $rules, $data, $hook, $action))
        ->toBe(hookedRequestOutcome(FullPathHookedRequest::class, $rules, $data, $hook, $action));
})->with(['withValidator', 'after']);

/**
 * What a hook sees after a custom rule throws, the exception and the number of runs.
 *
 * @param  class-string<FormRequest>  $class
 * @param  array<string, mixed>  $data
 * @return array{0: string, 1: mixed, 2: int}
 */
function hookedThrowOutcome(string $class, array $data): array
{
    $runs = 0;
    $rules = static fn (): array => ['code' => 'string', 'items' => 'array', 'items.*.a' => ['string', static function (string $attribute, mixed $value) use (&$runs): void {
        $runs++;

        if ($value === 'boom') {
            throw new RuntimeException("boom at {$attribute}");
        }
    }]];

    try {
        hookedRequestOutcome($class, $rules, $data, 'withValidator', static function (Validator $validator): array {
            try {
                $validator->fails();
            } catch (RuntimeException) {
            }

            return [$validator->errors()->toArray(), $validator->validated()];
        });
    } catch (RuntimeException $runtimeException) {
        return [$runtimeException->getMessage(), HookedRequests::$seen, $runs];
    }

    return ['no exception', HookedRequests::$seen, $runs];
}

it('removes the messages of the request that a hook removes', function (): void {
    $rules = static fn (): array => ['name' => 'string', 'items' => 'array', 'items.*.a' => 'string'];
    $data = ['name' => 5, 'items' => [['a' => 'x']]];
    $action = static function (Validator $validator): void {
        $validator->customMessages = [];
    };
    $messages = ['name.string' => 'Message of the request.'];

    expect(hookedRequestOutcome(FluentHookedRequest::class, $rules, $data, 'withValidator', $action, $messages))
        ->toBe(hookedRequestOutcome(NativeHookedRequest::class, $rules, $data, 'withValidator', $action, $messages));
});

it('keeps the state of Laravel after a custom rule throws in a hook', function (array $data): void {
    expect(hookedThrowOutcome(FluentHookedRequest::class, stringKeyed($data)))->toBe(hookedThrowOutcome(NativeHookedRequest::class, stringKeyed($data)));
})->with([
    'on the first item' => [['items' => [['a' => 'boom'], ['a' => 'x']]]],
    'on a later item' => [['items' => [['a' => 'x'], ['a' => 'boom']]]],
    'after an error of a field without a wildcard' => [['code' => 5, 'items' => [['a' => 'boom']]]],
]);

it('runs an after callback that another after callback adds, as Laravel does', function (array $data): void {
    $rules = static fn (): array => ['name' => 'required', 'items.*.a' => 'string'];
    $action = static function (Validator $validator): void {
        $validator->after(static function (Validator $validator): void {
            HookedRequests::$runs[] = 'first';
            $validator->after(static function (): void {
                HookedRequests::$runs[] = 'second';
            });
        });
        $validator->invalid();
    };

    assertHookParity($rules, stringKeyed($data), 'withValidator', $action);
})->with([
    'a request that passes' => [['name' => 'x', 'items' => [['a' => 'y']]]],
    'a request that fails' => [['name' => 'x', 'items' => [['a' => 1]]]],
    'a request without a wildcard rule' => [['name' => 'x']],
]);

it('runs an after callback that another after callback adds in FluentValidator, as Laravel does', function (array $data): void {
    $rules = ['name' => 'required', 'items.*.a' => 'string'];
    $log = static function (Validator $validator): array {
        $runs = [];
        $validator->after(static function (Validator $validator) use (&$runs): void {
            $runs[] = 'first';
            $validator->after(static function () use (&$runs): void {
                $runs[] = 'second';
            });
        });
        $validator->passes();
        $validator->passes();

        return $runs;
    };

    expect($log(new class (stringKeyed($data), $rules) extends FluentValidator {}))->toBe($log(validator($data, $rules)));
})->with([
    'data that passes' => [['name' => 'x', 'items' => [['a' => 'y']]]],
    'data that fails' => [['name' => 'x', 'items' => [['a' => 1]]]],
]);

it('takes the translator that a hook sets', function (): void {
    $rules = static fn (): array => ['items' => 'array', 'items.*.code' => ['string', static function (string $attribute, mixed $value, Closure $fail): void {
        if ($value === 'bad') {
            $fail('validation.bad_code')->translate();
        }
    }]];

    assertHookParity($rules, ['items' => [['code' => 'x'], ['code' => 'bad']]], 'withValidator', static function (Validator $validator): void {
        $translator = new Translator(new ArrayLoader(), 'nl');
        $translator->addLines(['validation.bad_code' => 'Slechte code.'], 'nl');

        $validator->setTranslator($translator);
    });
});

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
