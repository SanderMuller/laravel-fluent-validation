<?php declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\ValidationException;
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

it('checks only the fields of the data for a wildcard at the start of a name', function (): void {
    $rules = ['items.*.*_id' => 'required'];
    $valid = ['items' => [['user_id' => 1], ['name' => 'a']]];

    expect(validator($valid, $rules)->errors()->keys())->toBe(['items.0.*_id', 'items.1.*_id'])
        ->and(RuleSet::from($rules)->check($valid)->errors()->keys())
        ->toBeEmpty()
        ->and(RuleSet::from($rules)->check(['items' => [['user_id' => '']]])->errors()->keys())->toBe(['items.0.user_id']);
});

it('names the item that misses a field below a wildcard in a part of a name', function (): void {
    $rules = ['items.*.foo_*.x' => 'required'];
    $data = ['items' => [['foo_a' => ['x' => 1], 'foo_b' => []]]];

    expect(validator($data, $rules)->errors()->keys())->toBe(['items.0.foo_*.x'])
        ->and(RuleSet::from($rules)->check($data)->errors()->keys())->toBe(['items.0.foo_b.x']);
});

it('returns an array whose fields do not fit a wildcard in a part of a name', function (): void {
    // As Laravel does for `items.*.tags.*` without tags: no rule applies below `items`.
    $rules = ['items' => 'array', 'items.*.*_id' => 'integer'];

    expect(validator(['items' => [['name' => 'a']]], $rules)->validated())
        ->toBeEmpty()
        ->and(RuleSet::from($rules)->validate(['items' => [['name' => 'a']]]))->toBe(['items' => [['name' => 'a']]])
        ->and(RuleSet::from($rules)->validate(['items' => [['name' => 'a', 'user_id' => 1]]]))->toBe(['items' => [['user_id' => 1]]]);
});

it('does not read the fields of an item that is an object, where Laravel accepts the item and clears its properties', function (): void {
    $rules = ['items.*.name' => 'required|string'];
    $native = (object) ['name' => ['not a string']];
    $item = (object) ['name' => 'a'];

    expect(validator(['items' => [$native]], $rules)->passes())->toBeTrue()
        ->and($native->name)->toBeNull()
        ->and(RuleSet::from($rules)->check(['items' => [$item]])->errors()->keys())->toBe(['items.0.name'])
        ->and($item->name)->toBe('a');
});
