<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\PlayerActionType;
use SanderMuller\FluentValidation\Tests\Fixtures\RemainingRulesProbe;

// =========================================================================
// A rule that reads the rules through the validator during Laravel's loop
// gets the rules that Laravel holds there, also in the optimized validator,
// which takes fast-checked and excluded attributes out of the loop. The read
// changes nothing: the data of an excluded attribute still goes.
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
    $request = RulesReadingRequest::createFrom(Request::create('/test', 'POST'));
    $request->replace($data);
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));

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
