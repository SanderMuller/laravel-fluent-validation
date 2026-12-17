<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use WeakMap;

/**
 * Gives the full path of a form request the results of the closures of rule
 * objects such as `Rule::requiredIf()` that the engine got before it.
 * Laravel runs such a closure once for each attribute, when its validator
 * gets the rules, so a request that fails in the engine must not run it again.
 *
 * @internal Implementation detail of `HasFluentRules`.
 */
final class ConditionClosureResults
{
    private const CLASSES = [RequiredIf::class, RequiredUnless::class, ExcludeIf::class, ExcludeUnless::class, ProhibitedIf::class, ProhibitedUnless::class];

    /** @var WeakMap<Closure, list<bool>>|null the results of each closure that the full path did not take, in the order of the runs */
    private ?WeakMap $results = null;

    /** @param  list<array{RequiredIf|RequiredUnless|ExcludeIf|ExcludeUnless|ProhibitedIf|ProhibitedUnless, Closure}>  $rules  the rule objects with a closure, and their closure */
    private function __construct(private readonly array $rules) {}

    /** @param  array<string, mixed>  $compiledRules */
    public static function of(array $compiledRules): self
    {
        $rules = [];

        foreach (self::CLASSES as $class) {
            // No rule is such an object before PHP loads its class.
            if (! class_exists($class, false)) {
                continue;
            }

            foreach ($compiledRules as $rule) {
                foreach (is_array($rule) ? $rule : [$rule] as $part) {
                    if ($part instanceof $class && $part->condition instanceof Closure) {
                        $rules[spl_object_id($part)] = [$part, $part->condition];
                    }
                }
            }
        }

        return new self(array_values($rules));
    }

    /**
     * Runs the engine, and keeps the result of each closure that it runs.
     *
     * @template T
     *
     * @param  Closure(): T  $engine
     * @return T
     */
    public function record(Closure $engine): mixed
    {
        return $this->runWith(fn (Closure $condition): Closure => function () use ($condition): bool {
            $result = (bool) $condition();
            $this->results ??= new WeakMap();
            $this->results[$condition] = [...($this->results[$condition] ?? []), $result];

            return $result;
        }, $engine);
    }

    /**
     * Builds the full path, which takes the kept results before it runs a
     * closure again.
     *
     * @template T
     *
     * @param  Closure(): T  $fullPath
     * @return T
     */
    public function replay(Closure $fullPath): mixed
    {
        return $this->runWith(fn (Closure $condition): Closure => function () use ($condition): bool {
            $results = $this->results[$condition] ?? [];

            if ($results === []) {
                return (bool) $condition();
            }

            $this->results[$condition] = array_slice($results, 1);

            return $results[0];
        }, $fullPath);
    }

    /**
     * @template T
     *
     * @param  Closure(Closure): (Closure(): bool)  $wrap
     * @param  Closure(): T  $run
     * @return T
     */
    private function runWith(Closure $wrap, Closure $run): mixed
    {
        if ($this->rules === []) {
            return $run();
        }

        foreach ($this->rules as [$rule, $condition]) {
            $rule->condition = $wrap($condition);
        }

        try {
            return $run();
        } finally {
            foreach ($this->rules as [$rule, $condition]) {
                $rule->condition = $condition;
            }
        }
    }
}
