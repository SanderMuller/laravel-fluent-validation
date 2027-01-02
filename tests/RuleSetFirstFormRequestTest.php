<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\PresenceVerifierInterface;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\Internal\RuleSetFirstGate;
use SanderMuller\FluentValidation\RuleSet;

/**
 * @param  array<array-key, mixed>  $data
 */
function ruleSetFirstRequest(FormRequest $request, array $data): FormRequest
{
    $instance = $request::createFrom(Request::create('/test', 'POST', $data));
    $instance->setContainer(app());
    $instance->setRedirector(resolve(Redirector::class));

    return $instance;
}

function ruleSetFirstValidator(FormRequest $request): Validator
{
    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($request);

    if (! $validator instanceof Validator) {
        throw new RuntimeException('The form request made no Laravel validator.');
    }

    return $validator;
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 */
function plainRuleSetFirstRequest(array $rules, array $data): FormRequest
{
    RuleSetFirstRequest::$testRules = $rules;

    return ruleSetFirstRequest(new RuleSetFirstRequest(), $data);
}

final class RuleSetFirstRequest extends FluentFormRequest
{
    /** @var array<string, mixed> */
    public static array $testRules = [];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::$testRules;
    }
}

it('returns the validated data of Laravel when the request passes in RuleSet first', function (): void {
    $rules = ['items.*.b' => 'string', 'items.*.a' => 'string', 'name' => 'string'];
    // Item 1 has no `b`, so Laravel puts it after item 2.
    $data = ['name' => 'n', 'items' => [['b' => 'x', 'a' => 'y', 'extra' => 1], ['a' => 'z'], ['b' => 'w']]];
    $request = plainRuleSetFirstRequest($rules, $data);

    $request->validateResolved();

    $native = validator($data, $rules)->validated();

    expect((fn () => $this->validator)->call($request)::class)->toBe(PrevalidatedValidator::class)
        ->and($request->validated())->toBe($native)
        ->and($request->safe()->all())->toBe($native)
        ->and($request->validated('items.0.a'))->toBe('y');
});

it('gives the rules of the full path after a pass in RuleSet first', function (): void {
    $rules = ['items' => FluentRule::array()->required()->each(['name' => FluentRule::string()->required()])];
    $data = ['items' => [['name' => 'a'], ['name' => 'b']]];

    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest($rules, $data));

    expect($validator::class)->toBe(PrevalidatedValidator::class)
        ->and($validator->passes())->toBeTrue()
        ->and(array_keys($validator->getRules()))->toBe(['items', 'items.0.name', 'items.1.name']);
});

it('gives the errors of RuleSet when the request fails, and runs the full path when code reads the failed rules', function (): void {
    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest(['items.*.name' => 'string|min:3'], ['items' => [['name' => 'ab']]]));

    expect($validator->errors()->keys())->toBe(['items.0.name'])
        ->and($validator->getData())->toBe(['items' => [['name' => 'ab']]])
        ->and(hasFullPathRules($validator))->toBeFalse()
        ->and($validator->failed())->toBe(['items.0.name' => ['Min' => ['3']]])
        ->and($validator->errors()->keys())->toBe(['items.0.name'])
        ->and(hasFullPathRules($validator))->toBeTrue();
});

