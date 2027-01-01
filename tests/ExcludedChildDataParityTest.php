<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Laravel removes the data of an excluded field, and of the fields below it,
// after its loop. A rule in the loop still reads that data: a rule that reads
// getData(), and a rule such as required_with that reads another field. Laravel
// up to 13.49 removes a field below an excluded field when its loop reaches
// that field. The package does not follow it there.
// =========================================================================

final class DataReadingRule implements ValidationRule, ValidatorAwareRule
{
    /** @var list<array{string, mixed}> */
    public static array $reads = [];

    private ?Validator $validator = null;

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        self::$reads[] = [$attribute, $this->validator?->getData()['items'] ?? null];
    }
}

final class DataReadingRequest extends FluentFormRequest
{
    /** @var array<string, mixed> */
    public static array $testRules = [];

    public static bool $stopOnFirst = false;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $this->stopOnFirstFailure = self::$stopOnFirst;

        return self::$testRules;
    }
}

/**
 * @param  string|array<array-key, mixed>  $exclude  an exclude rule as a string or as a tuple
 * @return array<string, mixed>
 */
function excludedChildDataRules(string|array $exclude): array
{
    return [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.flag' => 'nullable|integer',
        'items.*.details' => is_array($exclude) ? ['nullable', $exclude, 'array'] : 'nullable|' . $exclude . '|array',
        'items.*.details.message' => 'nullable|string',
        'items.*.details.tags' => 'nullable|array',
        'items.*.details.tags.*' => 'string',
        'items.*.other' => 'required_with:items.*.details.message',
        'items.*.check' => ['required', new DataReadingRule()],
    ];
}

/**
 * @return array<string, mixed>
 */
function excludedChildDataPayload(): array
{
    return ['items' => [
        ['type' => 'b', 'flag' => 1, 'check' => 1, 'details' => ['message' => 'm', 'tags' => ['t']]],
        ['type' => 'a', 'other' => 'o', 'check' => 1, 'details' => ['message' => 'm', 'tags' => ['t']]],
        ['type' => 'a', 'check' => 1, 'details' => ['message' => 'm']],
    ]];
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function excludedChildDataNativeOutcome(array $rules, array $data, bool $stopOnFirstFailure): array
{
    DataReadingRule::$reads = [];
    $validator = validator($data, $rules)->stopOnFirstFailure($stopOnFirstFailure);
    $outcome = $validator->fails() ? ['errors' => $validator->errors()->toArray()] : ['validated' => $validator->validated()];

    return [...$outcome, 'reads' => DataReadingRule::$reads];
}

/**
 * @return array<string, array{string|list<string>}>
 */
function excludedChildDataExcludes(): array
{
    return [
        'exclude_unless' => ['exclude_unless:items.*.type,a'],
        'exclude_if' => ['exclude_if:items.*.type,b'],
        'Laravel decides, exclude_with' => ['exclude_with:items.*.flag'],
        'tuple exclude_unless' => [['exclude_unless', 'items.*.type', 'a']],
        'Laravel decides, tuple exclude_with' => [['exclude_with', 'items.*.flag']],
    ];
}

it('keeps the data below an excluded field in the loop of a form request', function (string|array $exclude, bool $stopOnFirstFailure): void {
    $rules = excludedChildDataRules($exclude);
    $data = excludedChildDataPayload();

    DataReadingRule::$reads = [];
    DataReadingRequest::$testRules = $rules;
    DataReadingRequest::$stopOnFirst = $stopOnFirstFailure;
    $request = bootFormRequest(new DataReadingRequest(), $data);

    expect((fn () => $this->getValidatorInstance())->call($request))->toBeInstanceOf(OptimizedValidator::class)->not->toBeInstanceOf(PrevalidatedValidator::class);

    try {
        $request->validateResolved();
        $outcome = ['validated' => $request->validated()];
    } catch (ValidationException $validationException) {
        $outcome = ['errors' => $validationException->errors()];
    }

    expect([...$outcome, 'reads' => DataReadingRule::$reads])->toBe(excludedChildDataNativeOutcome($rules, $data, $stopOnFirstFailure));
})->skip(fn (): bool => ! laravelKeepsExcludedChildren(), 'Laravel removes the fields below an excluded field while its loop runs.')->with(excludedChildDataExcludes())->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);

