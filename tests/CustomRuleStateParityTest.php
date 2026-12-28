<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\AnyOf;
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
    'the rule is on a field without a wildcard, and the item field has bail' => [
        static fn (): array => ['total' => [amountRule('items.1.code', 'The :attribute is wrong.')], 'items' => 'array', 'items.*.code' => ['bail', 'string', 'max:1', 'min:5']],
        ['total' => 0, 'items' => [['code' => 'ab'], ['code' => 'ab']]],
    ],
    'the rule is on a field without a wildcard, and the item has bail' => [
        static fn (): array => ['total' => [amountRule('items.1', 'The :attribute is wrong.')], 'items' => 'array', 'items.*' => ['bail', 'string', 'max:1', 'min:5']],
        ['total' => 0, 'items' => ['ab', 'ab']],
    ],
    'the rule is on a field without a wildcard, and the item field has no bail' => [
        static fn (): array => ['total' => [amountRule('items.1.code', 'The :attribute is wrong.')], 'items' => 'array', 'items.*.code' => ['string', 'max:1', 'min:5']],
        ['total' => 0, 'items' => [['code' => 'ab'], ['code' => 'ab']]],
    ],
    'the field has a number as its name' => [
        static fn (): array => ['total' => [amountRule('5', 'The :attribute is wrong.')], 'items' => 'array', 'items.*.code' => 'string'],
        ['total' => 0, 'items' => [['code' => 'a']]],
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

it('does not look up an item field that has an error already', function (): void {
    config(['database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::create('codes', static fn (Blueprint $table) => $table->string('code'));
    $rules = static fn (): array => ['total' => [amountRule('items.1.code', 'The :attribute is wrong.')], 'items' => 'array', 'items.*.code' => ['string', 'exists:codes,code']];

    assertEntryPointParity($rules, ['total' => 0, 'items' => [['code' => 'a'], ['code' => 'b']]], passes: false);
});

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

it('does not run a custom rule on a field after the first failure', function (bool $isObject, array $items): void {
    $runs = [];
    $closure = static function (string $attribute, mixed $value, Closure $fail) use (&$runs): void {
        $runs[] = $attribute;
    };
    $rule = $isObject ? new class ($closure) implements ValidationRule {
        public function __construct(private readonly Closure $closure) {}

        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            ($this->closure)($attribute, $value, $fail);
        }
    } : $closure;
    $rules = ['name' => 'string', 'code' => [$rule], 'age' => 'integer', ...($items === [] ? [] : ['items.*.code' => 'string'])];

    expect(RuleSet::from($rules)->stopOnFirstFailure()->check(['name' => 1, 'code' => 'a', 'age' => 1, ...stringKeyed($items)])->errors()->keys())->toBe(['name'])
        ->and($runs)->toBeEmpty()
        ->and(RuleSet::from($rules)->stopOnFirstFailure()->check(['name' => 'a', 'code' => 'a', 'age' => 'x', ...stringKeyed($items)])->errors()->keys())->toBe(['age'])
        ->and($runs)->toBe(['code']);
})->with(['a rule object' => [true], 'a closure' => [false]])->with([
    'without items' => [[]],
    'with items' => [['items' => [['code' => 'a']]]],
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

/**
 * Two rules that share a sum: the first one adds up the values of its field,
 * and the second one rejects a value below that sum. The second rule needs
 * every value of the first field, so the order of the runs decides the result.
 *
 * @return array<string, Closure(): array{0: mixed, 1: mixed}>
 */
function sumRules(): array
{
    $closures = static function (): array {
        $sum = 0;

        return [
            static function (string $attribute, mixed $value) use (&$sum): void {
                $sum += is_int($value) ? $value : 0;
            },
            static function (string $attribute, mixed $value, Closure $fail) use (&$sum): void {
                if ((is_array($value) ? $value['limit'] ?? null : $value) < $sum) {
                    $fail("The :attribute must be at least {$sum}.");
                }
            },
        ];
    };

    return [
        'closures' => $closures,
        'rule objects' => static fn (): array => array_map(static fn (Closure $rule): ValidationRule => new class ($rule) implements ValidationRule {
            public function __construct(private readonly Closure $rule) {}

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                ($this->rule)($attribute, $value, $fail);
            }
        }, $closures()),
    ];
}

it('runs custom rules that share a value in the order of the fields', function (string $kind, Closure $rules, array $data): void {
    assertEntryPointParity(static fn (): array => stringKeyed((array) $rules(...sumRules()[$kind]())), stringKeyed($data), passes: false);
})->with(array_keys(sumRules()))->with([
    'on two fields of the item' => [
        static fn (mixed $add, mixed $compare): array => ['items' => 'array', 'items.*.price' => ['integer', $add], 'items.*.limit' => ['integer', $compare]],
        ['items' => [['price' => 10, 'limit' => 10], ['price' => 20, 'limit' => 30]]],
    ],
    'on two fields of the item, and another field fails' => [
        static fn (mixed $add, mixed $compare): array => ['items' => 'array', 'items.*.price' => ['integer', $add], 'items.*.limit' => ['integer', $compare], 'items.*.name' => 'string'],
        ['items' => [['price' => 10, 'limit' => 10, 'name' => 1], ['price' => 20, 'limit' => 30, 'name' => 'a']]],
    ],
    'on a field below a nested wildcard' => [
        static fn (mixed $add, mixed $compare): array => ['items' => 'array', 'items.*.prices.*' => ['integer', $add], 'items.*.limit' => ['integer', $compare]],
        ['items' => [['prices' => [4, 6], 'limit' => 10], ['prices' => [20], 'limit' => 30]]],
    ],
    'on a field and the item itself' => [
        static fn (mixed $add, mixed $compare): array => ['items' => 'array', 'items.*.price' => ['integer', $add], 'items.*' => [$compare]],
        ['items' => [['price' => 10, 'limit' => 10], ['price' => 20, 'limit' => 30]]],
    ],
    'on the second field of one list and a field of another list' => [
        static fn (mixed $add, mixed $compare): array => ['items' => 'array', 'items.*.name' => 'string', 'rows' => 'array', 'rows.*.price' => ['integer', $add], 'items.*.limit' => ['integer', $compare]],
        ['items' => [['name' => 'a', 'limit' => 20]], 'rows' => [['price' => 10], ['price' => 20]]],
    ],
    'on two fields, and the second one stops at the first error' => [
        static fn (mixed $add, mixed $compare): array => ['items' => 'array', 'items.*.price' => ['integer', $add], 'items.*.limit' => ['bail', 'integer', $compare, 'max:5']],
        ['items' => [['price' => 10, 'limit' => 10], ['price' => 20, 'limit' => 30]]],
    ],
]);

it('runs a custom rule in the order of Laravel when some items hold an array', function (string $kind): void {
    $rules = static function () use ($kind): array {
        [$add, $compare] = sumRules()[$kind]();

        return ['items' => 'array', 'items.*' => [$add, $compare]];
    };

    assertEntryPointParity($rules, ['items' => [['limit' => 4], 5, 1]], passes: false);
})->skip(fn (): bool => ! laravelKeepsArraysInDataOrder(), 'Laravel lists the items that hold an array last.')->with(array_keys(sumRules()));

/**
 * The errors of a rule set, and the attribute of each run of its custom rules.
 *
 * @param  Closure(Closure): array<array-key, mixed>  $rules  gets a custom rule that rejects the value `bad`
 * @param  Closure(array<string, mixed>): ValidatorContract  $validator
 * @return array{0: array<array-key, mixed>, 1: list<string>}
 */
function errorsAndRuns(Closure $rules, Closure $validator): array
{
    $runs = [];
    $made = $validator(stringKeyed($rules(static function (string $attribute, mixed $value, Closure $fail) use (&$runs): void {
        $runs[] = $attribute;

        if ($value === 'bad') {
            $fail('The :attribute is wrong after ' . count($runs) . ' runs.');
        }
    })));
    $errors = $made->errors()->toArray();

    return [$errors, $runs];
}

it('runs the same custom rules as Laravel, in the same order', function (Closure $rules, array $data, bool $stopOnFirstFailure): void {
    $data = stringKeyed($data);
    $native = errorsAndRuns($rules, static fn (array $rules): ValidatorContract => validator($data, $rules)->stopOnFirstFailure($stopOnFirstFailure));
    $ruleSet = errorsAndRuns($rules, static function (array $rules) use ($data, $stopOnFirstFailure): ValidatorContract {
        $set = RuleSet::from($rules);

        return ($stopOnFirstFailure ? $set->stopOnFirstFailure() : $set)->check($data)->validator();
    });
    $request = errorsAndRuns($rules, static function (array $rules) use ($data, $stopOnFirstFailure): ValidatorContract {
        $request = createFormRequest($rules, $data);

        return (function () use ($stopOnFirstFailure): ValidatorContract {
            $this->stopOnFirstFailure = $stopOnFirstFailure;

            return $this->getValidatorInstance();
        })->call($request);
    });

    expect([...$native[0], ...$native[1]])->not->toBeEmpty()
        ->and($ruleSet)->toBe($native)
        ->and($request)->toBe($native);
})->with([
    'every rule passes' => [
        static fn (Closure $rule): array => ['code' => ['string', $rule], 'items' => 'array', 'items.*.code' => ['string', $rule], 'items.*.name' => [$rule]],
        ['code' => 'a', 'items' => [['code' => 'a', 'name' => 'b'], ['code' => 'c', 'name' => 'd']]],
    ],
    'a custom rule of a field without a wildcard fails' => [
        static fn (Closure $rule): array => ['name' => [$rule], 'code' => ['required_with:name', $rule], 'other' => [$rule], 'items' => 'array', 'items.*.code' => [$rule]],
        ['name' => 'a', 'code' => 'bad', 'other' => 'b', 'items' => [['code' => 'bad']]],
    ],
    'another rule of a field without a wildcard fails' => [
        static fn (Closure $rule): array => ['code' => [$rule], 'age' => 'integer', 'other' => [$rule], 'items' => 'array', 'items.*.code' => [$rule]],
        ['code' => 'bad', 'age' => 'x', 'other' => 'b', 'items' => [['code' => 'a']]],
    ],
    'a custom rule fails on an item after the first failure' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.age' => 'integer', 'items.*.code' => ['bail', 'string', $rule]],
        ['items' => [['age' => 1, 'code' => 1], ['age' => 2, 'code' => 'bad']]],
    ],
    'a rule of one custom field fails on a later item' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.age' => 'integer', 'items.*.code' => [$rule]],
        ['items' => [['age' => 1, 'code' => 'bad'], ['age' => 'x', 'code' => 'a'], ['age' => 2, 'code' => 'bad']]],
    ],
    'a field has no value for its rule' => [
        static fn (Closure $rule): array => ['name' => ['nullable', $rule], 'items' => 'array', 'items.*.code' => ['nullable', $rule], 'items.*.name' => [$rule]],
        ['name' => null, 'items' => [['code' => null, 'name' => 'bad'], ['name' => ''], ['code' => 'a']]],
    ],
    'an exclude rule removes a field with a custom rule' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.type' => 'string', 'items.*.code' => ['exclude_if:items.*.type,x', 'string', $rule], 'items.*.name' => [$rule]],
        ['items' => [['type' => 'x', 'code' => 'bad', 'name' => 'a'], ['type' => 'y', 'code' => 'a', 'name' => 'bad']]],
    ],
    'a rule of another field fails first' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.age' => 'integer', 'items.*.code' => [$rule]],
        ['items' => [['age' => 1, 'code' => 'a'], ['age' => 'x', 'code' => 'bad']]],
    ],
    'a custom rule fails first' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.code' => ['string', $rule], 'items.*.age' => 'integer', 'items.*.name' => [$rule]],
        ['items' => [['age' => 'x', 'code' => 'a', 'name' => 'bad'], ['age' => 1, 'code' => 'bad', 'name' => 'b'], ['age' => 'x', 'code' => 'bad', 'name' => 'c']]],
    ],
    'a later item fails another rule of the same field' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.code' => ['string', $rule], 'items.*.name' => [$rule]],
        ['items' => [['code' => 'a', 'name' => 'a'], ['code' => 1, 'name' => 'b'], ['code' => 'bad', 'name' => 'bad']]],
    ],
    'the second rule of the field fails too' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.code' => [$rule, static fn (string $attribute, mixed $value, Closure $fail) => $rule($attribute, $value, $fail), 'max:2'], 'items.*.name' => [$rule]],
        ['items' => [['code' => 'a', 'name' => 'a'], ['code' => 'bad', 'name' => 'b']]],
    ],
    'the field stops at its first error' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.code' => ['bail', $rule, static fn (string $attribute, mixed $value, Closure $fail) => $rule($attribute, $value, $fail), 'max:2'], 'items.*.name' => [$rule]],
        ['items' => [['code' => 'a', 'name' => 'a'], ['code' => 'bad', 'name' => 'b']]],
    ],
    'a rule puts an error on a later field that stops at its first error' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.amount' => [amountRule('items.1.code')], 'items.*.code' => ['bail', 'string', $rule]],
        ['items' => [['amount' => 0, 'code' => 'a'], ['amount' => 1, 'code' => 'b'], ['amount' => 1, 'code' => 'bad']]],
    ],
    'the fields are in two lists' => [
        static fn (Closure $rule): array => ['items' => 'array', 'rows' => 'array', 'items.*.age' => 'integer', 'rows.*.code' => [$rule], 'items.*.code' => [$rule]],
        ['items' => [['age' => 1, 'code' => 'bad'], ['age' => 2, 'code' => 'a']], 'rows' => [['code' => 'a'], ['code' => 'bad']]],
    ],
    'the keys of the items are not in order' => [
        static fn (Closure $rule): array => ['items' => 'array', 'items.*.codes.*' => ['string', $rule], 'items.*.name' => [$rule]],
        ['items' => [7 => ['codes' => ['a', 1], 'name' => 'a'], 'x' => ['codes' => ['bad'], 'name' => 'b'], 2 => ['codes' => [2], 'name' => 'bad']]],
    ],
])->with(['all errors' => false, 'stopOnFirstFailure' => true]);