it('takes the errors of the full path when the engine cannot give them', function (array $rules, Closure $change): void {
    $data = ['name' => 'bad', 'items' => [['name' => 'ab']]];
    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest(stringKeyed($rules), $data));
    $change($validator);

    expect($validator::class)->toBe(PrevalidatedValidator::class)
        ->and($validator->errors()->has('items.0.name'))->toBeTrue()
        ->and(hasFullPathRules($validator))->toBeTrue();
})->with([
    'a custom rule on an item field' => [['items.*.name' => ['string', 'min:3', rejectsBad()]], static function (): void {}],
    'a closure on a top-level field' => [['name' => [static function (): void {}], 'items.*.name' => 'string|min:3'], static function (): void {}],
    'stopOnFirstFailure' => [['items.*.name' => 'string|min:3'], static fn (Validator $validator) => $validator->stopOnFirstFailure()],
    'a changed message' => [['items.*.name' => 'string|min:3'], static fn (Validator $validator) => $validator->setCustomMessages(['min' => 'Short.'])],
    'a changed attribute name' => [['items.*.name' => 'string|min:3'], static fn (Validator $validator) => $validator->setAttributeNames(['name' => 'x'])],
    'a name for a value' => [['items.*.name' => 'string|min:3'], static fn (Validator $validator) => $validator->setValueNames(['name' => ['a' => 'b']])],
    'a replacer' => [['items.*.name' => 'string|min:3'], static function (Validator $validator): void {
        $validator->addReplacer('min', static fn (string $message): string => $message);
    }],
]);

it('runs a closure on a top-level field once when the request fails', function (): void {
    $runs = 0;
    $rules = ['name' => ['string', static function () use (&$runs): void {
        $runs++;
    }], 'items.*.name' => 'string|min:3'];
    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest($rules, ['name' => 'a', 'items' => [['name' => 'ab']]]));

    expect($validator->errors()->keys())->toBe(['items.0.name'])
        ->and($validator->failed())->toHaveKey('items.0.name')
        ->and($runs)->toBe(1);
});

/** Whether the validator of a request holds the expanded rules, which the engine of RuleSet does not need. */
function hasFullPathRules(Validator $validator): bool
{
    return (fn (): bool => $this->rules !== [])->call($validator);
}

function rejectsBad(): ValidationRule
{
    return new class implements ValidationRule {
        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            if ($value === 'bad') {
                $fail('The :attribute is bad.');
            }
        }
    };
}

/** @return array<string, array{Closure(): array<array-key, mixed>, array<string, mixed>}> */
function ruleSetFirstEngineCases(): array
{
    return [
        'a rule object on an item field' => [
            static fn (): array => ['items' => 'array', 'items.*.name' => ['required', 'string', rejectsBad()]],
            ['items' => [['name' => 'a'], ['name' => 'b']]],
        ],
        'a closure on an item field' => [
            static fn (): array => ['items' => 'array', 'items.*.name' => ['string', rejectsBad()->validate(...)]],
            ['items' => [['name' => 'a'], ['name' => 'b']]],
        ],
        'custom rules on two item fields' => [
            static fn (): array => ['items' => 'array', 'items.*.name' => ['string', rejectsBad()], 'items.*.code' => [rejectsBad()->validate(...)]],
            ['items' => [['name' => 'a', 'code' => 'x'], ['name' => 'b', 'code' => 'y']]],
        ],
        'a custom rule in each()' => [
            static fn (): array => ['items' => FluentRule::array()->required()->each(['name' => FluentRule::string()->required()->rule(rejectsBad())])],
            ['items' => [['name' => 'a'], ['name' => 'b']]],
        ],
        'a custom rule on a field without a wildcard' => [
            static fn (): array => ['name' => ['required', rejectsBad()], 'items' => 'array', 'items.*.name' => 'string'],
            ['name' => 'a', 'items' => [['name' => 'a']]],
        ],
        'a custom rule next to a rule that only Laravel runs' => [
            static fn (): array => ['name' => ['required', rejectsBad(), rejectsBad()->validate(...)], 'other' => 'required_if:name,b', 'items' => 'array', 'items.*.name' => 'string'],
            ['name' => 'a', 'items' => [['name' => 'a']]],
        ],
        'required_if before exclude_unless with the same values' => [
            static fn (): array => ['items' => 'array', 'items.*.type' => 'required|in:a,b', 'items.*.name' => 'required_if:items.*.type,a|exclude_unless:items.*.type,a|string'],
            ['items' => [['type' => 'a', 'name' => 'x'], ['type' => 'b', 'name' => 'y']]],
        ],
        'requiredIf() before excludeUnless() in each()' => [
            static fn (): array => ['items' => FluentRule::array()->required()->each([
                'type' => FluentRule::string()->required()->in(['a', 'b']),
                'name' => FluentRule::string()->nullable()->requiredIf('items.*.type', 'a')->excludeUnless('items.*.type', 'a'),
            ])],
            ['items' => [['type' => 'a', 'name' => 'x'], ['type' => 'b', 'name' => 'y']]],
        ],
    ];
}

