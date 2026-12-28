<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Livewire\Component;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentValidation;
use SanderMuller\FluentValidation\HasFluentValidationForFilament;

// =========================================================================
// validate() gives Laravel one rule for the wildcard rules of an array. The
// result must be the one of Livewire itself, also when the component changes
// the data or the validator.
// =========================================================================

abstract class WildcardOrderComponent extends Component
{
    public mixed $items = [['sku' => 'a', 'qty' => 1], ['sku' => 'b', 'qty' => 2]];

    /** @var array<string, mixed>|null */
    public ?array $itemsAfterPrepare = null;

    public string $brokenRule = '';

    public string $mode = 'on';

    public ?Closure $whenPreparing = null;

    /** @var array<mixed> */
    public array $innerResult = [];

    public function getId(): string
    {
        return 'order';
    }

    protected function prepareForValidation(mixed $attributes): mixed
    {
        // Once, as the closure can validate too.
        [$whenPreparing, $this->whenPreparing] = [$this->whenPreparing, null];

        if ($whenPreparing instanceof Closure) {
            $whenPreparing($this);
        }

        return is_array($attributes) && $this->itemsAfterPrepare !== null ? [...$attributes, ...$this->itemsAfterPrepare] : $attributes;
    }

    public function callProtectedMethodWithValidator(): void
    {
        $this->withValidator($this->addLateError(...));
    }

    protected function addLateError(Validator $validator): void
    {
        $validator->after(static fn (Validator $validator): mixed => $validator->errors()->add('items', 'Too late.'));
    }
}

final class NativeWildcardOrderComponent extends WildcardOrderComponent
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'items.*.sku' => 'required|string|distinct',
            'items.*.qty' => 'required_with:items.*.sku|integer|min:1',
            ...($this->brokenRule === '' ? [] : [$this->brokenRule => 'required']),
        ];
    }
}

trait HasFluentWildcardOrderRules
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'items.*.sku' => FluentRule::string()->required()->distinct(),
            'items.*.qty' => FluentRule::field()->requiredWith('items.*.sku')->rule('integer')->rule('min:1'),
            ...($this->brokenRule === '' ? [] : [$this->brokenRule => FluentRule::field()->required()]),
        ];
    }
}

final class FluentWildcardOrderComponent extends WildcardOrderComponent
{
    use HasFluentValidation;
    use HasFluentWildcardOrderRules;
}

final class FilamentWildcardOrderComponent extends WildcardOrderComponent
{
    use HasFluentValidationForFilament;
    use HasFluentWildcardOrderRules;
}

/**
 * @param  array<string, mixed>|null  $rules
 * @return array<mixed>
 */
function wildcardOrderResult(WildcardOrderComponent $component, ?string $field = null, ?array $rules = null): array
{
    try {
        return ['validated' => $field === null ? $component->validate($rules) : $component->validateOnly($field, $rules)];
    } catch (ValidationException $exception) {
        return ['errors' => $exception->errors()];
    } catch (Exception $exception) {
        return ['exception' => $exception->getMessage()];
    }
}

dataset('fluent wildcard components', [
    'HasFluentValidation' => [new FluentWildcardOrderComponent()],
    'HasFluentValidationForFilament' => [new FilamentWildcardOrderComponent()],
]);

