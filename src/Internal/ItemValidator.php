<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\BatchDatabaseChecker;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;
use SanderMuller\FluentValidation\MemoizingValidator;
use SanderMuller\FluentValidation\PrecomputedPresenceVerifier;
use SanderMuller\FluentValidation\PresenceConditionalReducer;
use SanderMuller\FluentValidation\ValueConditionalReducer;

/**
 * Validates the items of a wildcard group: all items at once when
 * {@see ItemRulePlan::allItemsPass()}, otherwise item by item, with the
 * fast-check closures first and Laravel validators for slow rules. Owns the
 * dispatch cache (reduce rules once per distinct dispatch-value).
 * {@see CachedItemValidators} reuses a `Validator` across the items with the
 * same effective rule set.
 *
 * @internal
 *
 * @phpstan-import-type ExcludedFields from WildcardValidatedData
 */
final readonly class ItemValidator
{
    public function __construct(
        private ItemRuleCompiler $compiler,
        private ItemErrorCollector $errors,
        private ?string $stopAt = null,
        /** @var list<string> the item fields that a wildcard reference names */
        private array $references = [],
        private ?ItemMessageSources $sources = null,
        private CustomRuleRuns $runs = new CustomRuleRuns(),
        private WholeGroups $wholeGroups = new WholeGroups(),
    ) {}

    /**
     * @param  array<int|string, mixed>  $items
     * @param  array<string, mixed>  $itemRules
     * @param  array<string, string>  $itemMessages
     * @param  array<string, string>  $itemAttributes
     * @param  array<string, list<array{action: string, field: string, values: list<string>}>>  $conditionalFields  {@see ItemRuleCompiler::analyzeConditionals()}
     * @param  array<int|string, ExcludedFields>  $excludedFields  receives, per item index, the fields an exclude rule removed
     * @return array<string, list<string>>
     */
    public function validate(array $items, array $itemRules, array $itemMessages, array $itemAttributes, string $parent, bool $isScalar, array $conditionalFields, array &$excludedFields = []): array
    {
        $plan = ItemRulePlan::for($this->compiler, $itemRules, $conditionalFields, $itemMessages, $isScalar, $this->runs);

        if (! $isScalar && $plan->allItemsPass($items, $parent, $this->wholeGroups)) {
            return [];
        }

        $itemRules = $plan->itemRules;
        $plan->path->parent = $parent;
        $siblingFields = $plan->siblingFields;
        $reducedRules = null;
        /** @var array<string, array{0: array<string, mixed>, 1: array<string, Closure(array<array-key, mixed>): bool>, 2: array<string, mixed>, 3: ExcludedFields, 4: Closure(array<array-key, mixed>): bool}> $byReduced */
        $byReduced = [];
        // A local copy saves a method call per item.
        $byDispatch = [];
        /** @var array<string, array<string, mixed>> $laravelRulesByDispatch */
        $laravelRulesByDispatch = [];
        /** @var array<string, list<string>> $errors */
        $errors = [];

        $verifier = $this->batchVerifier($plan, $items, $isScalar);
        $presenceChecks = $verifier instanceof PrecomputedPresenceVerifier ? new PresenceFastChecks($this->compiler, $verifier) : null;
        $validators = new CachedItemValidators($itemMessages, $itemAttributes, $verifier, $this->runs);
        $names = new ItemAttributeNames($isScalar, array_map(strval(...), array_keys($itemRules)), $parent, $itemMessages, $itemAttributes, $this->references, $this->sources);

        foreach ($items as $index => $item) {
            $plan->path->index = $index;
            /** @var array<string, mixed> $itemData */
            $itemData = $isScalar ? ['_v' => $item] : (\is_array($item) ? $item : []);

            $dispatchValue = $plan->dispatchField !== null ? DispatchField::key($itemData, $plan->dispatchField) : null;

            $rulesKey = $dispatchValue ?? '';

            if ($dispatchValue !== null) {
                [$effectiveRules, $dispatchFastChecks, $dispatchSlowRules, $excludedFields[$index], $passAll] = $byDispatch[$dispatchValue] ??= $plan->forDispatch($dispatchValue, $itemData);
            } elseif ($conditionalFields !== [] || $siblingFields !== []) {
                $reducedRules ??= ReducedRulesCache::for($this->compiler, $itemRules, $conditionalFields, $itemMessages, $siblingFields, $plan->rulesBelow);
                [$reduced, $reducedKey] = $reducedRules->reduce($itemData);
                $rulesKey = $reducedKey;
                // Many items reduce identically, so reuse beats recompiling.
                [$effectiveRules, $dispatchFastChecks, $dispatchSlowRules, $excludedFields[$index], $passAll] = $byReduced[$reducedKey] ??= $plan->reduced($reduced, $reducedKey);
            } else {
                $effectiveRules = $itemRules;
                $dispatchFastChecks = $plan->passChecks;
                $passAll = $plan->passAll();
                $dispatchSlowRules = $plan->slowRules;
            }

            $fastPass = $dispatchFastChecks === [] || $passAll($itemData);

            if ($fastPass && $this->passSlowRules($presenceChecks, $rulesKey, $dispatchSlowRules, $effectiveRules, $itemData)) {
                continue;
            }

            if ($fastPass && $dispatchFastChecks !== []) {
                $reducedSlowRules = $this->rulesForLaravel($dispatchSlowRules, $effectiveRules, $plan, $itemData, $dispatchValue, $laravelRulesByDispatch);

                if ($reducedSlowRules === []) {
                    continue;
                }

                $failed = $validators->validate($reducedSlowRules, $itemData, $index, $names, $excludedFields);

                if ($failed instanceof BaseValidator && $this->errors->collectErrors($failed, $parent, $index, $isScalar, $errors, $this->stopAt)) {
                    return $errors;
                }

                continue;
            }

            $laravelRules = ($plan->laravelFields)($effectiveRules, $dispatchFastChecks, $dispatchSlowRules, $itemData);
            $effectiveRules = $this->rulesForLaravel($laravelRules, $effectiveRules, $plan, $itemData, $dispatchValue, $laravelRulesByDispatch);
            $failed = $validators->validate($effectiveRules, $itemData, $index, $names, $excludedFields);

            if ($failed instanceof BaseValidator && $this->errors->collectErrors($failed, $parent, $index, $isScalar, $errors, $this->stopAt)) {
                return $errors;
            }
        }

        return $errors;
    }

    /**
     * Whether the item passes its slow rules without Laravel: it has none,
     * or {@see PresenceFastChecks} can tell.
     *
     * @param  array<string, mixed>  $slowRules
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $itemData
     */
    private function passSlowRules(?PresenceFastChecks $checks, string $rulesKey, array $slowRules, array $rules, array $itemData): bool
    {
        return $slowRules === [] || ($checks instanceof PresenceFastChecks && $checks->pass($rulesKey, $slowRules, $rules, $itemData));
    }

    /**
     * Looks up the exists/unique values of all items at once, so the item
     * validators run no query for them. With a conditional rule, the rules
     * can differ per item, so the values of each item go in the batch.
     *
     * @param  array<int|string, mixed>  $items
     */
    private function batchVerifier(ItemRulePlan $plan, array $items, bool $isScalar): ?PrecomputedPresenceVerifier
    {
        $rules = $plan->conditionalFields === [] && $plan->siblingFields === [] ? $plan->slowRules : $plan->itemRules;

        return AttributeDatabaseRules::mayBeIn($rules) && BatchDatabaseChecker::isAvailable()
            ? $this->compiler->buildBatchVerifier($rules, $items, $isScalar)
            : null;
    }

    /**
     * The rules Laravel validates an item against. A reduced field keeps its
     * active presence or value conditional as written, so Laravel writes its
     * own message ("required when type is image") instead of plain "required".
     *
     * @param  array<string, mixed>  $rules  the reduced rules that Laravel must run
     * @param  array<string, mixed>  $reducedRules  all reduced rules for the item, without the excluded fields
     * @param  array<string, mixed>  $itemData
     * @param  array<string, array<string, mixed>>  $byDispatch
     * @return array<string, mixed>
     */
    private function rulesForLaravel(array $rules, array $reducedRules, ItemRulePlan $plan, array $itemData, ?string $dispatchValue, array &$byDispatch): array
    {
        if (array_intersect_key($rules, $plan->siblingFields) !== []) {
            $rules = $this->withActiveConditionals($rules, $plan, $itemData, $dispatchValue, $byDispatch);
        }

        // The validator removes an excluded field, and the fields below it, only
        // after its loop, so a rule that reads one still sees its `boolean` or `date_format` rule.
        // A kept field that passed its fast check is not in the rules either,
        // but is not excluded.
        return $rules === [] ? [] : $rules + array_diff_key($plan->excludedFieldRules, $reducedRules);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $itemData
     * @param  array<string, array<string, mixed>>  $byDispatch
     * @return array<string, mixed>
     */
    private function withActiveConditionals(array $rules, ItemRulePlan $plan, array $itemData, ?string $dispatchValue, array &$byDispatch): array
    {
        $laravelRules = $dispatchValue !== null && isset($byDispatch[$dispatchValue])
            ? $byDispatch[$dispatchValue]
            : $this->compiler->reduceRulesForItem($plan->itemRules, $itemData, $plan->conditionalFields, $plan->itemMessages, $plan->siblingFields, keepActiveConditionals: true);

        if ($dispatchValue !== null) {
            $byDispatch[$dispatchValue] = $laravelRules;
        }

        // Laravel reads a dependency's rules too: `boolean` makes required_if:flag,true match '1'.
        $restored = array_intersect_key($laravelRules, $rules, $plan->siblingFields);
        $dependencies = array_fill_keys([...PresenceConditionalReducer::dependencies($restored), ...ValueConditionalReducer::dependencies($restored)], true);

        return array_intersect_key($laravelRules, $rules + $dependencies);
    }

    /**
     * Build a package validator with the setup of the factory's validator. The
     * per-item path builds one for each rule shape and reuses it across items
     * via setData().
     *
     * Call only when {@see LaravelValidatorClass::isMadeByFactory()}
     * is true: the copy does not have the rules and hooks of a resolver's class.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  CustomRuleRuns  $runs  gets the runs of the custom rules, and has those of the fast checks
     */
    public static function makeMemoizingValidator(array $data, array $rules, array $messages, array $attributes, CustomRuleRuns $runs): MemoizingValidator
    {
        $base = Validator::make($data, $rules, $messages, $attributes);

        // Empty rules on the target: the pre-exploded rules are copied from the
        // factory-built base, avoiding a second parse of the same shape.
        $memoizing = new MemoizingValidator($base->getTranslator(), $data, [], $messages, $attributes);

        ValidatorStateCopier::copy($base, $memoizing);
        $memoizing->setCustomRuleRuns($runs);

        return $memoizing;
    }
}
