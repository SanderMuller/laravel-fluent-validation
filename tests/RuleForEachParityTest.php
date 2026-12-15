<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Livewire\Component;
use Livewire\Livewire;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentValidation;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Rule::forEach() on a wildcard key. Laravel calls the closure for each
// attribute, and a closure that returns rules by key gives the rules of the
// fields below that attribute.
// =========================================================================

/** Has a fluent rule too, because the trait leaves a component without rule objects to Livewire. */
final class RuleForEachLivewireComponent extends Component
{
    use HasFluentValidation;

    public string $title = 'a';

    /** @var list<array<string, mixed>> */
    public array $items = [];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['title' => FluentRule::string()->required(), 'items.*' => rulesByKey()];
    }

    public function save(): void
    {
        $this->validate();
    }

    public function render(): string
    {
        return '<div></div>';
    }
}

function rulesByKey(): CompilableRules
{
    return Rule::forEach(static fn (): array => ['name' => 'required|string', 'qty' => 'integer']);
}

it('validates the fields that Rule::forEach() returns by key', function (string $field, CompilableRules $rule, array $items, bool $passes): void {
    assertEntryPointParity([$field => $rule], ['items' => $items], $passes);
})->with([
    'items that fail' => ['items.*', rulesByKey(), [['name' => 'a', 'qty' => 1], ['qty' => 'x']], false],
    'items that pass' => ['items.*', rulesByKey(), [['qty' => 1, 'name' => 'a', 'unknown' => 1]], true],
    'a field of the item' => ['items.*.sub', rulesByKey(), [['sub' => ['name' => 'a', 'qty' => 'x']], []], false],
    'a nested wildcard' => ['items.*.subs.*', rulesByKey(), [['subs' => [['name' => 'a'], ['qty' => 1]]]], false],
    'a wildcard in a returned key' => ['items.*', Rule::forEach(static fn (): array => ['subs.*.code' => 'required|integer']), [['subs' => [['code' => 1], []]]], false],
    'a fluent rule in a returned key' => ['items.*', Rule::forEach(static fn (): array => ['name' => FluentRule::string()->required()]), [[]], false],
    'a dot in an item key' => ['items.*', Rule::forEach(static fn (): array => ['subs.*.code' => 'required|integer']), ['a.b' => ['subs' => [['code' => 'x']]]], false],
    'no items' => ['items.*', rulesByKey(), [], true],
]);

it('validates the fields that Rule::forEach() returns by key next to another rule', function (string $field, string $rule, bool $passes): void {
    assertEntryPointParity(['items.*' => rulesByKey(), $field => $rule], ['items' => [['name' => 'a', 'unknown' => 1]]], $passes);
})->with([
    'on the list' => ['items', 'array', true],
    'on one of the fields' => ['items.*.qty', 'required', false],
    'that names one of the fields' => ['items.*.code', 'required_with:items.*.name', false],
]);

/**
 * @param  Closure(array<string, mixed>): mixed  $validate
 * @return list<array<array-key, mixed>> the arguments of each call of the closure
 */
function forEachCalls(string $field, Closure $validate): array
{
    $calls = [];
    $validate([$field => Rule::forEach(static function (mixed ...$arguments) use (&$calls): array {
        $calls[] = $arguments;

        return [];
    })]);

    return $calls;
}

it('gives the Rule::forEach() closure the arguments that Laravel gives it', function (string $field, array $items): void {
    $data = ['title' => 't', 'items' => $items];
    $native = forEachCalls($field, static fn (array $rules): bool => validator($data, $rules)->passes());

    expect($native)->not->toBeEmpty()
        ->and(forEachCalls($field, static fn (array $rules): bool => RuleSet::from($rules)->check($data)->passes()))->toBe($native)
        ->and(forEachCalls($field, static function (array $rules) use ($data): void {
            createFormRequest($rules, $data)->validateResolved();
        }))->toBe($native)
        ->and(forEachCalls($field, static fn (array $rules): bool => (new class ($data, $rules) extends FluentValidator {})->passes()))->toBe($native);
})->with([
    'the item' => ['items.*', [['name' => 'a'], ['name' => 'b', 'tags' => ['x']]]],
    'a field of the item' => ['items.*.name', [['name' => 'a'], ['qty' => 1]]],
    'a field of a nested item' => ['items.*.subs.*.code', [['subs' => [['code' => 1], []]], ['subs' => []]]],
    'an item key with a dot' => ['items.*.name', ['a.b' => ['name' => 'a']]],
]);

it('gives all data to the conditions and nested closures in the rules that Rule::forEach() returns', function (Closure $closure, array $items, bool $passes): void {
    assertEntryPointParity(['items.*' => Rule::forEach($closure)], ['items' => $items], $passes);
})->with([
    'a condition on another item' => [
        static fn (): array => ['name' => Rule::when(static fn (Fluent $data): bool => ($data->toArray()['items.1.type'] ?? null) === 'strict', 'required')],
        [[], ['type' => 'strict', 'name' => 'a']],
        false,
    ],
    'a condition in a list of rules' => [
        static fn (): array => ['name' => ['string', Rule::when(static fn (Fluent $data): bool => ($data->toArray()['items.1.type'] ?? null) === 'strict', 'min:3')]],
        [['name' => 'a'], ['type' => 'strict', 'name' => 'abc']],
        false,
    ],
    'a nested Rule::forEach() that reads the values of the list' => [
        static fn (): array => ['subs.*' => Rule::forEach(static fn (mixed $value, string $attribute, array $data): array => ['code' => count($data) > 2 ? 'required' : 'nullable'])],
        [['subs' => [['code' => 1], []]]],
        false,
    ],
]);

it('calls the Rule::forEach() closure again for the data of a second run', function (): void {
    $rules = ['items.*' => Rule::forEach(static fn (mixed $item): array => ['name' => is_array($item) && $item['type'] === 'a' ? 'required' : 'integer'])];
    $first = ['items' => [['type' => 'a']]];
    $second = ['items' => [['type' => 'b', 'name' => 'x'], ['type' => 'a', 'name' => 'x']]];
    $run = static function (Validator $validator) use ($second): array {
        $firstErrors = $validator->errors()->toArray();
        $validator->setData($second)->passes();

        return [$firstErrors, $validator->errors()->toArray(), $validator->getRules()];
    };

    $native = $run(ValidatorFacade::make($first, $rules));
    $ruleSetValidator = RuleSet::from($rules)->check($first)->validator();
    assert($ruleSetValidator instanceof Validator);

    expect($native[0])->toBe(['items.0.name' => ['The items.0.name field is required.']])
        ->and($native[1])->toBe(['items.0.name' => ['The items.0.name field must be an integer.']])
        ->and($run($ruleSetValidator))->toBe($native)
        ->and($run(new class ($first, $rules) extends FluentValidator {}))->toBe($native);
});

it('validates the fields that Rule::forEach() returns by key in a Livewire component', function (): void {
    Livewire::test(RuleForEachLivewireComponent::class)
        ->set('items', [['name' => 'a', 'qty' => 1], ['qty' => 'x']])
        ->call('save')
        ->assertHasErrors(['items.1.name' => 'required', 'items.1.qty' => 'integer'])
        ->assertHasNoErrors(['items.0.name', 'items.0.qty'])
        ->set('items', [['name' => 'a', 'qty' => 1]])
        ->call('save')
        ->assertHasNoErrors();
});
