<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Exceptions\MathException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\BatchDatabaseChecker;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;

final class NotApplicableRequiredValidator extends BaseValidator
{
    public function validateRequired(mixed $attribute, mixed $value): bool
    {
        return $value !== 'n/a' && parent::validateRequired($attribute, $value);
    }
}

final class ConstructorAfterHookValidator extends BaseValidator
{
    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $rules
     * @param  array<array-key, mixed>  $messages
     * @param  array<array-key, mixed>  $attributes
     */
    public function __construct(Translator $translator, array $data, array $rules, array $messages = [], array $attributes = [])
    {
        parent::__construct($translator, $data, $rules, $messages, $attributes);

        $this->after(static function (BaseValidator $validator): void {
            $validator->errors()->add('hook', 'The hook ran.');
        });
    }
}

final class ResolverValidationException extends ValidationException {}

/**
 * @param  class-string<BaseValidator>  $class
 */
function useValidatorClass(string $class): void
{
    Validator::resolver(static fn (Translator $translator, array $data, array $rules, array $messages, array $attributes): BaseValidator => new $class($translator, $data, $rules, $messages, $attributes));
}

/**
 * @param  array<array-key, mixed>  $data
 * @param  array<array-key, mixed>  $rules
 * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>}
 */
function laravelErrorsAndValidated(array $data, array $rules): array
{
    $validator = Validator::make($data, $rules);

    return $validator->fails() ? [$validator->errors()->toArray(), []] : [[], $validator->validated()];
}

/**
 * @param  array<string, mixed>  $data
 * @param  Closure(): array<string, mixed>  $makeRules
 * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>}
 */
function ruleSetErrorsAndValidated(array $data, Closure $makeRules): array
{
    try {
        return [[], RuleSet::from($makeRules())->validate($data)];
    } catch (ValidationException $validationException) {
        return [$validationException->errors(), []];
    }
}

function createUsersTable(): void
{
    config(['database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('email');
    });
    DB::table('users')->insert([['email' => 'a@example.com'], ['email' => 'b@example.com']]);
}

/**
 * Records the rules of each validator that the factory makes, as Laravel's
 * class. The package makes validators without rules for its own use.
 *
 * @return ArrayObject<int, array<array-key, mixed>>
 */
function recordMadeValidators(): ArrayObject
{
    /** @var ArrayObject<int, array<array-key, mixed>> $made */
    $made = new ArrayObject();

    Validator::resolver(static function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use ($made): BaseValidator {
        $made[] = $rules;

        return new BaseValidator($translator, $data, $rules, $messages, $attributes);
    });

    return $made;
}

/** @return array<string, array{0: Closure(): array<string, mixed>, 1: array<string, mixed>, 2: string, 3: list<string>}> */
function customResolverParityCases(): array
{
    $itemRules = ['items' => 'required|array', 'items.*.name' => 'required|string'];

    return [
        'top-level string rule' => [static fn (): array => ['name' => 'required|string'], ['name' => 'required|string'], 'n/a', ['name']],
        'wildcard item' => [static fn (): array => $itemRules, $itemRules, 'n/a', ['items.1.name']],
        'passing items' => [static fn (): array => $itemRules, $itemRules, 'b', []],
    ];
}

it('validates a rule set with a built-in rule that the resolver class changes, as Laravel does', function (Closure $makeRules, array $laravelRules, string $name, array $failedKeys): void {
    useValidatorClass(NotApplicableRequiredValidator::class);
    $data = ['name' => $name, 'items' => [['name' => 'a'], ['name' => $name]]];

    $laravel = laravelErrorsAndValidated($data, $laravelRules);

    expect(array_keys($laravel[0]))->toBe($failedKeys)
        ->and(ruleSetErrorsAndValidated($data, $makeRules))->toBe($laravel);
})->with(customResolverParityCases());

it('runs the after hook of the resolver class once for a rule set, as Laravel does', function (array $names): void {
    useValidatorClass(ConstructorAfterHookValidator::class);
    $rules = ['items' => 'required|array', 'items.*.name' => 'required|string'];
    $data = ['items' => array_map(static fn (mixed $name): array => ['name' => $name], $names)];

    $laravel = laravelErrorsAndValidated($data, $rules);

    expect($laravel[0])->toHaveKey('hook')
        ->and(ruleSetErrorsAndValidated($data, static fn (): array => $rules))->toBe($laravel);
})->with([
    'passing items' => [['a', 'b']],
    'failing items' => [['', '', 'ok']],
]);

