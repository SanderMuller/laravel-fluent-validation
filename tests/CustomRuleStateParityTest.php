<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\OlderRule;
use SanderMuller\FluentValidation\Tests\Fixtures\OneTimeCode;

/**
 * Custom rules that accept each code once. A rule that runs twice for a
 * field, such as a check of a captcha token, then gives an error that Laravel
 * does not give.
 *
 * @return array<string, Closure(): mixed>
 */
function oneTimeCodeRules(): array
{
    return [
        'a rule object' => static fn (): ValidationRule => new OneTimeCode(),
        'a closure' => static function (): Closure {
            $rule = new OneTimeCode();

            return $rule->validate(...);
        },
        'a closure that gets the validator' => static function (): Closure {
            $rule = new OneTimeCode();

            return static fn (string $attribute, mixed $value, Closure $fail, mixed $validator) => $rule->validate($attribute, $value, $fail);
        },
        'an older rule class' => static function (): object {
            $seen = [];

            return new OlderRule(static function (string $attribute) use (&$seen): bool {
                $isNew = ! isset($seen[$attribute]);
                $seen[$attribute] = true;

                return $isNew;
            });
        },
        'a rule of Validator::extend()' => static function (): string {
            $seen = [];

            Validator::extend('one_time_code', static function (string $attribute) use (&$seen): bool {
                $isNew = ! isset($seen[$attribute]);
                $seen[$attribute] = true;

                return $isNew;
            }, 'The :attribute is already used.');

            return 'one_time_code';
        },
    ];
}

it('runs a custom rule once for each field when the validation fails', function (string $rule, Closure $rules, array $data): void {
    assertEntryPointParity(static fn (): array => stringKeyed((array) $rules(oneTimeCodeRules()[$rule]())), stringKeyed($data), passes: false);
})->with(array_keys(oneTimeCodeRules()))->with([
    'another field fails' => [
        static fn (mixed $rule): array => ['code' => ['required', 'string', $rule], 'age' => 'integer'],
        ['code' => 'a', 'age' => 'x'],
    ],
    'another rule of the field fails' => [
        static fn (mixed $rule): array => ['code' => ['required', 'string', $rule, 'max:1']],
        ['code' => 'ab'],
    ],
    'a field without a wildcard fails' => [
        static fn (mixed $rule): array => ['age' => 'integer', 'items' => 'array', 'items.*.code' => ['required', 'string', $rule]],
        ['age' => 'x', 'items' => [['code' => 'a'], ['code' => 'b']]],
    ],
    'a wildcard field fails' => [
        static fn (mixed $rule): array => ['code' => ['required', 'string', $rule], 'items' => 'array', 'items.*.age' => 'integer'],
        ['code' => 'a', 'items' => [['age' => 1], ['age' => 'x']]],
    ],
    'another field of the item fails' => [
        static fn (mixed $rule): array => ['items' => 'array', 'items.*.code' => ['required', 'string', $rule], 'items.*.age' => 'integer'],
        ['items' => [['code' => 'a', 'age' => 'x'], ['code' => 'b', 'age' => 2]]],
    ],
    'a field of the item that reads the code fails' => [
        static fn (mixed $rule): array => ['items' => 'array', 'items.*.code' => ['required', 'string', $rule], 'items.*.repeat' => 'same:items.*.code'],
        ['items' => [['code' => 'a', 'repeat' => 'b'], ['code' => 'b', 'repeat' => 'b']]],
    ],
    'another rule of an item fails' => [
        static fn (mixed $rule): array => ['items' => 'array', 'items.*' => ['required', 'string', $rule, 'max:1']],
        ['items' => ['a', 'bc']],
    ],
]);

it('reports the fields that a custom rule with state rejects, as Laravel does', function (string $rule): void {
    $rules = static fn (): array => ['items' => 'array', 'items.*.code' => ['required', 'string', oneTimeCodeRules()[$rule]()], 'items.*.age' => 'integer'];
    $data = ['items' => [['code' => 'a', 'age' => 1], ['code' => 'a', 'age' => 'x'], ['code' => 'b', 'age' => 3], ['code' => 'b', 'age' => 4]]];

    assertEntryPointParity($rules, $data, passes: false);
})->with(['a rule object', 'a closure']);