it('keeps the data below an excluded field in the loop of FluentValidator', function (string|array $exclude, bool $stopOnFirstFailure): void {
    $rules = excludedChildDataRules($exclude);
    $data = excludedChildDataPayload();

    DataReadingRule::$reads = [];
    $validator = (new class ($data, $rules) extends FluentValidator {})->stopOnFirstFailure($stopOnFirstFailure);
    $outcome = $validator->fails() ? ['errors' => $validator->errors()->toArray()] : ['validated' => $validator->validated()];

    expect($validator)->toBeInstanceOf(OptimizedValidator::class)
        ->and([...$outcome, 'reads' => DataReadingRule::$reads])->toBe(excludedChildDataNativeOutcome($rules, $data, $stopOnFirstFailure));
})->skip(fn (): bool => ! laravelKeepsExcludedChildren(), 'Laravel removes the fields below an excluded field while its loop runs.')->with(excludedChildDataExcludes())->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);

/**
 * @return array<string, array{array<string, mixed>, array<string, mixed>}>
 */
function excludedChildDataShapes(): array
{
    $data = excludedChildDataPayload();

    return [
        'excluded child before its excluded parent' => [[
            'items' => 'array',
            'items.*.type' => 'required|string|in:a,b',
            'items.*.details.message' => 'nullable|exclude_unless:items.*.type,a|string',
            'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
            'items.*.details.tags' => 'nullable|exclude_unless:items.*.type,a|array',
            'items.*.other' => 'required_with:items.*.details.tags',
            'items.*.check' => ['required', new DataReadingRule()],
        ], $data],
        'excluded child after its excluded parent' => [[
            'items' => 'array',
            'items.*.type' => 'required|string|in:a,b',
            'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
            'items.*.details.message' => 'nullable|exclude_unless:items.*.type,a|string',
            'items.*.other' => 'required_with:items.*.details.message',
            'items.*.check' => ['required', new DataReadingRule()],
        ], $data],
        'child with an exclude rule that does not match, below a parent that Laravel decides' => [[
            'items' => 'array',
            'items.*.type' => 'required|string|in:a,b',
            'items.*.details' => 'nullable|exclude_with:items.*.flag|array',
            'items.*.details.message' => 'nullable|exclude_if:items.*.type,c|string',
            'items.*.other' => 'required_with:items.*.details.message',
            'items.*.check' => ['required', new DataReadingRule()],
        ], $data],
        'child with an exclude rule that matches, below a parent that Laravel decides' => [[
            'items' => 'array',
            'items.*.type' => 'required|string|in:a,b',
            'items.*.details' => 'nullable|exclude_with:items.*.flag|array',
            'items.*.details.message' => 'exclude_if:items.*.type,b|string',
            'items.*.other' => 'required_with:items.*.details.message',
            'items.*.check' => ['required', new DataReadingRule()],
        ], $data],
        'top-level child with an exclude rule that does not match, below a parent that Laravel decides' => [[
            'flag' => 'nullable|integer',
            'details' => 'exclude_with:flag|array',
            'details.message' => 'exclude_if:flag,2|nullable|string',
            'other' => 'exclude_without:details|required',
            'items' => 'array',
            'items.*.check' => ['required', new DataReadingRule()],
        ], ['flag' => 1, 'details' => ['message' => 'm'], 'items' => [['check' => 1]]]],
        'top-level parent that Laravel decides' => [[
            'flag' => 'nullable|integer',
            'details' => 'nullable|exclude_with:flag|array',
            'details.message' => 'nullable|string',
            'other' => 'required_with:details.message',
            'items' => 'array',
            'items.*.check' => ['required', new DataReadingRule()],
        ], ['flag' => 1, 'details' => ['message' => 'm'], 'items' => [['check' => 1]]]],
        'top-level parent' => [[
            'type' => 'required|in:a,b',
            'details' => 'nullable|exclude_unless:type,a|array',
            'details.message' => 'nullable|string',
            'other' => 'required_with:details.message',
            'items' => 'array',
            'items.*.check' => ['required', new DataReadingRule()],
        ], ['type' => 'b', 'details' => ['message' => 'm'], 'items' => [['check' => 1]]]],
    ];
}

