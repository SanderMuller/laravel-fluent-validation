<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ClosureValidationRule;
use Illuminate\Validation\InvokableValidationRule;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\MemoizingValidator;

/**
 * Validates the rules without a wildcard, which Laravel runs before every
 * wildcard rule.
 *
 * @internal Implementation detail of `RuleSet` and `EnginePass`.
 */
final class TopLevelValidation
{
    /**
     * Validate top-level rules with fast checks alone. Returns the validated
     * data, or null when Laravel must run: no fast checks, a slow rule, a
     * failed check (Laravel builds the error messages), or a key with an
     * escaped dot, with a placeholder or below an object.
     * Also returns the rules for Laravel, with the errors of the custom rules
     * that a check already ran.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $compiled
     * @param  CustomRuleRuns  $runs  gets the runs of the custom rules
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>}
     */
    public static function fastValidated(ItemRuleCompiler $compiler, array $data, array $compiled, CustomRuleRuns $runs = new CustomRuleRuns()): array
    {
        $keys = implode("\n", array_keys($compiled));
        $hasNestedKey = str_contains($keys, '.');

        // Laravel reads `{first}` and `{last}` in a key as an element.
        if ($hasNestedKey && (strpbrk($keys, '\\{') !== false || ! NativeValidatedData::factoryExcludesUnvalidatedKeys() || NativeValidatedData::hasObjectAbove($compiled, $data))) {
            return [null, $compiled];
        }

        [$fastChecks, $slowRules] = $compiler->buildFastChecks(self::decided($compiler, PlainRuleJoiner::joinAll($compiled, []), $data), new ItemPath(runs: $runs));

        if ($slowRules !== [] || $fastChecks === []) {
            return [null, $compiled];
        }

        foreach ($fastChecks as $check) {
            if (! $check($data)) {
                return [null, self::withErrorsOfRuns($compiled, $runs)];
            }
        }

        if (! $hasNestedKey) {
            return [array_intersect_key($data, $compiled), $compiled];
        }

        /** @var array<string, mixed>|null $validated */
        $validated = NativeValidatedData::of($compiled, $data, [], [], []);

        return [$validated, $compiled];
    }

    /**
     * The rules with each conditional rule decided for the data, such as
     * `required_if:type,company`. Laravel decides them when one names a
     * nested field, because the reducers also look inside an object, when a
     * rule excludes a field, and when a data key has a dot or a field holds an
     * object, which can equal a string.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private static function decided(ItemRuleCompiler $compiler, array $rules, array $data): array
    {
        $conditional = [];

        foreach ($rules as $field => $rule) {
            if (! \is_string($rule)) {
                continue;
            }

            if (str_contains($rule, 'exclude') || preg_match('/(?:required|prohibited)_\w+:[^|]*[.*{]/', $rule) === 1) {
                return $rules;
            }

            if (str_contains($rule, 'required_') || str_contains($rule, 'prohibited_')) {
                $conditional[$field] = true;
            }
        }

        if ($conditional === [] || DottedItemKeys::exist($data) || array_filter($data, is_object(...)) !== []) {
            return $rules;
        }

        /** @var array<string, mixed> $data */
        return $compiler->reduceRulesForItem($rules, $data, [], siblingFields: $conditional);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private static function withErrorsOfRuns(array $rules, CustomRuleRuns $runs): array
    {
        foreach ($rules as $field => $rule) {
            if (! \is_array($rule)) {
                continue;
            }

            foreach ($rule as $index => $part) {
                $customRule = match (true) {
                    $part instanceof ValidationRule => InvokableValidationRule::make($part),
                    $part instanceof Closure => new ClosureValidationRule($part),
                    default => null,
                };

                if ($customRule !== null) {
                    $rule[$index] = $runs->kept($customRule, (string) $field) ?? $part;
                }
            }

            $rules[$field] = $rule;
        }

        return $rules;
    }

