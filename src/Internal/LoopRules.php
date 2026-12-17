<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * The rules that code in Laravel's loop reads through the optimized
 * validator, which takes fast-checked and excluded attributes out of that
 * loop. Laravel removes an attribute when its loop reaches it below an
 * excluded attribute, so the rules follow the position of the loop.
 *
 * @internal Implementation detail of `OptimizedValidator`.
 */
final class LoopRules
{
    /** @var array<array-key, mixed>|null */
    private ?array $rules = null;

    /** @var array<string, int> */
    private array $positions = [];

    /** @var list<string> */
    private array $keys = [];

    /** The position of the first attribute that read() has not checked for removal. */
    private int $next = 0;

    /** @var array<string, true> */
    private array $removed = [];

    /** @var array<array-key, mixed>|null */
    private ?array $view = null;

    private ?string $lastReached = null;

    /**
     * @param  array<array-key, mixed>  $rulesBeforeFastChecks
     * @param  array<string, mixed>  $rulesBeforeExclusion
     * @param  list<string>  $excludedAttributes  the attributes an exclude rule removed before the loop
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $excludedBeforeLoop  the attributes Laravel excluded in an earlier run
     */
    public function __construct(
        private readonly array $rulesBeforeFastChecks,
        private readonly array $rulesBeforeExclusion,
        private readonly array $excludedAttributes,
        private readonly array $data,
        private readonly array $excludedBeforeLoop,
        private readonly ?ConditionClosureResults $closureResults,
        private readonly ?LoopDescendants $descendants,
    ) {}

    /**
     * Laravel calls this for each rule of an attribute, and again for each
     * attribute after its loop.
     */
    public function loopReached(string $attribute): void
    {
        if ($attribute !== $this->lastReached) {
            $this->lastReached = $attribute;
            $this->descendants?->reach($attribute);
        }
    }

    public function finish(): void
    {
        $this->descendants?->finish();
    }

    /**
     * @param  array<array-key, mixed>  $excludeAttributes  the attributes Laravel excluded so far
     * @return array<array-key, mixed>
     */
    public function read(array $excludeAttributes): array
    {
        $current = $this->lastReached;

        $rules = $this->rules ??= $this->buildRules();
        $excluded = $excludeAttributes + array_fill_keys($this->excludedAttributes, true);

        if ($excluded === []) {
            return $rules;
        }

        if ($current === null || ! isset($this->positions[$current])) {
            return $this->view ??= array_diff_key($rules, $this->removed);
        }

        for ($end = $this->positions[$current]; $this->next < $end; ++$this->next) {
            $attribute = $this->keys[$this->next];

            if ($this->removedOnReach($attribute, $this->next, $excluded)) {
                $this->removed[$attribute] = true;
                unset($this->view[$attribute]);
            }
        }

        return $this->view ??= array_diff_key($rules, $this->removed);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function buildRules(): array
    {
        $rules = ExcludedRules::restore($this->rulesBeforeFastChecks, $this->rulesBeforeExclusion, $this->excludedAttributes, $this->data, $this->closureResults);
        $this->keys = array_map(strval(...), array_keys($rules));
        $this->positions = array_flip($this->keys);

        return $rules;
    }

    /**
     * Whether Laravel removes the attribute when its loop reaches it: the
     * attribute or an attribute above it was excluded before, or an attribute
     * above it that the loop reached first is excluded.
     *
     * @param  array<array-key, mixed>  $excluded
     */
    private function removedOnReach(string $attribute, int $position, array $excluded): bool
    {
        if (isset($this->excludedBeforeLoop[$attribute])) {
            return true;
        }

        for ($path = $attribute; ($dot = strrpos($path, '.')) !== false;) {
            $path = substr($path, 0, $dot);

            if (isset($this->excludedBeforeLoop[$path]) || (isset($excluded[$path]) && ($this->positions[$path] ?? PHP_INT_MAX) < $position)) {
                return true;
            }
        }

        return false;
    }
}
