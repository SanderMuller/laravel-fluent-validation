<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\OptimizedValidator;

/**
 * A validator for data that RuleSet's own engine already validated. It
 * starts without rules: `passes()` runs only the after hooks, and
 * `validated()` gives RuleSet's result while no hook added an error.
 *
 * Code that reads or changes the rules or the data gets the validator of
 * the full path: the validator first builds those rules on itself.
 *
 * The validator of a `RuleSet` result also has the errors of the engine.
 * The engine validates each item in a validator of its own, so it does
 * not keep the failed rules. The first time code reads them, the validator
 * runs the rules of the full path, and keeps the errors of the engine.
 *
 * @internal Implementation detail of `HasFluentRules` and `RuleSet`.
 */
final class PrevalidatedValidator extends OptimizedValidator
{
    /** @var array<array-key, mixed> */
    private array $prevalidated = [];

    /** @var (Closure(self): void)|null builds the rules of the full path on the validator, null once it did */
    private ?Closure $fullPath = null;

    /** Whether the validator has errors of the engine and has not run the rules of the full path. */
    private bool $failedRulesPending = false;

    /**
     * @param  Validator  $base  a validator of the factory without data or rules
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $validated  RuleSet's validated data
     * @param  array<array-key, mixed>  $compiledRules  the rules before the wildcard expansion
     * @param  array<array-key, mixed>  $messages
     * @param  array<array-key, mixed>  $attributes
     * @param  Closure(self): void  $fullPath
     */
    public static function make(Validator $base, array $data, array $validated, array $compiledRules, array $messages, array $attributes, Closure $fullPath): self
    {
        $validator = new self($base->getTranslator(), $data, [], $messages, $attributes);
        ValidatorStateCopier::copy($base, $validator);
        $validator->prevalidated = RuleOrderedData::of($validated, $compiledRules, $validator->excludeUnvalidatedArrayKeys);
        $validator->fullPath = $fullPath;

        return $validator;
    }

    /**
     * Sets the result of `RuleSet`: the validator then acts as one that ran.
     *
     * @param  array<string, list<string>>  $errors
     */
    public function withResult(array $errors): static
    {
        $this->messages = new MessageBag($errors);
        $this->failedRulesPending = $errors !== [];

        return $this;
    }

    /**
     * Sets the rules of the full path, with their messages and attribute
     * names after those of the request, as on the full path.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<array-key, mixed>  $messages
     * @param  array<array-key, mixed>  $attributes
     */
    public function withFullPathRules(array $rules, array $messages, array $attributes): static
    {
        $this->customMessages += $messages;
        $this->customAttributes += $attributes;
        OptimizedRules::set($this, $rules);

        return $this;
    }

    public function passes(): bool
    {
        if ($this->failedRulesPending) {
            $this->failedRulesPending = false;
            $this->buildFullPath();
        }

        return parent::passes();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function failed(): array
    {
        if ($this->failedRulesPending) {
            $errors = $this->messages;
            $this->passes();
            $this->messages = $errors;
        }

        return parent::failed();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function validated(): array
    {
        if (! $this->fullPath instanceof Closure) {
            return parent::validated();
        }

        if (! $this->messages instanceof MessageBag) {
            $this->passes();
        }

        return $this->messages->isNotEmpty() ? parent::validated() : $this->prevalidated;
    }

    public function setData(array $data): static
    {
        $this->buildFullPath();

        return parent::setData($data);
    }

    public function setValue($attribute, $value): void
    {
        $this->buildFullPath();

        parent::setValue($attribute, $value);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getRules(): array
    {
        $this->buildFullPath();

        return parent::getRules();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getRulesWithoutPlaceholders(): array
    {
        $this->buildFullPath();

        return parent::getRulesWithoutPlaceholders();
    }

    public function setRules(array $rules): static
    {
        $this->buildFullPath();

        return parent::setRules($rules);
    }

    /**
     * @param  array<array-key, mixed>  $rules
     */
    public function addRules($rules): void
    {
        $this->buildFullPath();

        parent::addRules($rules);
    }

    /**
     * @param  string|array<array-key, mixed>  $attribute
     * @param  string|array<array-key, mixed>  $rules
     */
    public function sometimes($attribute, $rules, callable $callback): static
    {
        $this->buildFullPath();

        return parent::sometimes($attribute, $rules, $callback);
    }

    private function buildFullPath(): void
    {
        if (! $this->fullPath instanceof Closure) {
            return;
        }

        $build = $this->fullPath;
        $this->fullPath = null;
        $build($this);
    }
}