it('keeps each error and each changed message of a rule object that runs once', function (): void {
    resolve(Translator::class)->addLines(['rules.used' => 'Used in :place.'], 'en');
    $rules = static fn (): array => ['code' => ['string', new class implements ValidationRule {
        private bool $ran = false;

        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            $fail($this->ran ? 'It ran again.' : 'The :attribute is wrong.');
            $fail('rules.used')->translate(['place' => 'a list']);
            $fail('other', 'The other field is wrong.');
            $this->ran = true;
        }
    }]];

    assertEntryPointParity($rules, ['code' => 'a'], passes: false);
    expect(RuleSet::from($rules())->check(['code' => 'a'])->errors()->toArray())->toBe([
        'code' => ['The code is wrong.', 'Used in a list.'],
        'other' => ['The other field is wrong.'],
    ]);
});

/** A rule for `items.*.amount` that puts the error of a wrong amount on another field. */
function amountRule(string $field = 'total', string $message = 'The total is wrong.'): Closure
{
    return static function (string $attribute, mixed $value, Closure $fail) use ($field, $message): void {
        if ($value === 0) {
            $fail($field, $message);
        }
    };
}

it('runs a custom rule once when a rule of an item puts an error on another field', function (string $rule, Closure $rules, array $data): void {
    assertEntryPointParity(static fn (): array => stringKeyed((array) $rules(oneTimeCodeRules()[$rule]())), stringKeyed($data), passes: false);
})->with(array_keys(oneTimeCodeRules()))->with([
    'on an item field before it' => [
        static fn (mixed $rule): array => ['items' => 'array', 'items.*.code' => ['required', 'string', $rule], 'items.*.amount' => [amountRule()]],
        ['items' => [['code' => 'a', 'amount' => 1], ['code' => 'b', 'amount' => 0], ['code' => 'c', 'amount' => 0]]],
    ],
    'on an item field after it' => [
        static fn (mixed $rule): array => ['items' => 'array', 'items.*.amount' => [amountRule()], 'items.*.code' => ['required', 'string', $rule]],
        ['items' => [['code' => 'a', 'amount' => 1], ['code' => 'b', 'amount' => 0], ['code' => 'c', 'amount' => 1]]],
    ],
    'on the items' => [
        static fn (mixed $rule): array => ['items' => 'array', 'items.*' => ['required', 'string', $rule], 'rows' => 'array', 'rows.*.amount' => [amountRule()]],
        ['items' => ['a', 'b'], 'rows' => [['amount' => 0]]],
    ],
    'on a field without a wildcard' => [
        static fn (mixed $rule): array => ['code' => ['required', 'string', $rule], 'items' => 'array', 'items.*.amount' => [amountRule()]],
        ['code' => 'a', 'items' => [['amount' => 1], ['amount' => 0]]],
    ],
    'on a field without a wildcard, and another one fails' => [
        static fn (mixed $rule): array => ['total' => 'integer', 'code' => ['required', 'string', $rule, 'max:1'], 'items' => 'array', 'items.*.amount' => [amountRule()]],
        ['total' => 'x', 'code' => 'ab', 'items' => [['amount' => 0], ['amount' => 0]]],
    ],
    'on a field that an exclude rule removes' => [
        static fn (mixed $rule): array => ['kind' => 'string', 'code' => ['string', $rule, 'max:1', 'exclude_if:kind,x'], 'items' => 'array', 'items.*.amount' => [amountRule()]],
        ['kind' => 'x', 'code' => 'ab', 'items' => [['amount' => 0]]],
    ],
]);

it('runs a custom rule twice when an item field lists it twice', function (string $rule): void {
    $rules = static function () use ($rule): array {
        $custom = oneTimeCodeRules()[$rule]();

        return ['items' => 'array', 'items.*.code' => ['string', $custom, $custom]];
    };

    assertEntryPointParity($rules, ['items' => [['code' => 'a'], ['code' => 'b']]], passes: false);
})->with(['a rule object', 'a closure']);

it('keeps the errors of a rule object that also runs without a value', function (): void {
    $rules = static fn (): array => ['items' => 'array', 'items.*.code' => [new class implements ValidationRule {
        public bool $implicit = true;

        private int $runs = 0;

        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            $fail(':attribute ' . ++$this->runs);
        }
    }], 'items.*.amount' => [amountRule()]];

    assertEntryPointParity($rules, ['items' => [['amount' => 1], ['amount' => 0], ['amount' => 1]]], passes: false);
});

