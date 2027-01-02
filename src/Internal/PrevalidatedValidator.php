<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\PresenceVerifierInterface;
use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\OptimizedValidator;
use Throwable;

/**
 * A validator for data that RuleSet's own engine validates. It starts
 * without rules. For a form request, `passes()` runs the engine, and Laravel's
 * loop runs the rules of the full path only when the data fails there and the
 * engine does not give the errors. After a pass, `validated()` gives RuleSet's
 * result while no hook added an error.
 *
 * Code that reads or changes the rules, or changes the data, gets the
 * validator of the full path: the validator first builds those rules on
 * itself. After a pass, Laravel removed the data and rules of the excluded
 * attributes, so the first read of the data or the rules runs only the
 * exclude rules of the full path, when it has those. The engine
 * does not know what code changes on the validator, such as an extension that
 * a `withValidator()` method adds, so the rules of the full path run then.
 *
 * After a failure, the validator can have the errors of the engine, as the
 * validator of a `RuleSet` result always does. The engine validates each item
 * in a validator of its own, so it does not keep the failed rules, nor the
 * data that Laravel removes. The first time code reads them, the validator
 * runs the rules of the full path, and keeps the errors of the engine. It
 * parses the data the first time code reads it, so a failure that code does
 * not inspect costs no more than the errors.
 *
 * @internal Implementation detail of `HasFluentRules` and `RuleSet`.
 */
final class PrevalidatedValidator extends OptimizedValidator
{
    /** @var array<array-key, mixed> */
    private array $prevalidated = [];

    /** @var (Closure(CustomRuleRuns, bool, array{0: array<array-key, mixed>, 1: array<array-key, mixed>}|null): (array<array-key, mixed>|MessageBag|null))|null validates with the engine, see {@see EnginePass}; null for a result of `RuleSet` */
    private ?Closure $engine = null;

    /** @var array<array-key, mixed> the rules before the wildcard expansion */
    private array $compiledRules = [];

    /** @var (Closure(self): void)|null builds the rules of the full path on the validator, null once it did */
    private ?Closure $fullPath = null;

    /** @var list<mixed> what the engine assumes of the validator, see {@see setup()} */
    private array $engineSetup = [];

    /** Whether the validator has errors of the engine and has not run the rules of the full path. */
    private bool $failedRulesPending = false;

    /** @var array<array-key, mixed>|null the data of a `RuleSet` result, parsed when code first reads it */
    private ?array $unparsedData = null;

    /** @var array<array-key, mixed>|null the rules of a pass, while their exclude rules did not run on the data and rules */
    private ?array $passedRules = null;

    /** Whether the validator runs only the exclude rules, see {@see runExcludeRules()}. */
    private bool $onlyExcludeRules = false;

    /** Whether code replaced the attribute names, so that the full path adds no label of a rule. */
    private bool $attributeNamesReplaced = false;

    /** @var array{0: array<array-key, mixed>, 1: array<array-key, mixed>, 2: list<mixed>} the messages and attribute names that the validator got, before code changed them, see {@see names()} */
    private array $givenNames = [[], [], []];

    /**
     * @param  Validator  $base  a validator of the factory without data or rules
     * @param  array<array-key, mixed>  $data
     * @param  (Closure(CustomRuleRuns, bool, array{0: array<array-key, mixed>, 1: array<array-key, mixed>}|null): (array<array-key, mixed>|MessageBag|null))|null  $engine  gives the validated data or the errors of RuleSet, or null when the rules of the full path must run; null for a result of `RuleSet`
     * @param  array<array-key, mixed>  $compiledRules  the rules before the wildcard expansion
     * @param  array<array-key, mixed>  $messages
     * @param  array<array-key, mixed>  $attributes
     * @param  Closure(self): void  $fullPath
     */
    public static function make(Validator $base, array $data, ?Closure $engine, array $compiledRules, array $messages, array $attributes, Closure $fullPath): self
    {
        $validator = new self($base->getTranslator(), $data, [], $messages, $attributes);
        ValidatorStateCopier::copy($base, $validator);
        $validator->engine = $engine;
        $validator->compiledRules = $compiledRules;
        $validator->fullPath = $fullPath;
        $validator->engineSetup = $validator->setup();
        $validator->givenNames = $validator->names();

        return $validator;
    }