it('validates a request that passes with the engine of RuleSet alone', function (string $case): void {
    [$rules, $data] = ruleSetFirstEngineCases()[$case];
    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest(stringKeyed($rules()), $data));

    expect($validator->passes())->toBeTrue()
        ->and(hasFullPathRules($validator))->toBeFalse()
        ->and($validator->validated())->toBe(validator($data, RuleSet::from(stringKeyed($rules()))->prepare($data)->rules)->validated());
})->with(array_keys(ruleSetFirstEngineCases()));

it('takes the full path for a request without a wildcard rule, which the engine does not make faster', function (): void {
    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest(['name' => 'required|string', 'other' => 'required_if:name,b'], ['name' => 'a']));

    expect($validator::class)->not->toBe(PrevalidatedValidator::class)
        ->and($validator->validated())->toBe(['name' => 'a']);
});

/**
 * A request with a custom rule that counts its runs.
 *
 * @param  array<int, string>  $runs  gets the attribute of each run
 * @param  array<string, mixed>  $data
 */
function countedRequestValidator(array &$runs, array $data): Validator
{
    $rule = static function (string $attribute, mixed $value, Closure $fail) use (&$runs): void {
        $runs[] = $attribute;

        if ($value === 'bad') {
            $fail('The :attribute is bad.');
        }
    };

    return ruleSetFirstValidator(plainRuleSetFirstRequest(['items' => 'array', 'items.*.name' => ['string', $rule]], $data));
}

it('runs no custom rule before the request validates', function (): void {
    $runs = [];
    $validator = countedRequestValidator($runs, ['items' => [['name' => 'a'], ['name' => 'b']]]);

    expect($validator->getData())->toBe(['items' => [['name' => 'a'], ['name' => 'b']]])
        ->and($runs)
        ->toBeEmpty()
        ->and($validator->passes())->toBeTrue()
        ->and($runs)->toBe(['items.0.name', 'items.1.name']);
});

it('runs a custom rule once when code changes the validator before it validates', function (Closure $change, array $errors): void {
    $runs = [];
    $validator = countedRequestValidator($runs, ['items' => [['name' => 'a'], ['name' => 'bad']], 'age' => 'x']);
    $change($validator);

    expect($validator->errors()->keys())->toBe($errors)
        ->and($runs)->toBe(['items.0.name', 'items.1.name']);
})->with([
    'a new rule' => [static fn (Validator $validator) => $validator->sometimes('age', 'integer', static fn (): bool => true), ['items.1.name', 'age']],
    'an after hook' => [static fn (Validator $validator) => $validator->after(static fn (Validator $validator) => $validator->errors()->add('hook', 'No.')), ['items.1.name', 'hook']],
    'a read of the rules' => [static fn (Validator $validator): array => $validator->getRules(), ['items.1.name']],
    'stopOnFirstFailure' => [static fn (Validator $validator) => $validator->stopOnFirstFailure(), ['items.1.name']],
]);

it('stops at the first failure when code sets that option on the validator of a request', function (): void {
    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest(['items.*.name' => 'string|min:3'], ['items' => [['name' => 'a'], ['name' => 'b']]]));

    expect($validator->stopOnFirstFailure()->errors()->keys())->toBe(['items.0.name']);
});

it('runs the custom rules again when code validates a request again', function (string $last, bool $passes): void {
    $runs = [];
    $validator = countedRequestValidator($runs, ['items' => [['name' => 'a'], ['name' => $last]]]);

    expect($validator->passes())->toBe($passes)
        ->and($validator->passes())->toBe($passes)
        ->and($runs)->toBe(['items.0.name', 'items.1.name', 'items.0.name', 'items.1.name']);
})->with(['a pass' => ['b', true], 'a failure' => ['bad', false]]);

