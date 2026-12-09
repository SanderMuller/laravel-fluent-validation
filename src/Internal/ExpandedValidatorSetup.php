<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\BatchDatabaseChecker;
use SanderMuller\FluentValidation\PrecomputedPresenceVerifier;

/**
 * Makes the validator of expanded wildcard rules, and gives it the wildcard
 * pattern of each attribute. It looks up the values of each `exists` or
 * `unique` rule under one wildcard in one query, as the item validators of
 * `RuleSet` do.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class ExpandedValidatorSetup
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<string, list<string>>  $implicitAttributes
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    public static function make(array $data, array $rules, array $implicitAttributes, array $messages, array $attributes, bool $withResolverClass): Validator
    {
        // The package's validator finds the messages and excluded attributes of many items in linear time.
        $validator = $withResolverClass
            ? ValidatorFacade::make($data, $rules, $messages, $attributes)
            : ItemValidator::makeMemoizingValidator($data, $rules, $messages, $attributes);

        self::apply($validator, $rules, $implicitAttributes, $data);

        return $validator;
    }

    /**
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<string, list<string>>  $implicitAttributes
     * @param  array<string, mixed>  $data
     */
    private static function apply(Validator $validator, array $rules, array $implicitAttributes, array $data): void
    {
        if ($implicitAttributes === []) {
            return;
        }

        ImplicitAttributes::set($validator, $implicitAttributes);

        if (BatchDatabaseChecker::isAvailable()) {
            self::batchDatabaseRules($validator, $rules, $implicitAttributes, $data);
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, list<string>>  $implicitAttributes
     * @param  array<string, mixed>  $data
     */
    private static function batchDatabaseRules(Validator $validator, array $rules, array $implicitAttributes, array $data): void
    {
        // A nested wildcard needs the guards of the form request batch, such as the `max` of the parent array.
        $singleWildcard = array_filter($implicitAttributes, static fn (string $pattern): bool => substr_count($pattern, '*') === 1, ARRAY_FILTER_USE_KEY);
        $wildcardRules = array_intersect_key($rules, array_flip(array_merge(...array_values($singleWildcard))));
        $groups = BatchDatabaseChecker::collectExpandedValues($wildcardRules, $data);
        $verifier = $groups === [] ? null : BatchDatabaseChecker::buildVerifier($groups);

        if ($verifier instanceof PrecomputedPresenceVerifier) {
            $validator->setPresenceVerifier($verifier);
        }
    }
}
