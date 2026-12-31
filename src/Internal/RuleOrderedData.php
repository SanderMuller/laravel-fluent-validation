<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Puts RuleSet's validated data, which keeps the order of the input, in the
 * key order of Laravel's validated(). Laravel sets the keys rule key by rule
 * key, and only where the data holds the whole path, so a key comes where
 * the first rule key that reaches it puts it.
 *
 * A pattern holds the position of a rule key, the rest of its segments,
 * and whether Laravel skips the array it ends at.
 *
 * @internal Implementation detail of `PrevalidatedValidator`.
 *
 * @phpstan-type Pattern array{0: int, 1: list<string>, 2: bool}
 */
final class RuleOrderedData
{
    /**
     * @param  array<array-key, mixed>  $validated  RuleSet's validated data
     * @param  array<array-key, mixed>  $compiledRules  the rules before the wildcard expansion, in rule order
     * @return array<array-key, mixed>
     */
    public static function of(array $validated, array $compiledRules, bool $excludeUnvalidatedArrayKeys): array
    {
        return self::withPlan($validated, self::planFor($compiledRules, $excludeUnvalidatedArrayKeys), keepsItems: false);
    }

    /**
     * @param  array<array-key, mixed>  $validated
     * @param  bool  $keepsItems  whether a list can keep the order of its items, {@see RuleOrderPlan::$keepsItems}
     * @return array<array-key, mixed>
     */
    public static function withPlan(array $validated, RuleOrderPlan $plan, bool $keepsItems): array
    {
        $changed = false;

        return self::order($validated, $plan, $changed, $keepsItems);
    }

    /** @param  array<array-key, mixed>  $compiledRules */
    public static function planFor(array $compiledRules, bool $excludeUnvalidatedArrayKeys): RuleOrderPlan
    {
        return self::plan(self::patterns($compiledRules, $excludeUnvalidatedArrayKeys));
    }

    /**
     * The rule keys in the order Laravel sets them: the keys without a
     * wildcard keep their place, before the attributes a wildcard adds.
     *
     * @param  array<array-key, mixed>  $compiledRules
     * @return list<Pattern>
     */
    private static function patterns(array $compiledRules, bool $excludeUnvalidatedArrayKeys): array
    {
        $parents = $excludeUnvalidatedArrayKeys ? self::parentKeys(array_keys($compiledRules)) : [];
        $patterns = [];
        $keys = array_keys($compiledRules);
        $keys = [...array_filter($keys, static fn (int|string $key): bool => ! str_contains((string) $key, '*')), ...array_filter($keys, static fn (int|string $key): bool => str_contains((string) $key, '*'))];

        foreach ($keys as $index => $key) {
            $key = (string) $key;
            // Laravel leaves out an array with rules below it: those rules give its keys.
            $patterns[] = [$index, explode('.', $key), isset($parents[$key]) && self::holdsArrayRule($compiledRules[$key])];
        }

        return $patterns;
    }

    /**
     * @param  list<Pattern>  $patterns
     */
    private static function plan(array $patterns): RuleOrderPlan
    {
        $fields = self::fields($patterns);

        if ($fields !== null) {
            return new RuleOrderPlan($fields);
        }

        // Null when no rule key ends at this array.
        $whole = null;
        $touches = [];
        $shared = [];
        $own = [];

        foreach ($patterns as [$index, $segments, $skipsArray]) {
            $segment = array_shift($segments);

            if ($segment === null) {
                // Laravel sets the whole array, in the order of the input.
                $whole = $whole === true || ! $skipsArray;

                continue;
            }

            $touches[] = [$segment, $segments, $skipsArray];

            if ($segment === '*') {
                $shared[] = [$index, $segments, $skipsArray];
            } else {
                $own[$segment][] = [$index, $segments, $skipsArray];
            }
        }

        $star = $shared === [] ? null : self::plan($shared);
        $ownPlans = array_map(static fn (array $keyPatterns): RuleOrderPlan => self::plan(self::merged($shared, $keyPatterns)), $own);

        return new RuleOrderPlan(
            null,
            $whole === true,
            $touches,
            $star,
            $ownPlans,
            $shared === [] && ($whole === null || RuleOrderTouches::namesEachKey($touches)) ? RuleOrderTouches::fixedKeys($touches) : null,
        );
    }