it('gives the errors of Laravel when a rule of an item puts an error on another field', function (Closure $rules, array $data): void {
    assertEntryPointParity(static fn (): array => stringKeyed((array) $rules()), stringKeyed($data), passes: false);
})->with([
    'the field has the same error already' => [
        static fn (): array => ['total' => [static fn (string $attribute, mixed $value, Closure $fail) => $fail('The total is wrong.')], 'items' => 'array', 'items.*.amount' => [amountRule()]],
        ['total' => 1, 'items' => [['amount' => 0]]],
    ],
    'the field is a later item field with bail' => [
        static fn (): array => ['items' => 'array', 'items.*.amount' => [amountRule('items.1.code', 'The :attribute is wrong.')], 'items.*.code' => ['bail', 'string', 'max:1', 'min:5']],
        ['items' => [['amount' => 0, 'code' => 'ab'], ['amount' => 1, 'code' => 'ab'], ['amount' => 1, 'code' => 'abc']]],
    ],
    'the field is the field of the rule itself' => [
        static fn (): array => ['items' => 'array', 'items.*.amount' => [amountRule('items.0.amount', 'The :attribute is wrong.'), 'integer', 'min:1']],
        ['items' => [['amount' => 0], ['amount' => 'x']]],
    ],
    'an exclude rule removes a field that an item field reads' => [
        static fn (): array => ['kind' => 'string', 'flag' => ['boolean', 'exclude_if:kind,x'], 'items' => 'array', 'items.*.amount' => [amountRule()], 'items.*.note' => 'required_if:flag,true'],
        ['kind' => 'x', 'flag' => '1', 'items' => [['amount' => 0]]],
    ],
    'an exclude rule removes an item' => [
        static fn (): array => ['kind' => 'string', 'items' => 'array', 'items.0' => ['array', 'exclude_if:kind,x'], 'items.*.amount' => [amountRule(), 'integer', 'min:1']],
        ['kind' => 'x', 'items' => [['amount' => 0], ['amount' => 0]]],
    ],
]);

it('runs the custom rules again when code validates again', function (string $rule, Closure $rules, array $data): void {
    $make = static fn (): array => stringKeyed((array) $rules(oneTimeCodeRules()[$rule]()));
    $native = validator($data, $make());
    $native->passes();

    try {
        RuleSet::from($make())->validate(stringKeyed($data));
    } catch (ValidationException $validationException) {
        $validator = $validationException->validator;
    }

    expect($native->passes())->toBeFalse()
        ->and(isset($validator) && ! $validator->passes())->toBeTrue()
        ->and(($validator ?? null)?->errors()->toArray())->toBe($native->errors()->toArray());
})->with(['a rule object', 'a closure'])->with([
    'without items' => [
        static fn (mixed $rule): array => ['code' => ['required', 'string', $rule], 'age' => 'integer'],
        ['code' => 'a', 'age' => 'x'],
    ],
    'with an error of an item on another field' => [
        static fn (mixed $rule): array => ['code' => ['required', 'string', $rule], 'items' => 'array', 'items.*.amount' => [amountRule()]],
        ['code' => 'a', 'items' => [['amount' => 0]]],
    ],
]);

/** Laravel takes any value with text as a message. */
function failWithTextObject(Closure $fail): void
{
    $fail(str('The :attribute is wrong.'));
}

it('takes a message that is an object with text', function (Closure $rule): void {
    $rules = static fn (): array => ['items' => 'array', 'items.*.code' => ['string', $rule()]];

    assertEntryPointParity($rules, ['items' => [['code' => 'a']]], passes: false);
})->with([
    'from a closure' => [static fn (): Closure => static fn (string $attribute, mixed $value, Closure $fail) => failWithTextObject($fail)],
    'from a rule object' => [static fn (): ValidationRule => new class implements ValidationRule {
        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            failWithTextObject($fail);
        }
    }],
]);

it('writes the message of a rule of an item for the other field that it names', function (): void {
    $rules = RuleSet::from([
        'total' => FluentRule::integer('sum')->max(3),
        'items' => FluentRule::array()->each(['amount' => FluentRule::field()->rule(amountRule(message: 'The :attribute :input is wrong.'))]),
    ]);

    expect($rules->check(['total' => 5, 'items' => [['amount' => 0]]])->errors()->toArray())->toBe([
        'total' => ['The sum field must not be greater than 3.', 'The sum 5 is wrong.'],
    ]);
});
