<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// A rule with the validator can change the data. Laravel validates the rules
// that come later against the new data, and returns it.
// =========================================================================

/** @return array<string, Closure(Validator): void> */
function dataChanges(): array
{
    return [
        'its own value' => static function (Validator $validator): void {
            $validator->setValue('name', 'changed');
        },
        'the value of another field' => static function (Validator $validator): void {
            $validator->setValue('code', 'new');
        },
        'a value of an item' => static function (Validator $validator): void {
            $validator->setValue('items.0.name', 'new');
        },
        'a value of an item, which then fails' => static function (Validator $validator): void {
            $validator->setValue('items.0.name', 5);
        },
        'a new item' => static function (Validator $validator): void {
            $validator->setValue('items.2', ['name' => 5]);
        },
        'nothing' => static function (Validator $validator): void {},
    ];
}

/** @param  Closure(Validator): void  $change */
function dataChangingRule(string $kind, Closure $change): mixed
{
    if ($kind === 'extension') {
        ValidatorFacade::extend('changes_data', static function (string $attribute, mixed $value, array $parameters, Validator $validator) use ($change): bool {
            $change($validator);

            return true;
        });

        return 'changes_data';
    }

    if ($kind === 'closure') {
        return static function (string $attribute, mixed $value, Closure $fail, Validator $validator) use ($change): void {
            $change($validator);
        };
    }

    return new class ($change) implements ValidationRule, ValidatorAwareRule {
        private ?Validator $validator = null;

        /** @param  Closure(Validator): void  $change */
        public function __construct(private readonly Closure $change) {}

        public function setValidator(Illuminate\Contracts\Validation\Validator $validator): static
        {
            $this->validator = $validator instanceof Validator ? $validator : null;

            return $this;
        }

        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            if ($this->validator instanceof Validator) {
                ($this->change)($this->validator);
            }
        }
    };
}

/** @return array<string, mixed> */
function dataChangingRules(string $change, string $kind, string $others): array
{
    $otherRules = [
        'no other rule' => [],
        'another field' => ['code' => 'string|max:3', 'meta' => 'array'],
        'a field that fails' => ['code' => 'integer'],
        'an excluded field' => ['code' => 'exclude'],
    ][$others];

    return ['name' => ['string', dataChangingRule($kind, dataChanges()[$change])], ...$otherRules, 'items.*.name' => 'string|max:3'];
}

it('keeps the data that a rule changes, in RuleSet with a list', function (string $change, string $kind, string $others): void {
    $data = ['name' => 'x', 'code' => 'old', 'meta' => ['a.b' => 1], 'items' => [['name' => 'a'], ['name' => 'b']]];
    $rules = dataChangingRules($change, $kind, $others);

    $outcome = validationOutcome(static fn (): array => RuleSet::from($rules)->validate($data));

    expect($outcome)->toBe(validationOutcome(static fn (): array => validator($data, $rules)->validate()));
})->with(array_keys(dataChanges()))->with(['closure', 'rule object', 'extension'])->with(['no other rule', 'another field', 'a field that fails', 'an excluded field']);

it('runs a rule that changes the data once', function (): void {
    $runs = 0;
    $rule = static function (string $attribute, mixed $value, Closure $fail, Validator $validator) use (&$runs): void {
        $runs++;
        $validator->setValue($attribute, 'changed');
    };

    expect(RuleSet::from(['name' => [$rule], 'items.*.name' => 'string'])->validate(['name' => 'x', 'items' => [['name' => 'a']]]))->toBe(['name' => 'changed', 'items' => [['name' => 'a']]])
        ->and($runs)->toBe(1);
});