it('gives the result of Laravel for each shape of the data', function (WildcardOrderComponent $component, Closure $change, string $outcome): void {
    $native = new NativeWildcardOrderComponent();
    $component = clone $component;
    $change($native);
    $change($component);

    $expected = wildcardOrderResult($native);

    expect(array_key_first($expected))->toBe($outcome)
        ->and(wildcardOrderResult($component))->toEqual($expected)
        ->and($component->innerResult)->toBe($native->innerResult);
})->with('fluent wildcard components')->with([
    'valid items' => [fn (WildcardOrderComponent $component): mixed => null, 'validated'],
    'no items' => [fn (WildcardOrderComponent $component): mixed => $component->items = [], 'validated'],
    'items that are not an array' => [fn (WildcardOrderComponent $component): mixed => $component->items = 'x', 'validated'],
    'duplicate and missing values' => [fn (WildcardOrderComponent $component): mixed => $component->items = [['sku' => 'a'], ['sku' => 'a', 'qty' => 0], []], 'errors'],
    'string item keys' => [fn (WildcardOrderComponent $component): mixed => $component->items = ['first' => ['sku' => 'a'], 'second' => ['sku' => 'a', 'qty' => 1]], 'errors'],
    'item keys with a dot or an asterisk' => [fn (WildcardOrderComponent $component): mixed => $component->items = ['a.b' => ['sku' => 'a'], 'c*d' => ['sku' => 'a', 'qty' => 1]], 'errors'],
    'items added in prepareForValidation()' => [fn (WildcardOrderComponent $component): mixed => $component->itemsAfterPrepare = ['items' => [['sku' => 'a', 'qty' => 1], ['sku' => 'b', 'qty' => 1], ['sku' => 'b']]], 'errors'],
    'items removed in prepareForValidation()' => [fn (WildcardOrderComponent $component): mixed => $component->itemsAfterPrepare = ['items' => [['sku' => 'c', 'qty' => 3]]], 'validated'],
    'items changed in withValidator()' => [fn (WildcardOrderComponent $component): mixed => $component->withValidator(fn (Validator $validator): Validator => $validator->setData(['items' => [['sku' => 'a', 'qty' => 1], ['sku' => 'b', 'qty' => 1], ['sku' => 'b']]])), 'errors'],
    'the rules read in withValidator()' => [fn (WildcardOrderComponent $component): mixed => $component->withValidator(fn (Validator $validator): array => $component->innerResult = $validator->getRules()), 'validated'],
    'an error added in withValidator()' => [fn (WildcardOrderComponent $component): mixed => $component->withValidator(fn (Validator $validator): Validator => $validator->after(fn (Validator $validator): mixed => $validator->errors()->add('items', 'Too late.'))), 'errors'],
    'an error added by a protected method' => [function (WildcardOrderComponent $component): void {
        $component->callProtectedMethodWithValidator();
    }, 'errors'],
    'withValidator() called in prepareForValidation()' => [function (WildcardOrderComponent $component): void {
        $component->items = [['sku' => 'a', 'qty' => 1], ['sku' => 'a', 'qty' => 1]];
        $component->whenPreparing = fn (WildcardOrderComponent $component): mixed => $component->withValidator(fn (Validator $validator): mixed => null);
    }, 'errors'],
    'validate() called in prepareForValidation()' => [function (WildcardOrderComponent $component): void {
        $component->items = [['sku' => 'a', 'qty' => 1], ['sku' => 'a', 'qty' => 1]];
        $component->whenPreparing = fn (WildcardOrderComponent $component): array => $component->innerResult = wildcardOrderResult($component, rules: ['mode' => 'in:off']);
    }, 'errors'],
    'validateOnly() called in withValidator()' => [function (WildcardOrderComponent $component): void {
        $component->itemsAfterPrepare = ['items' => [['sku' => 'c', 'qty' => 0]]];
        $component->withValidator(function () use ($component): void {
            $component->withValidator(fn (Validator $validator): mixed => null);
            $component->innerResult = wildcardOrderResult($component, 'mode', ['mode' => 'in:off']);
        });
    }, 'errors'],
    'items that are objects' => [fn (WildcardOrderComponent $component): mixed => $component->items = [(object) ['qty' => 1], collect(['qty' => 1])], 'validated'],
    'a list of arrays and objects' => [fn (WildcardOrderComponent $component): mixed => $component->items = [['sku' => 'a', 'qty' => 1], (object) [], ['sku' => 'a', 'qty' => 0]], 'errors'],
    'a collection' => [fn (WildcardOrderComponent $component): mixed => $component->items = collect([['sku' => 'a', 'qty' => 1], ['sku' => 'a']]), 'errors'],
    'a wildcard rule without a property' => [fn (WildcardOrderComponent $component): mixed => $component->brokenRule = 'lines.*.sku', 'exception'],
    'a model' => [function (WildcardOrderComponent $component): void {
        $component->items = new class extends Model {
            protected $guarded = [];
        };
        $component->items->setAttribute('0', ['sku' => 'a'])->setAttribute('1', ['sku' => 'a', 'qty' => 1]);
    }, 'errors'],
]);

it('gives Laravel one wildcard rule for an array', function (WildcardOrderComponent $component): void {
    $keys = [];
    resolve(Factory::class)->resolver(static function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use (&$keys): Validator {
        $keys = array_keys($rules);

        return new Validator($translator, $data, $rules, $messages, $attributes);
    });

    (clone $component)->validate();

    expect($keys)->toBe(['items.*']);
})->with('fluent wildcard components');

it('validates other rules after a validation that threw', function (WildcardOrderComponent $component): void {
    $component = clone $component;
    $component->brokenRule = 'missing';

    expect(wildcardOrderResult($component))->toBe(['exception' => 'No property found for validation: [missing]']);

    $component->items = [];
    $errors = ['errors' => ['mode' => ['The selected mode is invalid.']]];

    expect(wildcardOrderResult($component, rules: ['mode' => 'in:off']))->toBe($errors)
        ->and(wildcardOrderResult($component, 'mode', ['mode' => 'in:off']))->toBe($errors);
})->with('fluent wildcard components');