it('keeps the data below an excluded field as Laravel does for each shape', function (array $rules, array $data, bool $stopOnFirstFailure, bool $fluentValidator): void {
    $rules = array_combine(array_map(strval(...), array_keys($rules)), $rules);
    $data = array_combine(array_map(strval(...), array_keys($data)), $data);
    DataReadingRule::$reads = [];

    if ($fluentValidator) {
        // FluentValidator keeps unvalidated item keys in validated(), see KnownDifferencesTest.
        $validator = (new class ($data, $rules) extends FluentValidator {})->stopOnFirstFailure($stopOnFirstFailure);
        $validator->passes();
        $outcome = ['errors' => $validator->errors()->toArray(), 'reads' => DataReadingRule::$reads];
        $native = excludedChildDataNativeOutcome($rules, $data, $stopOnFirstFailure);

        expect($outcome)->toBe(['errors' => $native['errors'] ?? [], 'reads' => $native['reads']]);

        return;
    }

    DataReadingRequest::$testRules = $rules;
    DataReadingRequest::$stopOnFirst = $stopOnFirstFailure;
    $request = bootFormRequest(new DataReadingRequest(), $data);

    try {
        $request->validateResolved();
        $outcome = ['validated' => $request->validated()];
    } catch (ValidationException $validationException) {
        $outcome = ['errors' => $validationException->errors()];
    }

    expect([...$outcome, 'reads' => DataReadingRule::$reads])->toBe(excludedChildDataNativeOutcome($rules, $data, $stopOnFirstFailure));
})->skip(fn (): bool => ! laravelKeepsExcludedChildren(), 'Laravel removes the fields below an excluded field while its loop runs.')->with(excludedChildDataShapes())->with([
    'all failures' => [false],
    'stop on first failure' => [true],
])->with([
    'form request' => [false],
    'FluentValidator' => [true],
]);

it('gives a dependent rule on a field below an excluded field the result of Laravel', function (string $dependentRule, bool $stopOnFirstFailure): void {
    $rules = [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
        'items.*.details.message' => 'nullable|string',
        'items.*.other' => $dependentRule,
        'items.*.check' => ['required', new DataReadingRule()],
    ];
    $data = ['items' => [
        ['type' => 'b', 'check' => 1, 'details' => ['message' => 'm']],
        ['type' => 'a', 'check' => 1, 'details' => ['message' => 'm'], 'other' => 'o'],
    ]];

    DataReadingRule::$reads = [];
    DataReadingRequest::$testRules = $rules;
    DataReadingRequest::$stopOnFirst = $stopOnFirstFailure;
    $request = bootFormRequest(new DataReadingRequest(), $data);

    try {
        $request->validateResolved();
        $outcome = ['validated' => $request->validated()];
    } catch (ValidationException $validationException) {
        $outcome = ['errors' => $validationException->errors()];
    }

    expect([...$outcome, 'reads' => DataReadingRule::$reads])->toBe(excludedChildDataNativeOutcome($rules, $data, $stopOnFirstFailure));
})->skip(fn (): bool => ! laravelKeepsExcludedChildren(), 'Laravel removes the fields below an excluded field while its loop runs.')->with([
    'required_with' => ['nullable|required_with:items.*.details.message'],
    'required_without' => ['required_without:items.*.details.message'],
    'required_if' => ['required_if:items.*.details.message,m'],
    'required_unless' => ['required_unless:items.*.details.message,m'],
    'exclude_unless' => ['exclude_unless:items.*.details.message,m|required|string'],
])->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);

it('keeps the data below an excluded field in a second run of FluentValidator', function (array $rules, array $data): void {
    $rules = array_combine(array_map(strval(...), array_keys($rules)), $rules);
    $data = array_combine(array_map(strval(...), array_keys($data)), $data);

    $runTwice = static function (Validator $validator): array {
        DataReadingRule::$reads = [];
        $first = [$validator->passes(), $validator->errors()->toArray()];
        $second = [$validator->passes(), $validator->errors()->toArray()];

        return [$first, $second, DataReadingRule::$reads];
    };

    $ours = $runTwice(new class ($data, $rules) extends FluentValidator {});

    expect($ours)->toBe($runTwice(ValidatorFacade::make($data, $rules)));
})->skip(fn (): bool => ! laravelKeepsExcludedChildren(), 'Laravel removes the fields below an excluded field while its loop runs.')->with(excludedChildDataShapes());