    /**
     * The validator of a result of `RuleSet`: it acts as one that ran.
     *
     * @param  Validator  $base  a validator of the factory without data or rules
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $validated  RuleSet's validated data, when it has no errors
     * @param  array<array-key, mixed>  $compiledRules  the rules before the wildcard expansion
     * @param  array<array-key, mixed>  $messages
     * @param  array<array-key, mixed>  $attributes
     * @param  Closure(self): void  $fullPath
     * @param  array<string, list<string>>  $errors
     */
    public static function ofResult(Validator $base, array $data, array $validated, array $compiledRules, array $messages, array $attributes, Closure $fullPath, array $errors): self
    {
        $validator = self::make($base, [], null, $errors === [] ? $compiledRules : [], $messages, $attributes, $fullPath);
        $validator->takeResult($errors === [] ? $validated : []);
        $validator->unparsedData = $data;
        $validator->messages = new MessageBag($errors);
        $validator->failedRulesPending = $errors !== [];

        return $validator;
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
        $this->parseUnparsedData();

        if ($this->failedRulesPending) {
            $this->failedRulesPending = false;
            $this->buildFullPath();
        }

        try {
            $this->runEngine();
        } catch (Throwable $throwable) {
            // Laravel's validator has a message bag after a rule threw, and runs all rules in the next run.
            $this->messages = new MessageBag();
            $this->buildFullPath();

            throw $throwable;
        }

        if ($this->failedRulesPending) {
            return $this->passesAfterHooks();
        }

        try {
            $passes = parent::passes();
        } finally {
            $this->setCustomRuleRuns(null);
        }

        if (! $this->fullPath instanceof Closure) {
            // Laravel's loop ran the rules of the full path.
            $this->passedRules = null;
        }

        return $passes;
    }

    /**
     * Validates with the engine of RuleSet, when code did not ask for the
     * rules of the full path before. When the data fails there and the engine
     * does not give the errors, those rules give Laravel's errors. They take
     * the errors of the custom rules that the engine ran. When code runs the validator again, or changed its setup
     * before the run, all rules run in Laravel's loop. The validator of a
     * `RuleSet` result ran, so all its rules run.
     */
    private function runEngine(): void
    {
        if (! $this->fullPath instanceof Closure) {
            return;
        }

        if (! $this->engine instanceof Closure || $this->messages instanceof MessageBag || $this->engineSetup !== $this->setup()) {
            $this->settleBeforeChange();

            return;
        }

        $runs = new CustomRuleRuns();
        $result = ($this->engine)($runs, $this->stopOnFirstFailure, $this->engineCanGiveErrors() ? [$this->customMessages, $this->customAttributes] : null);

        if ($result === null) {
            $this->buildFullPath();
            $this->setCustomRuleRuns($runs);
        } elseif ($result instanceof MessageBag) {
            $this->messages = $result;
            $this->failedRulesPending = true;
        } else {
            $this->takeResult($result);
        }
    }

    /**
     * Not when code changed what the error messages hold: a changed message
     * goes before or after one of a rule on the full path only. And not with
     * stopOnFirstFailure: the engine can run a rule on a later item, which
     * Laravel does not reach.
     */
    private function engineCanGiveErrors(): bool
    {
        return ! $this->stopOnFirstFailure && ! $this->attributeNamesReplaced && $this->givenNames === $this->names();
    }

    /**
     * What the error messages hold, apart from the rules.
     *
     * @return array{0: array<array-key, mixed>, 1: array<array-key, mixed>, 2: list<mixed>}
     */
    private function names(): array
    {
        return [$this->customMessages, $this->customAttributes, [$this->customValues, $this->replacers, $this->fallbackMessages, $this->implicitAttributesFormatter]];
    }

