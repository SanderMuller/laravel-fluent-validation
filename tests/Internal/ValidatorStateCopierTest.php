<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator as TranslatorContract;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\Internal\ValidatorStateCopier;

/**
 * @param  array<array-key, mixed>  $data
 * @param  array<array-key, mixed>  $rules
 */
function stateCopierValidator(array $data, array $rules): BaseValidator
{
    return new BaseValidator(new Translator(new ArrayLoader(), 'en'), $data, $rules);
}

function readValidatorProperty(BaseValidator $validator, string $property): mixed
{
    return (new ReflectionProperty(BaseValidator::class, $property))->getValue($validator);
}

it('copies wildcard implicitAttributes so expansion metadata pairs with the copied rules', function (): void {
    // A wildcard rule populates implicitAttributes during explode. The target is
    // built empty (as ItemValidator / HasFluentRules do to skip re-parsing), so
    // without copying this metadata a nested-wildcard per-item validator would
    // lose the pattern→path mapping `:attribute` naming and exists/unique column
    // derivation depend on.
    $base = stateCopierValidator(['tags' => [['label' => 'a'], ['label' => 'b']]], ['tags.*.label' => 'required']);
    $target = stateCopierValidator([], []);

    ValidatorStateCopier::copy($base, $target);

    $baseImplicit = readValidatorProperty($base, 'implicitAttributes');

    expect($baseImplicit)->not->toBeEmpty(); // guard: the base really has wildcard metadata
    expect(readValidatorProperty($target, 'implicitAttributes'))->toBe($baseImplicit);
});

it('copies the exploded rules onto the target', function (): void {
    $base = stateCopierValidator(['name' => 'x'], ['name' => 'required|string']);
    $target = stateCopierValidator([], []);

    ValidatorStateCopier::copy($base, $target);

    expect(readValidatorProperty($target, 'rules'))
        ->toBe(readValidatorProperty($base, 'rules'))
        ->not->toBeEmpty();
});

it('lists only properties that the Laravel validator declares', function (): void {
    // copy() skips a name that the validator does not declare, so a wrong name fails silently.
    $copied = (new ReflectionClassConstant(ValidatorStateCopier::class, 'COPIED_PROPERTIES'))->getValue();

    $undeclared = is_array($copied)
        ? array_filter($copied, static fn (mixed $property): bool => ! is_string($property) || ! property_exists(BaseValidator::class, $property))
        : $copied;

    expect($copied)->toBeArray()->not->toBeEmpty()
        ->and($undeclared)
        ->toBeEmpty();
});

it('can replace the validator of the factory only when the factory makes the Laravel class', function (?Closure $resolver, bool $expected): void {
    if ($resolver instanceof Closure) {
        Validator::resolver($resolver);
    }

    expect(ValidatorStateCopier::canReplaceFactoryValidator())->toBe($expected);
})->with([
    'no resolver' => [null, true],
    'resolver of the Laravel class' => [static fn (TranslatorContract $translator, array $data, array $rules, array $messages, array $attributes): BaseValidator => new BaseValidator($translator, $data, $rules, $messages, $attributes), true],
    'resolver of a subclass' => [static fn (TranslatorContract $translator, array $data, array $rules, array $messages, array $attributes): BaseValidator => new class ($translator, $data, $rules, $messages, $attributes) extends BaseValidator {}, false],
]);

it('cannot replace the validator of a factory subclass that makes another class', function (): void {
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

    expect(ValidatorStateCopier::canReplaceFactoryValidator())->toBeFalse();
});
