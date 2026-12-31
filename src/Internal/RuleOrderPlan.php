<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * What the rule keys do at one level of the validated data, see
 * {@see RuleOrderedData}. It depends on the rules alone, so the items of one
 * array share it.
 *
 * @internal Implementation detail of `RuleOrderedData`.
 */
final readonly class RuleOrderPlan
{
    /**
     * The keys in the order Laravel sets them, each with null, when the data
     * cannot change that order.
     *
     * @var array<array-key, null>|null
     */
    public ?array $template;

    /**
     * The plans of the named keys that have rule keys below them.
     *
     * @var array<array-key, RuleOrderPlan>
     */
    public array $nested;

    /**
     * Whether a list keeps the order of its items in `RuleSet`, see
     * {@see RuleOrderTouches::moveItems()}.
     */
    public bool $keepsItems;

    /**
     * The field that the first rule key below a list names, when it sets each
     * item that holds that field.
     */
    public ?string $firstField;

    /**
     * @param  list<string>|null  $fields  the fields in rule order, when each rule key names one field and ends there
     * @param  bool  $whole  whether a rule key sets the whole array, in the order of the input
     * @param  list<array{0: string, 1: list<string>, 2: bool}>  $touches  the segment, the rest and whether Laravel skips the array, of each rule key in rule order
     * @param  RuleOrderPlan|null  $star  the plan of each key that `*` reaches
     * @param  array<array-key, RuleOrderPlan>  $own  the plan of each key that a rule key names
     * @param  list<string>|null  $keys  the keys in the order Laravel sets them, when the data cannot change that order
     */
    public function __construct(
        public ?array $fields,
        public bool $whole = false,
        public array $touches = [],
        public ?RuleOrderPlan $star = null,
        public array $own = [],
        public ?array $keys = null,
    ) {
        $names = $fields ?? $keys ?? [];
        $this->template = $whole || $names === [] ? null : array_fill_keys($names, null);
        $this->nested = array_filter($own, static fn (RuleOrderPlan $plan): bool => ! $plan->whole);
        [$segment, $rest, $skipsArray] = $touches[0] ?? ['', [], true];
        $this->firstField = $segment === '*' && ! $skipsArray && \count($rest) === 1 && $rest[0] !== '*' ? $rest[0] : null;
        $this->keepsItems = $star instanceof self && ! RuleOrderTouches::moveItems($touches);
    }
}
