<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\PlayerActionType;
use SanderMuller\FluentValidation\Tests\Fixtures\RemainingRulesProbe;

// =========================================================================
// A rule that reads the rules through the validator during Laravel's loop
// gets the rules that Laravel holds there, also in the optimized validator,
// which takes fast-checked and excluded attributes out of the loop. The read
// changes nothing: the data of an excluded attribute still goes. The rules of
// an excluded attribute, and of those below it, stay until the loop ends.
// =========================================================================

final class RulesReadingRule implements ValidationRule, ValidatorAwareRule
{
    /** @var list<array{list<string>, list<string>, array<string, bool>}> */
    public static array $reads = [];

    /** @var list<array{string, string}> the attributes and rules to ask hasRule() for */
    public static array $asks = [];

    private ?Validator $validator = null;

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->validator instanceof Validator) {
            $has = [];

            foreach (self::$asks as [$field, $rule]) {
                $has[$field . ':' . $rule] = $this->validator->hasRule($field, $rule);
            }

            self::$reads[] = [
                array_map(strval(...), array_keys($this->validator->getRules())),
                array_map(strval(...), array_keys($this->validator->getRulesWithoutPlaceholders())),
                $has,
            ];
        }
    }
}

final class RulesReadingRequest extends FluentFormRequest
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
 * @param  array<string, mixed>  $rules
 * @param  array<array-key, mixed>  $data
 * @return array<string, mixed>
 */
function rulesReadingRequestOutcome(array $rules, array $data, bool $stopOnFirstFailure): array
{
    RulesReadingRule::$reads = [];
    RulesReadingRequest::$testRules = $rules;
    RulesReadingRequest::$stopOnFirst = $stopOnFirstFailure;
    $request = bootFormRequest(new RulesReadingRequest(), $data);

    expect((fn () => $this->getValidatorInstance())->call($request))->toBeInstanceOf(OptimizedValidator::class)->not->toBeInstanceOf(PrevalidatedValidator::class);

    try {
        $request->validateResolved();
        $outcome = ['validated' => $request->validated()];
    } catch (ValidationException $validationException) {
        $outcome = ['errors' => $validationException->errors(), 'failed' => $validationException->validator->failed()];
    }

    return [...$outcome, 'reads' => RulesReadingRule::$reads];
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<array-key, mixed>  $data
 * @return array<string, mixed>
 */
function rulesReadingNativeOutcome(array $rules, array $data, bool $stopOnFirstFailure): array
{
    RulesReadingRule::$reads = [];
    $validator = validator($data, RuleSet::compile(RuleSet::from($rules)->flattenRules()))->stopOnFirstFailure($stopOnFirstFailure);
    $outcome = $validator->fails()
        ? ['errors' => $validator->errors()->toArray(), 'failed' => $validator->failed()]
        : ['validated' => $validator->validated()];

    return [...$outcome, 'reads' => RulesReadingRule::$reads];
}

/**
 * @return array<string, array{array<string, mixed>, array<array-key, mixed>}>
 */
function rulesReadInLoopCases(): array
{
    $items = [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.price' => 'nullable|exclude_unless:items.*.type,a|numeric',
        'items.*.name' => 'required|string|max:20',
        'items.*.status' => ['required', 'string', new Enum(PlayerActionType::class)],
    ];
    $item = static fn (string $type, mixed $price = 5): array => ['type' => $type, 'price' => $price, 'name' => 'n', 'status' => 'play'];

    return [
        'rule after the items' => [[...$items, 'probe' => ['required', new RulesReadingRule()]], ['items' => [$item('a'), $item('b', 'x'), $item('a', 'x')], 'probe' => 'x']],
        'rule before the items' => [['probe' => ['required', new RulesReadingRule()], ...$items], ['probe' => 'x', 'items' => [$item('a'), $item('b', 'x')]]],
        'rule on each item' => [[...$items, 'items.*.check' => ['required', new RulesReadingRule()]], ['items' => [[...$item('a'), 'check' => 1], [...$item('b', 'x'), 'check' => 1]]]],
        'all items pass' => [[...$items, 'probe' => ['required', new RulesReadingRule()]], ['items' => [$item('a'), $item('b', 'x'), $item('b')], 'probe' => 'x']],
        'top-level exclude rule' => [['type' => 'required|in:a,b', 'price' => 'nullable|exclude_unless:type,a|numeric', 'name' => 'required|string', 'probe' => ['required', new RulesReadingRule()]], ['type' => 'b', 'price' => 'x', 'name' => 'n', 'probe' => 'x']],
        'fluent rules' => [[
            'items' => FluentRule::array()->required()->each([
                'type' => FluentRule::string()->required()->in(['a', 'b']),
                'price' => FluentRule::numeric()->nullable()->requiredIf('items.*.type', 'a')->excludeUnless('items.*.type', 'a'),
            ]),
            'probe' => ['required', new RulesReadingRule()],
        ], ['items' => [['type' => 'a', 'price' => 1], ['type' => 'b', 'price' => 'x']], 'probe' => 'x']],
        'children of an excluded parent' => [[
            'items' => 'array',
            'items.*.type' => 'required|string|in:a,b',
            'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
            'items.*.details.message' => 'nullable|string',
            'items.*.details.level' => 'nullable|string',
            'probe' => ['required', new RulesReadingRule()],
        ], ['items' => [['type' => 'a', 'details' => ['message' => 'm']], ['type' => 'b', 'details' => ['message' => 'm', 'level' => 'l']]], 'probe' => 'x']],
        'dotted data key' => [['items' => 'array', 'items.*' => 'string', 'probe' => ['required', new RulesReadingRule()]], ['items' => ['a.b' => 'x', 'c' => 'y'], 'probe' => 'x']],
    ];
}

it('gives a rule that reads the rules in the loop what Laravel gives it', function (array $rules, array $data, bool $stopOnFirstFailure): void {
    $rules = array_combine(array_map(strval(...), array_keys($rules)), $rules);
    RulesReadingRule::$asks = [['items.0.name', 'Required'], ['items.1.price', 'Numeric'], ['items.0.status', 'Required'], ['items.1.details.message', 'String'], ['price', 'Numeric'], ['items.0.price', 'Numeric']];

    expect(rulesReadingRequestOutcome($rules, $data, $stopOnFirstFailure))->toBe(rulesReadingNativeOutcome($rules, $data, $stopOnFirstFailure));
})->with(rulesReadInLoopCases())->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);