    /**
     * The result with the errors of all rules. With `$failFirst` the rules
     * stop at the first failure and call it, as for stopOnFirstFailure,
     * because Laravel then reports no wildcard error.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  (Closure(array<string, list<string>>): never)|null  $failFirst  throws the errors
     */
    public static function run(array $data, array $rules, array $messages, array $attributes, ?Closure $failFirst = null): TopLevelResult
    {
        $validator = self::validator($data, $rules, $messages, $attributes)->stopOnFirstFailure($failFirst instanceof Closure);
        $dataBefore = self::canChangeData($rules) ? $validator->getData() : null;
        $fails = $validator->fails();
        $changedData = $dataBefore === null ? null : self::changedData($validator, $dataBefore);

        if (! $fails) {
            return self::passed($validator, $rules, $data, $changedData);
        }

        /** @var array<string, list<string>> $errors */
        $errors = $validator->errors()->toArray();

        if ($failFirst instanceof Closure) {
            $failFirst($errors);
        }

        return new TopLevelResult($rules, [], $errors, $validator->failed(), self::excludedAttributes($validator), $changedData);
    }

    /**
     * Laravel's validator, or the package's one for rules that can exclude an
     * attribute, see {@see MemoizingValidator::removeAttribute()}.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    public static function validator(array $data, array $rules, array $messages, array $attributes): BaseValidator
    {
        return ExcludeRuleFinder::canExclude($rules)
            ? ItemValidator::makeMemoizingValidator($data, $rules, $messages, $attributes, new CustomRuleRuns())
            : Validator::make($data, $rules, $messages, $attributes);
    }

    /**
     * The result when every rule passes, or null. The custom rules wait in
     * `$runs`, and pass until they run.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules  compiled
     */
    public static function passing(array $data, array $rules, CustomRuleRuns $runs): ?TopLevelResult
    {
        $validator = ItemValidator::makeMemoizingValidator($data, $rules, [], [], $runs);
        $validator->setPlaceholderAttribute(static fn (string $attribute): string => $attribute);

        return $validator->stopOnFirstFailure()->fails() ? null : self::passed($validator, $rules, $data);
    }

    /**
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>|null  $changedData  {@see changedData()}
     */
    private static function passed(ValidatorContract $validator, array $rules, array $data, ?array $changedData = null): TopLevelResult
    {
        if ($changedData === null && self::validatesWholeFields($rules)) {
            /** @var array<string, mixed> $validated */
            $validated = array_intersect_key($data, $rules);

            return new TopLevelResult($rules, $validated);
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        return new TopLevelResult($rules, $validated, excluded: self::excludedAttributes($validator), changedData: $changedData);
    }

    /**
     * Can a rule of the application change the data of the validator, for
     * example with setValue()?
     *
     * @param  array<string, mixed>  $rules  compiled
     */
    private static function canChangeData(array $rules): bool
    {
        $wholeDataRules = new WholeDataRules();

        foreach ($rules as $rule) {
            if ($wholeDataRules->existIn($rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The data of the validator when a rule changed it, or null. Laravel
     * also removes the excluded attributes from it.
     *
     * @param  array<array-key, mixed>  $dataBefore
     * @return array<array-key, mixed>|null
     */
    private static function changedData(BaseValidator $validator, array $dataBefore): ?array
    {
        ExcludedData::forget($dataBefore, self::excludedAttributes($validator));

        return $validator->getData() === $dataBefore ? null : $validator->getData();
    }

    /**
     * Whether the validated data is each field as it came in. Laravel's
     * validator walks through the whole value of a field to tell, which
     * takes time for a large list.
     *
     * @param  array<string, mixed>  $rules  compiled
     */
    private static function validatesWholeFields(array $rules): bool
    {
        return strpbrk(implode('', array_keys($rules)), '.\\{') === false && ! ExcludeRuleFinder::canExclude($rules);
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
            $index = str_starts_with($attribute, $parent . '.') ? substr($attribute, \strlen($parent) + 1) : '';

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
            if (str_starts_with($attribute, $parent . '.') && str_contains(substr($attribute, \strlen($parent) + 1), '.') && (! \is_string($rule) || ExcludeRuleFinder::canExclude([$rule]))) {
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
