<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\OlderRule;

// =========================================================================
// RuleSet validates a wildcard item on its own. A custom rule must still get
// what Laravel gives it: the full path of the field, such as `items.0.end`,
// and all of the data. A rule that looks up another field with them finds
// nothing in the item alone, and accepts what it must reject.
// =========================================================================

/** The attributes that the custom rules of these tests got. */
final class SeenByRules
{
    /** @var list<string> */
    public static array $attributes = [];
}

final class RejectsFirstItemRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        SeenByRules::$attributes[] = $attribute;

        if (str_contains($attribute, '.0')) {
            $fail("{$attribute} is the first one, :attribute.");
        }
    }
}

final class RejectsFirstItemImplicitRule implements ValidationRule
{
    public bool $implicit = true;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        SeenByRules::$attributes[] = $attribute;

        if (str_contains($attribute, '.0')) {
            $fail("{$attribute} is the first one, :attribute.");
        }
    }
}

final class AboveStartRule implements DataAwareRule, ValidationRule
{
    /** @var array<mixed> */
    private array $data = [];

    /** @param  array<mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value <= data_get($this->data, str_replace('.end', '.start', $attribute)) || $value > data_get($this->data, 'max')) {
            $fail('The :attribute is not between the start and the max.');
        }
    }
}

final class BelowMaxRule implements ValidationRule, ValidatorAwareRule
{
    private ?BaseValidator $validator = null;

    public function setValidator(BaseValidator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value > ($this->validator?->getData()['max'] ?? 0)) {
            $fail('The :attribute is above the max.');
        }
    }
}

final class RejectsOtherFieldRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === 'b') {
            $fail('total', 'The :attribute does not match the items.');
            $fail('The :attribute must not be b.');
        }
    }
}

/**
 * Rules that use only the attribute, in each form that Laravel accepts.
 *
 * @return array<string, Closure(): mixed>
 */
function attributeReadingRules(): array
{
    return [
        'a closure' => static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
            SeenByRules::$attributes[] = $attribute;

            if (str_contains($attribute, '.0')) {
                $fail("{$attribute} is the first one, :attribute.");
            }
        },
        'a rule object' => static fn (): ValidationRule => new RejectsFirstItemRule(),
        'an implicit rule object' => static fn (): ValidationRule => new RejectsFirstItemImplicitRule(),
        'an older rule class' => static fn (): OlderRule => new OlderRule(static function (string $attribute): bool {
            SeenByRules::$attributes[] = $attribute;

            return ! str_contains($attribute, '.0');
        }),
    ];
}

/**
 * assertEntryPointParity() without a FluentValidator, which does not know the
 * extensions of the factory.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 */
function assertExtensionParity(array $rules, array $data, bool $passes): void
{
    $native = validator($data, $rules);
    $expected = $native->passes() ? $native->validated() : $native->errors()->toArray();
    $outcome = static fn (FormRequest $request): array => validationOutcome(static function () use ($request): array {
        $request->validateResolved();

        return (array) $request->validated();
    });

    expect($native->passes())->toBe($passes)
        ->and(validationOutcome(static fn (): array => RuleSet::from($rules)->validate($data)))->toBe($expected)
        ->and($outcome(createFormRequest($rules, $data)))->toBe($expected)
        ->and($outcome(createFormRequestWithHook($rules, $data)))->toBe($expected);
}

