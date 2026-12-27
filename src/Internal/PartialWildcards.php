<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * A `*` in a part of a name, such as in `items.*.foo_*`, stands for each data
 * key that fits the name. For a rule key that does not end in `*`, Laravel also
 * adds an attribute with the name itself to each item, so there `required` on
 * `items.*.*_id` fails for every item. This package does not.
 *
 * @internal
 */
final class PartialWildcards
{
    public static function isIn(string $ruleKey): bool
    {
        return preg_match('/[^.]\*|\*[^.]/', $ruleKey) === 1;
    }

    /**
     * The items whose key fits a segment of a rule key.
     *
     * @param  array<array-key, mixed>  $items
     * @param  bool  $isFirst  whether no earlier segment has a wildcard; Laravel then reads the text before the `*` as a whole name
     * @return array<array-key, mixed>
     */
    public static function itemsFor(string $segment, array $items, bool $isFirst): array
    {
        if ($segment === '*') {
            return $items;
        }

        $pattern = '/^' . str_replace('\*', '.*', preg_quote($segment, '/')) . '\z/s';
        $name = $isFirst ? strstr($segment, '*', true) : '';

        return array_filter($items, static fn (int|string $key): bool => ($name === '' || $name === (string) $key) && preg_match($pattern, (string) $key) === 1, ARRAY_FILTER_USE_KEY);
    }
}