it('gives an extension that reads the rules in the loop what Laravel gives it', function (bool $stopOnFirstFailure): void {
    ValidatorFacade::extend('reads_rules', static function (string $attribute, mixed $value, array $parameters, Validator $validator): bool {
        RulesReadingRule::$reads[] = [
            array_map(strval(...), array_keys($validator->getRules())),
            array_map(strval(...), array_keys($validator->getRulesWithoutPlaceholders())),
            ['items.0.price:Numeric' => $validator->hasRule('items.0.price', 'Numeric')],
        ];

        return true;
    });
    $rules = [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.price' => 'nullable|exclude_unless:items.*.type,a|numeric',
        'probe' => 'required|reads_rules',
        // A validator-aware rule keeps the request from validating in RuleSet first.
        'fallback' => ['required', new RemainingRulesProbe()],
    ];
    $data = ['items' => [['type' => 'a', 'price' => 1], ['type' => 'b', 'price' => 'x']], 'probe' => 'x', 'fallback' => 'x'];
    RulesReadingRule::$asks = [];

    expect(rulesReadingRequestOutcome($rules, $data, $stopOnFirstFailure))->toBe(rulesReadingNativeOutcome($rules, $data, $stopOnFirstFailure));
})->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);

final class AfterHookReadingRequest extends FluentFormRequest
{
    /** @var array<string, mixed> */
    public static array $testRules = [];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::$testRules;
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [recordRulesAfterLoop(...)];
    }
}

function recordRulesAfterLoop(Validator $validator): void
{
    RulesReadingRule::$reads[] = [
        array_map(strval(...), array_keys($validator->getRules())),
        array_map(strval(...), array_keys($validator->getRulesWithoutPlaceholders())),
        ['items.1.price:Numeric' => $validator->hasRule('items.1.price', 'Numeric')],
    ];
}