it('gives a custom rule the full path of a wildcard field', function (string $rule, array $rules, array $data): void {
    $custom = attributeReadingRules()[$rule];
    $rules = stringKeyed(array_map(static fn (mixed $fieldRules): mixed => is_array($fieldRules) ? [...$fieldRules, $custom()] : $fieldRules, $rules));
    $data = stringKeyed($data);

    SeenByRules::$attributes = [];
    validator($data, $rules)->passes();
    $seenByLaravel = array_values(array_unique(SeenByRules::$attributes));

    SeenByRules::$attributes = [];
    RuleSet::from($rules)->check($data);

    expect(array_values(array_unique(SeenByRules::$attributes)))->toBe($seenByLaravel)
        ->and($seenByLaravel)->not->toBeEmpty();

    assertEntryPointParity($rules, $data, passes: false);
})->with(array_keys(attributeReadingRules()))->with([
    'a field of an item' => [['items' => 'array', 'items.*.f' => []], ['items' => [['f' => 'a'], ['f' => 'b'], ['f' => 'c']]]],
    'a field with string rules too' => [['items' => 'array', 'items.*.f' => ['required', 'string']], ['items' => [['f' => 'a'], ['f' => 'b']]]],
    'a list of values' => [['tags' => 'array', 'tags.*' => ['string']], ['tags' => ['a', 'b']]],
    'items with keys of text' => [['items' => 'array', 'items.*.f' => ['string']], ['items' => ['x' => ['f' => 'a'], '00' => ['f' => 'b'], 'y.0' => ['f' => 'c']]]],
    'a field in an array of an item' => [['items' => 'array', 'items.*.meta.f' => ['string']], ['items' => [['meta' => ['f' => 'a']], ['meta' => ['f' => 'b']]]]],
    'a field of a nested item' => [['items' => 'array', 'items.*.rows.*.f' => ['string']], ['items' => [['rows' => [['f' => 'a'], ['f' => 'b']]], ['rows' => [[], ['f' => 'c']]]]]],
    'a parent below another field' => [['order.items' => 'array', 'order.items.*.f' => ['string']], ['order' => ['items' => [['f' => 'a'], ['f' => 'b']]]]],
    'a field that an exclude rule keeps' => [['items' => 'array', 'items.*.f' => ['exclude_if:items.*.type,x', 'string']], ['items' => [['type' => 'y', 'f' => 'a'], ['type' => 'x', 'f' => 'b'], ['type' => 'y', 'f' => 'c']]]],
    'a field beside a field that fails' => [['items' => 'array', 'items.*.g' => 'integer', 'items.*.f' => ['string']], ['items' => [['g' => 'x', 'f' => 'a'], ['g' => 1, 'f' => 'b']]]],
]);

it('accepts with a custom rule on a wildcard field what Laravel accepts', function (string $rule): void {
    $custom = attributeReadingRules()[$rule];

    // The rules reject the first item only.
    assertEntryPointParity(['items' => 'array', 'items.*.f' => ['string', $custom()]], ['items' => [1 => ['f' => 'a'], 2 => ['f' => 'b']]], passes: true);
})->with(array_keys(attributeReadingRules()));

it('lets a rule find another field of the item with its attribute', function (mixed $end, bool $passes): void {
    $data = ['items' => [['start' => 1, 'end' => 9], ['start' => 5, 'end' => $end]]];
    $afterStart = static function (string $attribute, mixed $value, Closure $fail) use ($data): void {
        if ($value <= data_get($data, str_replace('.end', '.start', $attribute))) {
            $fail('The :attribute must be after the start.');
        }
    };

    assertEntryPointParity(['items' => 'array', 'items.*.end' => ['required', 'integer', $afterStart]], $data, $passes);
    assertEntryPointParity(['items' => FluentRule::array()->each(['end' => FluentRule::integer()->required()->rule($afterStart)])], $data, $passes);
})->with([
    'above the start' => [6, true],
    'on the start' => [5, false],
    'below the start' => [3, false],
]);

