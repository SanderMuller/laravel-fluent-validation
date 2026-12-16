<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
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
