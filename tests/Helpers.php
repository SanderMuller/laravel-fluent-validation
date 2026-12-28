<?php declare(strict_types=1);

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Concerns\ValidatesAttributes;
use Illuminate\Validation\Validator;

/**
 * Laravel's `integer:strict` is honored by `validateInteger` only on
 * Laravel 12.23+ (it gained an `array $parameters` argument there). On
 * older Laravel the modifier is silently ignored — `validateInteger`
 * runs `filter_var(..., FILTER_VALIDATE_INT)` and accepts numeric
 * strings. Tests that assert strict-mode rejection through Laravel's
 * outer validator must skip on the older path.
 */
function laravelSupportsIntegerStrict(): bool
{
    $reflection = new ReflectionMethod(
        ValidatesAttributes::class,
        'validateInteger'
    );

    return count($reflection->getParameters()) >= 3;
}

/**
 * Laravel up to 13.49 removes a field below an excluded field while its loop
 * runs, so a later rule reads the data without it (laravel/framework#63198).
 * The validators of the package keep the field until the loop ends on each
 * version, so a test that compares the two must skip on the older ones.
 */
function laravelKeepsExcludedChildren(): bool
{
    $validator = new Validator(
        new Translator(new ArrayLoader(), 'en'),
        ['a' => ['b' => 1], 'c' => 1],
        ['a' => 'exclude', 'a.b' => 'integer', 'c' => 'prohibited_unless:a.b,1'],
    );

    return $validator->passes();
}

/**
 * Laravel up to 13.49 lists the items that hold a non-empty array after the
 * others for a rule key that ends in `*` or has a `*` in a part of a name
 * (laravel/framework#63201). The package keeps the order of the data where it
 * expands the key, so a test that compares the two must skip on the older ones.
 */
function laravelKeepsArraysInDataOrder(): bool
{
    $validator = new Validator(new Translator(new ArrayLoader(), 'en'), ['a' => [[1], 2]], ['a.*' => 'integer']);

    return array_keys($validator->getRules()) === ['a.0', 'a.1'];
}