/** @return array<string, array<string, mixed>> */
function ruleSetFirstFullPathRules(): array
{
    return [
        'an exclude rule after another rule' => ['items.*.name' => ['string', 'exclude_unless:items.*.type,b']],
        'an exclude rule after required_if' => ['items.*.name' => ['required_if:items.*.type,a', 'exclude_unless:items.*.type,b']],
        'an exclude_with rule after another rule' => ['items.*.name' => 'string|exclude_with:items.*.type'],
        'an exists rule that the batch cannot replay' => ['items.*.name' => 'string|exists:users'],
        'an exists rule with a closure' => ['items.*.name' => [Rule::exists('users', 'name')->where(static fn (mixed $query): mixed => $query)]],
        'a top-level exists rule with a closure' => ['items.*.name' => 'string', 'name' => [Rule::exists('users', 'name')->where(static fn (mixed $query): mixed => $query)]],
        'a password rule on the items' => ['items.*.name' => [Password::min(3)]],
        'a password rule that asks another server' => ['items.*.name' => 'string', 'password' => [Password::min(3)->uncompromised()]],
        'a password rule with a rule of the application' => ['items.*.name' => 'string', 'password' => [Password::min(3)->rules([rejectsBad()])]],
        'a password rule with a rule of the application next to a condition' => ['items.*.name' => 'string', 'password' => [Rule::when(true, ['required']), Password::min(3)->rules([rejectsBad()])]],
        'a rule of Validator::extend()' => ['items.*.name' => 'string|always_passes'],
        'a custom rule in Rule::when()' => ['items.*.name' => ['string', Rule::when(true, static fn (): array => [rejectsBad()])]],
        'a custom rule that the field lists twice' => ['items.*.name' => array_fill(0, 2, rejectsBad())],
        'a closure that gets the validator' => ['items.*.name' => ['string', static function (string $attribute, mixed $value, Closure $fail, Validator $validator): void {}]],
        'a rule that reads the data' => ['items.*.name' => ['string', new class implements DataAwareRule, ValidationRule {
            /** @param  array<mixed>  $data */
            public function setData(array $data): static
            {
                return $this;
            }

            public function validate(string $attribute, mixed $value, Closure $fail): void {}
        }]],
    ];
}

it('takes the full path for a rule that a pass in RuleSet does not cover', function (string $case): void {
    ValidatorFacade::extend('always_passes', static fn (): bool => true);
    Schema::create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest(ruleSetFirstFullPathRules()[$case], ['items' => [['type' => 'a', 'name' => 'xyz']]]));

    expect($validator::class)->not->toBe(PrevalidatedValidator::class);
})->with(array_keys(ruleSetFirstFullPathRules()));

/**
 * @return array<string, array{array<string, mixed>, array<string, mixed>}>
 */
