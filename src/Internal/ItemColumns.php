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
     * @param  WholeGroups  $wholeGroups  gets the parent only when each item, and each nested item, holds only fields with a rule
     */
    public function pass(array $items, string $parent, WholeGroups $wholeGroups): bool
    {
        if (! self::areArrays($items)) {
            return false;
        }

        $values = self::countPassing($items, $this->fields);

        if ($values === null) {
            return false;
        }

        $lists = [$items];

        foreach ($this->nested as $field => $fields) {
            $nestedLists = array_column($items, $field);
            $nestedItems = self::itemsOf($nestedLists);
            $nestedValues = self::areArrays($nestedItems) ? self::countPassing($nestedItems, $fields) : null;

            if ($nestedValues === null) {
                return false;
            }

            array_push($lists, ...$nestedLists);
            $values += \count($nestedItems) + $nestedValues + (isset($this->fields[$field]) ? 0 : \count($nestedLists));
        }

        if ($this->itemChecks !== []) {
            return $this->itemChecksPass($items);
        }

        // Another key, or a value that is a filled array, makes the count higher.
        if (\count($items, COUNT_RECURSIVE) === \count($items) + $values && self::areFilledLists($lists)) {
            $wholeGroups->parents[] = $parent;
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $items
     *
     * @phpstan-assert-if-true array<array-key, array<array-key, mixed>> $items
     */
    private static function areArrays(array $items): bool
    {
        foreach ($items as $item) {
            if (! \is_array($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The items of all lists. array_values() keeps items with the same string
     * key apart. A value that is not an array has no items.
     *
     * @param  list<mixed>  $lists
     * @return list<mixed>
     */
    private static function itemsOf(array $lists): array
    {
        $lists = array_map(static fn (mixed $list): array => \is_array($list) ? array_values($list) : [], $lists);

        return array_merge(...$lists);
    }

    /**
     * Is each value a list of filled arrays, and not empty? Laravel can
     * leave an empty array out of the validated data, and escapes a dot in a
     * key, which a list cannot have.
     *
     * @param  list<mixed>  $lists
     */
    private static function areFilledLists(array $lists): bool
    {
        foreach ($lists as $list) {
            if (! \is_array($list) || $list === [] || ! array_is_list($list) || \in_array([], $list, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<array-key, array<array-key, mixed>>  $items */
    private function itemChecksPass(array $items): bool
    {
        foreach ($this->itemChecks as $check) {
            foreach ($items as $item) {
                if (! $check($item)) {
                    return false;
                }
            }
        }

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