it('gives an after hook the rules that Laravel holds after its loop', function (array $data, bool $ruleSetFirst): void {
    $rules = [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.price' => 'nullable|exclude_unless:items.*.type,a|numeric',
        'items.*.name' => 'required|string',
        // A validator-aware rule keeps the request from validating in RuleSet first.
        ...($ruleSetFirst ? [] : ['fallback' => ['required', new RemainingRulesProbe()]]),
    ];
    $data['fallback'] = 'x';

    RulesReadingRule::$reads = [];
    AfterHookReadingRequest::$testRules = $rules;
    $request = bootFormRequest(new AfterHookReadingRequest(), $data);

    $validator = (fn () => $this->getValidatorInstance())->call($request);
    expect($validator)->toBeInstanceOf(OptimizedValidator::class)
        ->and($validator::class === PrevalidatedValidator::class)->toBe($ruleSetFirst);

    try {
        $request->validateResolved();
        $outcome = ['validated' => $request->validated()];
    } catch (ValidationException $validationException) {
        $outcome = ['errors' => $validationException->errors()];
    }

    $outcome['reads'] = RulesReadingRule::$reads;

    RulesReadingRule::$reads = [];
    $native = validator($data, $rules)->after(recordRulesAfterLoop(...));
    $nativeOutcome = $native->fails() ? ['errors' => $native->errors()->toArray()] : ['validated' => $native->validated()];
    $nativeOutcome['reads'] = RulesReadingRule::$reads;

    expect($outcome)->toBe($nativeOutcome);
})->with([
    'all items pass' => [['items' => [['type' => 'a', 'price' => 1, 'name' => 'n'], ['type' => 'b', 'price' => 'x', 'name' => 'n']]]],
    'an item fails' => [['items' => [['type' => 'a', 'price' => 'x', 'name' => 'n'], ['type' => 'b', 'price' => 'x', 'name' => 'n']]]],
])->with(['RuleSet first' => [true], 'the full path' => [false]]);

it('gives a rule the rules of each run when the validator runs again', function (): void {
    $rules = [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.price' => 'nullable|exclude_unless:items.*.type,a|numeric',
        'probe' => ['required', new RulesReadingRule()],
    ];
    $data = ['items' => [['type' => 'a', 'price' => 1], ['type' => 'b', 'price' => 'x']], 'probe' => 'x', 'extra' => 'e'];
    RulesReadingRule::$asks = [['extra', 'Required']];
    $run = static function (ValidatorContract $validator): array {
        RulesReadingRule::$reads = [];
        $validator->fails();
        $validator->sometimes('extra', 'required', static fn (): bool => true);
        $validator->fails();

        return RulesReadingRule::$reads;
    };

    $request = bootFormRequest(new RulesReadingRequest(), $data);
    RulesReadingRequest::$testRules = $rules;
    RulesReadingRequest::$stopOnFirst = false;
    $validator = (fn () => $this->getValidatorInstance())->call($request);

    expect($validator)->toBeInstanceOf(OptimizedValidator::class)
        ->and($run($validator))->toBe($run(validator($data, $rules)));
});

/**
 * @return array<string, array{array<string, mixed>, array<array-key, mixed>}>
 */
function excludedChildrenCases(): array
{
    $reader = static fn (): array => ['required', new RulesReadingRule()];
    $data = ['items' => [['type' => 'b', 'flag' => 1, 'check' => 1, 'details' => ['message' => 'm', 'level' => 'l']], ['type' => 'a', 'check' => 1, 'details' => ['message' => 'm', 'level' => 'l']]], 'probe' => 'x'];
    $rules = static fn (string $exclude): array => [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.flag' => 'nullable|integer',
        'items.*.details' => 'nullable|' . $exclude . '|array',
        'items.*.details.message' => 'nullable|string',
        'items.*.check' => $reader(),
        'items.*.details.level' => 'nullable|string',
    ];

    return [
        'reader before the parent' => [['probe' => $reader(), ...$rules('exclude_unless:items.*.type,a')], $data],
        'reader between the children' => [$rules('exclude_unless:items.*.type,a'), $data],
        'reader after the children' => [[...$rules('exclude_unless:items.*.type,a'), 'probe' => $reader()], $data],
        'Laravel decides, reader between the children' => [$rules('exclude_with:items.*.flag'), $data],
        'Laravel decides, reader after the children' => [[...$rules('exclude_with:items.*.flag'), 'probe' => $reader()], $data],
        'reader on the child' => [[
            'items' => 'array',
            'items.*.type' => 'required|string|in:a,b',
            'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
            'items.*.details.message' => ['nullable', 'string', new RulesReadingRule()],
            'items.*.details.level' => 'nullable|string',
        ], $data],
        'child before its parent' => [[
            'items' => 'array',
            'items.*.type' => 'required|string|in:a,b',
            'items.*.details.message' => 'nullable|string',
            'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
            'items.*.check' => $reader(),
            'items.*.details.level' => 'nullable|string',
            'probe' => $reader(),
        ], $data],
    ];
}