it('accepts the values that Laravel accepts when custom rules share a value', function (string $kind): void {
    $rules = static function () use ($kind): array {
        [$add, $compare] = sumRules()[$kind]();

        return ['items' => 'array', 'items.*.limit' => ['integer', $compare], 'items.*.price' => ['integer', $add]];
    };

    assertEntryPointParity($rules, ['items' => [['limit' => 0, 'price' => 10], ['limit' => 5, 'price' => 20]]], passes: true);
})->with(array_keys(sumRules()));

it('runs custom rules inside anyOf() in the order of the fields', function (string $kind): void {
    $rules = static function () use ($kind): array {
        [$add, $compare] = sumRules()[$kind]();

        return ['items' => 'array', 'items.*.price' => FluentRule::anyOf([['integer', $add]]), 'items.*.limit' => FluentRule::anyOf([['integer', $compare]])];
    };

    assertEntryPointParity($rules, ['items' => [['price' => 10, 'limit' => 10], ['price' => 20, 'limit' => 30]]], passes: false);
})->with(array_keys(sumRules()))->skip(! class_exists(AnyOf::class), 'Rule::anyOf() needs Laravel 13.');

it('runs a gate in the order of the fields when a custom rule sets a value for it', function (): void {
    $rules = static function (): array {
        $owner = '';
        Gate::define('use-code', static function (?object $user, string $code) use (&$owner): bool {
            return $code === $owner;
        });

        return [
            'items' => 'array',
            'items.*.owner' => [static function (string $attribute, mixed $value) use (&$owner): void {
                $owner = $value;
            }],
            'items.*.code' => [Rule::can('use-code')],
        ];
    };

    assertEntryPointParity($rules, ['items' => [['owner' => 'a', 'code' => 'a'], ['owner' => 'b', 'code' => 'b']]], passes: false);
});
