<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Laravel does not resolve a wildcard in a dependent rule for an item whose
 * key contains a dot, and excludes a field of an item whose key contains a dot
 * or an asterisk only since 12.77 and 13.47. A per-item validator would decide
 * such a rule differently. It also names a field below such a key without the
 * item in a message. The fully expanded validator matches Laravel.
 *
 * @internal
 */
final class DottedItemKeys
{
    /**
     * Whether a `*` of the rules stands for a key with a dot or an asterisk.
     *
     * @param  array<int|string, mixed>  $items
     * @param  list<string>  $ruleKeys  relative to the item
     */
    public static function exist(array $items, array $ruleKeys): bool
    {
        if (self::inKeysOf($items)) {
            return true;
        }

        $lists = [];

        foreach ($ruleKeys as $ruleKey) {
            $segments = explode('.', $ruleKey);

            // The key `*` is the rule of the item itself.
            foreach ($ruleKey === '*' ? [] : array_keys($segments, '*', true) as $depth) {
                $lists[implode('.', array_slice($segments, 0, $depth))] = array_slice($segments, 0, $depth);
            }
        }

        foreach ($lists as $path) {
            foreach (self::listsAt($items, $path) as $list) {
                if (is_array($list) && self::inKeysOf($list)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The value at the path in each item.
     *
     * @param  array<array-key, mixed>  $items
     * @param  list<string>  $path
     * @return array<array-key, mixed>
     */
    private static function listsAt(array $items, array $path): array
    {
        foreach ($path as $segment) {
            // Not a loop over the items, which costs more for a large list.
            $items = $segment === '*'
                ? array_merge(...array_map(array_values(...), array_values(array_filter($items, is_array(...)))))
                : array_column($items, $segment);
        }

        return $items;
    }

    /** @param  array<array-key, mixed>  $list */
    private static function inKeysOf(array $list): bool
    {
        if (array_is_list($list)) {
            return false;
        }

        foreach (array_keys($list) as $key) {
            if (is_string($key) && strpbrk($key, '.*') !== false) {
                return true;
            }
        }

        return false;
    }
}
