<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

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

    /** @var array<string, bool> per cache key */
    private array $holdsExcludeRule = [];

    /**
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    public function __construct(
        private readonly array $messages,
        private readonly array $attributes,
        private readonly ?PrecomputedPresenceVerifier $verifier,
        private readonly ItemPath $path,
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
            $validator->setItemPath($this->path);

            if ($this->verifier instanceof PrecomputedPresenceVerifier) {
                $validator->setPresenceVerifier($this->verifier);
            }
        }

        $names->forItem($validator, $index, $itemData);
        $passes = $validator->passes();

        if ($this->holdsExcludeRule[$key] ??= ExcludeRuleFinder::canExclude($rules)) {
            $this->takeExcluded($validator, $index, $excludedFields);
        }

        return $passes ? null : $validator;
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
