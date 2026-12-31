<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Puts the fields of the items of a list in rule order, when the data cannot
 * change that order. PHP has no cheaper check of the key order than to list
 * the keys of each item, so this loops without a call per item.
 *
 * @internal Implementation detail of `RuleOrderedData`.
 */
final class ItemFieldOrder
{
    /**
     * @param  array<array-key, mixed>  $items
     * @param  array<array-key, null>  $template  {@see RuleOrderPlan::$template}
     * @param  bool  $changed  set to true when a key at this level or below moved
     * @param  bool  $keepsItems  {@see RuleOrderedData::withPlan()}
     * @return array<array-key, mixed>
     */
    public static function of(array $items, RuleOrderPlan $plan, array $template, bool &$changed, bool $keepsItems): array
    {
        return self::allInOrder($items, $plan, $keepsItems) ? $items : self::ordered($items, $plan, $template, $changed, $keepsItems);
    }

    /**
     * Are the fields of each item in order, and all keys of the arrays below
     * it? The arrays at one path are checked in one loop, and most have the
     * keys of the one before them, so most need one compare. False also when
     * this check cannot tell.
     *
     * @param  array<array-key, mixed>  $items
     */
    private static function allInOrder(array $items, RuleOrderPlan $plan, bool $keepsItems): bool
    {
        if ($plan->template === null) {
            return false;
        }

        $names = array_keys($plan->template);
        $keysInOrder = [];

        foreach ($items as $item) {
            if (! \is_array($item) || ($keys = array_keys($item)) === $keysInOrder) {
                continue;
            }

            if (! RuleOrderedData::inOrder($item, $names)) {
                return false;
            }

            $keysInOrder = $keys;
        }

        foreach ($plan->nested as $field => $child) {
            $below = array_column($items, $field);

            if ($child->star instanceof RuleOrderPlan) {
                $below = array_merge(...array_map(static fn (mixed $list): array => \is_array($list) ? array_values($list) : [], $below));

                if (! self::itemsStay($below, $child, $keepsItems)) {
                    return false;
                }

                $child = $child->star;
            }

            if (! $child->whole && ! self::allInOrder($below, $child, $keepsItems)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Do the items keep their place? They do too when each item holds the
     * field of the first rule key: Laravel then sets them all with that key.
     *
     * @param  list<mixed>  $items  the items of all lists at one path
     */
    private static function itemsStay(array $items, RuleOrderPlan $list, bool $keepsItems): bool
    {
        if ($keepsItems && $list->keepsItems) {
            return true;
        }

        return $list->own === [] && $list->firstField !== null && \count(array_column($items, $list->firstField)) === \count($items);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  array<array-key, null>  $template
     * @return array<array-key, mixed>
     */
    private static function ordered(array $items, RuleOrderPlan $plan, array $template, bool &$changed, bool $keepsItems): array
    {
        $names = array_keys($template);

        foreach ($items as $index => $item) {
            // With a key that no rule key names, Laravel set the whole item, in the order of the input.
            if (\is_array($item) && array_keys($item) !== $names && array_diff_key($item, $template) === []) {
                $items[$index] = array_replace(array_intersect_key($template, $item), $item);
                $changed = true;
            }
        }

        foreach ($plan->nested as $field => $child) {
            $items = self::orderedBelow($items, $field, $child, $changed, $keepsItems);
        }

        return $items;
    }

    /**
     * Orders the array that each item holds in one field.
     *
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    private static function orderedBelow(array $items, int|string $field, RuleOrderPlan $plan, bool &$changed, bool $keepsItems): array
    {
        $itemPlan = $keepsItems && $plan->keepsItems ? $plan->star : null;

        foreach ($items as $index => $item) {
            $value = \is_array($item) ? ($item[$field] ?? null) : null;

            if (! \is_array($value)) {
                continue;
            }

            $childChanged = false;
            $value = $itemPlan?->template !== null
                ? self::ordered($value, $itemPlan, $itemPlan->template, $childChanged, true)
                : RuleOrderedData::order($value, $plan, $childChanged, $keepsItems);

            if ($childChanged) {
                $item[$field] = $value;
                $items[$index] = $item;
                $changed = true;
            }
        }

        return $items;
    }
}