it('validates a fluent rule object in a validator of the resolver class as its string rules', function (Closure $useClass, mixed $name): void {
    $useClass();

    $laravel = laravelErrorsAndValidated(['name' => $name], ['name' => 'required|string']);

    expect($laravel[0])->not->toBeEmpty()
        ->and(laravelErrorsAndValidated(['name' => $name], ['name' => FluentRule::string()->required()]))->toBe($laravel);
})->with([
    'changed built-in rule' => [static fn () => useValidatorClass(NotApplicableRequiredValidator::class), 'n/a'],
    'after hook, failing value' => [static fn () => useValidatorClass(ConstructorAfterHookValidator::class), ''],
]);

it('looks up the values of an exists rule in one query for a rule set with a resolver class', function (): void {
    createUsersTable();
    useValidatorClass(NotApplicableRequiredValidator::class);
    $rules = ['items' => 'required|array', 'items.*.email' => ['required', Rule::exists('users', 'email')]];
    $data = ['items' => [['email' => 'a@example.com'], ['email' => 'b@example.com'], ['email' => 'c@example.com']]];
    $laravel = laravelErrorsAndValidated($data, $rules);

    DB::enableQueryLog();
    $ruleSet = ruleSetErrorsAndValidated($data, static fn (): array => $rules);

    expect($ruleSet)->toBe($laravel)
        ->and(array_keys($laravel[0]))->toBe(['items.2.email'])
        ->and(DB::getQueryLog())->toHaveCount(1);
});

it('looks up the values of an exists rule under a nested wildcard for each value, as Laravel does', function (): void {
    createUsersTable();
    useValidatorClass(NotApplicableRequiredValidator::class);
    $rules = ['orders' => 'required|array', 'orders.*.items.*.email' => ['required', Rule::exists('users', 'email')]];
    $order = ['items' => [['email' => 'a@example.com'], ['email' => 'c@example.com']]];
    $data = ['orders' => [$order, $order]];
    $laravel = laravelErrorsAndValidated($data, $rules);

    DB::enableQueryLog();
    $ruleSet = ruleSetErrorsAndValidated($data, static fn (): array => $rules);

    expect($ruleSet)->toBe($laravel)
        ->and(array_keys($laravel[0]))->toBe(['orders.0.items.1.email', 'orders.1.items.1.email'])
        ->and(DB::getQueryLog())->toHaveCount(4);
});

it('validates a rule set with a resolver class like Laravel when an exists rule has more values than the batch allows', function (): void {
    createUsersTable();
    useValidatorClass(NotApplicableRequiredValidator::class);
    $rules = ['items' => 'required|array', 'items.*.email' => ['required', Rule::exists('users', 'email')]];
    $data = ['items' => [['email' => 'a@example.com'], ['email' => 'b@example.com'], ['email' => 'c@example.com']]];
    $limit = BatchDatabaseChecker::$maxValuesPerGroup;
    BatchDatabaseChecker::$maxValuesPerGroup = 2;

    try {
        $errors = RuleSet::from($rules)->check($data)->errors()->toArray();
    } finally {
        BatchDatabaseChecker::$maxValuesPerGroup = $limit;
    }

    expect(array_keys($errors))->toBe(['items.2.email'])
        ->and($errors)->toBe(Validator::make($data, $rules)->errors()->toArray());
});

it('rejects unknown fields with a resolver class as without one', function (): void {
    $rules = ['name' => 'required|string', 'items' => 'array', 'items.*.name' => 'string'];
    $data = ['name' => 'a', 'extra' => 1, 'items' => [['name' => 'b', 'x' => 1]]];
    $withoutResolver = RuleSet::from($rules)->failOnUnknownFields()->check($data)->errors()->toArray();

    useValidatorClass(NotApplicableRequiredValidator::class);

    expect(array_keys($withoutResolver))->toBe(['extra', 'items.0.x'])
        ->and(RuleSet::from($rules)->failOnUnknownFields()->check($data)->errors()->toArray())->toBe($withoutResolver);
});

it('uses the messages, attributes and stop option of a rule set with a resolver class, as Laravel does', function (bool $stopOnFirstFailure): void {
    useValidatorClass(NotApplicableRequiredValidator::class);
    $rules = ['name' => 'required|string', 'items' => 'required|array', 'items.*.name' => 'required|string'];
    $data = ['name' => 'n/a', 'items' => [['name' => 'n/a']]];
    $messages = ['items.*.name.required' => 'Give :attribute.'];
    $attributes = ['name' => 'full name'];

    $ruleSet = RuleSet::from($rules);
    $laravel = Validator::make($data, $rules, $messages, $attributes)->stopOnFirstFailure($stopOnFirstFailure);

    expect(($stopOnFirstFailure ? $ruleSet->stopOnFirstFailure() : $ruleSet)->check($data, $messages, $attributes)->errors()->toArray())
        ->toBe($laravel->errors()->toArray())
        ->toHaveCount($stopOnFirstFailure ? 1 : 2);
})->with([
    'all failures' => [false],
    'first failure' => [true],
]);

