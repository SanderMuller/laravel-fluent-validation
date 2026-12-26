<?php declare(strict_types=1);

use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentValidationForFilament;

// =========================================================================
// Test doubles
// =========================================================================

/**
 * Simulates a Livewire+Filament component base.
 * Records validate/validateOnly calls so we can assert the compiled output.
 * As Livewire does, it reads the component's messages when it receives none.
 */
class FakeFilamentBase
{
    /** @var array{rules: mixed, messages: array<mixed>, attributes: array<mixed>} */
    public array $lastValidateCall = ['rules' => null, 'messages' => [], 'attributes' => []];

    /** @var array{field: string, rules: mixed, messages: array<mixed>, attributes: array<mixed>} */
    public array $lastValidateOnlyCall = ['field' => '', 'rules' => null, 'messages' => [], 'attributes' => []];

    public function validate(mixed $rules = null, mixed $messages = [], mixed $attributes = []): mixed
    {
        $this->lastValidateCall = [
            'rules' => $rules,
            'messages' => is_array($messages) && $messages !== [] ? $messages : $this->getMessages(),
            'attributes' => is_array($attributes) && $attributes !== [] ? $attributes : $this->getValidationAttributes(),
        ];

        return is_array($rules) ? $rules : [];
    }

    public function validateOnly(mixed $field, mixed $rules = null, mixed $messages = [], mixed $attributes = [], mixed $dataOverrides = []): mixed
    {
        $this->lastValidateOnlyCall = [
            'field' => is_string($field) ? $field : '',
            'rules' => $rules,
            'messages' => is_array($messages) && $messages !== [] ? $messages : $this->getMessages(),
            'attributes' => is_array($attributes) && $attributes !== [] ? $attributes : $this->getValidationAttributes(),
        ];

        return is_array($rules) ? $rules : [];
    }

    /** @return array<mixed> */
    protected function providedOrGlobalRulesMessagesAndAttributes(mixed $rules, mixed $messages, mixed $attributes): array
    {
        return [$rules, $messages, $attributes];
    }

    /** @return array<string, string> */
    public function getMessages(): array
    {
        return [];
    }

    /** @return array<string, string> */
    public function getValidationAttributes(): array
    {
        return [];
    }
}

/**
 * Simulates a Filament form that returns schema-driven validation rules and attributes.
 */
class FakeFilamentForm
{
    /**
     * @param  array<string, mixed>  $validationRules
     * @param  array<string, string>  $validationAttributes
     */
    public function __construct(
        private readonly array $validationRules = [],
        private readonly array $validationAttributes = [],
    ) {}

    /** @return array<string, mixed> */
    public function getValidationRules(): array
    {
        return $this->validationRules;
    }

    /** @return array<string, string> */
    public function getValidationAttributes(): array
    {
        return $this->validationAttributes;
    }
}

class TestableFilamentComponent extends FakeFilamentBase
{
    use HasFluentValidationForFilament;

    /**
     * @param  array<string, mixed>  $fluentRules
     * @param  array<string, mixed>  $data
     * @param  list<FakeFilamentForm>  $forms
     */
    public function __construct(
        private array $fluentRules = [],
        public array $data = [],
        private array $forms = [],
    ) {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->fluentRules;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function getDataForValidation(array $rules): array
    {
        return $this->data;
    }

    /** @return list<FakeFilamentForm> */
    public function getCachedForms(): array
    {
        return $this->forms;
    }
}

// =========================================================================
// validate() — compiles FluentRules
// =========================================================================

it('Filament: validate() passes null rules so getRules() merges both sources', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'name' => FluentRule::string('Full Name')->required()->max(255),
        ],
    );

    $component->validate();

    // Global-rules path: rules are null, Livewire calls getRules()
    expect($component->lastValidateCall['rules'])->toBeNull();
    // Labels extracted via getMessages()/getValidationAttributes()
    expect($component->lastValidateCall['attributes'])->toHaveKey('name', 'Full Name');
});

it('Filament: validate() extracts messages', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'name' => FluentRule::string()->required()->message('Name is required!'),
        ],
    );

    $component->validate();

    expect($component->lastValidateCall['messages'])
        ->toHaveKey('name.required', 'Name is required!');
});

it('Filament: getRules() compiles FluentRules with each() and children()', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string('Item Name')->required(),
            ]),
            'credentials' => FluentRule::array()->children([
                'base_uri' => FluentRule::string('Base URI')->nullable()->url(),
            ]),
        ],
    );

    $rules = $component->getRules();

    expect($rules)
        ->toHaveKeys(['items', 'items.*.name', 'credentials', 'credentials.base_uri']);
});

it('Filament: validate() passes plain string rules through', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: ['name' => 'required|string|max:255'],
    );

    $component->validate();

    expect($component->lastValidateCall['rules'])->toBeNull();
});

// =========================================================================
// validateOnly() — single-field validation
// =========================================================================