it('keeps the exclusions of an earlier run after setData, as Laravel does', function (array $rules, bool $stopOnFirstFailure): void {
    $rules = array_combine(array_map(strval(...), array_keys($rules)), $rules);
    $first = ['items' => [
        ['type' => 'b', 'check' => 1, 'details' => ['message' => 'm', 'tags' => ['t']]],
        ['type' => 'a', 'check' => 1, 'other' => 'o', 'details' => ['message' => 'm']],
    ]];
    $second = ['items' => [
        ['type' => 'a', 'check' => 1, 'other' => 'o', 'details' => ['message' => 'm', 'tags' => ['t']]],
        ['type' => 'b', 'check' => 1, 'details' => ['message' => 'm']],
    ]];

    $runAfterSetData = static function (Validator $validator) use ($second, $stopOnFirstFailure): array {
        $validator->stopOnFirstFailure($stopOnFirstFailure);
        $validator->passes();
        $validator->setData($second);

        $dataInAfterHook = null;
        $validator->after(static function (Validator $validator) use (&$dataInAfterHook): void {
            $dataInAfterHook = $validator->getData();
        });

        DataReadingRule::$reads = [];
        $passes = $validator->passes();

        return [$passes, $validator->errors()->toArray(), DataReadingRule::$reads, $dataInAfterHook, $validator->getData(), $passes ? $validator->validated() : null];
    };

    // The factory leaves out unvalidated array keys; a validator made with `new` keeps them.
    $fluentValidator = new class ($first, $rules) extends FluentValidator {};
    $fluentValidator->excludeUnvalidatedArrayKeys = true;

    expect($runAfterSetData($fluentValidator))->toBe($runAfterSetData(ValidatorFacade::make($first, $rules)));
})->skip(fn (): bool => ! laravelKeepsExcludedChildren(), 'Laravel removes the fields below an excluded field while its loop runs.')->with([
    'exclude_unless' => [excludedChildDataRules('exclude_unless:items.*.type,a')],
    'excluded child after its excluded parent' => [excludedChildDataShapes()['excluded child after its excluded parent'][0]],
    'excluded child before its excluded parent' => [excludedChildDataShapes()['excluded child before its excluded parent'][0]],
    'no rule left in the loop' => [[
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.check' => 'integer',
        'items.*.other' => 'nullable|string',
        'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
    ]],
    'reader before the excluded field' => [[
        'items.*.check' => ['required', new DataReadingRule()],
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.other' => 'nullable|string',
        'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
    ]],
    'a failure before the excluded field' => [[
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.check' => 'integer',
        'items.*.other' => 'required|string',
        'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
    ]],
])->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);

it('gives a rule the field below an excluded field on each version of Laravel', function (string $exclude): void {
    $rules = [
        'items' => 'array',
        'items.*.type' => 'required|string',
        'items.*.details' => $exclude . '|array',
        'items.*.details.message' => 'string',
        'items.*.other' => 'required_with:items.*.details.message',
        'items.*.note' => 'exclude_without:items.*.details.message|string',
    ];
    $item = ['type' => 'b', 'details' => ['message' => 'm'], 'note' => 'n'];
    $outcomes = static function (array $data) use ($rules): array {
        $data = stringKeyed($data);

        return [
            validationOutcome(static fn (): array => RuleSet::from($rules)->validate($data)),
            validationOutcome(static fn (): array => validatedFormRequestData(createFormRequest($rules, $data))),
            validationOutcome(static fn (): array => validatedFormRequestData(createFullPathFormRequest($rules, $data))),
            validationOutcome(static function () use ($rules, $data): array {
                $validator = new class ($data, $rules) extends FluentValidator {};
                $validator->excludeUnvalidatedArrayKeys = true;

                return $validator->validate();
            }),
        ];
    };

    $errors = ['items.0.other' => ['The items.0.other field is required when items.0.details.message is present.']];
    $validated = ['items' => [['type' => 'b', 'other' => 'o', 'note' => 'n']]];

    expect($outcomes(['items' => [$item]]))->toBe([$errors, $errors, $errors, $errors])
        ->and($outcomes(['items' => [[...$item, 'other' => 'o']]]))->toEqual([$validated, $validated, $validated, $validated]);
})->with([
    'the package decides' => ['exclude_unless:items.*.type,a'],
    'Laravel decides' => ['exclude_with:items.*.type'],
]);