    /**
     * The state of the validator that can change the result, and that code can
     * set without a call to {@see settleBeforeChange()}. The engine uses the
     * state that the factory gives to a validator, and gets the option
     * `stopOnFirstFailure` itself.
     *
     * @return list<mixed>
     */
    private function setup(): array
    {
        return [
            $this->extensions,
            $this->implicitRules,
            $this->dependentRules,
            $this->excludeUnvalidatedArrayKeys,
            $this->ensureExponentWithinAllowedRangeUsing,
            $this->translator,
        ];
    }

    /** @param  array<array-key, mixed>  $validated  RuleSet's validated data */
    private function takeResult(array $validated): void
    {
        $this->prevalidated = RuleOrderedData::of($validated, $this->compiledRules, $this->excludeUnvalidatedArrayKeys);
        $this->passedRules = $this->compiledRules;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function failed(): array
    {
        $this->settle();

        return parent::failed();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function validated(): array
    {
        if (! $this->messages instanceof MessageBag) {
            $this->passes();
        }

        if ($this->failedRulesPending && $this->messages->isEmpty()) {
            // A hook removed the errors of the engine.
            $this->settle();
        }

        if (! $this->fullPath instanceof Closure || $this->messages->isNotEmpty()) {
            return parent::validated();
        }

        if ($this->engineSetup !== $this->setup()) {
            $this->settleBeforeChange();

            return parent::validated();
        }

        return $this->prevalidated;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getData(): array
    {
        $this->settleData();

        return parent::getData();
    }

    /**
     * @param  string  $attribute
     */
    public function getValue($attribute): mixed
    {
        $this->settleData();

        return parent::getValue($attribute);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function valid(): array
    {
        $this->runAndSettle();

        return parent::valid();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function invalid(): array
    {
        $this->runAndSettle();

        return parent::invalid();
    }

    public function setData(array $data): static
    {
        $this->settleBeforeChange();

        return parent::setData($data);
    }

    public function setValue($attribute, $value): void
    {
        $this->settleBeforeChange();

        parent::setValue($attribute, $value);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getRules(): array
    {
        $this->settle();
        $this->buildFullPath();

        return parent::getRules();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getRulesWithoutPlaceholders(): array
    {
        $this->settle();
        $this->buildFullPath();

        return parent::getRulesWithoutPlaceholders();
    }

    /**
     * @param  string  $attribute
     * @param  string|array<array-key, mixed>  $rules
     */
    public function hasRule($attribute, $rules): bool
    {
        // Laravel's loop calls this for each attribute, after the rules of the full path are there.
        if ($this->fullPath instanceof Closure) {
            $this->settleBeforeChange();
        }

        return parent::hasRule($attribute, $rules);
    }

    /**
     * The full path has the labels of the rules, and the wildcard attributes.
     *
     * @param  string  $attribute
     */
    public function getDisplayableAttribute($attribute): mixed
    {
        // Laravel's loop calls this for each message, after the rules of the full path are there.
        if ($this->fullPath instanceof Closure) {
            $this->settleBeforeChange();
        }

        return parent::getDisplayableAttribute($attribute);
    }

    /** @param  array<array-key, mixed>  $attributes */
    public function setAttributeNames(array $attributes): static
    {
        $this->attributeNamesReplaced = true;

        return parent::setAttributeNames($attributes);
    }

    /** The full path sets a verifier with the batched queries, which must not replace that of the code. */
    public function setPresenceVerifier(PresenceVerifierInterface $presenceVerifier): void
    {
        $this->settleBeforeChange();

        parent::setPresenceVerifier($presenceVerifier);
    }

    public function setRules(array $rules): static
    {
        $this->settleBeforeChange();

        return parent::setRules($rules);
    }

    /**
     * @param  array<array-key, mixed>  $rules
     */
    public function addRules($rules): void
    {
        $this->settleBeforeChange();

        parent::addRules($rules);
    }

    /**
     * @param  string|array<array-key, mixed>  $attribute
     * @param  string|array<array-key, mixed>  $rules
     */
    public function sometimes($attribute, $rules, callable $callback): static
    {
        $this->settleBeforeChange();

        return parent::sometimes($attribute, $rules, $callback);
    }

    /**
     * Builds the rules of the full path before code changes the validator,
     * reads what those rules decide, or runs it again. After a run, that
     * starts from the data and rules of the run.
     */
    private function settleBeforeChange(): void
    {
        $this->settle();
        $this->buildFullPath();
    }

    /**
     * Gives the data and rules of a validator that ran, as Laravel's: the
     * rules of the full path run after a failure of the engine, and the
     * exclude rules after a pass. A validator that did not run yet keeps
     * its data and rules, as in Laravel.
     */
    private function settle(): void
    {
        $this->parseUnparsedData();

        if (! $this->messages instanceof MessageBag) {
            return;
        }

        if ($this->failedRulesPending) {
            [$errors, $after] = [$this->messages, $this->after];
            $this->after = [];

            try {
                $this->passes();
            } finally {
                [$this->messages, $this->after] = [$errors, $after];
            }

            return;
        }

        $passedRules = $this->passedRules;
        $this->passedRules = null;

        if ($passedRules !== null && ExcludeRuleFinder::canExclude($passedRules)) {
            $this->runExcludeRules();
        }
    }

    /** After a failure of the engine, the data differs from Laravel's only when a rule can exclude a field. */
    private function settleData(): void
    {
        if ($this->failedRulesPending && $this->engine instanceof Closure && ! ExcludeRuleFinder::canExclude($this->compiledRules)) {
            return;
        }

        $this->settle();
    }

    /** Laravel validates the data first when code asks which data is valid. */
    private function runAndSettle(): void
    {
        if (! $this->messages instanceof MessageBag) {
            $this->passes();
        }

        $this->settle();
    }

    /**
     * Runs Laravel's loop with the exclude rules of the full path only.
     * After a pass, no other rule stops the loop, so it excludes the same
     * attributes. It keeps the errors and runs no after hook.
     */
    private function runExcludeRules(): void
    {
        $this->buildFullPath();
        [$messages, $after] = [$this->messages, $this->after];
        $this->after = [];
        $this->onlyExcludeRules = true;

        try {
            parent::passes();
        } finally {
            [$this->messages, $this->after, $this->onlyExcludeRules] = [$messages, $after, false];
        }
    }

    /**
     * @param  string  $attribute
     * @param  string  $rule
     */
    protected function validateAttribute($attribute, $rule): void
    {
        if ($this->onlyExcludeRules && ! \in_array(ValidationRuleParser::parse($rule)[0], $this->excludeRules, true)) {
            return;
        }

        parent::validateAttribute($attribute, $rule);
    }

    private function parseUnparsedData(): void
    {
        if ($this->unparsedData === null) {
            return;
        }

        $data = $this->unparsedData;
        $this->unparsedData = null;
        $this->data = $this->parseData($data);
    }

    private function buildFullPath(): void
    {
        $this->parseUnparsedData();

        if (! $this->fullPath instanceof Closure) {
            return;
        }

        [$build, $messages, $attributes] = [$this->fullPath, $this->customMessages, $this->customAttributes];
        $this->fullPath = null;
        // The full path adds the messages and names of the rules after those that the validator got and code kept. Changes of code come after them.
        $this->customMessages = array_intersect_key($this->givenNames[0], $messages);
        $this->customAttributes = array_intersect_key($this->givenNames[1], $attributes);
        $build($this);
        $this->customMessages = array_replace($this->customMessages, $messages);
        $this->customAttributes = $this->attributeNamesReplaced ? $attributes : array_replace($this->customAttributes, $attributes);
    }
}
