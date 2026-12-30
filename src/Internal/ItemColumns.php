<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use SanderMuller\FluentValidation\FastCheck\ColumnCheck;
use SanderMuller\FluentValidation\FastCheckCompiler;

/**
 * Checks the items of a group field by field instead of item by item. PHP
 * collects the values of a field in one call, and {@see ColumnCheck} loops
 * over them without a call per value. It only tells whether all items pass:
 * for a group with an item that fails, the loop over the items finds it.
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

    /** @param  array<array-key, mixed>  $items */
    public function pass(array $items): bool
    {
        foreach ($items as $item) {
            if (! \is_array($item)) {
                return false;
            }
        }

        /** @var array<array-key, array<array-key, mixed>> $items */
        if (! self::columnsPass($items, $this->fields)) {
            return false;
        }

        foreach ($this->nested as $parent => $fields) {
            $rows = [];

            foreach (array_column($items, $parent) as $nestedItems) {
                // A value that is not an array has no items.
                foreach (\is_array($nestedItems) ? $nestedItems : [] as $row) {
                    if (! \is_array($row)) {
                        return false;
                    }

                    $rows[] = $row;
                }
            }

            if (! self::columnsPass($rows, $fields)) {
                return false;
            }
        }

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
     * @param  array<array-key, array<array-key, mixed>>  $items
     * @param  array<array-key, array{Closure(array<array-key, mixed>): bool, bool}>  $columns
     */
    private static function columnsPass(array $items, array $columns): bool
    {
        foreach ($columns as $field => [$check, $mayBeAbsent]) {
            // array_column() leaves out the items without the field.
            $values = array_column($items, $field);

            if ((! $mayBeAbsent && \count($values) !== \count($items)) || ! $check($values)) {
                return false;
            }
        }

        return true;
    }
}