function ruleSetFirstBareReferenceCases(): array
{
    $cases = [
        'required_without' => [['addresses.*.postcode' => 'required_without:birthdate|string'], ['addresses' => [['birthdate' => '1990-01-01']]]],
        'required_without in each()' => [['addresses' => FluentRule::array()->each(['postcode' => FluentRule::string()->requiredWithout('birthdate')])], ['addresses' => [['birthdate' => '1990-01-01']]]],
        'required_without_all' => [['addresses.*.postcode' => 'required_without_all:birthdate,age|string'], ['addresses' => [['birthdate' => '1990-01-01', 'age' => 30]]]],
        'same' => [['items.*.code' => 'same:code'], ['items' => [['code' => 'x']]]],
        'same as a tuple' => [['items.*.code' => [['same', 'code']]], ['items' => [['code' => 'x']]]],
        'same as a tuple with an integer field' => [['items.*.code' => [['same', 0]]], ['items' => [['code' => 'x', 0 => 'x']]]],
        'same as a tuple with a boolean field' => [['items.*.code' => [['same', true]]], ['items' => [['code' => 'x', 1 => 'x']]]],
        'same as a tuple with a null field' => [['items.*.code' => [['same', null]]], ['items' => [['code' => 'x', '' => 'x']]]],
        'same as a tuple with a stringable field' => [['items.*.code' => [['same', new class implements Stringable {
            public function __toString(): string
            {
                return 'code';
            }
        }]]], ['items' => [['code' => 'x']]]],
        'after a literal date that names a field with a date format' => [['items.*.end' => 'date_format:Y|after:2020', 'items.*.2020' => 'date_format:Hi'], ['items' => [['end' => '2000']]]],
        'before in a date rule object' => [['items.*.end' => [Rule::date()->before('start')]], ['items' => [['start' => '2030-01-01', 'end' => '2025-01-01']]]],
    ];

    // Laravel 12 may not have this interface.
    if (interface_exists(ParameterizedRule::class)) {
        $cases['same as a parameterized rule'] = [['items.*.code' => [new class implements ParameterizedRule {
            /** @return list<string> */
            public function toArray(): array
            {
                return ['same', 'code'];
            }

            public function __toString(): string
            {
                return 'same:code';
            }
        }]], ['items' => [['code' => 'x']]]];
    }

    return $cases;
}

it('reads a bare name in a wildcard rule as the top-level field, as Laravel does', function (string $case): void {
    [$rules, $data] = ruleSetFirstBareReferenceCases()[$case];
    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest($rules, $data));

    expect($validator->errors()->toArray())
        ->not->toBeEmpty()
        ->toBe(validator($data, RuleSet::from($rules)->toArray())->errors()->toArray());
})->with(array_keys(ruleSetFirstBareReferenceCases()));

it('runs a rule callback as often as Laravel does', function (): void {
    $rules = static function (): array {
        $calls = 0;

        return ['items.*.code' => [Rule::excludeIf(static function () use (&$calls): bool {
            return ++$calls > 1;
        }), 'string']];
    };
    $data = ['items' => [['code' => 'x']]];

    expect(ruleSetFirstValidator(plainRuleSetFirstRequest($rules(), $data))->validated())
        ->toBe(validator($data, $rules())->validated());
});

it('leaves a custom rule object that Laravel reads as a string to Laravel', function (): void {
    $rules = static fn (): array => ['items.*.code' => [new class implements Stringable {
        private int $calls = 0;

        public function __toString(): string
        {
            return ++$this->calls === 1 ? 'same:code' : 'string';
        }
    }]];
    $data = ['items' => [['code' => 'x']]];

    expect(ruleSetFirstValidator(plainRuleSetFirstRequest($rules(), $data))->errors()->toArray())
        ->not->toBeEmpty()
        ->toBe(validator($data, $rules())->errors()->toArray());
});

it('leaves a custom parameterized rule to Laravel', function (): void {
    $rules = static fn (): array => ['items.*.code' => [new class implements ParameterizedRule {
        private int $calls = 0;

        /** @return list<string> */
        public function toArray(): array
        {
            return ++$this->calls === 1 ? ['same', 'code'] : ['string'];
        }

        public function __toString(): string
        {
            return 'same:code';
        }
    }]];
    $data = ['items' => [['code' => 'x']]];

    expect(ruleSetFirstValidator(plainRuleSetFirstRequest($rules(), $data))->errors()->toArray())
        ->not->toBeEmpty()
        ->toBe(validator($data, $rules())->errors()->toArray());
})->skip(! interface_exists(ParameterizedRule::class), 'Laravel 12 may not have this interface.');

it('takes the path in RuleSet first for a wildcard reference and a literal date', function (): void {
    $rules = ['items.*.end' => ['date', 'after:items.*.start', 'before:2030-01-01', 'after:today'], 'items.*.start' => 'date|required_with:items.*.end'];

    expect(ruleSetFirstValidator(plainRuleSetFirstRequest($rules, ['items' => [['start' => '2029-01-01', 'end' => '2029-06-01']]]))::class)
        ->toBe(PrevalidatedValidator::class);
});

