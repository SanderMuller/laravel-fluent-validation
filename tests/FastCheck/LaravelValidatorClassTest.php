<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\FastCheck;

use Closure;
use Illuminate\Contracts\Translation\Translator as TranslatorContract;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;

it('finds that the factory makes the Laravel class only without a resolver of a subclass', function (?Closure $resolver, bool $expected): void {
    if ($resolver instanceof Closure) {
        Validator::resolver($resolver);
    }

    expect(LaravelValidatorClass::isMadeByFactory())->toBe($expected);
})->with([
    'no resolver' => [null, true],
    'resolver of the Laravel class' => [static fn (TranslatorContract $translator, array $data, array $rules, array $messages, array $attributes): BaseValidator => new BaseValidator($translator, $data, $rules, $messages, $attributes), true],
    'resolver of a subclass' => [static fn (TranslatorContract $translator, array $data, array $rules, array $messages, array $attributes): BaseValidator => new class ($translator, $data, $rules, $messages, $attributes) extends BaseValidator {}, false],
]);

it('finds that a factory subclass can make another class', function (): void {
    Validator::swap(new class (new Translator(new ArrayLoader(), 'en')) extends Factory {
        /**
         * @param  array<array-key, mixed>  $data
         * @param  array<array-key, mixed>  $rules
         * @param  array<array-key, mixed>  $messages
         * @param  array<array-key, mixed>  $attributes
         */
        protected function resolve(array $data, array $rules, array $messages, array $attributes): BaseValidator
        {
            return new class ($this->translator, $data, $rules, $messages, $attributes) extends BaseValidator {};
        }
    });

    expect(LaravelValidatorClass::isMadeByFactory())->toBeFalse();
});
