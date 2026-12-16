<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\InvokableValidationRule;
use Illuminate\Validation\Validator as BaseValidator;

/**
 * Validates the rules without a wildcard, which Laravel runs before every
 * wildcard rule.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class TopLevelValidation
{
    /**
     * Validate top-level rules with fast checks alone. Returns the validated
     * data, or null when Laravel must run: no fast checks, a slow rule, a
     * failed check (Laravel builds the error messages), or a dotted key
     * (children() needs Laravel's nested lookup and validated-data shaping).
     * Also returns the rules for Laravel, with the errors of the custom rules
     * that a check already ran.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $compiled
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>}
     */
    public static function fastValidated(ItemRuleCompiler $compiler, array $data, array $compiled): array
    {
        foreach (array_keys($compiled) as $key) {
            // PHP stores a key such as '1' as an integer.
            if (str_contains(strval($key), '.')) {
                return [null, $compiled];
            }
        }

        $path = new ItemPath();
        [$fastChecks, $slowRules] = $compiler->buildFastChecks($compiled, $path);

        if ($slowRules !== [] || $fastChecks === []) {
            return [null, $compiled];
        }

        foreach ($fastChecks as $check) {
            if (! $check($data)) {
                return [null, self::withErrorsOfRuns($compiled, $path)];
            }
        }

        return [array_intersect_key($data, $compiled), $compiled];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private static function withErrorsOfRuns(array $rules, ItemPath $path): array
    {
        foreach ($rules as $field => $rule) {
            if (! is_array($rule)) {
                continue;
            }

            foreach ($rule as $index => $part) {
                $errors = $part instanceof ValidationRule ? $path->errors($part, (string) $field) : null;

                if ($errors !== null) {
                    $rule[$index] = new ItemFieldRule(InvokableValidationRule::make($part), (string) $field, $errors);
                }
            }

            $rules[$field] = $rule;
        }

        return $rules;
    }

    /**
     * The validated data, the errors and the attributes an exclude rule
     * removed. With stopOnFirstFailure a failure calls `$fail`, because
     * Laravel then reports no wildcard error.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  Closure(array<string, list<string>>): never  $fail  throws the errors
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>, 2: list<string>}
     */
    public static function run(array $data, array $rules, array $messages, array $attributes, bool $stopOnFirstFailure, Closure $fail): array
    {
        $validator = Validator::make($data, $rules, $messages, $attributes)->stopOnFirstFailure($stopOnFirstFailure);

        if (! $validator->fails()) {
            /** @var array<string, mixed> $validated */
            $validated = $validator->validated();

            return [$validated, [], self::excludedAttributes($validator)];
        }

        /** @var array<string, list<string>> $errors */
        $errors = $validator->errors()->toArray();

        if ($stopOnFirstFailure) {
            $fail($errors);
        }

        return [[], $errors, self::excludedAttributes($validator)];
    }

    /**
     * @return list<string>
     */
    private static function excludedAttributes(ValidatorContract $validator): array
    {
        if (! $validator instanceof BaseValidator) {
            return [];
        }

        return array_values((fn (): array => $this->excludeAttributes)->call($validator));
    }

    /**
     * The items without those a top-level exclude rule removed, such as
     * `items.0`. Laravel skips the rules below an excluded attribute.
     *
     * @param  array<array-key, mixed>  $items
     * @param  list<string>  $excluded  the attributes the top-level validator excluded
     * @return array<array-key, mixed>
     */
    public static function withoutExcludedItems(array $items, string $parent, array $excluded): array
    {
        foreach ($excluded as $attribute) {
            $index = str_starts_with($attribute, $parent . '.') ? substr($attribute, strlen($parent) + 1) : '';

            if ($index !== '' && ! str_contains($index, '.')) {
                unset($items[$index]);
            }
        }

        return $items;
    }

    /**
     * Can a top-level exclude rule remove an attribute inside an item, such
     * as `items.0.tags.1`? The per-item validator cannot skip its rules. A
     * rule that is not a string can hold an object that excludes.
     *
     * @param  array<string, mixed>  $topRules  compiled
     */
    public static function mayExcludeInsideItem(array $topRules, string $parent): bool
    {
        foreach ($topRules as $attribute => $rule) {
            if (str_starts_with($attribute, $parent . '.') && str_contains(substr($attribute, strlen($parent) + 1), '.') && (! is_string($rule) || ExcludeRuleFinder::canExclude([$rule]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Can a top-level exclude rule remove a field with an escaped dot, such
     * as `a\.b`? Laravel excludes it only since 12.77 and 13.47, and names it
     * with a placeholder, so Laravel must give the validated data.
     *
     * @param  array<string, mixed>  $topRules  compiled
     */
    public static function mayExcludeEscapedKey(array $topRules): bool
    {
        foreach ($topRules as $attribute => $rule) {
            if (str_contains($attribute, '\\.') && ExcludeRuleFinder::canExclude([$rule])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The groups to validate per item. Laravel skips the rules below an
     * attribute that an exclude rule removed, so a group under one is left out.
     *
     * @template TGroup
     *
     * @param  array<string, TGroup>  $wildcardGroups
     * @param  list<string>  $excluded  the attributes the top-level validator excluded
     * @return array<string, TGroup>
     */
    public static function groupsToValidate(array $wildcardGroups, array $excluded): array
    {
        if ($excluded === []) {
            return $wildcardGroups;
        }

        return array_filter(
            $wildcardGroups,
            static fn (string $parent): bool => array_filter(
                $excluded,
                static fn (string $key): bool => $key === $parent || str_starts_with($parent, $key . '.'),
            ) === [],
            ARRAY_FILTER_USE_KEY,
        );
    }
}
