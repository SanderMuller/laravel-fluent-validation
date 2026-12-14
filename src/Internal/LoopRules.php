<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\Validator;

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

    /** The position of the first attribute the loop has not passed. */
    private int $next = 0;

    /** @var array<string, true> */
    private array $removed = [];

    /** @var array<array-key, mixed>|null */
    private ?array $view = null;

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
    ) {}

    /**
     * @param  Validator  $validator  the validator whose loop reads the rules
     * @param  array<array-key, mixed>  $excludeAttributes  the attributes Laravel excluded so far
     * @return array<array-key, mixed>
     */
    public function read(Validator $validator, array $excludeAttributes): array
    {
        $rules = $this->rules ??= $this->buildRules();
        $excluded = $excludeAttributes + array_fill_keys($this->excludedAttributes, true);

        // Without an excluded attribute, the loop removes nothing.
        if ($excluded === []) {
            return $rules;
        }

        $current = $this->attributeInLoop($validator);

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
        $rules = ExcludedRules::restore($this->rulesBeforeFastChecks, $this->rulesBeforeExclusion, $this->excludedAttributes, $this->data);
        $this->keys = array_map(strval(...), array_keys($rules));
        $this->positions = array_flip($this->keys);

        return $rules;
    }

    /**
     * Whether Laravel removes the attribute when its loop reaches it: an
     * attribute above it was excluded before, or an attribute above it that
     * the loop reached first is excluded.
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

    /**
     * The attribute that the loop of the validator validates now. The read
     * comes from a rule, an extension or Laravel itself, inside that
     * validator's validateAttribute(), also through a nested validator.
     */
    private function attributeInLoop(Validator $validator): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
            if ($frame['function'] === 'validateAttribute' && ($frame['object'] ?? null) === $validator && is_string($frame['args'][0] ?? null)) {
                return $frame['args'][0];
            }
        }

        return null;
    }
}