it('takes the path in RuleSet first for a literal date in the date format of the field', function (): void {
    $rules = ['items.*.end' => 'date_format:d/m/Y|before:31/12/2030'];

    expect(ruleSetFirstValidator(plainRuleSetFirstRequest($rules, ['items' => [['end' => '01/01/2030']]]))::class)
        ->toBe(PrevalidatedValidator::class);
});

/**
 * @return array<string, array{array<string, mixed>, array<string, mixed>}>
 */
function ruleSetFirstStringBareNameCases(): array
{
    return [
        'no item has the field' => [['items.*.p' => 'string|required_with:code'], ['items' => [['p' => 'x']]]],
        'an item has the field' => [['items.*.p' => 'required_without:birthdate|string'], ['items' => [['birthdate' => '1990-01-01', 'p' => 'x']]]],
        'in each()' => [['items' => FluentRule::array()->each(['p' => FluentRule::string()->requiredWithout('birthdate')])], ['items' => [['birthdate' => '1990-01-01', 'p' => 'x']]]],
    ];
}

it('takes the path in RuleSet first for a bare name in a string rule', function (string $case): void {
    [$rules, $data] = ruleSetFirstStringBareNameCases()[$case];
    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest($rules, $data));

    expect($validator::class)->toBe(PrevalidatedValidator::class)
        ->and($validator->validated())->toBe(validator($data, $rules)->validated());
})->with(array_keys(ruleSetFirstStringBareNameCases()));

it('leaves a bare name that only Laravel reads correctly to the full path', function (array $rules): void {
    expect(RuleSetFirstGate::allows(stringKeyed($rules)))->toBeFalse();
})->with([
    'a tuple' => [['items.*.code' => [['same', 'code']]]],
    'a Laravel rule object' => [['items.*.end' => [Rule::date()->before('start')]]],
    'a date rule' => [['items.*.end' => 'date|after:start']],
]);

/** @return array<string, array<string, mixed>> */
function ruleSetFirstRepeatableRules(): array
{
    return [
        'exists on the items' => ['items.*.name' => 'string|exists:users,name'],
        'an exists object on the items' => ['items.*.name' => ['string', Rule::exists('users', 'name')]],
        'unique on the items' => ['items.*.name' => ['string', Rule::unique('users', 'name')->ignore(5)]],
        'exists on a field' => ['items.*.name' => 'string', 'name' => 'required|exists:users,name'],
        'unique without a column on a field' => ['items.*.name' => 'string', 'name' => ['required', Rule::unique('users')]],
        'a password' => ['items.*.name' => 'string', 'password' => ['required', Password::min(6)->letters()]],
        'exists and a custom rule' => ['items.*.name' => 'string|exists:users,name', 'items.*.type' => [rejectsBad()]],
    ];
}

it('takes the path in RuleSet first for a database or password rule', function (string $case, bool $passes): void {
    Schema::create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    DB::table('users')->insert([['name' => 'ann'], ['name' => 'bob']]);

    $rules = ruleSetFirstRepeatableRules()[$case];
    $name = str_contains($case, 'unique') === $passes ? 'eve' : 'ann';
    $data = ['name' => $name, 'password' => $passes ? 'secret' : '123456', 'items' => [['type' => 'a', 'name' => $name], ['type' => 'a', 'name' => str_contains($case, 'unique') ? 'zed' : 'bob']]];

    expect(ruleSetFirstValidator(plainRuleSetFirstRequest($rules, $data))::class)->toBe(PrevalidatedValidator::class);

    assertEntryPointParity(static fn (): array => ruleSetFirstRepeatableRules()[$case], $data, $passes);
})->with(array_keys(ruleSetFirstRepeatableRules()))->with(['passes' => true, 'fails' => false]);