    /**
     * Gives the node itself when no key moves, so an array in order is not
     * copied.
     *
     * @param  array<array-key, mixed>  $node
     * @param  bool  $changed  set to true when a key at this level or below moved
     * @return array<array-key, mixed>
     */
    public static function order(array $node, RuleOrderPlan $plan, bool &$changed, bool $keepsItems): array
    {
        if ($plan->fields !== null) {
            return self::orderFields($node, $plan->fields, $changed);
        }

        if ($plan->whole) {
            return $node;
        }

        if ($keepsItems && $plan->keepsItems) {
            return self::orderChildren($node, $plan, $changed, true);
        }

        $keys = $plan->keys ?? RuleOrderTouches::firstKeys($node, $plan->touches);

        if (self::inOrder($node, $keys)) {
            return self::orderChildren($node, $plan, $changed, $keepsItems);
        }

        $changed = true;
        $ordered = [];

        foreach ($keys as $key) {
            if (! \array_key_exists($key, $node)) {
                continue;
            }

            $value = $node[$key];
            $childPlan = $plan->own[$key] ?? $plan->star;
            $ordered[$key] = \is_array($value) && $childPlan instanceof RuleOrderPlan ? self::order($value, $childPlan, $changed, $keepsItems) : $value;
        }

        // A key that no rule key reaches keeps its place after the others.
        return \count($ordered) === \count($node) ? $ordered : $ordered + $node;
    }

    /**
     * Orders the children of a node whose own keys are in order.
     *
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private static function orderChildren(array $node, RuleOrderPlan $plan, bool &$changed, bool $keepsItems): array
    {
        if ((! $plan->star instanceof RuleOrderPlan || $plan->star->whole) && $plan->own === []) {
            return $node;
        }

        if ($plan->own === [] && $plan->star?->template !== null) {
            return ItemFieldOrder::of($node, $plan->star, $plan->star->template, $changed, $keepsItems);
        }

        foreach ($node as $key => $value) {
            $childPlan = $plan->own[$key] ?? $plan->star;

            if (! \is_array($value) || ! $childPlan instanceof RuleOrderPlan || $childPlan->whole || ($childPlan->fields !== null && array_keys($value) === $childPlan->fields)) {
                continue;
            }

            $childChanged = false;
            $child = self::order($value, $childPlan, $childChanged, $keepsItems);

            if ($childChanged) {
                $node[$key] = $child;
                $changed = true;
            }
        }

        return $node;
    }

    /**
     * Do the keys of the node come in the given order, with no other key?
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array-key>  $keys
     */
    public static function inOrder(array $node, array $keys): bool
    {
        $nodeKeys = array_keys($node);

        if ($nodeKeys === $keys) {
            return true;
        }

        $position = 0;
        $count = \count($keys);

        foreach ($nodeKeys as $key) {
            while ($position < $count && (string) $keys[$position] !== (string) $key) {
                $position++;
            }

            if ($position === $count) {
                return false;
            }

            $position++;
        }

        return true;
    }

    /**
     * The fields in rule order when each pattern names one field and ends
     * there, the common shape of an item.
     *
     * @param  list<Pattern>  $patterns
     * @return list<string>|null
     */
    private static function fields(array $patterns): ?array
    {
        $fields = [];

        foreach ($patterns as [, $segments]) {
            if (\count($segments) !== 1 || $segments[0] === '*') {
                return null;
            }

            $fields[] = $segments[0];
        }

        return $fields === [] ? null : $fields;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<string>  $fields
     * @return array<array-key, mixed>
     */
    private static function orderFields(array $node, array $fields, bool &$changed): array
    {
        if (self::inOrder($node, $fields)) {
            return $node;
        }

        $changed = true;

        $ordered = [];

        foreach ($fields as $field) {
            if (\array_key_exists($field, $node)) {
                $ordered[$field] = $node[$field];
            }
        }

        return \count($ordered) === \count($node) ? $ordered : $ordered + $node;
    }

    /**
     * @param  list<Pattern>  $shared
     * @param  list<Pattern>  $own
     * @return list<Pattern>
     */
    private static function merged(array $shared, array $own): array
    {
        if ($shared === []) {
            return $own;
        }

        $patterns = [...$shared, ...$own];
        usort($patterns, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $patterns;
    }

    /**
     * @param  list<array-key>  $keys
     * @return array<string, true>
     */
    private static function parentKeys(array $keys): array
    {
        $parents = [];

        foreach ($keys as $key) {
            for ($path = (string) $key; ($dot = strrpos($path, '.')) !== false;) {
                $path = substr($path, 0, $dot);
                $parents[$path] = true;
            }
        }

        return $parents;
    }

    private static function holdsArrayRule(mixed $rules): bool
    {
        foreach (\is_array($rules) ? $rules : [$rules] as $rule) {
            if (\is_string($rule) && array_intersect(explode('|', $rule), ['array', 'list']) !== []) {
                return true;
            }
        }

        return false;
    }
}
