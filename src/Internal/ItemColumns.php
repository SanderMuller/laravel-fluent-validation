<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use SanderMuller\FluentValidation\FastCheck\ColumnCheck;
use SanderMuller\FluentValidation\FastCheckCompiler;

/**
 * Checks the items of a group field by field instead of item by item. PHP
 * collects the values of a field in one call, and {@see ColumnCheck} loops
 * over them without a call per value. It only tells whether all items pass:
 * for a group with an item that fails, the loop over the items finds it. The
 * number of values also tells whether the items hold a key without a rule.
 *
 * @internal Implementation detail of `ItemRulePlan`.
 */
final readonly class ItemColumns
{
    /**
     * @param  array<array-key, array{Closure(array<array-key, mixed>): bool, bool}>  $fields  per field, the check of its values, and whether the field may be absent
     * @param  array<array-key, array<array-key, array{Closure(array<array-key, mixed>): bool, bool}>>  $nested  the same for `parent.*.child`, per parent
     * @param  list<Closure(array<array-key, mixed>): bool>  $itemChecks  the checks of the other fields
     */
    private function __construct(
        private array $fields,
        private array $nested,
        private array $itemChecks,
    ) {}

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<array-key, Closure(array<array-key, mixed>): bool>  $fastChecks  the check of each field, {@see ItemRuleCompiler::buildFastChecks()}
     */
    public static function of(array $rules, array $fastChecks): self
    {
        $fields = [];
        $nested = [];
        $itemChecks = [];

        foreach ($fastChecks as $field => $fastCheck) {
            $rule = $rules[$field] ?? null;
            $check = \is_string($rule) && preg_match('/\A(?:([^.*\\\\]+)\.\*\.)?([^.*\\\\]+)\z/', (string) $field, $match) === 1 ? FastCheckCompiler::compile($rule) : null;

            if (! $check instanceof Closure) {
                $itemChecks[] = $fastCheck;

                continue;
            }

            $column = [ColumnCheck::for($check), $check(null)];

            if ($match[1] === '') {
                $fields[$match[2]] = $column;
            } else {
                $nested[$match[1]][$match[2]] = $column;
            }
        }

        return new self($fields, $nested, $itemChecks);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  bool  $holdOnlyFields  receives whether each item, and each nested item, is a filled array with only keys that have a rule. False can also mean that a value is an array with other values.
     */
    public function pass(array $items, bool &$holdOnlyFields = false): bool
    {
        $holdOnlyFields = false;

        foreach ($items as $item) {
            if (! \is_array($item)) {
                return false;
            }
        }

        /** @var array<array-key, array<array-key, mixed>> $items */
        $values = self::countPassing($items, $this->fields);

        if ($values === null) {
            return false;
        }

        $areFilledLists = array_is_list($items) && ! \in_array([], $items, true);

        foreach ($this->nested as $parent => $fields) {
            $rows = [];
            $lists = array_column($items, $parent);

            foreach ($lists as $nestedItems) {
                // A value that is not an array has no items.
                if (! \is_array($nestedItems)) {
                    $areFilledLists = false;

                    continue;
                }

                $areFilledLists = $areFilledLists && $nestedItems !== [] && array_is_list($nestedItems);

                foreach ($nestedItems as $row) {
                    if (! \is_array($row)) {
                        return false;
                    }

                    $rows[] = $row;
                }
            }

            $nestedValues = self::countPassing($rows, $fields);

            if ($nestedValues === null) {
                return false;
            }

            $areFilledLists = $areFilledLists && ! \in_array([], $rows, true);
            $values += \count($rows) + $nestedValues + (isset($this->fields[$parent]) ? 0 : \count($lists));
        }

        foreach ($this->itemChecks as $check) {
            foreach ($items as $item) {
                if (! $check($item)) {
                    return false;
                }
            }
        }

        $holdOnlyFields = $areFilledLists && $this->itemChecks === [] && \count($items, COUNT_RECURSIVE) === \count($items) + $values;

        return true;
    }

    /**
     * The number of values in the fields, or null when one fails.
     *
     * @param  array<array-key, array<array-key, mixed>>  $items
     * @param  array<array-key, array{Closure(array<array-key, mixed>): bool, bool}>  $columns
     */
    private static function countPassing(array $items, array $columns): ?int
    {
        $count = 0;

        foreach ($columns as $field => [$check, $mayBeAbsent]) {
            // array_column() leaves out the items without the field.
            $values = array_column($items, $field);

            if ((! $mayBeAbsent && \count($values) !== \count($items)) || ! $check($values)) {
                return null;
            }

            $count += \count($values);
        }

        return $count;
    }
}
