<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

/**
 * Pre-evaluates `exclude_unless` / `exclude_if` rule tuples against a
 * validator's data so passing/excluded attributes can be dropped before
 * Laravel's main validation loop runs.
 *
 * Owned by {@see OptimizedValidator}; one
 * instance per `passes()` call. Caches stringified condition values across
 * the call so multiple rules referencing the same field share one lookup.
 *
 * @internal
 */
final class ConditionalEvaluationPhase
{
    /** @var array<string, mixed> */
    private array $valueCache = [];

    private readonly ExcludeRuleParents $excludeRuleParents;

    /**
     * @param  string|null  $dotPlaceholder  what the validator writes for an escaped dot (`\.`) in an attribute
     * @param  array<array-key, mixed>  $rules  every rule of the validator, also those an exclude rule removed
     */
    public function __construct(private readonly ?string $dotPlaceholder = null, private readonly array $rules = [])
    {
        $this->excludeRuleParents = new ExcludeRuleParents($rules);
    }

    /**
     * @param  array<array-key, mixed>  $rules  every rule of the validator, also those an exclude rule removed
     */
    public static function for(Validator $validator, array $rules): self
    {
        // The validator writes the same placeholder for a dot in a data key.
        $placeholder = array_key_first($validator->parseData(['.' => null]));

        return new self(is_string($placeholder) ? $placeholder : null, $rules);
    }

    /**
     * Build a flat map of attributes that carry exclude_unless / exclude_if
     * tuples, paired with the parsed tuple data. Pure — depends only on the
     * rule shape. Accepts the Validator's untyped `$rules` array directly;
     * non-string keys are filtered inside.
     *
     * @param  array<array-key, mixed>  $rules
     * @return array<string, list<array{action: string, field: string, values: list<string>}>>
     */
    public function indexConditionalAttrs(array $rules): array
    {
        $map = [];
        $previousRules = null;
        $tuples = [];

        foreach ($rules as $attribute => $attributeRules) {
            if (! is_string($attribute)) {
                continue;
            }

            // Recognise tuple AND string/pipe-joined exclude_* forms (the fluent
            // `->excludeUnless()` API compiles to the string form). The
            // attributes of one pattern come in a row with the same rules.
            if ($attributeRules !== $previousRules) {
                $previousRules = $attributeRules;
                $tuples = ExcludeConditionExtractor::extract($attributeRules);
            }

            if ($tuples !== []) {
                $map[$attribute] = $tuples;
            }
        }

        return $map;
    }

    /**
     * Evaluate pre-extracted conditional tuples for an attribute.
     *
     * Returns {@see ConditionalVerdict::Exclude} when a decidable tuple fires,
     * {@see ConditionalVerdict::Defer} when no tuple fires but at least one
     * couldn't be safely decided (so the validator must evaluate it), and
     * {@see ConditionalVerdict::NotExcluded} only when every tuple was decided
     * and none excluded.
     *
     * `$getValue` resolves a (possibly wildcard-replaced) field reference
     * to its value in the validator's data. Closure rather than callable
     * because `Validator::getValue()` is protected — the closure must be
     * constructed inside the validator subclass to capture scope.
     *
     * @param  list<array{action: string, field: string, values: list<string>}>  $tuples
     * @param  Closure(string): mixed  $getValue
     */
    public function evaluate(string $attribute, array $tuples, Closure $getValue): ConditionalVerdict
    {
        $deferred = false;

        foreach ($tuples as $tuple) {
            $field = $tuple['field'];

            if (str_contains($field, '*')) {
                $field = self::resolveWildcard($this->withEscapedDots($attribute), $field);

                // Unresolved wildcard (the dep position has no matching segment)
                // — can't pin down the dependent path, so defer to Laravel.
                if (str_contains($field, '*')) {
                    $deferred = true;

                    continue;
                }
            }

            // Laravel reads an escaped dot as part of a data key. It can also
            // remove a field below an excluded attribute before it reads the
            // field here.
            if (str_contains($field, '\\') || $this->excludeRuleParents->areAbove($field)) {
                $deferred = true;

                continue;
            }

            if (! array_key_exists($field, $this->valueCache)) {
                $this->valueCache[$field] = $getValue($field);
            }

            $value = $this->valueCache[$field];

            // exclude_if is inactive when the dependent is absent. getValue()
            // can't tell a missing field from an explicit null, so defer null
            // exclude_if to the validator (which distinguishes them and is
            // authoritative). exclude_unless has no such presence short-circuit.
            if ($tuple['action'] === 'exclude_if' && $value === null) {
                $deferred = true;

                continue;
            }

            // Match Laravel's dependent-value coercion (null/bool/loose scalar)
            // via the shared matcher, against the value resolved through the
            // validator's getValue() closure.
            $match = ConditionalValueMatcher::matchesValue($value, $tuple['values'], ConditionalValueMatcher::hasBooleanRule($field, [$field => $this->rules[$field] ?? null]));
            $excludes = $tuple['action'] === 'exclude_unless' ? ! $match : $match;

            if ($excludes) {
                return ConditionalVerdict::Exclude;
            }
        }

        return $deferred ? ConditionalVerdict::Defer : ConditionalVerdict::NotExcluded;
    }