it('keeps the fast checks of a rule set when the resolver makes the Laravel class', function (): void {
    $made = recordMadeValidators();

    RuleSet::from(['name' => 'required|string', 'items' => 'required|array', 'items.*.name' => 'required|string'])
        ->validate(['name' => 'a', 'items' => [['name' => 'b'], ['name' => 'c']]]);

    expect(array_filter($made->getArrayCopy()))
        ->toBeEmpty();
});

it('keeps the fast checks of a fluent rule object when the resolver makes the Laravel class', function (): void {
    $made = recordMadeValidators();

    Validator::make(['items' => array_fill(0, 20, ['name' => 'a'])], ['items.*.name' => FluentRule::string()->max(10)])->validate();

    // The validator and the check of the factory, not one validator for each value.
    expect($made)->toHaveCount(2);
});

/** @return array<string, array{0: Closure(BaseValidator): mixed}> */
function resolverChangesOfLaravelClass(): array
{
    return [
        'an after hook' => [static fn (BaseValidator $validator): BaseValidator => $validator->after(static function (BaseValidator $validator): void {
            $validator->errors()->add('hook', 'The hook ran.');
        })],
        'custom messages' => [static fn (BaseValidator $validator): BaseValidator => $validator->setCustomMessages(['required' => 'Fill :attribute.'])],
        'custom attribute names' => [static fn (BaseValidator $validator): BaseValidator => $validator->addCustomAttributes(['name' => 'full name', 'items.*.name' => 'item name'])],
        'custom values' => [static fn (BaseValidator $validator): BaseValidator => $validator->addCustomValues(['kind' => ['a' => 'Alpha']])],
        'an attribute formatter' => [static fn (BaseValidator $validator): BaseValidator => $validator->setImplicitAttributesFormatter(static fn (string $attribute): string => strtoupper($attribute))],
        'an exception class' => [static fn (BaseValidator $validator): BaseValidator => $validator->setException(ResolverValidationException::class)],
        'an exponent check' => [static fn (BaseValidator $validator): BaseValidator => $validator->ensureExponentWithinAllowedRangeUsing(static fn (int $scale): bool => $scale <= 2)],
    ];
}

/**
 * The exception class, the errors and the validated data.
 *
 * @param  Closure(): mixed  $validate
 * @return array{0: string, 1: array<array-key, mixed>, 2: mixed}
 */
function resolverChangeOutcome(Closure $validate): array
{
    try {
        return ['', [], $validate()];
    } catch (ValidationException $validationException) {
        return [$validationException::class, $validationException->errors(), []];
    }
}

it('validates like Laravel when the resolver changes the Laravel class', function (Closure $change, string $entryPoint, string $outcome): void {
    Validator::resolver(static function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use ($change): BaseValidator {
        $validator = new BaseValidator($translator, $data, $rules, $messages, $attributes);
        $change($validator);

        return $validator;
    });
    $rules = ['name' => 'required|string', 'kind' => 'required|string', 'note' => 'required_if:kind,a', 'items' => 'required|array', 'items.*.name' => 'required|string', 'items.*.size' => 'nullable|numeric|gt:0'];
    $data = match ($outcome) {
        'passing' => ['name' => 'n', 'kind' => 'b', 'items' => [['name' => 'x']]],
        'failing' => ['name' => '', 'kind' => 'a', 'items' => [['name' => 'x'], ['name' => '']]],
        'failing items' => ['name' => 'n', 'kind' => 'b', 'items' => [['name' => 'x', 'size' => '1e5'], ['name' => '']]],
        default => throw new InvalidArgumentException($outcome),
    };

    $laravel = resolverChangeOutcome(static fn (): array => Validator::make($data, $rules)->validate());
    $package = resolverChangeOutcome(match ($entryPoint) {
        'rule set' => static fn (): array => RuleSet::from($rules)->validate($data),
        'form request' => static function () use ($rules, $data): mixed {
            $request = createFormRequest($rules, $data);
            $request->validateResolved();

            return $request->validated();
        },
        default => throw new InvalidArgumentException($entryPoint),
    });

    expect($package)->toBe($laravel);
})->with(resolverChangesOfLaravelClass())->with([
    'rule set',
    'form request',
])->with([
    'passing',
    'failing',
    'failing items',
]);

