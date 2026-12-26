<?php declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentValidation;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Test doubles
// =========================================================================

/**
 * Simulates the minimal Livewire Component parent.
 * Methods are typed as mixed to match what HasFluentValidation overrides.
 */
class FakeLivewireBase
{
    /** @var list<mixed> */
    public array $messagesFromOutside = [];

    /** @var list<mixed> */
    public array $validationAttributesFromOutside = [];

    public function validate(mixed $rules = null, mixed $messages = [], mixed $attributes = []): mixed
    {
        return null;
    }

    public function validateOnly(mixed $field, mixed $rules = null, mixed $messages = [], mixed $attributes = [], mixed $dataOverrides = []): mixed
    {
        return null;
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
 * Exposes compileFluentRules() for unit testing.
 * Livewire's validate()/validateOnly() are not called here — we test
 * the compilation step in isolation.
 */
class TestableComponent extends FakeLivewireBase
{
    use HasFluentValidation;

    /**
     * @param  array<string, mixed>  $data
     * @param array<string, mixed> $fluentRules
     */
    public function __construct(public array $data = [], private array $fluentRules = []) {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->fluentRules;
    }

    /**
     * Simulates Livewire's data resolution.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function getDataForValidation(array $rules): array
    {
        return $this->data;
    }

    /**
     * Expose the protected compilation step for testing.
     *
     * @param  array<string, mixed>|null  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array{0: array<string, mixed>|null, 1: array<string, string>, 2: array<string, string>}
     */
    public function compile(?array $rules = null, array $messages = [], array $attributes = []): array
    {
        return $this->compileFluentRules($rules, $messages, $attributes);
    }
}

/**
 * Component without a rules() method — simulates a Livewire component
 * that passes rules inline to each validate() call.
 */
class TestableComponentNoRulesMethod extends FakeLivewireBase
{
    use HasFluentValidation;

    /** @param  array<string, mixed>  $data */
    public function __construct(public array $data = []) {}

    /**
     * @param  array<string, mixed>|null  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array{0: array<string, mixed>|null, 1: array<string, string>, 2: array<string, string>}
     */
    public function compile(?array $rules = null, array $messages = [], array $attributes = []): array
    {
        return $this->compileFluentRules($rules, $messages, $attributes);
    }
}

class TestableComponentWithRuleSet extends FakeLivewireBase
{
    use HasFluentValidation;

    public function __construct(private RuleSet $ruleSet) {}

    public function rules(): RuleSet
    {
        return $this->ruleSet;
    }
}

// =========================================================================
// Basic compilation
// =========================================================================

it('compiles FluentRule objects to native string rules', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: ['name' => FluentRule::string()->required()->max(255)],
    );

    [$compiled] = $component->compile();

    assert(is_array($compiled));
    expect($compiled)->toHaveKey('name')
        ->and($compiled['name'])->toBeString()
        ->and($compiled['name'])->toContain('required')
        ->and($compiled['name'])->toContain('string')
        ->and($compiled['name'])->toContain('max:255');
});

it('resolves wildcard fields in dependent rule parameters for Livewire', function (): void {
    $data = ['items' => [['type' => 'a', 'size' => 'bad'], ['type' => 'b', 'size' => 'bad']]];
    $component = new TestableComponent(
        data: $data,
        fluentRules: ['items' => FluentRule::array()->each(['type' => FluentRule::string(), 'size' => FluentRule::integer()->excludeIf('items.*.type', 'a')])],
    );

    [$compiled] = $component->compile();

    assert(is_array($compiled));
    expect(Validator::make($data, $compiled)->errors()->keys())->toBe(['items.1.size']);
});

it('extracts labels into the attributes array', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: ['name' => FluentRule::string('Full Name')->required()],
    );

    [, , $attributes] = $component->compile();

    expect($attributes)->toHaveKey('name')
        ->and($attributes['name'])->toBe('Full Name');
});

it('extracts per-rule messages into the messages array', function (): void {
    $component = new TestableComponent(
        data: ['name' => ''],
        fluentRules: ['name' => FluentRule::string()->required()->message('Name is required!')],
    );

    [, $messages] = $component->compile();

    expect($messages)->toHaveKey('name.required')
        ->and($messages['name.required'])->toBe('Name is required!');
});

// =========================================================================
// Short-circuit paths
// =========================================================================

it('passes rules through unchanged when no FluentRule objects are present', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: ['name' => 'required|string|max:255'],
    );

    [$compiled] = $component->compile();

    // No FluentRule objects — null signals Livewire to use getRules()
    expect($compiled)->toBeNull();
});

