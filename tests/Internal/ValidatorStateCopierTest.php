<?php declare(strict_types=1);

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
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

it('knows how the package treats each property of the Laravel validator', function (): void {
    // The nightly run against the next Laravel release fails here when Laravel adds a property.
    // A resolver or the factory can set it, and the validators of the package do not have it.
    // Copy it in ValidatorStateCopier, require its default in LaravelValidatorClass::is(), or name it below.
    $copied = (new ReflectionClassConstant(ValidatorStateCopier::class, 'COPIED_PROPERTIES'))->getValue();
    $known = [
        ...(is_array($copied) ? array_filter($copied, is_string(...)) : []),
        // LaravelValidatorClass::is() requires the default value.
        'after', 'customMessages', 'customAttributes', 'customValues', 'implicitAttributesFormatter', 'exception', 'ensureExponentWithinAllowedRangeUsing',
        // The package gives the translator of the base validator to its own validators.
        'translator',
        // The validator sets these from its arguments or as it validates.
        'data', 'messages', 'failedRules', 'excludeAttributes', 'currentRule', 'implicitAttributeKeys', 'distinctValues', 'distinctValueGroups',
        // RuleSet and form requests set their own value, as Laravel's FormRequest does.
        'stopOnFirstFailure',
        // The class declares these rule lists, and the factory does not change them.
        'fileRules', 'excludeRules', 'sizeRules', 'numericRules', 'defaultNumericRules',
        // Static: all validators share them.
        'placeholderHash', 'fakeDnsLookups',
    ];

    $properties = array_map(
        static fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass(BaseValidator::class))->getProperties(),
    );

    expect(array_values(array_diff($properties, $known)))->toBe([], 'Laravel added these validator properties. Decide how the package treats each one.');
});