    /**
     * The excluded attributes the optimizer can remove, and the rules below
     * them. Laravel skips a rule below an excluded path that comes after the
     * path, but runs one that comes before it. An exclude rule with such a
     * rule before it stays with Laravel. So does an attribute with a dot or an
     * asterisk in a data key: Laravel excludes it only since 12.77 and 13.47.
     *
     * @param  array<array-key, mixed>  $rules  in validation order
     * @param  array<string, true>  $excluded
     * @return array{0: array<string, true>, 1: array<string, true>} the attributes, and the rules below them
     */
    public static function removableExclusions(array $rules, array $excluded): array
    {
        $positions = [];
        $firstBelow = [];

        foreach (array_keys($rules) as $position => $key) {
            $key = (string) $key;
            $positions[$key] = $position;

            if (isset($excluded[$key])) {
                if (! self::holdsEscapedKey($key)) {
                    continue;
                }

                unset($excluded[$key]);
            }

            for ($path = $key; ($dot = strrpos($path, '.')) !== false && ! isset($firstBelow[$path = substr($path, 0, $dot)]);) {
                $firstBelow[$path] = $position;
            }
        }

        $removed = [];

        foreach (array_keys($excluded) as $attribute) {
            if (($firstBelow[$attribute] ?? PHP_INT_MAX) > $positions[$attribute]) {
                $removed[$attribute] = true;
            }
        }

        return [$removed, array_intersect_key($removed, $firstBelow) === [] ? [] : self::keysBelow($rules, $excluded, $removed)];
    }

    /**
     * Does a data key in the attribute hold a dot or an asterisk? A rule key
     * holds that dot as `\.`, and the validator as a placeholder.
     */
    private static function holdsEscapedKey(string $attribute): bool
    {
        return str_contains($attribute, '\\.') || str_contains($attribute, '__dot__') || str_contains($attribute, '__asterisk__');
    }

    /**
     * @param  array<array-key, mixed>  $rules
     * @param  array<string, true>  $excluded
     * @param  array<string, true>  $removed
     * @return array<string, true>
     */
    private static function keysBelow(array $rules, array $excluded, array $removed): array
    {
        $below = [];

        foreach (array_keys(array_diff_key($rules, $excluded)) as $key) {
            for ($path = (string) $key; ($dot = strrpos($path, '.')) !== false;) {
                $path = substr($path, 0, $dot);

                if (isset($removed[$path])) {
                    $below[(string) $key] = true;

                    break;
                }
            }
        }

        return $below;
    }

    /**
     * Replace wildcards in a condition field reference with the concrete key
     * at the SAME dot-position in the attribute path — mirroring how Laravel
     * resolves a dependent wildcard reference against the attribute under
     * validation. E.g. "interactions.*.type" against "interactions.5.style.top"
     * → "interactions.5.type", and "items.*.type" against "items.foo.rows.0.x"
     * → "items.foo.type" (associative keys handled, not just numeric indices).
     *
     * Laravel replaces the first `*` with the first wildcard key of the
     * attribute, and so on. The positions give the same keys only while the
     * two paths are the same, so a later `*`, such as the second one of
     * "items.*.group.rows.*.type" against "items.0.subs.1.code", is left in
     * place. So is a `*` whose position has no corresponding attribute
     * segment. Callers detect the unresolved wildcard and defer.
     *
     * Pure — exposed `static` so tests can pin it without instantiating.
     */
    public static function resolveWildcard(string $attribute, string $conditionField): string
    {
        // An escaped dot (`\.`) is part of a key, so the dot positions no longer
        // line up; leave the wildcard for the validator to resolve.
        if (! str_contains($conditionField, '*') || str_contains($attribute, '\\.')) {
            return $conditionField;
        }

        $attributeSegments = explode('.', $attribute);
        $fieldSegments = explode('.', $conditionField);

        foreach ($fieldSegments as $i => $segment) {
            if ($segment === '*') {
                $fieldSegments[$i] = $attributeSegments[$i] ?? '*';
            } elseif (($attributeSegments[$i] ?? null) !== $segment) {
                break;
            }
        }

        return implode('.', $fieldSegments);
    }

    /**
     * The rule that each value-conditional rule becomes when it is active.
     */
    public const PRESENCE_RULES = ['required_if' => 'required', 'required_unless' => 'required', 'prohibited_if' => 'prohibited', 'prohibited_unless' => 'prohibited'];

    /**
     * What a `required_if`, `required_unless`, `prohibited_if` or
     * `prohibited_unless` rule of the attribute becomes, as Laravel decides
     * it: `required` or `prohibited` when active, an empty string when not,
     * or null when the rule stays with Laravel.
     *
     * @param  array<array-key, mixed>  $parameters
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $rules  the rules Laravel reads for a `boolean` dependent
     */
    public static function presenceRule(string $name, string $attribute, array $parameters, array $data, array $rules): ?string
    {
        $parameters = array_values($parameters);
        $values = array_slice($parameters, 1);
        $field = $parameters[0] ?? null;

        if (! isset(self::PRESENCE_RULES[$name]) || ! is_string($field) || str_contains($field, '\\') || $values === [] || array_filter($values, is_string(...)) !== $values) {
            return null;
        }

        $field = self::resolveWildcard($attribute, $field);

        if (str_contains($field, '*') || ConditionalValueMatcher::hasBooleanRule($field, [$field => $rules[$field] ?? null])) {
            return null;
        }

        // Only required_if is inactive when the dependent is absent.
        if ($name === 'required_if' && ! Arr::has($data, $field)) {
            return '';
        }

        $active = ConditionalValueMatcher::matchesValue(Arr::get($data, $field), $values) === str_ends_with($name, '_if');

        return $active ? self::PRESENCE_RULES[$name] : '';
    }

    private function withEscapedDots(string $attribute): string
    {
        return $this->dotPlaceholder === null ? $attribute : str_replace($this->dotPlaceholder, '\\.', $attribute);
    }
}
