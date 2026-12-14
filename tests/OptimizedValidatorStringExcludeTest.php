<?php declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\RemainingRulesProbe;

// =========================================================================
// A form request that RuleSet does not validate first falls back to the
// optimized wildcard validator. A field that its exclude rule keeps gets a
// fast check of its other rules, also when the exclude rule is a string, as
// the fluent excludeUnless() and excludeIf() compile to.
// =========================================================================

final class StringExcludeRequest extends FluentFormRequest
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
 * @return array{outcome: array<string, mixed>, seen: list<string>}
 */
function stringExcludeRequestOutcome(array $rules, array $data, bool $stopOnFirstFailure = false, bool $record = false): array
{
    RemainingRulesProbe::$seen = [];
    StringExcludeRequest::$testRules = [...$rules, 'probe' => ['required', new RemainingRulesProbe($record)]];
    StringExcludeRequest::$stopOnFirst = $stopOnFirstFailure;
    $request = StringExcludeRequest::createFrom(Request::create('/test', 'POST'));
    $request->replace([...$data, 'probe' => 'x']);
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));

    expect((fn () => $this->getValidatorInstance())->call($request))->toBeInstanceOf(OptimizedValidator::class)->not->toBeInstanceOf(PrevalidatedValidator::class);

    try {
        $request->validateResolved();
        $outcome = ['validated' => array_diff_key($request->validated(), ['probe' => true])];
    } catch (ValidationException $validationException) {
        $outcome = ['errors' => $validationException->errors(), 'failed' => array_diff_key($validationException->validator->failed(), ['probe' => true])];
    }

    return ['outcome' => $outcome, 'seen' => array_values(array_diff(RemainingRulesProbe::$seen, ['probe']))];
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<array-key, mixed>  $data
 * @return array<string, mixed>
 */
function stringExcludeNativeOutcome(array $rules, array $data, bool $stopOnFirstFailure = false): array
{
    $validator = validator($data, RuleSet::compile(RuleSet::from($rules)->flattenRules()))->stopOnFirstFailure($stopOnFirstFailure);

    return $validator->fails()
        ? ['errors' => $validator->errors()->toArray(), 'failed' => $validator->failed()]
        : ['validated' => $validator->validated()];
}

/**
 * The rules of the item type, with the given rules after them.
 *
 * @param  array<array-key, mixed>  $rules
 * @return array<string, mixed>
 */
function stringExcludeRules(array $rules): array
{
    $all = ['items' => 'array', 'items.*.type' => 'required|string|in:a,b'];

    foreach ($rules as $key => $rule) {
        $all[(string) $key] = $rule;
    }

    return $all;
}

/**
 * @return array<string, array{array<string, mixed>}>
 */
function keptByStringExcludeRules(): array
{
    return [
        'exclude_unless string' => [['items.*.price' => 'nullable|exclude_unless:items.*.type,a|numeric']],
        'exclude_if string' => [['items.*.price' => 'nullable|exclude_if:items.*.type,b|numeric']],
        'with required_if' => [['items.*.price' => 'nullable|required_if:items.*.type,a|exclude_unless:items.*.type,a|numeric']],
        'element of an array' => [['items.*.price' => ['nullable', 'exclude_unless:items.*.type,a', 'numeric']]],
        'two exclude rules' => [['items.*.price' => 'nullable|exclude_unless:items.*.type,a|exclude_if:items.*.type,b|numeric']],
        'fluent excludeUnless' => [['items.*.price' => FluentRule::numeric()->nullable()->requiredIf('items.*.type', 'a')->excludeUnless('items.*.type', 'a')]],
    ];
}

it('fast-checks a field that its string exclude rule keeps', function (array $rules): void {
    $rules = stringExcludeRules($rules);
    $result = stringExcludeRequestOutcome($rules, ['items' => [['type' => 'a', 'price' => 5], ['type' => 'a', 'price' => '7.5']]], record: true);

    expect($result['seen'])
        ->toBeEmpty();
})->with(keptByStringExcludeRules());

