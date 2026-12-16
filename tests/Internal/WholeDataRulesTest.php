<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Internal;

use Closure;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\Internal\WholeDataRules;
use SanderMuller\FluentValidation\Tests\Fixtures\OlderRule;
use SanderMuller\FluentValidation\Tests\Fixtures\TestStringEnum;

// =========================================================================
// A rule that can read more than its value takes the items of a rule set out
// of the fast per-item engine, so only such a rule may count.
// =========================================================================

it('finds a rule that can read more than its value', function (mixed $rule, bool $expected): void {
    ValidatorFacade::extend('known_code', static fn (): bool => true);

    expect((new WholeDataRules())->existIn($rule))->toBe($expected);
})->with([
    'rule strings' => ['required|string|max:255', false],
    'a rule object' => [['required', new class implements ValidationRule {
        public function validate(string $attribute, mixed $value, Closure $fail): void {}
    }], false],
    'a rule object that gets the data' => [['required', new class implements DataAwareRule, ValidationRule {
        /** @param  array<mixed>  $data */
        public function setData(array $data): static
        {
            return $this;
        }

        public function validate(string $attribute, mixed $value, Closure $fail): void {}
    }], true],
    'an older rule class' => [[new OlderRule(static fn (): bool => true)], true],
    'a closure' => [[static function (string $attribute, mixed $value, Closure $fail): void {}], false],
    'a closure that gets the validator' => [[static function (string $attribute, mixed $value, Closure $fail, Validator $validator): void {}], true],
    'a closure that gets all arguments' => [[static function (mixed ...$arguments): void {}], true],
    'Laravel rule objects' => [[Rule::in(['a']), Rule::exists('users', 'id'), new Enum(TestStringEnum::class), Rule::requiredIf(true)], false],
    'an anonymous class of a Laravel rule' => [[new class (TestStringEnum::class) extends Enum {}], true],
    'a Laravel rule with Laravel rules inside' => [[Password::min(8)->rules(['max:72']), (new Email())->rules([Rule::in(['a@example.com'])]), File::types('pdf')->rules('max:10')], false],
    'a Laravel rule with a closure inside' => [[Password::min(8)->rules([static function (string $attribute, mixed $value, Closure $fail): void {}])], true],
    'a Laravel rule with an extension inside' => [[(new Email())->rules('known_code')], true],
    'an extension in a rule string' => ['required|known_code:nl', true],
    'an extension in studly case' => [['required', 'KnownCode'], true],
    'an extension as a tuple' => [['required', ['known_code', 'nl']], true],
    'the name of an extension as a parameter' => ['in:known_code,other', false],
]);

it('finds a rule that a resolver adds to the validator', function (): void {
    ValidatorFacade::resolver(static function (Translator $translator, array $data, array $rules, array $messages, array $attributes): Validator {
        $validator = new Validator($translator, $data, $rules, $messages, $attributes);
        $validator->addExtension('known_code', static fn (): bool => true);

        return $validator;
    });

    expect((new WholeDataRules())->existIn('required|known_code'))->toBeTrue()
        ->and((new WholeDataRules())->existIn('required|string'))->toBeFalse();
});
