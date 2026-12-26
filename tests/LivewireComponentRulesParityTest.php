<?php declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\Form;
use Livewire\Livewire;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentValidation;
use SanderMuller\FluentValidation\HasFluentValidationForFilament;

// =========================================================================
// validate() and validateOnly() without rules. Livewire then also applies the
// rules of the form objects and of the #[Validate] attributes, so a component
// with a trait must report what the same component reports without one.
// =========================================================================

final class ParityAddressForm extends Form
{
    public string $city = 'Paris';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['city' => 'required|string|min:3'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['city.min' => 'No such :attribute.'];
    }

    /** @return array<string, string> */
    public function validationAttributes(): array
    {
        return ['city' => 'town'];
    }
}

abstract class ParityOrderComponent extends Component
{
    public ParityAddressForm $form;

    public string $name = 'Jane';

    #[Validate('required')]
    public string $note = 'Ring twice';

    /** @var list<array<string, mixed>> */
    public array $items = [['sku' => 'a'], ['sku' => 'b']];

    /** @var array<mixed> */
    public array $validated = [];

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['items.*.sku.required' => 'Each item needs a SKU.'];
    }

    public function save(): void
    {
        $this->validated = (array) $this->validate();
    }

    public function check(string $field): void
    {
        $this->validated = (array) $this->validateOnly($field);
    }

    public function render(): string
    {
        return '<div></div>';
    }
}

final class NativeParityOrderComponent extends ParityOrderComponent
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => 'required|string',
            'items' => 'array',
            'items.*.sku' => 'required|string|distinct',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [...parent::messages(), 'name.required' => 'Who is it for?'];
    }
}

trait HasFluentParityOrderRules
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => FluentRule::string()->required()->message('Who is it for?'),
            'items' => FluentRule::array()->each([
                'sku' => FluentRule::string()->required()->distinct(),
            ]),
        ];
    }
}

final class FluentParityOrderComponent extends ParityOrderComponent
{
    use HasFluentParityOrderRules;
    use HasFluentValidation;
}

final class FilamentParityOrderComponent extends ParityOrderComponent
{
    use HasFluentParityOrderRules;
    use HasFluentValidationForFilament;
}

/**
 * @param  array<mixed>  $state
 * @return array<string, mixed>
 */
function parityOrderResult(string $component, array $state, ?string $field): array
{
    $test = Livewire::test($component)->set($state);
    $test = $field === null ? $test->call('save') : $test->call('check', $field);

    return ['keys' => $test->errors()->keys(), 'errors' => $test->errors()->messages(), 'validated' => $test->get('validated')];
}

dataset('fluent order components', [
    'HasFluentValidation' => [FluentParityOrderComponent::class],
    'HasFluentValidationForFilament' => [FilamentParityOrderComponent::class],
]);

it('reports what Livewire reports for a component with a form object', function (string $component, array $state, ?string $field, array $errorKeys): void {
    $native = parityOrderResult(NativeParityOrderComponent::class, $state, $field);

    expect($native['keys'])->toBe($errorKeys)
        ->and(parityOrderResult($component, $state, $field))->toBe($native);
})->with('fluent order components')->with([
    'validate(), valid' => [[], null, []],
    'validate(), invalid form object' => [['form.city' => 'x'], null, ['form.city']],
    'validate(), invalid component' => [['name' => ''], null, ['name']],
    'validate(), both invalid' => [['name' => '', 'form.city' => 'x'], null, ['name', 'form.city']],
    'validate(), invalid #[Validate] property' => [['note' => ''], null, ['note']],
    'validate(), message of the component' => [['items' => [['sku' => '']]], null, ['items.0.sku']],
    'validate(), distinct items' => [['items' => [['sku' => 'a'], ['sku' => 'a']]], null, ['items.0.sku', 'items.1.sku']],
    'validateOnly(), valid form field' => [[], 'form.city', []],
    'validateOnly(), invalid form field' => [['form.city' => 'x'], 'form.city', ['form.city']],
    'validateOnly(), #[Validate] property' => [['note' => ''], 'note', ['note']],
    'validateOnly(), field of an item' => [['items' => [['sku' => 'a'], ['sku' => '']]], 'items.1.sku', ['items.1.sku']],
    'validateOnly(), field of every item' => [['items' => [['sku' => 'a'], ['sku' => '']]], 'items.*.sku', ['items.1.sku']],
]);

it('reports what Livewire reports for rules that the caller passes', function (Component $component, ?string $field, array $errors): void {
    $native = new NativeParityOrderComponent();
    $fluentRules = ['items' => FluentRule::array()->each(['sku' => FluentRule::string('SKU')->required()->distinct()->message('Used twice.')])];
    $nativeRules = ['items' => 'array', 'items.*.sku' => 'required|string|distinct'];
    $result = static function (Component $component, array $rules, array ...$texts) use ($field): mixed {
        $component->setId('order');
        $component->items = [['sku' => 'a'], ['sku' => 'b'], ['sku' => 'a'], ['sku' => '']];

        try {
            return $field === null ? $component->validate($rules, ...$texts) : $component->validateOnly($field, $rules, ...$texts);
        } catch (ValidationException $validationException) {
            return $validationException->errors();
        }
    };

    expect($result($native, $nativeRules, ['items.*.sku.distinct' => 'Used twice.'], ['items.*.sku' => 'SKU']))->toBe($errors)
        ->and($result($component, $fluentRules))->toBe($errors);
})->with([
    'HasFluentValidation' => [new FluentParityOrderComponent()],
    'HasFluentValidationForFilament' => [new FilamentParityOrderComponent()],
])->with([
    'validate()' => [null, ['items.0.sku' => ['Used twice.'], 'items.2.sku' => ['Used twice.'], 'items.3.sku' => ['The SKU field is required.']]],
    'validateOnly(), one item' => ['items.3.sku', ['items.3.sku' => ['The SKU field is required.']]],
    'validateOnly(), every item' => ['items.*.sku', ['items.0.sku' => ['Used twice.'], 'items.2.sku' => ['Used twice.'], 'items.3.sku' => ['The SKU field is required.']]],
]);

it('puts the messages and attributes of the caller on top of those of the component', function (string $component): void {
    $order = Livewire::test($component)->set(['name' => '', 'note' => ''])->instance();
    $messages = ['note.required' => 'Add a note for :attribute.'];
    $attributes = ['note' => 'the driver'];

    $errors = [];

    foreach ([
        static fn (): mixed => $order->validate(null, $messages, $attributes),
        static fn (): mixed => $order->validateOnly('note', null, $messages, $attributes),
    ] as $validate) {
        try {
            $validate();
        } catch (ValidationException $exception) {
            $errors[] = $exception->errors();
        }
    }

    expect($errors)->toBe([
        ['name' => ['Who is it for?'], 'note' => ['Add a note for the driver.']],
        ['note' => ['Add a note for the driver.']],
    ]);
})->with('fluent order components');