it('gives a rule without a wildcard the field below an excluded field on each version of Laravel', function (array $moreRules, array $moreData, bool $stopOnFirstFailure): void {
    $rules = stringKeyed([
        'type' => 'required|string',
        'address' => 'exclude_if:type,pickup|array',
        'address.street' => 'string',
        'billing' => 'required_with:address.street',
        ...$moreRules,
    ]);
    $data = stringKeyed(['type' => 'pickup', 'address' => ['street' => 'Main St'], ...$moreData]);
    $outcomes = static function (array $data) use ($rules, $stopOnFirstFailure): array {
        $data = stringKeyed($data);

        return [
            validationOutcome(static fn (): array => ($stopOnFirstFailure ? RuleSet::from($rules)->stopOnFirstFailure() : RuleSet::from($rules))->validate($data)),
            validationOutcome(static fn (): array => validatedFormRequestData(createFormRequest($rules, $data))),
            validationOutcome(static fn (): array => (new class ($data, $rules) extends FluentValidator {})->stopOnFirstFailure($stopOnFirstFailure)->validate()),
        ];
    };

    $errors = ['billing' => ['The billing field is required when address.street is present.']];
    $validated = ['type' => 'pickup', 'billing' => 'b', ...$moreData];

    expect($outcomes($data))->toBe([$errors, $errors, $errors])
        ->and($outcomes([...$data, 'billing' => 'b']))->toEqual([$validated, $validated, $validated]);
})->with([
    'without a wildcard rule' => [[], []],
    'with a wildcard rule' => [['items' => 'array', 'items.*' => 'integer'], ['items' => [1]]],
])->with([
    'all errors' => [false],
    'stop on first failure' => [true],
]);

it('reads the boolean rule of a field below an excluded field on each version of Laravel', function (): void {
    $rules = [
        'items' => 'array',
        'items.*.p' => 'required',
        'items.*.a' => 'exclude_if:items.*.p,1|array',
        'items.*.a.same' => 'boolean',
        'items.*.b' => 'required_if:items.*.a.same,true',
    ];

    expect(RuleSet::from($rules)->check(['items' => [['p' => '1', 'a' => ['same' => '1']]]])->errors()->keys())->toBe(['items.0.b']);
});

it('keeps the data of a new run after a run that threw', function (): void {
    $rules = [
        'type' => 'required',
        'post.details' => 'exclude_with:type|array',
        'post.details.message' => static function (): void {},
        'check' => static fn (): never => throw new RuntimeException(),
    ];
    $data = ['type' => 'b', 'post' => ['details' => ['message' => 'm']], 'check' => 1];
    $validator = new class ($data, $rules) extends FluentValidator {};

    expect(static fn (): bool => $validator->passes())->toThrow(RuntimeException::class);

    $validator->setRules(['post' => 'array'])->setData($data);

    expect($validator->passes())->toBeTrue()
        ->and($validator->getData())->toBe($data);
});

it('removes the data below an excluded field in the run after setData', function (): void {
    $data = ['type' => 'b', 'details' => ['message' => 'm']];
    $validator = new class ($data, ['type' => 'required', 'details' => 'exclude_with:type|array', 'details.message' => 'string']) extends FluentValidator {};
    $validator->passes();
    $validator->setData($data)->passes();

    expect($validator->getData())->toBe(['type' => 'b']);
});

it('runs each after hook once in each run, also after a run that threw', function (): void {
    $throws = true;
    $rules = [
        'type' => 'required',
        'details' => 'exclude_with:type|array',
        'details.message' => 'string',
        'check' => static function () use (&$throws): void {
            throw_if($throws, RuntimeException::class);
        },
    ];
    $data = ['type' => 'b', 'details' => ['message' => 'm'], 'check' => 1];
    $validator = new class ($data, $rules) extends FluentValidator {};
    $seen = [];
    $validator->after(static function (Validator $validator) use (&$seen): void {
        $seen[] = $validator->getData();
    });

    expect(static fn (): bool => $validator->passes())->toThrow(RuntimeException::class);

    $throws = false;
    $validator->passes();
    $validator->passes();

    expect($seen)->toBe(array_fill(0, 2, ['type' => 'b', 'check' => 1]))
        ->and($validator->validated())->toBe(['type' => 'b', 'check' => 1]);
});

