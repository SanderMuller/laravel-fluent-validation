<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\Arr;
use SanderMuller\FluentValidation\BatchDatabaseChecker;
use SanderMuller\FluentValidation\FastCheckCompiler;
use SanderMuller\FluentValidation\PrecomputedPresenceVerifier;
use SanderMuller\FluentValidation\PresenceConditionalReducer;
use SanderMuller\FluentValidation\ValueConditionalReducer;

/**
 * Collaborator for {@see ItemValidator}. Extracts the rule-shape concerns
 * previously tangled in `RuleSet`: conditional analysis, rule reduction,
 * dispatch-field detection, cache-key generation, fast-check compilation,
 * and batch-verifier construction.
 *
 * Holds no per-call state.
 *
 * @internal
 */
final class ItemRuleCompiler
{
    /**
     * Analyze conditional rules (exclude_unless/exclude_if) in item rules.
     * Returns a map of field → all of its exclude conditions for fast per-item
     * evaluation. A field may carry more than one exclude_* rule; all of them
     * must be evaluated (the field is excluded if any fires), matching native.
     *
     * @param  array<string, mixed>  $itemRules
     * @return array<string, list<array{action: string, field: string, values: list<string>}>>
     */
    public function analyzeConditionals(array $itemRules): array
    {
        $conditionals = [];

        foreach ($itemRules as $field => $rules) {
            // Recognise tuple AND string/pipe-joined exclude_* forms (the fluent
            // `->excludeUnless()` API compiles to the string form).
            $conditions = ExcludeConditionExtractor::extract($rules);

            if ($conditions !== []) {
                $conditionals[$field] = $conditions;
            }
        }

        return $conditionals;
    }

    /**
     * Reduce item rules against the item data: drop excluded fields, then run
     * the presence and value reducers on the fields that carry a conditional.
     *
     * @param  array<string, mixed>  $itemRules
     * @param  array<string, mixed>  $itemData
     * @param  array<string, list<array{action: string, field: string, values: list<string>}>>  $conditionalFields
     * @param  array<string, string>  $itemMessages
     * @param  array<string, true>|null  $siblingFields  the fields with a presence or value conditional; null reduces every field
     * @param  array<string, list<string>>|null  $rulesBelow  {@see rulesBelow()}, for a caller that reduces many items
     * @return array<string, mixed>
     */
    public function reduceRulesForItem(array $itemRules, array $itemData, array $conditionalFields, array $itemMessages = [], ?array $siblingFields = null, bool $keepActiveConditionals = false, ?array $rulesBelow = null): array
    {
        // Laravel removes an excluded field only after it has run every rule,
        // so a `boolean` rule on an excluded field still converts the values.
        $allRules = $itemRules;
        $rulesBelow ??= self::rulesBelow($itemRules, $conditionalFields);

        foreach ($conditionalFields as $field => $conditions) {
            if (self::fieldIsExcluded($conditions, $itemData, $allRules)) {
                unset($itemRules[$field]);

                foreach ($rulesBelow[$field] ?? [] as $below) {
                    unset($itemRules[$below]);
                }
            } elseif (array_key_exists($field, $itemRules)) {
                // Kept — strip the exclude tuple so only the actual validation
                // rules remain. This enables fast-checking.
                $itemRules[$field] = ExcludeRuleStripper::strip($itemRules[$field]);
            }
        }

        $reducible = $siblingFields === null ? $itemRules : array_intersect_key($itemRules, $siblingFields);

        foreach ($reducible as $field => $rule) {
            $rule = PresenceConditionalReducer::apply($rule, (string) $field, $itemData, $itemMessages, $keepActiveConditionals);
            $itemRules[$field] = ValueConditionalReducer::apply($rule, (string) $field, $itemData, $itemMessages, $allRules, $keepActiveConditionals);
        }

        return $itemRules;
    }

    /**
     * The rules that Laravel skips when it excludes a field: those below the
     * field, unless they come before the exclude rule.
     *
     * @param  array<string, mixed>  $itemRules  in validation order
     * @param  array<array-key, mixed>  $conditionalFields
     * @return array<string, list<string>>  per conditional field with such rules
     */
    public static function rulesBelow(array $itemRules, array $conditionalFields): array
    {
        $reached = [];
        $below = [];

        foreach (array_keys($itemRules) as $field) {
            if (isset($conditionalFields[$field])) {
                $reached[$field] = true;
            }

            for ($path = strval($field); $reached !== [] && ($dot = strrpos($path, '.')) !== false;) {
                $path = substr($path, 0, $dot);

                if (isset($reached[$path])) {
                    $below[$path][] = strval($field);
                }
            }
        }

        return $below;
    }