it('gives a rule in the loop the rules below an excluded field, as Laravel does', function (array $rules, array $data, bool $stopOnFirstFailure): void {
    if (! laravelKeepsExcludedChildren()) {
        $this->markTestSkipped('Laravel removes the fields below an excluded field while its loop runs.');
    }

    $rules = array_combine(array_map(strval(...), array_keys($rules)), $rules);
    RulesReadingRule::$asks = [['items.0.details.message', 'String'], ['items.0.details.level', 'String'], ['items.0.details', 'Array']];

    expect(rulesReadingRequestOutcome($rules, $data, $stopOnFirstFailure))->toBe(rulesReadingNativeOutcome($rules, $data, $stopOnFirstFailure));
})->with(excludedChildrenCases())->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);

it('gives a rule in the loop of FluentValidator the rules below an excluded field, as Laravel does', function (array $rules, array $data): void {
    if (! laravelKeepsExcludedChildren()) {
        $this->markTestSkipped('Laravel removes the fields below an excluded field while its loop runs.');
    }

    $rules = array_combine(array_map(strval(...), array_keys($rules)), $rules);
    $data = array_combine(array_map(strval(...), array_keys($data)), $data);
    RulesReadingRule::$asks = [['items.0.details.message', 'String'], ['items.0.details.level', 'String']];
    RulesReadingRule::$reads = [];
    $validator = new class ($data, $rules) extends FluentValidator {};
    $validator->passes();

    $outcome = ['errors' => $validator->errors()->toArray(), 'reads' => RulesReadingRule::$reads];
    $native = validator($data, $rules);
    RulesReadingRule::$reads = [];
    $native->fails();

    expect($validator)->toBeInstanceOf(OptimizedValidator::class)
        ->and($outcome)->toBe(['errors' => $native->errors()->toArray(), 'reads' => RulesReadingRule::$reads]);
})->with(excludedChildrenCases());

it('gives a rule in the second run the rules below an excluded field, as Laravel does', function (): void {
    if (! laravelKeepsExcludedChildren()) {
        $this->markTestSkipped('Laravel removes the fields below an excluded field while its loop runs.');
    }

    [$rules, $data] = excludedChildrenCases()['reader between the children'];
    $data['last'] = 'x';
    RulesReadingRule::$asks = [['items.0.details.message', 'String'], ['items.0.details', 'Array']];
    $run = static function (ValidatorContract $validator): array {
        RulesReadingRule::$reads = [];
        $validator->fails();
        $first = RulesReadingRule::$reads;
        RulesReadingRule::$reads = [];
        // Rules added below an excluded field, and on it, before a rule that reads the rules.
        $validator->sometimes('items.0.details.message', 'string', static fn (): bool => true);
        $validator->sometimes('items.0.details.note', 'string', static fn (): bool => true);
        $validator->sometimes('items.0.details', 'array', static fn (): bool => true);
        $validator->sometimes('last', ['required', new RulesReadingRule()], static fn (): bool => true);
        $validator->fails();

        return [$first, RulesReadingRule::$reads];
    };

    $request = bootFormRequest(new RulesReadingRequest(), $data);
    RulesReadingRequest::$testRules = $rules;
    RulesReadingRequest::$stopOnFirst = false;
    $validator = (fn () => $this->getValidatorInstance())->call($request);

    expect($validator)->toBeInstanceOf(OptimizedValidator::class)
        ->and($run($validator))->toBe($run(validator($data, $rules)));
});

/**
 * Runs a validator of its own, whose rule reads the rules of the outer validator.
 */
final class NestedRulesReadingRule implements ValidationRule, ValidatorAwareRule
{
    private ?Validator $validator = null;

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $outer = $this->validator;

        validator(['items' => [1 => ['details' => ['level' => 'l']]]], ['items.1.details.level' => [static function () use ($outer): void {
            RulesReadingRule::$reads[] = [array_map(strval(...), array_keys($outer?->getRules() ?? [])), [], []];
        }]])->passes();
    }
}

it('gives a rule that reads the rules from a nested validator the rules of its own loop', function (bool $stopOnFirstFailure): void {
    if (! laravelKeepsExcludedChildren()) {
        $this->markTestSkipped('Laravel removes the fields below an excluded field while its loop runs.');
    }

    [$rules, $data] = excludedChildrenCases()['reader between the children'];
    $rules = ['probe' => ['required', new NestedRulesReadingRule()], ...$rules];
    RulesReadingRule::$asks = [];

    expect(rulesReadingRequestOutcome($rules, $data, $stopOnFirstFailure))->toBe(rulesReadingNativeOutcome($rules, $data, $stopOnFirstFailure));
})->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);