it('removes an excluded value below a data key with a special character', function (string $key, array $rules, array $item): void {
    /** @var array<string, mixed> $rules */
    $data = ['items' => [['k' => 'a', 'tags' => [$key => ['v' => 1, 'w' => 2]]]]];
    $request = createFormRequest($rules, $data);
    $request->validateResolved();

    // Before 12.77 and 13.47, Laravel keeps the value for a key with a dot or an asterisk. The package keeps it only for a dot.
    $expected = $key === 'x.y' ? ValidatorFacade::make($data, $rules)->validate() : ['items' => [$item]];

    expect(RuleSet::from($rules)->validate($data))->toBe($expected)
        ->and($request->validated())->toBe($expected);
})->with([
    'a dot' => ['x.y'],
    'an asterisk' => ['x*y'],
    'only an asterisk' => ['*'],
    'a backslash' => ['x\\y'],
    'no special character' => ['xy'],
])->with([
    'exclude' => [['items' => 'array', 'items.*.tags.*' => 'exclude'], ['k' => 'a', 'tags' => []]],
    'exclude_with' => [['items' => 'array', 'items.*.tags.*' => 'exclude_with:items.*.k'], ['k' => 'a', 'tags' => []]],
    'Rule::excludeIf()' => [['items' => 'array', 'items.*.tags.*' => [Rule::excludeIf(true)]], ['k' => 'a', 'tags' => []]],
]);

it('removes an excluded field below a data key with a dot and keeps the field next to it', function (): void {
    $rules = ['items' => 'array', 'items.*.tags' => 'array', 'items.*.tags.*.v' => 'exclude_with:items.*.k', 'items.*.tags.*.w' => 'integer'];
    $data = ['items' => [['k' => 'a', 'tags' => ['x.y' => ['v' => 1, 'w' => 2]]]]];

    expect(RuleSet::from($rules)->validate($data))->toBe(ValidatorFacade::make($data, $rules)->validate());
});

it('keeps a field that is excluded only below a data key that is an asterisk', function (): void {
    $version = app()->version();

    if (version_compare($version, version_compare($version, '13', '<') ? '12.77' : '13.47', '<')) {
        $this->markTestSkipped('Laravel names an excluded field below such a key as it names a wildcard.');
    }

    $rules = ['items' => 'array', 'items.*.tags.*.v' => 'exclude_if:items.*.tags.*.k,1', 'items.*.tags.*.k' => 'integer'];
    $data = ['items' => [['tags' => ['*' => ['k' => 1, 'v' => 1], 'b' => ['k' => 2, 'v' => 2]]]]];
    $request = createFormRequest($rules, $data);
    $request->validateResolved();

    expect(RuleSet::from($rules)->validate($data)['items'][0]['tags']['b'])->toEqual(['k' => 2, 'v' => 2])
        ->and($request->validated()['items'][0]['tags']['b'])->toEqual(['k' => 2, 'v' => 2]);
});

it('keeps a list whose only item fields are excluded when a rule key holds an escaped dot', function (array $rules, array $data): void {
    assertEntryPointParity(stringKeyed(['a\.b' => 'nullable', ...$rules]), stringKeyed(['a.b' => '1', ...$data]), passes: true);
})->with([
    'every item field with a rule is excluded' => [['items' => 'array', 'items.*.x' => 'exclude'], ['items' => [['x' => 1, 'y' => 2], ['x' => 3]]]],
    'the excluded field is absent' => [['items' => 'array', 'items.*.x' => 'exclude'], ['items' => [['y' => 2]]]],
    'every item is excluded' => [['items' => 'array', 'items.*' => 'exclude', 'items.*.x' => 'integer'], ['items' => [['x' => 1]]]],
    'the field of one item is excluded' => [['items' => 'array', 'items.*.x' => 'exclude_if:items.*.y,2|integer'], ['items' => [['x' => 1, 'y' => 2], ['x' => 3, 'y' => 1]]]],
    'a list in an item' => [['items.*.tags' => 'array', 'items.*.tags.*.x' => 'exclude'], ['items' => [['tags' => [['x' => 1, 'y' => 2]]]]]],
    'a field with a dot in its key' => [['items' => 'array', 'items.*.c\.d' => 'exclude'], ['items' => [['c.d' => 1, 'y' => 2]]]],
    'a field without a wildcard' => [['address' => 'array', 'address.x' => 'exclude', 'items.*.x' => 'integer'], ['address' => ['x' => 1, 'y' => 2], 'items' => [['x' => 1]]]],
]);

it('keeps a list whose only item field is excluded next to an object', function (): void {
    $rules = ['author.name' => 'nullable', 'items' => 'array', 'items.*.x' => 'exclude'];
    $data = ['author' => (object) ['name' => 'a'], 'items' => [['x' => 1, 'y' => 2]]];

    assertEntryPointParity($rules, $data, passes: true);
});
