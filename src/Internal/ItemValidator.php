<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\BatchDatabaseChecker;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;
use SanderMuller\FluentValidation\MemoizingValidator;
use SanderMuller\FluentValidation\PresenceConditionalReducer;
use SanderMuller\FluentValidation\ValueConditionalReducer;

/**
 * Executes the per-item validation loop for a wildcard group. Applies
 * fast-check closures first, falling back to Laravel validators for
 * slow rules. Owns the dispatch cache (reduce rules once per distinct
 * dispatch-value). {@see CachedItemValidators} reuses a `Validator` across
 * the items with the same effective rule set.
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
        $itemRules = $plan->itemRules;
        $plan->path->parent = $parent;
        $siblingFields = $plan->siblingFields;
        $reducedRules = null;
        /** @var array<string, array{0: array<string, mixed>, 1: array<string, Closure(array<string, mixed>): bool>, 2: array<string, mixed>, 3: ExcludedFields, 4: Closure(array<string, mixed>): bool}> $byReduced */
        $byReduced = [];
        // A local copy saves a method call per item.
        $byDispatch = [];
        /** @var array<string, array<string, mixed>> $laravelRulesByDispatch */
        $laravelRulesByDispatch = [];
        /** @var array<string, list<string>> $errors */
        $errors = [];

        // Batch database validation: for rules without conditionals, pre-query
        // all exists/unique values in one shot and set a precomputed verifier
        // on per-item validators so they skip individual DB queries. Presence
        // conditionals can drop or rewrite rules per item, so the batched set
        // would no longer match the per-item rule set — disable batching.
        $batchVerifier = null;
        if ($conditionalFields === [] && $siblingFields === [] && BatchDatabaseChecker::isAvailable()) {
            $batchVerifier = $this->compiler->buildBatchVerifier($plan->slowRules, $items, $isScalar);
        }

        $validators = new CachedItemValidators($itemMessages, $itemAttributes, $batchVerifier, $this->runs);
        $names = new ItemAttributeNames($isScalar, array_map(strval(...), array_keys($itemRules)), $parent, $itemMessages, $itemAttributes, $this->references, $this->sources);

        foreach ($items as $index => $item) {
            $plan->path->index = $index;
            /** @var array<string, mixed> $itemData */
            $itemData = $isScalar ? ['_v' => $item] : (is_array($item) ? $item : []);

            $dispatchValue = $plan->dispatchField !== null ? DispatchField::key($itemData, $plan->dispatchField) : null;

            if ($dispatchValue !== null) {
                [$effectiveRules, $dispatchFastChecks, $dispatchSlowRules, $excludedFields[$index], $passAll] = $byDispatch[$dispatchValue] ??= $plan->forDispatch($dispatchValue, $itemData);
            } elseif ($conditionalFields !== [] || $siblingFields !== []) {
                $reducedRules ??= ReducedRulesCache::for($this->compiler, $itemRules, $conditionalFields, $itemMessages, $siblingFields, $plan->rulesBelow);
                [$reduced, $reducedKey] = $reducedRules->reduce($itemData);
                // Many items reduce identically, so reuse beats recompiling.
                [$effectiveRules, $dispatchFastChecks, $dispatchSlowRules, $excludedFields[$index], $passAll] = $byReduced[$reducedKey] ??= $plan->reduced($reduced, $reducedKey);
            } else {
                $effectiveRules = $itemRules;
                $dispatchFastChecks = $plan->passChecks;
                $passAll = $plan->passAll();
                $dispatchSlowRules = $plan->slowRules;
            }

            if ($dispatchFastChecks !== []) {
                $fastPass = $passAll($itemData);

                if ($fastPass && $dispatchSlowRules === []) {
                    continue;
                }

                if ($fastPass) {
                    $reducedSlowRules = $this->rulesForLaravel($dispatchSlowRules, $effectiveRules, $itemRules, $itemData, $conditionalFields, $itemMessages, $siblingFields, $plan->excludedBooleanRules, $dispatchValue, $laravelRulesByDispatch);

                    if ($reducedSlowRules === []) {
                        continue;
                    }

                    $failed = $validators->validate($reducedSlowRules, $itemData, $index, $names, $excludedFields);

                    if ($failed instanceof BaseValidator && $this->errors->collectErrors($failed, $parent, $index, $isScalar, $errors, $this->stopAt)) {
                        return $errors;
                    }

                    continue;
                }
            }

            $laravelRules = ($plan->laravelFields)($effectiveRules, $dispatchFastChecks, $dispatchSlowRules, $itemData);
            $effectiveRules = $this->rulesForLaravel($laravelRules, $effectiveRules, $itemRules, $itemData, $conditionalFields, $itemMessages, $siblingFields, $plan->excludedBooleanRules, $dispatchValue, $laravelRulesByDispatch);
            $failed = $validators->validate($effectiveRules, $itemData, $index, $names, $excludedFields);

            if ($failed instanceof BaseValidator && $this->errors->collectErrors($failed, $parent, $index, $isScalar, $errors, $this->stopAt)) {
                return $errors;
            }
        }

        return $errors;
    }

    /**
     * The rules Laravel validates an item against. A reduced field keeps its
     * active presence or value conditional as written, so Laravel writes its
     * own message ("required when type is image") instead of plain "required".
     *
     * @param  array<string, mixed>  $rules  the reduced rules that Laravel must run
     * @param  array<string, mixed>  $reducedRules  all reduced rules for the item, without the excluded fields
     * @param  array<string, mixed>  $itemRules
     * @param  array<string, mixed>  $itemData
     * @param  array<string, list<array{action: string, field: string, values: list<string>}>>  $conditionalFields
     * @param  array<string, string>  $itemMessages
     * @param  array<string, true>  $siblingFields
     * @param  array<string, list<string>>  $excludedBooleanRules  {@see ItemRuleCompiler::excludedBooleanRules()}
     * @param  array<string, array<string, mixed>>  $byDispatch
     * @return array<string, mixed>
     */
    private function rulesForLaravel(array $rules, array $reducedRules, array $itemRules, array $itemData, array $conditionalFields, array $itemMessages, array $siblingFields, array $excludedBooleanRules, ?string $dispatchValue, array &$byDispatch): array
    {
        if (array_intersect_key($rules, $siblingFields) !== []) {
            $rules = $this->withActiveConditionals($rules, $itemRules, $itemData, $conditionalFields, $itemMessages, $siblingFields, $dispatchValue, $byDispatch);
        }

        // Laravel removes an excluded field, and the fields below it, only after
        // its rule loop, so a rule that reads one still sees its `boolean` rule.
        // A kept field that passed its fast check is not in the rules either,
        // but is not excluded.
        return $rules === [] ? [] : $rules + array_diff_key($excludedBooleanRules, $reducedRules);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $itemRules
     * @param  array<string, mixed>  $itemData
     * @param  array<string, list<array{action: string, field: string, values: list<string>}>>  $conditionalFields
     * @param  array<string, string>  $itemMessages
     * @param  array<string, true>  $siblingFields
     * @param  array<string, array<string, mixed>>  $byDispatch
     * @return array<string, mixed>
     */
    private function withActiveConditionals(array $rules, array $itemRules, array $itemData, array $conditionalFields, array $itemMessages, array $siblingFields, ?string $dispatchValue, array &$byDispatch): array
    {
        $laravelRules = $dispatchValue !== null && isset($byDispatch[$dispatchValue])
            ? $byDispatch[$dispatchValue]
            : $this->compiler->reduceRulesForItem($itemRules, $itemData, $conditionalFields, $itemMessages, $siblingFields, keepActiveConditionals: true);

        if ($dispatchValue !== null) {
            $byDispatch[$dispatchValue] = $laravelRules;
        }

        // Laravel reads a dependency's rules too: `boolean` makes required_if:flag,true match '1'.
        $restored = array_intersect_key($laravelRules, $rules, $siblingFields);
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
     * @param  array<string, mixed>  $data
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
