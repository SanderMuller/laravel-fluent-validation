<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;

/**
 * The excluded attributes that the optimized validator took out of Laravel's
 * loop: those below an excluded attribute, and those that Laravel still
 * holds as excluded from an earlier run. Laravel removes the data of such an
 * attribute when its loop reaches it, so a rule after it reads the data
 * without it. The validator removes that data when its loop passes the
 * attribute, and the rest when the loop ends.
 *
 * @internal Implementation detail of `OptimizedValidator`.
 */
final class LoopDescendants
{
    /** The position in $keys of the first attribute the loop has not passed. */
    private int $next = 0;

    /**
     * @param  list<string>  $keys  in validation order
     * @param  array<string, true>  $excluded  the keys that are excluded already
     * @param  array<array-key, int>  $positions  the position of each attribute in validation order
     * @param  Closure(string): bool  $isExcluded  whether Laravel holds a key as excluded now
     * @param  Closure(string): void  $forget  removes the data of a key
     */
    private function __construct(
        private readonly array $keys,
        private readonly array $excluded,
        private readonly array $positions,
        private readonly Closure $isExcluded,
        private readonly Closure $forget,
    ) {}

    /**
     * @param  array<array-key, mixed>  $rules  the rules of the loop
     * @param  array<string, mixed>  $removedRules  the rules that passed a fast check
     * @param  array{array<array-key, mixed>, array<array-key, mixed>}  $order  the rules before the exclusion and the rules before the fast checks, in validation order
     * @param  array{list<string>, list<string>}  $excluded  the attributes an exclude rule removed before the loop, and the attributes below them
     * @param  list<string>  $patterns  the patterns with a fast check
     * @param  array<array-key, mixed>  $implicitAttributes  the attributes of each wildcard pattern
     * @param  bool  $excludedEarlier  whether Laravel holds attributes that an earlier run excluded
     * @param  Closure(string): bool  $isExcluded
     * @param  Closure(string): void  $forget
     */
    public static function forLoop(array $rules, array $removedRules, array $order, array $excluded, array $patterns, array $implicitAttributes, bool $excludedEarlier, Closure $isExcluded, Closure $forget): ?self
    {
        if ($removedRules === [] && $excluded === [[], []]) {
            return null;
        }

        // Laravel keeps the exclusions of an earlier run, also after setData().
        $excludedInEarlierRun = $excludedEarlier ? array_filter($removedRules, static fn (int|string $key): bool => $isExcluded((string) $key), ARRAY_FILTER_USE_KEY) : [];

        // Only a rule in the loop reads the data while the loop runs. The data
        // of an earlier exclusion goes also without one, before the after hooks.
        if ($rules === [] && $excludedInEarlierRun === []) {
            return null;
        }

        $order = $order[0] + $order[1];
        $excluded = [...$excluded[0], ...$excluded[1]];

        $below = $removedRules === [] ? [] : self::belowLoopExclusions($removedRules, $rules, $patterns, $implicitAttributes);

        if ($below === [] && $excludedInEarlierRun === [] && ! self::nested($excluded)) {
            return null;
        }

        $positions = array_flip(array_keys($order));
        $last = max([-1, ...array_intersect_key($positions, $rules)]);
        $reached = self::reached($excluded, $positions, $last);
        // The positions come in validation order.
        $keys = array_keys(array_filter(array_intersect_key($positions, $reached + $below + $excludedInEarlierRun), static fn (int $position, int|string $key): bool => $position < $last || isset($excludedInEarlierRun[$key]), ARRAY_FILTER_USE_BOTH));

        return $keys === [] ? null : new self(array_map(strval(...), $keys), $reached, $positions, $isExcluded, $forget);
    }

    /**
     * Removes the data of the excluded keys that the loop passed before it
     * reached the attribute.
     */
    public function reach(string $attribute): void
    {
        $position = $this->positions[$attribute] ?? null;

        if ($position !== null) {
            $this->removeBefore($position);
        }
    }

