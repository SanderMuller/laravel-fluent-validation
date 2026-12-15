<?php declare(strict_types=1);

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;

/**
 * The state of a validator that ran, read in the given order. Laravel
 * removes the data and rules of an excluded attribute while it runs, so
 * the first read sees the same state as a later one.
 *
 * @param  list<string>  $order
 * @return array<string, mixed>
 */
function excludedAttributeState(BaseValidator $validator, array $order): array
{
    $state = [];

    foreach ($order as $read) {
        $state[$read] = match ($read) {
            'data' => $validator->getData(),
            'valid' => $validator->valid(),
            'rules' => $validator->getRules(),
            'failed' => $validator->failed(),
            'errors' => $validator->errors()->toArray(),
            default => throw new InvalidArgumentException($read),
        };
    }

    try {
        $state['validated'] = $validator->validated();
    } catch (ValidationException) {
        $state['validated'] = 'fails';
    }

    return $state;
}

/**
 * @return array<string, array{array<string, mixed>, array<string, mixed>}>
 */
function excludedAttributeCases(): array
{
    return [
        'a field passes after an exclude rule' => [
            ['flag' => 'nullable', 'other' => 'exclude_if:flag,1|string', 'name' => 'string'],
            ['flag' => 1, 'other' => 'x', 'name' => 'n'],
        ],
        'items pass after an exclude rule' => [
            ['items' => 'array', 'items.*.type' => 'required|string', 'items.*.extra' => 'exclude_unless:items.*.type,keep|required|integer'],
            ['items' => [['type' => 'keep', 'extra' => 1], ['type' => 'drop', 'extra' => 'x']]],
        ],
        'a conditional rule follows an exclude rule' => [
            ['flag' => 'nullable', 'other' => ['exclude_if:flag,1', Rule::when(true, ['string'])], 'name' => 'string'],
            ['flag' => 1, 'other' => 'x', 'name' => 'n'],
        ],
        'a field fails before an exclude rule' => [
            ['title' => 'required', 'other' => 'exclude_if:flag,1|string', 'flag' => 'nullable'],
            ['flag' => 1, 'other' => 'x'],
        ],
        'a field fails after an exclude rule' => [
            ['other' => 'exclude_if:flag,1|string', 'title' => 'required', 'flag' => 'nullable'],
            ['flag' => 1, 'other' => 'x'],
        ],
        'a field fails before excluded items' => [
            ['title' => 'required', 'items' => 'array', 'items.*.type' => 'required|string', 'items.*.extra' => 'exclude_unless:items.*.type,keep|required|integer'],
            ['items' => [['type' => 'keep', 'extra' => 1], ['type' => 'drop', 'extra' => 'x']]],
        ],
        'an item fails before an excluded item' => [
            ['items' => 'array', 'items.*.type' => 'required|string', 'items.*.extra' => 'exclude_unless:items.*.type,keep|required|integer'],
            ['items' => [['type' => 5], ['type' => 'drop', 'extra' => 'x']]],
        ],
        'a rule fails before the exclude rule of its field' => [
            ['a' => 'required|exclude_if:b,1', 'b' => 'nullable'],
            ['b' => 1],
        ],
    ];
}

/**
 * The validator of each entry point of the package, after it ran.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 */
function excludedAttributeValidator(string $entryPoint, array $rules, array $data, bool $stopOnFirstFailure): BaseValidator
{
    if ($entryPoint === 'rule set') {
        $ruleSet = RuleSet::from($rules);

        if ($stopOnFirstFailure) {
            $ruleSet->stopOnFirstFailure();
        }

        $validator = $ruleSet->check($data)->validator();
    } elseif ($entryPoint === 'FluentValidator') {
        $validator = (new class ($data, $rules) extends FluentValidator {})->stopOnFirstFailure($stopOnFirstFailure);
        $validator->passes();
    } else {
        $request = bootFormRequest(new class extends FormRequest {
            use HasFluentRules;

            /** @var array<string, mixed> */
            public static array $testRules = [];

            /** @return array<string, mixed> */
            public function rules(): array
            {
                return self::$testRules;
            }
        }, $data);
        $request::$testRules = $rules;
        (fn (): bool => $this->stopOnFirstFailure = $stopOnFirstFailure)->call($request);

        try {
            $request->validateResolved();
        } catch (ValidationException) {
        }

        $validator = (fn (): mixed => $this->validator)->call($request);
    }

    assert($validator instanceof BaseValidator);

    return $validator;
}

it('removes the data and rules of an excluded attribute as Laravel does', function (string $entryPoint, string $case, bool $stopOnFirstFailure, string $firstRead): void {
    [$rules, $data] = excludedAttributeCases()[$case];
    $order = $firstRead === 'data' ? ['data', 'valid', 'rules', 'failed', 'errors'] : ['failed', 'errors', 'rules', 'valid', 'data'];
    $laravel = Validator::make($data, $rules)->stopOnFirstFailure($stopOnFirstFailure);
    $laravel->passes();

    expect(excludedAttributeState(excludedAttributeValidator($entryPoint, $rules, $data, $stopOnFirstFailure), $order))
        ->toBe(excludedAttributeState($laravel, $order));
})->with([
    'rule set',
    'FluentValidator',
    'form request',
])->with(array_keys(excludedAttributeCases()))->with([
    'all errors' => false,
    'stop on first failure' => true,
])->with([
    'data first' => 'data',
    'failed rules first' => 'failed rules',
]);

