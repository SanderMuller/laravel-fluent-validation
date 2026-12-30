<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use Illuminate\Validation\ValidationRuleParser;

/**
 * Runs the closures of rule objects such as `Rule::requiredIf()` as
 * Laravel's validator does when it gets its rules: once for each attribute
 * of the rule key, in the order of the rules and the data. That includes an
 * attribute that an exclude rule removes before the package explodes its
 * rules. While a step of the validation runs, each rule object holds the
 * result of its closure, so no step runs the closure again. A closure with
 * different results gives them again in the order of Laravel's runs.
 *
 * @internal Implementation detail of the validators of `FluentValidator`, `HasFluentRules` and `RuleSet`.
 */
final readonly class ConditionClosureResults
{
    private const CLASSES = [RequiredIf::class, RequiredUnless::class, ExcludeIf::class, ExcludeUnless::class, ProhibitedIf::class, ProhibitedUnless::class];

    /** @param  list<array{RequiredIf|RequiredUnless|ExcludeIf|ExcludeUnless|ProhibitedIf|ProhibitedUnless, Closure, list<bool>}>  $rules  the rule objects with a closure, their closure, and its results in the order of the runs */
    private function __construct(private array $rules) {}

    /**
     * @param  array<string, mixed>  $compiledRules  the rules before the wildcard expansion
     * @param  Closure(): array<array-key, mixed>  $parsedData  gives the data as Laravel's validator has it
     */
    public static function of(array $compiledRules, Closure $parsedData): self
    {
        [$closureRules, $rules] = self::closureRules($compiledRules);

        if ($rules === []) {
            return new self([]);
        }

        $results = [];

        foreach ($rules as $id => [$rule, $condition]) {
            $rule->condition = static function () use ($condition, &$results, $id): bool {
                return $results[$id][] = (bool) $condition();
            };
        }

        try {
            // Laravel's parser runs each closure as often, and in the same order, as Laravel's validator.
            (new ValidationRuleParser($parsedData()))->explode($closureRules);
        } finally {
            foreach ($rules as [$rule, $condition]) {
                $rule->condition = $condition;
            }
        }

        $held = [];

        foreach ($rules as $id => [$rule, $condition]) {
            $held[] = [$rule, $condition, $results[$id] ?? []];
        }

        return new self($held);
    }

    /**
     * Runs a step of the validation while each rule object holds the results
     * of its closure.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public function runWith(Closure $run): mixed
    {
        $before = $this->hold();

        try {
            return $run();
        } finally {
            $this->release($before);
        }
    }

    /**
     * Makes each rule object hold the results of its closure, for code that
     * cannot pay for a closure. Give the result to {@see self::release()}.
     *
     * @return list<bool|Closure> what the rule objects held before
     */
    public function hold(): array
    {
        $before = [];

        foreach ($this->rules as [$rule, $condition, $results]) {
            $before[] = $rule->condition;
            $rule->condition = $this->conditionDuringStep($condition, $results);
        }

        return $before;
    }

    /** @param  list<bool|Closure>  $before  the result of {@see self::hold()} */
    public function release(array $before): void
    {
        foreach ($this->rules as $index => [$rule]) {
            $rule->condition = $before[$index];
        }
    }

    /**
     * The rule keys with only their rule objects that hold a closure, and
     * those rule objects with their closure.
     *
     * @param  array<string, mixed>  $compiledRules
     * @return array{array<string, mixed>, array<int, array{RequiredIf|RequiredUnless|ExcludeIf|ExcludeUnless|ProhibitedIf|ProhibitedUnless, Closure}>}
     */
    private static function closureRules(array $compiledRules): array
    {
        // No rule is such an object before PHP loads its class.
        if (array_filter(self::CLASSES, static fn (string $class): bool => class_exists($class, false)) === []) {
            return [[], []];
        }

        $closureRules = [];
        $rules = [];
        $wildcardKeys = [];

        foreach ($compiledRules as $key => $rule) {
            $parts = self::closureParts($rule);

            if ($parts === []) {
                if (str_contains((string) $key, '*')) {
                    $wildcardKeys[] = (string) $key;
                }

                continue;
            }

            $closureRules[$key] = \is_array($rule) ? array_column($parts, 0) : $parts[0][0];

            foreach ($parts as $part) {
                $rules[spl_object_id($part[0])] = $part;
            }
        }

        return [self::withWildcardKeys($compiledRules, $closureRules, $wildcardKeys), $rules];
    }

    /**
     * The rule objects of a rule that hold a closure, with their closure.
     *
     * @return list<array{RequiredIf|RequiredUnless|ExcludeIf|ExcludeUnless|ProhibitedIf|ProhibitedUnless, Closure}>
     */
    private static function closureParts(mixed $rule): array
    {
        $parts = [];

        foreach (\is_array($rule) ? $rule : [$rule] as $part) {
            if (($part instanceof RequiredIf || $part instanceof RequiredUnless || $part instanceof ExcludeIf || $part instanceof ExcludeUnless || $part instanceof ProhibitedIf || $part instanceof ProhibitedUnless) && $part->condition instanceof Closure) {
                $parts[] = [$part, $part->condition];
            }
        }

        return $parts;
    }

    /**
     * Adds, without rules, each wildcard rule key that names a field with a
     * closure: when it comes first, Laravel runs the closures of that field
     * for both rule keys.
     *
     * @param  array<string, mixed>  $compiledRules
     * @param  array<string, mixed>  $closureRules
     * @param  list<string>  $wildcardKeys  the wildcard rule keys without such a rule object
     * @return array<string, mixed>
     */
    private static function withWildcardKeys(array $compiledRules, array $closureRules, array $wildcardKeys): array
    {
        $fields = array_filter(array_map(strval(...), array_keys($closureRules)), static fn (string $key): bool => ! str_contains($key, '*'));

        if ($fields === []) {
            return $closureRules;
        }

        $kept = $closureRules;

        foreach ($wildcardKeys as $key) {
            // The pattern of Laravel's ValidationRuleParser.
            if (preg_grep('/^' . str_replace('\\*', '[^\\.]*', preg_quote($key, '/')) . '\\z/', $fields) !== []) {
                $kept[$key] = [];
            }
        }

        // In the order of the rule keys.
        return array_replace(array_intersect_key($compiledRules, $kept), $kept);
    }

    /**
     * What a rule object holds during a step: the result of its closure, or
     * its results in the order of the runs when they differ.
     *
     * @param  list<bool>  $results
     */
    private function conditionDuringStep(Closure $condition, array $results): bool|Closure
    {
        if ($results === []) {
            // Laravel did not run the closure: no attribute matched the rule key.
            return $condition;
        }

        if (! \in_array(! $results[0], $results, true)) {
            return $results[0];
        }

        $run = 0;

        return static function () use ($results, &$run): bool {
            return $results[$run++ % \count($results)];
        };
    }
}