    /**
     * Removes the data of the excluded keys after the last attribute of the
     * loop: Laravel's loop reaches them before the after hooks.
     */
    public function finish(): void
    {
        $this->removeBefore(PHP_INT_MAX);
    }

    private function removeBefore(int $position): void
    {
        for ($count = count($this->keys); $this->next < $count && $this->positions[$this->keys[$this->next]] < $position; ++$this->next) {
            $key = $this->keys[$this->next];

            if (isset($this->excluded[$key]) || ($this->isExcluded)($key)) {
                ($this->forget)($key);
            }
        }
    }

    /**
     * Whether an excluded key can be below another one: it has more segments.
     *
     * @param  list<string>  $excluded
     */
    private static function nested(array $excluded): bool
    {
        $depth = null;

        foreach ($excluded as $key) {
            $keyDepth = substr_count($key, '.');

            if ($depth !== null && $keyDepth !== $depth) {
                return true;
            }

            $depth = $keyDepth;
        }

        return false;
    }

    /**
     * The excluded keys below an excluded key that comes before them, up to
     * the last attribute of the loop.
     *
     * @param  list<string>  $excluded
     * @param  array<array-key, int>  $positions
     * @return array<string, true>
     */
    private static function reached(array $excluded, array $positions, int $last): array
    {
        if (! self::nested($excluded)) {
            return [];
        }

        $seen = [];
        $reached = [];
        foreach (array_intersect_key($positions, array_flip($excluded)) as $key => $position) {
            if ($position > $last) {
                break;
            }

            $key = (string) $key;

            for ($path = $key; ($dot = strrpos($path, '.')) !== false;) {
                $path = substr($path, 0, $dot);

                if (isset($seen[$path])) {
                    $reached[$key] = true;

                    break;
                }
            }

            $seen[$key] = true;
        }

        return $reached;
    }

    /**
     * The attributes that passed a fast check below an attribute that holds
     * an exclude rule in Laravel's loop. Laravel decides that exclusion.
     *
     * @param  array<string, mixed>  $removedRules
     * @param  array<array-key, mixed>  $rules  the rules of the loop
     * @param  list<string>  $patterns  the patterns that can hold such an attribute
     * @param  array<array-key, mixed>  $implicitAttributes
     * @return array<string, true>
     */
    private static function belowLoopExclusions(array $removedRules, array $rules, array $patterns, array $implicitAttributes): array
    {
        $parents = [];

        foreach (self::parentPatterns($patterns) as $pattern) {
            $attributes = $implicitAttributes[$pattern] ?? [$pattern];

            foreach (is_array($attributes) ? $attributes : [] as $attribute) {
                if (is_string($attribute) && array_key_exists($attribute, $rules) && self::holdsExcludeRule($rules[$attribute])) {
                    $parents[$attribute] = true;
                }
            }
        }

        if ($parents === []) {
            return [];
        }

        $below = [];

        foreach (array_keys($removedRules) as $key) {
            for ($path = (string) $key; ($dot = strrpos($path, '.')) !== false;) {
                $path = substr($path, 0, $dot);

                if (isset($parents[$path])) {
                    $below[(string) $key] = true;

                    break;
                }
            }
        }

        return $below;
    }

    /**
     * @param  list<string>  $patterns
     * @return list<string> the patterns above them
     */
    private static function parentPatterns(array $patterns): array
    {
        $parents = [];

        foreach ($patterns as $pattern) {
            for ($path = $pattern; ($dot = strrpos($path, '.')) !== false;) {
                $parents[$path = substr($path, 0, $dot)] = true;
            }
        }

        return array_map(strval(...), array_keys($parents));
    }

    /**
     * Laravel's loop holds parsed rules: a list of strings and tuples, with
     * an ExcludeIf object already cast to a string.
     */
    private static function holdsExcludeRule(mixed $rules): bool
    {
        foreach (is_array($rules) ? $rules : [] as $rule) {
            $name = is_array($rule) ? ($rule[0] ?? null) : $rule;

            if (is_string($name) && str_starts_with(strtolower($name), 'exclude')) {
                return true;
            }
        }

        return false;
    }
}