    /**
     * Rules that let Laravel exclude each given field that has a `boolean`
     * rule, and still see that rule when another rule reads the field.
     *
     * @param  list<array-key>  $fields  the fields that an exclude rule can remove, and those below them
     * @param  array<string, mixed>  $itemRules
     * @return array<string, list<string>>
     */
    public static function excludedBooleanRules(array $fields, array $itemRules): array
    {
        $rules = [];

        foreach ($fields as $field) {
            if (ConditionalValueMatcher::hasBooleanRule((string) $field, $itemRules)) {
                $rules[(string) $field] = ['exclude', 'boolean'];
            }
        }

        return $rules;
    }

    /**
     * Is the field excluded by ANY of its exclude_* conditions? Mirrors native
     * Laravel, which evaluates every exclude rule on a field.
     *
     * @param  list<array{action: string, field: string, values: list<string>}>  $conditions
     * @param  array<array-key, mixed>  $itemData
     * @param  array<string, mixed>  $itemRules
     */
    public static function fieldIsExcluded(array $conditions, array $itemData, array $itemRules): bool
    {
        foreach ($conditions as $condition) {
            // exclude_if is inactive when the dependent field is absent (mirrors
            // Laravel's Arr::has short-circuit); short-circuiting also skips the
            // matcher's data_get there. Otherwise match via the shared matcher,
            // which reproduces Laravel's null/bool/loose-scalar coercion.
            $present = $condition['action'] !== 'exclude_if' || Arr::has($itemData, $condition['field']);
            $match = $present
                && ConditionalValueMatcher::matches($condition['field'], $condition['values'], $itemData, $itemRules);

            if ($condition['action'] === 'exclude_unless' ? ! $match : $match) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find a common dispatch field if EVERY exclude condition references the
     * same field. Returns the field name (e.g., "type") or null if conditions
     * reference different fields or there are no conditionals.
     *
     * @param  array<string, list<array{action: string, field: string, values: list<string>}>>  $conditionalFields
     */
    public function findCommonDispatchField(array $conditionalFields): ?string
    {
        if ($conditionalFields === []) {
            return null;
        }

        $field = null;

        foreach ($conditionalFields as $conditions) {
            foreach ($conditions as $condition) {
                if ($field === null) {
                    $field = $condition['field'];
                } elseif ($field !== $condition['field']) {
                    return null; // Multiple fields — can't dispatch.
                }
            }
        }

        return $field;
    }

    /**
     * Delegate to `RuleCacheKey::for` — see that class for the rationale on
     * why field names alone are insufficient after per-item reducers engage.
     *
     * @param  array<string, mixed>  $rules
     */
    public function ruleCacheKey(array $rules): string
    {
        return RuleCacheKey::for($rules);
    }

    /**
     * The checks of {@see buildFastChecks()} for the question whether all of
     * them pass: the plain checks of two or more fields below one wildcard
     * (`items.*.a`, `items.*.b`) run in one loop over the items.
     *
     * @param  array<string, mixed>  $compiledRules
     * @param  array<string, Closure(array<array-key, mixed>): bool>  $fastChecks  from buildFastChecks() for the same rules
     * @return array<array-key, Closure(array<array-key, mixed>): bool>
     */
    public function passChecks(array $compiledRules, array $fastChecks): array
    {
        $byParent = [];

        foreach (array_keys($fastChecks) as $field) {
            $rule = $compiledRules[$field] ?? null;

            if (is_string($rule) && preg_match('/\A([^.]+)\.\*\.([^.*\\\\]+)\z/', (string) $field, $match) === 1 && FastCheckCompiler::compile($rule) instanceof Closure) {
                $byParent[$match[1]][$field] = $match[2];
            }
        }

        foreach ($byParent as $parent => $children) {
            if (count($children) < 2) {
                continue;
            }

            $valueChecks = [];

            foreach ($children as $field => $child) {
                /** @var string $rule */
                $rule = $compiledRules[$field];
                $valueChecks[$child] = FastCheckCompiler::compile($rule);
                unset($fastChecks[$field]);
            }

            // A new key: the item can have a check of its own under `parent.*`.
            $fastChecks[] = PathFastCheck::eachItemAll($parent, array_filter($valueChecks));
        }

        return $fastChecks;
    }

    /**
     * Build fast-check closures for eligible fields.
     * Returns fast checks for compilable fields, and the rules Laravel runs
     * for an item that passes them: {@see FieldLocalRules::withReadReferences()}.
     *
     * @param  array<string, mixed>  $compiledRules
     * @param  ItemPath  $path  {@see CustomRuleFastCheck::split()}
     * @return array{0: array<string, Closure(array<array-key, mixed>): bool>, 1: array<string, mixed>} checks keyed by field, then the slow rules
     */
    public function buildFastChecks(array $compiledRules, ItemPath $path = new ItemPath()): array
    {
        [$readableRules, $slowRules] = PathFastCheck::splitUnreadable($compiledRules);
        [$customChecks, $readableRules] = CustomRuleFastCheck::split($readableRules, $path);
        $checks = [];

        foreach ($readableRules as $field => $rule) {
            // A numeric rule key such as `0` is an integer array key.
            $field = (string) $field;

            $check = is_string($rule) ? $this->fieldCheck($field, $rule, $compiledRules) : null;

            if ($check instanceof Closure) {
                $checks[$field] = $check;
            } else {
                $slowRules[$field] = $rule;
            }
        }

        // Slow rules keep the input order, so Laravel reports errors in rule order.
        // The custom rules come last: when another field fails, Laravel decides whether they run.
        return [$checks + $customChecks, array_intersect_key($compiledRules, FieldLocalRules::withReadReferences($slowRules, $compiledRules))];
    }

    /**
     * The fast check of one field of the item, or null when Laravel checks it.
     *
     * @param  array<string, mixed>  $compiledRules
     * @return (Closure(array<array-key, mixed>): bool)|null
     */
    private function fieldCheck(string $field, string $rule, array $compiledRules): ?Closure
    {
        if (str_ends_with($field, '.*')) {
            return PathFastCheck::eachValue($field, $rule);
        }

        if (str_contains($rule, 'sometimes')) {
            $parts = explode('|', $rule);
            $otherParts = array_diff($parts, ['sometimes']);

            if ($otherParts !== $parts) {
                return $this->optionalFieldCheck($field, implode('|', $otherParts), $compiledRules);
            }
        }

        $valueCheck = FastCheckCompiler::compile($rule);

        // Nested wildcard field (e.g., options.*.label): expand and check each item
        if (str_contains($field, '*.')) {
            [$parentField, $childField] = explode('.*.', $field, 2);

            return $valueCheck instanceof Closure
                ? PathFastCheck::eachItem($parentField, $childField, $valueCheck)
                : NestedFieldCheck::for($parentField, $childField, $rule, $compiledRules);
        }

        $itemAwareCheck = $valueCheck instanceof Closure ? null : $this->compileItemAwareCheck($field, $rule);

        if (! $valueCheck instanceof Closure && ! $itemAwareCheck instanceof Closure) {
            return null;
        }

        if ($field === '*' || str_contains($field, '.')) {
            return PathFastCheck::build($field === '*' ? ['_v'] : explode('.', $field), $valueCheck, $itemAwareCheck);
        }

        if ($itemAwareCheck instanceof Closure) {
            return static function (array $data) use ($field, $itemAwareCheck): bool {
                /** @var array<string, mixed> $data — caller guarantees string-keyed. */
                return $itemAwareCheck($data[$field] ?? null, $data);
            };
        }

        return static fn (array $data): bool => $valueCheck($data[$field] ?? null);
    }

    /**
     * The check of a field with `sometimes`: an absent field passes, as
     * Laravel runs no rule on it, and a present one needs the check of the
     * other rules. Null for a path that is deeper than one field.
     *
     * @param  string  $rule  without `sometimes`
     * @param  array<string, mixed>  $compiledRules
     * @return (Closure(array<array-key, mixed>): bool)|null
     */
    private function optionalFieldCheck(string $field, string $rule, array $compiledRules): ?Closure
    {
        if ($rule === '') {
            return static fn (array $data): bool => true;
        }

        if (preg_match('/\A([^.*]+)\.\*\.([^.*\\\\]+)\z/', $field, $path) === 1) {
            $valueCheck = FastCheckCompiler::compile($rule);

            return $valueCheck instanceof Closure ? PathFastCheck::eachItem($path[1], $path[2], $valueCheck, isOptional: true) : null;
        }

        $check = strpbrk($field, '.*') === false ? $this->fieldCheck($field, $rule, $compiledRules) : null;

        return $check instanceof Closure
            ? static fn (array $data): bool => ! array_key_exists($field, $data) || $check($data)
            : null;
    }

    /** @return (Closure(mixed, array<array-key, mixed>): bool)|null */
    private function compileItemAwareCheck(string $field, string $rule): ?Closure
    {
        // Pass the attribute name so `confirmed` can rewrite to
        // `same:${attr}_confirmation`.
        return FastCheckCompiler::compileWithItemContext($rule, $field)
            ?? FastCheckCompiler::compileWithPresenceConditionals($rule);
    }

    /**
     * Build a PrecomputedPresenceVerifier by batching all exists/unique values
     * from slow rules across all items in a single whereIn query.
     *
     * @param  array<string, mixed>  $slowRules
     * @param  array<int|string, mixed>  $items
     */
    public function buildBatchVerifier(array $slowRules, array $items, bool $isScalar): ?PrecomputedPresenceVerifier
    {
        $batchableFields = BatchDatabaseChecker::findBatchableRules($slowRules);

        if ($batchableFields === []) {
            return null;
        }

        $groups = BatchDatabaseChecker::collectValues($batchableFields, $items, $isScalar, $slowRules);

        if ($groups === []) {
            return null;
        }

        return BatchDatabaseChecker::buildVerifier($groups);
    }
}