it('Filament: validateOnly() passes null rules so getRules() is used', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'name' => FluentRule::string('Full Name')->required()->max(255),
        ],
    );

    $component->validateOnly('name');

    expect($component->lastValidateOnlyCall['field'])->toBe('name');
    // Global-rules path: rules are null
    expect($component->lastValidateOnlyCall['rules'])->toBeNull();
    // Labels extracted
    expect($component->lastValidateOnlyCall['attributes'])->toHaveKey('name', 'Full Name');
});

it('Filament: validateOnly() extracts messages', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'name' => FluentRule::string()->required()->message('Name is required!'),
        ],
    );

    $component->validateOnly('name');

    expect($component->lastValidateOnlyCall['messages'])
        ->toHaveKey('name.required', 'Name is required!');
});

// =========================================================================
// Merging caller-provided messages/attributes
// =========================================================================

it('Filament: validate() merges caller messages with FluentRule messages', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'name' => FluentRule::string()->required()->message('Name is required!'),
        ],
    );

    $component->validate(messages: ['name.max' => 'Too long!']);

    expect($component->lastValidateCall['messages'])
        ->toHaveKey('name.required', 'Name is required!')
        ->toHaveKey('name.max', 'Too long!');
});

// =========================================================================
// Form-schema rule aggregation
// =========================================================================

it('Filament: getRules() merges FluentRules with form-schema rules', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'slug' => FluentRule::string()->required()->alphaDash(),
        ],
        forms: [
            new FakeFilamentForm(
                validationRules: ['title' => ['required', 'string', 'max:255']],
                validationAttributes: ['title' => 'Title'],
            ),
        ],
    );

    $rules = $component->getRules();

    // FluentRule from rules()
    expect($rules)->toHaveKey('slug');
    // Schema rule from form
    expect($rules)->toHaveKey('title');
    expect($rules['title'])->toBe(['required', 'string', 'max:255']);
});

it('Filament: getValidationAttributes() merges FluentRule labels with form-schema attributes', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'slug' => FluentRule::string('URL Slug')->required(),
        ],
        forms: [
            new FakeFilamentForm(
                validationRules: ['title' => ['required']],
                validationAttributes: ['title' => 'Article Title'],
            ),
        ],
    );

    $attributes = $component->getValidationAttributes();

    expect($attributes)
        ->toHaveKey('slug', 'URL Slug')
        ->toHaveKey('title', 'Article Title');
});

it('Filament: getRules() works with multiple forms', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'name' => FluentRule::string()->required(),
        ],
        forms: [
            new FakeFilamentForm(
                validationRules: ['email' => ['required', 'email']],
            ),
            new FakeFilamentForm(
                validationRules: ['phone' => ['nullable', 'string']],
            ),
        ],
    );

    $rules = $component->getRules();

    expect($rules)
        ->toHaveKeys(['name', 'email', 'phone']);
});

it('Filament: getRules() works without forms', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'name' => FluentRule::string()->required(),
        ],
        forms: [],
    );

    $rules = $component->getRules();

    expect($rules)->toHaveKey('name');
});

it('Filament: validate() includes form-schema rules alongside FluentRules', function (): void {
    $component = new TestableFilamentComponent(
        fluentRules: [
            'slug' => FluentRule::string('URL Slug')->required()->alphaDash(),
        ],
        forms: [
            new FakeFilamentForm(
                validationRules: ['title' => ['required', 'string', 'max:255']],
                validationAttributes: ['title' => 'Title'],
            ),
        ],
    );

    $component->validate();

    // validate() should pass null rules to let getRules() merge both sources
    expect($component->lastValidateCall['rules'])->toBeNull();

    // Attributes should include both FluentRule labels and form-schema attributes
    expect($component->lastValidateCall['attributes'])
        ->toHaveKey('slug', 'URL Slug')
        ->toHaveKey('title', 'Title');
});

/**
 * A Filament v4/v5 component with only `InteractsWithSchemas`, which has
 * `getCachedSchemas()` but no `getCachedForms()`.
 */
class TestableFilamentSchemasComponent extends FakeFilamentBase
{
    use HasFluentValidationForFilament;

    /**
     * @param  array<string, mixed>  $fluentRules
     * @param  list<FakeFilamentForm>  $schemas
     */
    public function __construct(
        private array $fluentRules = [],
        private array $schemas = [],
    ) {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->fluentRules;
    }

    /** @return list<FakeFilamentForm> */
    public function getCachedSchemas(): array
    {
        return $this->schemas;
    }
}

it('Filament: merges the rules and attributes of a schema-only component', function (): void {
    $component = new TestableFilamentSchemasComponent(
        fluentRules: ['slug' => FluentRule::string('URL Slug')->required()],
        schemas: [new FakeFilamentForm(
            validationRules: ['title' => ['required']],
            validationAttributes: ['title' => 'Article Title'],
        )],
    );

    expect($component->getRules())->toHaveKeys(['slug', 'title'])
        ->and($component->getValidationAttributes())->toHaveKey('slug', 'URL Slug')->toHaveKey('title', 'Article Title');
});