it('keeps the data that code sets after a run, as Laravel does', function (string $entryPoint, string $case): void {
    [$rules, $data] = excludedAttributeCases()[$case];
    $laravel = Validator::make($data, $rules);
    $laravel->passes();

    $validator = excludedAttributeValidator($entryPoint, $rules, $data, false);

    expect($validator->setData($data)->getData())->toBe($laravel->setData($data)->getData());
})->with([
    'rule set',
    'FluentValidator',
    'form request',
])->with(['a field passes after an exclude rule', 'items pass after an exclude rule', 'a field fails before an exclude rule']);

/**
 * A change that code makes to a validator: a rule on an excluded field, new
 * data that no longer excludes the field, or a read of the rules. Gives what
 * the read returns.
 *
 * @return array<string, Closure(BaseValidator): (array<array-key, mixed>|null)>
 */
function excludedAttributeChanges(string $case): array
{
    $items = $case === 'items pass after an exclude rule';

    return [
        'a rule on an excluded field' => static function (BaseValidator $validator) use ($items): ?array {
            $validator->sometimes($items ? 'items.*.extra' : 'other', 'integer', static fn (): bool => true);

            return null;
        },
        'new data' => static function (BaseValidator $validator) use ($items): ?array {
            $validator->setData($items ? ['items' => [['type' => 'keep', 'extra' => 1], ['type' => 'keep', 'extra' => 'x']]] : ['flag' => 0, 'other' => 5, 'name' => 'n']);

            return null;
        },
        'a read of the rules' => static fn (BaseValidator $validator): array => $validator->getRules(),
    ];
}

/**
 * The validator of an entry point that code changes before it runs, after
 * the run, with what the change returned.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @param  Closure(BaseValidator): (array<array-key, mixed>|null)  $change
 * @return array{BaseValidator, array<array-key, mixed>|null}
 */
function excludedAttributeChangedValidator(string $entryPoint, array $rules, array $data, Closure $change): array
{
    if ($entryPoint === 'FluentValidator') {
        $validator = new class ($data, $rules) extends FluentValidator {};
        $result = $change($validator);
        $validator->passes();

        return [$validator, $result];
    }

    $request = bootFormRequest(new class extends FormRequest {
        use HasFluentRules;

        /** @var array<string, mixed> */
        public static array $testRules = [];

        /** @var Closure(BaseValidator): (array<array-key, mixed>|null) */
        public static Closure $change;

        /** @var array<array-key, mixed>|null */
        public static ?array $result = null;

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return self::$testRules;
        }

        public function withValidator(BaseValidator $validator): void
        {
            self::$result = (self::$change)($validator);
        }
    }, $data);
    $request::$testRules = $rules;
    $request::$change = $change;

    try {
        $request->validateResolved();
    } catch (ValidationException) {
    }

    $validator = (fn (): mixed => $this->validator)->call($request);
    assert($validator instanceof BaseValidator);

    return [$validator, $request::$result];
}

it('changes a validator before it runs as Laravel does', function (string $entryPoint, string $case, string $change): void {
    [$rules, $data] = excludedAttributeCases()[$case];
    $changeValidator = excludedAttributeChanges($case)[$change];
    $laravel = Validator::make($data, $rules);
    $laravelChange = $changeValidator($laravel);
    $laravel->passes();

    [$validator, $result] = excludedAttributeChangedValidator($entryPoint, $rules, $data, $changeValidator);

    expect($result)->toBe($laravelChange)
        ->and(excludedAttributeState($validator, ['errors', 'failed', 'rules', 'data']))
        ->toBe(excludedAttributeState($laravel, ['errors', 'failed', 'rules', 'data']));
})->with([
    'FluentValidator',
    'form request',
])->with(['a field passes after an exclude rule', 'items pass after an exclude rule', 'a conditional rule follows an exclude rule'])->with([
    'a rule on an excluded field',
    'new data',
    'a read of the rules',
]);

it('changes a validator after it ran as Laravel does', function (string $entryPoint, string $case, string $change): void {
    [$rules, $data] = excludedAttributeCases()[$case];
    $changeValidator = excludedAttributeChanges($case)[$change];
    $laravel = Validator::make($data, $rules);
    $laravel->passes();

    $laravelChange = $changeValidator($laravel);
    $laravel->passes();

    $validator = excludedAttributeValidator($entryPoint, $rules, $data, false);
    $result = $changeValidator($validator);
    $validator->passes();

    expect($result)->toBe($laravelChange)
        ->and(excludedAttributeState($validator, ['errors', 'failed', 'rules', 'data']))
        ->toBe(excludedAttributeState($laravel, ['errors', 'failed', 'rules', 'data']));
})->with([
    'rule set',
    'FluentValidator',
    'form request',
])->with(['a field passes after an exclude rule', 'items pass after an exclude rule', 'a conditional rule follows an exclude rule'])->with([
    'a rule on an excluded field',
    'new data',
    'a read of the rules',
]);