it('keeps the presence verifier that a hook sets', function (): void {
    $verifier = new class implements PresenceVerifierInterface {
        /** @param  array<mixed>  $extra */
        public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = []): int
        {
            return $value === 'known' ? 1 : 0;
        }

        /**
         * @param  array<mixed>  $values
         * @param  array<mixed>  $extra
         */
        public function getMultiCount($collection, $column, array $values, array $extra = []): int
        {
            return 0;
        }
    };
    Schema::create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    $validator = ruleSetFirstValidator(plainRuleSetFirstRequest(['items.*.name' => 'string|exists:users,name'], ['items' => [['name' => 'known'], ['name' => 'other']]]));
    $validator->setPresenceVerifier($verifier);

    expect(array_keys($validator->errors()->toArray()))->toBe(['items.1.name']);
});

it('takes the path in RuleSet first for an exclude rule after bail, nullable or sometimes', function (): void {
    $rules = ['items.*.name' => ['bail', 'nullable', 'sometimes', 'exclude_unless:items.*.type,b', 'string']];

    expect(ruleSetFirstValidator(plainRuleSetFirstRequest($rules, ['items' => [['type' => 'a', 'name' => 'xyz']]]))::class)
        ->toBe(PrevalidatedValidator::class);
});

it('takes the full path for a top-level wildcard', function (): void {
    $request = ruleSetFirstRequest(new class extends FluentFormRequest {
        /** @return array<string, mixed> */
        public function rules(): array
        {
            return ['*' => ['string']];
        }
    }, ['a', 'b']);

    expect(ruleSetFirstValidator($request)::class)->not->toBe(PrevalidatedValidator::class);
});

it('fails on an unknown field after a pass in RuleSet first', function (bool $unknown): void {
    if (version_compare(app()->version(), '13', '<')) {
        $this->markTestSkipped('Laravel 12 has no failOnUnknownFields().');
    }

    FormRequest::failOnUnknownFields();

    try {
        $request = plainRuleSetFirstRequest(['items.*.name' => 'string'], ['items' => [['name' => 'xyz']], ...($unknown ? ['extra' => 1] : [])]);
        $errors = [];

        try {
            $request->validateResolved();
        } catch (ValidationException $validationException) {
            $errors = array_keys($validationException->errors());
        }
    } finally {
        FormRequest::failOnUnknownFields(false);
    }

    expect($errors)->toBe($unknown ? ['extra'] : []);
})->with(['an unknown field' => [true], 'no unknown field' => [false]]);

final class NamedRuleSetFirstRequest extends FluentFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['items' => FluentRule::array()->each(['size' => FluentRule::integer('The size')->max(5)->message('Rule max for :attribute.')])];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['items.0.size.max' => 'Request max for :attribute.'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['items.0.size' => 'request size'];
    }
}

it('gives the messages and names of the request priority over those of the rules after a failure in RuleSet', function (): void {
    $validator = ruleSetFirstValidator(ruleSetFirstRequest(new NamedRuleSetFirstRequest(), ['items' => [['size' => 9]]]));

    expect($validator)->toBeInstanceOf(PrevalidatedValidator::class)
        ->and($validator->errors()->toArray())->toBe(['items.0.size' => ['Request max for request size.']]);
});

it('runs no custom rule on a field that a precognitive request does not validate', function (): void {
    $runs = [];
    $request = plainRuleSetFirstRequest([
        'name' => 'required|string|min:2',
        'items' => 'array',
        'items.*.code' => ['required', 'string', static function (string $attribute) use (&$runs): void {
            $runs[] = $attribute;
        }],
    ], ['name' => 'Jane', 'items' => [['code' => 'a']]]);
    $request->attributes->set('precognitive', true);
    $request->headers->set('Precognition-Validate-Only', 'name');

    expect(ruleSetFirstValidator($request)->fails())->toBeFalse()
        ->and($runs)
        ->toBeEmpty();
});

it('gives a request of createFullPathFormRequest() the validator of the full path', function (): void {
    $validator = ruleSetFirstValidator(createFullPathFormRequest(['items.*.name' => 'string'], ['items' => [['name' => 'a']]]));

    expect($validator)->not->toBeInstanceOf(PrevalidatedValidator::class);
});