/**
 * @return array<string, array{array<string, mixed>}>
 */
function stringExcludeParityRules(): array
{
    return keptByStringExcludeRules() + [
        'rule before the exclude rule' => [['items.*.price' => 'numeric|exclude_unless:items.*.type,a']],
        'pipe inside an array element' => [['items.*.price' => ['nullable', 'exclude_unless:items.*.type,a|numeric']]],
        'quoted value' => [['items.*.price' => 'nullable|exclude_unless:items.*.type,"a"|numeric']],
        'boolean dependency' => [['items.*.flag' => 'boolean', 'items.*.price' => 'nullable|exclude_if:items.*.flag,true|numeric']],
        'fluent excludeIf' => [['items.*.price' => FluentRule::numeric()->excludeIf('items.*.type', 'b')->min(1)]],
    ];
}

it('gives the result of Laravel for a string exclude rule', function (array $rules, bool $stopOnFirstFailure): void {
    $rules = stringExcludeRules($rules);
    $items = [
        ['type' => 'a', 'price' => 5],
        ['type' => 'a', 'price' => '7.5'],
        ['type' => 'a', 'price' => 0],
        ['type' => 'a', 'price' => 'x'],
        ['type' => 'a', 'price' => null],
        ['type' => 'a', 'price' => ''],
        ['type' => 'a'],
        ['type' => 'b', 'price' => 'x'],
        ['type' => 'b', 'price' => 5],
        ['type' => 'b'],
        ['type' => 'c', 'price' => 5],
        ['price' => 5],
        ['type' => 'a', 'price' => 5, 'flag' => true],
        ['type' => 'a', 'price' => 'x', 'flag' => '1'],
        ['type' => 'a', 'price' => 5, 'flag' => 'no'],
    ];

    foreach ([['items' => $items], ...array_map(static fn (array $item): array => ['items' => [['type' => 'a', 'price' => 1], $item]], $items)] as $data) {
        expect(stringExcludeRequestOutcome($rules, $data, $stopOnFirstFailure)['outcome'])
            ->toBe(stringExcludeNativeOutcome($rules, $data, $stopOnFirstFailure));
    }
})->with(stringExcludeParityRules())->with([
    'all failures' => [false],
    'stop on first failure' => [true],
]);

it('leaves a field to Laravel when its string exclude rule cannot be fast-checked', function (array $rules): void {
    $rules = stringExcludeRules($rules);
    $result = stringExcludeRequestOutcome($rules, ['items' => [['type' => 'a', 'price' => 5]]], record: true);

    expect($result['seen'])->toContain('items.0.price');
})->with([
    'pipe inside an array element' => [['items.*.price' => ['nullable', 'exclude_unless:items.*.type,a|numeric']]],
]);

it('fast-checks a top-level field that its string exclude rule keeps, as Laravel validates it', function (array $data, ?bool $fastChecked): void {
    $rules = ['type' => 'required|string|in:a,b', 'price' => 'nullable|exclude_unless:type,a|numeric'];

    // The probe reads the rules, which gives an excluded rule back, so it says nothing on an excluded field.
    if ($fastChecked !== null) {
        expect(stringExcludeRequestOutcome($rules, $data, record: true)['seen'])->toBe($fastChecked ? [] : ['price']);
    }

    expect(stringExcludeRequestOutcome($rules, $data)['outcome'])->toBe(stringExcludeNativeOutcome($rules, $data));
})->with([
    'kept and valid' => [['type' => 'a', 'price' => 5], true],
    'kept and invalid' => [['type' => 'a', 'price' => 'x'], false],
    'kept and null' => [['type' => 'a', 'price' => null], true],
    'excluded' => [['type' => 'b', 'price' => 'x'], null],
    'excluded and missing' => [['type' => 'b'], null],
]);