it('orders the errors of items that mix arrays and scalars by the data on each version of Laravel', function (WildcardOrderComponent $component): void {
    $component = clone $component;
    $component->items = [[1], 'x'];

    expect(wildcardOrderResult($component, rules: ['items.*' => 'integer']))->toBe(['errors' => [
        'items.0' => ['The items.0 field must be an integer.'],
        'items.1' => ['The items.1 field must be an integer.'],
    ]]);
})->with('fluent wildcard components');

it('gives the result of Laravel for each kind of wildcard rule', function (WildcardOrderComponent $component, Closure $rules): void {
    /** @var array<string, mixed> $wildcardRules */
    $wildcardRules = $rules();

    if (! laravelKeepsArraysInDataOrder() && array_key_exists('items.*.*', $wildcardRules)) {
        $this->markTestSkipped('Laravel lists the items that hold an array last.');
    }

    $native = new NativeWildcardOrderComponent();
    $component = clone $component;
    $native->items = [
        ['sku' => 'a', 'qty' => 1, 'lines' => [['code' => 'x', 'size' => 1], ['code' => 'x']]],
        ['sku' => 'a', 'qty' => 0, 'lines' => []],
        ['qty' => 3, 'lines' => 'none'],
    ];
    $component->items = [
        ['sku' => 'a', 'qty' => 1, 'lines' => [['code' => 'x', 'size' => 1], ['code' => 'x']]],
        ['sku' => 'a', 'qty' => 0, 'lines' => []],
        ['qty' => 3, 'lines' => 'none'],
    ];

    $expected = wildcardOrderResult($native, rules: $wildcardRules);

    expect(array_key_first($expected))->toBe('errors')
        ->and(wildcardOrderResult($component, rules: $wildcardRules))->toBe($expected);
})->with('fluent wildcard components')->with([
    'nested wildcards' => [fn (): array => ['items.*.lines' => 'array', 'items.*.lines.*.code' => 'distinct', 'items.*.lines.*.size' => 'required']],
    'an excluded field' => [fn (): array => ['items.*.qty' => 'integer', 'items.*.sku' => 'exclude_if:items.*.qty,0|required', 'items.*.lines' => 'exclude_unless:items.*.qty,3|array']],
    'rules for the item and all its fields' => [fn (): array => ['items.*' => 'array:sku,qty', 'items.*.sku' => 'distinct', 'items.*.*' => 'string']],
    'an explicit key for one item' => [fn (): array => ['items.1.qty' => 'min:5', 'items.*.qty' => 'min:2', 'items.*.sku' => 'required', 'items.2.sku' => 'integer']],
    'explicit keys for whole items' => [fn (): array => ['items.0' => 'distinct', 'items.1' => 'distinct|array:sku', 'items.*.sku' => 'nullable', 'items.*.qty' => 'min:2']],
    'a wildcard key that matches the items of two arrays' => [fn (): array => ['items.0.lines.*.code' => 'string', 'items.1.lines.*.code' => 'string', 'items.*.lines.*' => 'array:code', 'items.*.sku' => 'distinct', 'items.*.qty' => 'min:1']],
    'distinct over the items of two arrays' => [fn (): array => ['items.0.*.code' => 'string', 'items.1.*.code' => 'string', 'items.*.*' => 'distinct']],
    'rules of the array in two places' => [fn (): array => ['items.*.sku' => 'required', 'mode' => 'in:off', 'items.*.qty' => 'min:2', 'items.*.lines' => 'array']],
    'a wildcard in a part of a name' => [fn (): array => ['items.*.sku' => 'distinct', 'items.*.q*' => 'min:2']],
    'Rule::forEach()' => [fn (): array => ['items.*' => Rule::forEach(fn (mixed $value, string $attribute): array => ['sku' => ['required', Rule::notIn([$attribute])]]), 'items.*.sku' => 'distinct']],
    'a rule for the item that Laravel must compile, after the rules of its fields' => [fn (): array => ['items.*.sku' => 'string', 'items.*' => Rule::when(true, ['array:sku,qty'])]],
    'Rule::when()' => [fn (): array => ['items.*.sku' => Rule::when(fn (mixed $data): bool => data_get($data, 'mode') === 'on', 'required|distinct'), 'items.*.qty' => ['min:2', Rule::when(true, ['integer'])]]],
]);