it('gives a custom rule on a wildcard field all of the data', function (string $rule, int $max, bool $passes): void {
    $rules = [
        'a rule that gets the data' => static fn (): AboveStartRule => new AboveStartRule(),
        'a rule that gets the validator' => static fn (): BelowMaxRule => new BelowMaxRule(),
        'a closure that gets the validator' => static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail, BaseValidator $validator): void {
            if ($value > ($validator->getData()['max'] ?? 0)) {
                $fail('The :attribute is above the max.');
            }
        },
        'a closure that gets all arguments' => static fn (): Closure => static function (mixed ...$arguments): void {
            [, $value, $fail, $validator] = $arguments;

            if ($validator instanceof BaseValidator && is_callable($fail) && $value > ($validator->getData()['max'] ?? 0)) {
                $fail('The :attribute is above the max.');
            }
        },
        'a fluent rule in a rule list' => static fn (): mixed => FluentRule::numeric()->lessThanOrEqualTo('max'),
        'a rule inside a Laravel rule' => static fn (): Password => Password::min(1)->rules([new AboveStartRule()]),
    ];
    $data = ['max' => $max, 'items' => [['start' => 1, 'end' => '5'], ['start' => 2, 'end' => '4']]];

    assertEntryPointParity(['items' => 'array', 'items.*.end' => ['required', $rules[$rule]()]], $data, $passes);
})->with([
    'a rule that gets the data',
    'a rule that gets the validator',
    'a closure that gets the validator',
    'a closure that gets all arguments',
    'a fluent rule in a rule list',
    'a rule inside a Laravel rule',
])->with([
    'below the max' => [9, true],
    'above the max for one item' => [4, false],
]);

it('gives an extension on a wildcard field the full path and all of the data', function (string $rule, int $max, bool $passes): void {
    Validator::extend('not_first', static fn (string $attribute): bool => ! str_contains($attribute, '.0.'), 'The :attribute is the first one.');
    Validator::extend('below_max', static fn (string $attribute, mixed $value, array $parameters, BaseValidator $validator): bool => $value <= ($validator->getData()['max'] ?? 0), 'The :attribute is above the max.');
    Validator::extendImplicit('needs_max', static fn (string $attribute, mixed $value, array $parameters, BaseValidator $validator): bool => ($validator->getData()['max'] ?? 0) > 4, 'The :attribute needs a max.');
    Validator::extendDependent('above', static fn (string $attribute, mixed $value, array $parameters, BaseValidator $validator): bool => $value > data_get($validator->getData(), is_string($parameters[0]) ? $parameters[0] : '') && $value < ($validator->getData()['max'] ?? 0), 'The :attribute is not above.');
    $data = ['max' => $max, 'items' => [3 => ['start' => 1, 'end' => 5], 4 => ['start' => 2, 'end' => 4]]];

    assertExtensionParity(['items' => 'array', 'items.*.end' => $rule], $data, $passes);
    assertExtensionParity(['items' => 'array', 'items.*.end' => explode('|', $rule)], $data, $passes);
})->with([
    'extend' => ['below_max'],
    'extend in studly case' => ['required|BelowMax'],
    'extendImplicit' => ['needs_max'],
    'extendDependent' => ['above:items.*.start'],
])->with([
    'below the max' => [9, true],
    'above the max' => [4, false],
]);

it('gives an extension the index of the item', function (): void {
    Validator::extend('not_first', static fn (string $attribute): bool => ! str_contains($attribute, '.0.'), 'The :attribute is the first one.');

    assertExtensionParity(['items' => 'array', 'items.*.f' => 'string|not_first'], ['items' => [['f' => 'a'], ['f' => 'b']]], passes: false);
    assertExtensionParity(['items' => 'array', 'items.*.f' => 'string|not_first'], ['items' => [1 => ['f' => 'a'], 2 => ['f' => 'b']]], passes: true);
});

it('keeps the error that a custom rule puts on another field', function (array $rule): void {
    assertEntryPointParity(
        ['total' => 'integer|max:1', 'items' => 'array', 'items.*.f' => $rule, 'items.*.g' => 'integer'],
        ['total' => 2, 'items' => [['f' => 'a', 'g' => 'x'], ['f' => 'b', 'g' => 1]]],
        passes: false,
    );
})->with([
    'a rule object' => [['string', new RejectsOtherFieldRule()]],
    'a closure' => [['string', static function (string $attribute, mixed $value, Closure $fail): void {
        $fail('items.9.f', "The {$attribute} field is wrong.");
    }]],
]);

it('gives a rule chosen by a condition the full path', function (): void {
    assertEntryPointParity(
        ['items' => 'array', 'items.*.f' => [Rule::when(static fn (): bool => true, ['string', new RejectsFirstItemRule()])]],
        ['items' => [['f' => 'a'], ['f' => 'b']]],
        passes: false,
    );
});
