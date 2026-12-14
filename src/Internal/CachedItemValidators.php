<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\PrecomputedPresenceVerifier;

/**
 * The Laravel validators of a wildcard group, one per rule set, reused
 * across the items through setData().
 *
 * @internal Implementation detail of `ItemValidator`.
 *
 * @phpstan-import-type ExcludedFields from WildcardValidatedData
 */
final class CachedItemValidators
{
    /** @var array<string, BaseValidator> */
    private array $validators = [];

    /** @var array<string, bool> whether the rule set of a validator holds an exclude rule */
    private array $excludes = [];

    /**
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    public function __construct(
        private readonly array $messages,
        private readonly array $attributes,
        private readonly ?PrecomputedPresenceVerifier $verifier,
    ) {}

    /**
     * Validates an item, and records the fields that Laravel excluded in it.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $itemData
     * @param  array<int|string, ExcludedFields>  $excludedFields
     * @return BaseValidator|null the validator when the item fails
     */
    public function validate(array $rules, array $itemData, int|string $index, ItemAttributeNames $names, array &$excludedFields): ?BaseValidator
    {
        $key = RuleCacheKey::for($rules);
        $validator = $this->validators[$key] ?? null;

        if ($validator instanceof BaseValidator) {
            $validator->setData($itemData);
        } else {
            $validator = $this->validators[$key] = ItemValidator::makeMemoizingValidator($itemData, $rules, $this->messages, $this->attributes);

            if ($this->verifier instanceof PrecomputedPresenceVerifier) {
                $validator->setPresenceVerifier($this->verifier);
            }
        }

        $names->forItem($validator, $index, $itemData);
        $passes = $validator->passes();

        if ($this->excludes[$key] ??= $this->holdsExcludeRule($rules)) {
            $this->takeExcluded($validator, $index, $excludedFields);
        }

        return $passes ? null : $validator;
    }

    /**
     * Whether a rule of the item can make Laravel exclude a field.
     *
     * @param  array<string, mixed>  $rules
     */
    private function holdsExcludeRule(array $rules): bool
    {
        foreach ($rules as $rule) {
            foreach (is_string($rule) ? explode('|', $rule) : (is_array($rule) ? $rule : [$rule]) as $part) {
                $name = is_array($part) ? ($part[0] ?? null) : $part;

                if ($name instanceof ExcludeIf || (is_string($name) && str_starts_with(strtolower($name), 'exclude'))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Records the fields that Laravel excluded in the item, and clears them:
     * Laravel's validator keeps them when the next item reuses it.
     *
     * @param  array<int|string, ExcludedFields>  $excludedFields
     */
    private function takeExcluded(BaseValidator $validator, int|string $index, array &$excludedFields): void
    {
        $attributes = (function (): array {
            $excluded = $this->excludeAttributes;
            $this->excludeAttributes = [];

            return $excluded;
        })->call($validator);

        $excluded = WildcardValidatedData::excludedTree($attributes);

        if ($excluded === false) {
            return;
        }

        $current = $excludedFields[$index] ?? false;
        $excludedFields[$index] = $current === false ? $excluded : $current->with($excluded);
    }
}