it('validates in the package validators when the resolver changes the Laravel class', function (Closure $change, string $entryPoint): void {
    /** @var ArrayObject<int, array<array-key, mixed>> $made */
    $made = new ArrayObject();
    Validator::resolver(static function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use ($change, $made): BaseValidator {
        $made[] = $rules;
        $validator = new BaseValidator($translator, $data, $rules, $messages, $attributes);
        $change($validator);

        return $validator;
    });
    $rules = ['name' => 'required|string', 'kind' => 'required|string', 'items' => 'required|array', 'items.*.name' => 'required|string', 'items.*.size' => 'nullable|numeric|gt:0'];
    $data = ['name' => '', 'kind' => 'a', 'items' => [['name' => 'x', 'size' => '5'], ['name' => '']]];

    resolverChangeOutcome(resolverEntryPoint($entryPoint, $rules, $data));

    // The package makes validators without rules to copy the state of the resolver.
    expect($made)->not->toBeEmpty()
        ->and(array_filter($made->getArrayCopy()))
        ->toBeEmpty();
})->with(resolverChangesOfLaravelClass())->with([
    'rule set',
    'form request',
]);

/**
 * Validates the data at an entry point, and gives the validated data.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return Closure(): mixed
 */
function resolverEntryPoint(string $entryPoint, array $rules, array $data): Closure
{
    return match ($entryPoint) {
        'rule set' => static fn (): array => RuleSet::from($rules)->validate($data),
        'form request' => static function () use ($rules, $data): mixed {
            $request = createFormRequest($rules, $data);
            $request->validateResolved();

            return $request->validated();
        },
        default => throw new InvalidArgumentException($entryPoint),
    };
}

it("validates in Laravel's class when the exponent check of the resolver applies, as Laravel does", function (string $case, string $entryPoint): void {
    [$rules, $data] = match ($case) {
        'a value in scientific notation' => [['size' => 'numeric|gt:0'], ['size' => '5e1']],
        'a compared value in scientific notation' => [['size' => 'numeric|gt:min', 'min' => 'numeric'], ['size' => '50', 'min' => '1e1']],
        default => throw new InvalidArgumentException($case),
    };
    /** @var ArrayObject<int, array<array-key, mixed>> $made */
    $made = new ArrayObject();
    Validator::resolver(static function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use ($made): BaseValidator {
        $made[] = $rules;

        return (new BaseValidator($translator, $data, $rules, $messages, $attributes))
            ->ensureExponentWithinAllowedRangeUsing(static fn (int $scale): bool => $scale <= 0);
    });

    $outcome = static function (Closure $validate): array {
        try {
            return resolverChangeOutcome($validate);
        } catch (MathException $mathException) {
            return [$mathException::class, [], []];
        }
    };

    $laravel = $outcome(static fn (): array => Validator::make($data, $rules)->validate());

    expect($outcome(resolverEntryPoint($entryPoint, $rules, $data)))->toBe($laravel)
        ->and(array_filter($made->getArrayCopy()))->not->toBeEmpty();
})->with([
    'a value in scientific notation',
    'a compared value in scientific notation',
])->with([
    'rule set',
    'form request',
]);

it('gives the resolver the messages and attribute names of the caller, as Laravel does', function (string $entryPoint): void {
    Validator::resolver(static fn (Translator $translator, array $data, array $rules, array $messages, array $attributes): BaseValidator => new BaseValidator(
        $translator,
        $data,
        $rules,
        array_merge($messages, ['required' => 'Resolver :attribute.']),
        ['name' => 'resolver name'] + $attributes,
    ));
    $rules = ['name' => 'required', 'kind' => 'required', 'items' => 'array', 'items.*.name' => 'required'];
    $data = ['name' => '', 'kind' => '', 'items' => [['name' => 'x'], ['name' => '']]];
    $messages = ['required' => 'Caller :attribute.', 'items.*.name.required' => 'Caller item :attribute.'];
    $attributes = ['name' => 'caller name', 'kind' => 'caller kind', 'items.*.name' => 'item name'];

    $laravel = resolverChangeOutcome(static fn (): array => Validator::make($data, $rules, $messages, $attributes)->validate());
    $package = resolverChangeOutcome(match ($entryPoint) {
        'rule set' => static fn (): array => RuleSet::from($rules)->validate($data, $messages, $attributes),
        'form request' => static function () use ($rules, $data, $messages, $attributes): mixed {
            $formRequest = new class extends FormRequest {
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
            };
            $formRequest::$testRules = $rules;
            $formRequest::$testMessages = $messages;
            $formRequest::$testAttributes = $attributes;
            $request = bootFormRequest($formRequest, $data);
            $request->validateResolved();

            return $request->validated();
        },
        default => throw new InvalidArgumentException($entryPoint),
    });

    expect($laravel[1])->toBe([
        'name' => ['Resolver resolver name.'],
        'kind' => ['Resolver caller kind.'],
        'items.1.name' => ['Caller item item name.'],
    ])->and($package)->toBe($laravel);
})->with([
    'rule set',
    'form request',
]);