it('returns null rules when no rules() method and no inline rules passed', function (): void {
    $component = new TestableComponentNoRulesMethod(data: ['name' => 'John']);

    [$compiled] = $component->compile();

    expect($compiled)->toBeNull();
});

it('explicitly passed empty rules array does NOT fall back to rules() method', function (): void {
    // Regression: $this->validate([]) or validateOnly(..., []) on a Livewire
    // component must honor the explicit empty override, not silently reuse
    // the component's rules() default. A falsy-empty check would treat [] as
    // "no rules passed" — this test pins the null-vs-[] distinction.
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: ['name' => FluentRule::string()->required()->max(255)],
    );

    [$compiled, $messages, $attributes] = $component->compile([]);

    // Empty inline rules → passed through as-is; rules() default (which has
    // a FluentRule object) must NOT be compiled.
    expect($compiled)->toBeEmpty();
    expect($messages)->toBeEmpty()
        ->and($attributes)->toBeEmpty();
});

it('returns null rules when rules() returns empty array', function (): void {
    $component = new TestableComponent(data: [], fluentRules: []);

    [$compiled] = $component->compile();

    expect($compiled)->toBeNull();
});

// =========================================================================
// Inline rules override
// =========================================================================

it('uses inline rules passed to compile() instead of rules()', function (): void {
    $component = new TestableComponent(
        data: ['email' => 'test@example.com'],
        fluentRules: ['name' => FluentRule::string()->required()],
    );

    [$compiled] = $component->compile(['email' => FluentRule::email()->required()]);

    assert(is_array($compiled));
    expect($compiled)->toHaveKey('email')
        ->and($compiled)->not->toHaveKey('name');
});

// =========================================================================
// Messages and attributes merging
// =========================================================================

it('merges compiled messages with caller-provided messages', function (): void {
    $component = new TestableComponent(
        data: ['name' => ''],
        fluentRules: ['name' => FluentRule::string()->required()->message('Name is required!')],
    );

    [, $messages] = $component->compile(messages: ['name.min' => 'Too short!']);

    expect($messages)
        ->toHaveKeys(['name.required', 'name.min']);
});

it('caller-provided messages override compiled messages for the same key', function (): void {
    $component = new TestableComponent(
        data: ['name' => ''],
        fluentRules: ['name' => FluentRule::string()->required()->message('Compiled message')],
    );

    [, $messages] = $component->compile(messages: ['name.required' => 'Caller message']);

    expect($messages['name.required'])->toBe('Caller message');
});

it('merges compiled attributes with caller-provided attributes', function (): void {
    $component = new TestableComponent(
        data: ['name' => ''],
        fluentRules: ['name' => FluentRule::string('Full Name')->required()],
    );

    [, , $attributes] = $component->compile(attributes: ['email' => 'e-mail']);

    expect($attributes)
        ->toHaveKey('name', 'Full Name')
        ->toHaveKey('email', 'e-mail');
});

it('caller-provided attributes override compiled attributes for the same key', function (): void {
    $component = new TestableComponent(
        data: ['name' => ''],
        fluentRules: ['name' => FluentRule::string('Compiled Label')->required()],
    );

    [, , $attributes] = $component->compile(attributes: ['name' => 'Caller Label']);

    expect($attributes['name'])->toBe('Caller Label');
});

// =========================================================================
// Wildcard keys
// =========================================================================

it('keeps the wildcard keys, which distinct and validateOnly() need', function (): void {
    $component = new TestableComponent(
        data: ['items' => [['name' => 'Foo'], ['name' => 'Bar']]],
        fluentRules: [
            'items' => FluentRule::array()->required(),
            'items.*' => FluentRule::array()->required(),
            'items.*.name' => FluentRule::string()->required()->max(255),
        ],
    );

    [$compiled] = $component->compile();

    assert(is_array($compiled));
    expect(array_keys($compiled))->toBe(['items', 'items.*', 'items.*.name']);
});

// =========================================================================
// HasFluentValidation — auto-unwrap RuleSet returned from rules()
// =========================================================================

it('HasFluentValidation auto-unwraps a RuleSet returned from rules()', function (): void {
    $ruleSet = RuleSet::from([
        'name' => FluentRule::string()->required()->min(2),
    ]);

    $component = new TestableComponentWithRuleSet($ruleSet);

    $rules = $component->getRules();

    expect($rules)->toHaveKey('name')
        ->and($rules['name'])->toContain('required')
        ->and($rules['name'])->toContain('min:2');
});

// =========================================================================
// Livewire + each() support via getRules()
// =========================================================================

