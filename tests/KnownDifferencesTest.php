<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\DeclaresFluentRules;
use SanderMuller\FluentValidation\Tests\Fixtures\ItemFieldsFluentValidator;

// =========================================================================
// Known differences from Laravel. Each test pins the package's current
// result next to Laravel's. A change that removes a difference makes its
// test fail: then assert parity instead, as FixtureFormRequestParityTest does.
// =========================================================================

/**
 * @param  class-string<FluentFormRequest&DeclaresFluentRules>  $class
 * @param  array<string, mixed>  $data
 * @return array<array-key, mixed>
 */
function knownDifferenceRequestErrors(string $class, array $data): array
{
    $request = $class::createFrom(Request::create('/test', 'POST', $data));
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));

    try {
        $request->validateResolved();
    } catch (ValidationException $validationException) {
        return $validationException->errors();
    }

    return [];
}

/**
 * @param  class-string<FluentFormRequest&DeclaresFluentRules>  $class
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function knownDifferenceNativeErrors(string $class, array $data, bool $stopOnFirstFailure = false): array
{
    $validator = validator($data, RuleSet::compile(RuleSet::from($class::fluentRules())->flattenRules()));
    $validator->stopOnFirstFailure($stopOnFirstFailure);
    $validator->passes();

    return $validator->errors()->toArray();
}

it('keeps unvalidated item keys in FluentValidator, which the factory default leaves out', function (): void {
    $data = ['items' => [['a' => 1, 'junk' => 2]]];
    $validator = new ItemFieldsFluentValidator($data);
    $native = validator($data, RuleSet::compile(RuleSet::from(['items' => 'required|array', 'items.*.a' => 'required|integer'])->flattenRules()));

    expect($native->validated())->toBe(['items' => [['a' => 1]]])
        ->and($validator->validated())->toBe(['items' => [['a' => 1, 'junk' => 2]]]);
});

it('keeps the field order of the input inside an item in RuleSet, where Laravel uses rule order', function (): void {
    $rules = ['items.*.b' => 'string', 'items.*.a' => 'string'];
    $data = ['items' => [['a' => 'x', 'b' => 'y']]];

    expect(validator($data, $rules)->validated())->toBe(['items' => [['b' => 'y', 'a' => 'x']]])
        ->and(RuleSet::from($rules)->check($data)->validated())->toBe(['items' => [['a' => 'x', 'b' => 'y']]]);
});

it('keeps the item order of the input in RuleSet, where Laravel sets the items that hold the first rule field first', function (): void {
    $rules = ['items.*.b' => 'nullable', 'items.*.a' => 'nullable'];
    $data = ['items' => [['a' => 1], ['a' => 2, 'b' => 3]]];

    expect(validator($data, $rules)->validated())->toBe(['items' => [1 => ['b' => 3, 'a' => 2], 0 => ['a' => 1]]])
        ->and(RuleSet::from($rules)->check($data)->validated())->toBe(['items' => [['a' => 1], ['a' => 2, 'b' => 3]]]);
});

final class LoopRulesReader implements ValidationRule, ValidatorAwareRule
{
    /** @var list<list<string>> */
    public static array $reads = [];

    private ?Validator $validator = null;

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        self::$reads[] = array_map(strval(...), array_keys($this->validator?->getRules() ?? []));
    }
}

final class LoopRulesReaderRequest extends FluentFormRequest
{
    /** @var array<string, mixed> */
    public static array $testRules = [];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::$testRules;
    }
}

it('keeps the child of an excluded field in the rules that a rule reads in the loop, where Laravel removes it when its loop reaches it', function (): void {
    $rules = [
        'items' => 'array',
        'items.*.type' => 'required|string|in:a,b',
        'items.*.details' => 'nullable|exclude_unless:items.*.type,a|array',
        'items.*.details.message' => ['nullable', 'string', new LoopRulesReader()],
    ];
    $data = ['items' => [['type' => 'b', 'details' => ['message' => 'm']], ['type' => 'a', 'details' => ['message' => 'm']]]];

    LoopRulesReader::$reads = [];
    validator($data, $rules)->passes();
    $native = LoopRulesReader::$reads;

    LoopRulesReader::$reads = [];
    LoopRulesReaderRequest::$testRules = $rules;
    bootFormRequest(new LoopRulesReaderRequest(), $data)->validateResolved();

    expect($native)->toBe([['items', 'items.0.type', 'items.1.type', 'items.0.details', 'items.1.details', 'items.1.details.message']])
        ->and(LoopRulesReader::$reads)->toBe([['items', 'items.0.type', 'items.1.type', 'items.0.details', 'items.1.details', 'items.0.details.message', 'items.1.details.message']]);
});