it('getRules() expands each() into wildcard keys', function (): void {
    $component = new TestableComponent(
        data: ['items' => [['name' => 'Foo'], ['name' => 'Bar']]],
        fluentRules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required(),
            ]),
        ],
    );

    $rules = $component->getRules();

    // getRules() returns wildcard keys (items.*.name) not concrete keys (items.0.name)
    // so Livewire's hasRuleFor() and validateOnly() can match them
    expect($rules)
        ->toHaveKeys(['items', 'items.*.name']);
});

it('getRules() preserves flat wildcard keys', function (): void {
    $component = new TestableComponent(
        data: ['items' => [['name' => 'Foo']]],
        fluentRules: [
            'items' => FluentRule::array()->required(),
            'items.*.name' => FluentRule::string()->required(),
        ],
    );

    $rules = $component->getRules();

    expect($rules)->toHaveKey('items.*.name');
});

it('getRules() returns plain string rules unchanged', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: [
            'name' => 'required|string|max:255',
        ],
    );

    $rules = $component->getRules();

    expect($rules)->toBe(['name' => 'required|string|max:255']);
});

// =========================================================================
// getMessages() and getValidationAttributes() from FluentRule metadata
// =========================================================================

it('getMessages() extracts messages from FluentRule objects', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: [
            'name' => FluentRule::string()->required()->message('Name is required!'),
        ],
    );

    $messages = $component->getMessages();

    expect($messages)->toHaveKey('name.required')
        ->and($messages['name.required'])->toBe('Name is required!');
});

it('getValidationAttributes() extracts labels from FluentRule objects', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: [
            'name' => FluentRule::string('Full Name')->required(),
        ],
    );

    $attributes = $component->getValidationAttributes();

    expect($attributes)->toHaveKey('name')
        ->and($attributes['name'])->toBe('Full Name');
});

it('getMessages() extracts messages from each() rules', function (): void {
    $component = new TestableComponent(
        data: ['items' => [['name' => 'Foo']]],
        fluentRules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string('Item Name')->required()->message('Each item needs a name'),
            ]),
        ],
    );

    $messages = $component->getMessages();
    $attributes = $component->getValidationAttributes();

    expect($messages)->toHaveKey('items.*.name.required')
        ->and($attributes)->toHaveKey('items.*.name')
        ->and($attributes['items.*.name'])->toBe('Item Name');
});

it('getRules() expands children() into fixed paths', function (): void {
    $component = new TestableComponent(
        data: ['credentials' => ['base_uri' => 'https://example.com', 'client_id' => '123']],
        fluentRules: [
            'credentials' => FluentRule::array()->children([
                'base_uri' => FluentRule::string()->nullable()->url(),
                'client_id' => FluentRule::string()->required()->uuid(),
            ]),
        ],
    );

    $rules = $component->getRules();

    expect($rules)
        ->toHaveKeys(['credentials', 'credentials.base_uri', 'credentials.client_id']);
});

it('getValidationAttributes() extracts labels from children() rules', function (): void {
    $component = new TestableComponent(
        data: ['credentials' => ['base_uri' => 'https://example.com']],
        fluentRules: [
            'credentials' => FluentRule::array()->children([
                'base_uri' => FluentRule::string('Base URI')->nullable()->url(),
            ]),
        ],
    );

    $attributes = $component->getValidationAttributes();

    expect($attributes)->toHaveKey('credentials.base_uri')
        ->and($attributes['credentials.base_uri'])->toBe('Base URI');
});

it('getMessages() returns empty array when no FluentRules', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: ['name' => 'required|string'],
    );

    expect($component->getMessages())->toBeEmpty()
        ->and($component->getValidationAttributes())->toBeEmpty();
});

it('getMessages() merges messagesFromOutside with FluentRule messages', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John'],
        fluentRules: [
            'name' => FluentRule::string()->required()->message('Name is required!'),
        ],
    );

    $component->messagesFromOutside[] = ['name.max' => 'Too long!'];

    $messages = $component->getMessages();

    expect($messages)
        ->toHaveKey('name.required', 'Name is required!')
        ->toHaveKey('name.max', 'Too long!');
});

it('getValidationAttributes() merges validationAttributesFromOutside with FluentRule labels', function (): void {
    $component = new TestableComponent(
        data: ['name' => 'John', 'email' => 'john@example.com'],
        fluentRules: [
            'name' => FluentRule::string('Full Name')->required(),
            'email' => FluentRule::email()->required(),
        ],
    );

    $component->validationAttributesFromOutside[] = ['email' => 'E-mail Address'];

    $attributes = $component->getValidationAttributes();

    expect($attributes)
        ->toHaveKey('name', 'Full Name')
        ->toHaveKey('email', 'E-mail Address');
});
