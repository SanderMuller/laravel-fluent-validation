<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds the keys of one level of the validated data in the order Laravel's
 * validated() sets them, from the rule keys that touch that level, see
 * {@see RuleOrderedData}.
 *
 * @internal Implementation detail of `RuleOrderedData`.
 */
final class RuleOrderTouches
{
    /**
     * The keys of the node in the order Laravel sets them. The touches come
     * in rule order, so a key keeps its first place.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array{0: string, 1: list<string>, 2: bool}>  $touches
     * @return list<array-key>
     */
    public static function firstKeys(array $node, array $touches): array
    {
        $first = [];

        $count = \count($node);

        foreach ($touches as [$segment, $rest, $skipsArray]) {
            $first += $segment === '*' && ! $skipsArray && \count($rest) === 1 && $rest[0] !== '*'
                ? self::itemsWith($rest[0], $node)
                : self::touched($node, $touches, $segment, $rest, $skipsArray, $first);

            if (\count($first) === $count) {
                break;
            }
        }

        return array_keys($first);
    }

    /**
     * Do the rule keys below a list decide the order of its items in
     * `RuleSet`? They do when one names an item, which Laravel sets first, or
     * when the first one sets only some of the items: one that ends in a
     * second `*`, or one with an array rule and rules below it. When the first
     * one names a field, Laravel moves the items without that field to the
     * end, and `RuleSet` keeps the order of the input, see KnownDifferencesTest.
     *
     * @param  list<array{0: string, 1: list<string>, 2: bool}>  $touches
     */
    public static function moveItems(array $touches): bool
    {
        foreach ($touches as [$segment]) {
            if ($segment !== '*') {
                return true;
            }
        }

        if (\count($touches) < 2) {
            return false;
        }

        [, $rest, $skipsArray] = $touches[0];

        return $rest === [] ? $skipsArray : end($rest) === '*';
    }

    /**
     * Does each key have a rule key that ends at it? Laravel then never sets
     * the array that holds the keys as a whole. Otherwise the data can hold
     * only keys that no rule key sets, such as an empty `tags` with only
     * `tags.*`, and Laravel sets the whole array in the order of the input.
     *
     * @param  list<array{0: string, 1: list<string>, 2: bool}>  $touches
     */
    public static function namesEachKey(array $touches): bool
    {
        $ending = array_filter($touches, static fn (array $touch): bool => $touch[1] === []);

        return array_diff(array_column($touches, 0), array_column($ending, 0)) === [];
    }

    /**
     * The named keys in rule order, when the rule keys of each key follow
     * each other. The data then cannot change which key comes first, unless
     * no rule key sets one of them, see {@see namesEachKey()}.
     *
     * @param  list<array{0: string, 1: list<string>, 2: bool}>  $touches
     * @return list<string>|null
     */
    public static function fixedKeys(array $touches): ?array
    {
        $keys = [];
        $previous = null;

        foreach ($touches as [$segment]) {
            if ($segment !== $previous && isset($keys[$segment])) {
                return null;
            }

            $keys[$segment] = true;
            $previous = $segment;
        }

        return array_map(strval(...), array_keys($keys));
    }

    /**
     * The items that `*.field` sets, the most common rule key, without a
     * method call per item.
     *
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, true>
     */
    private static function itemsWith(string $field, array $node): array
    {
        $keys = [];

        foreach ($node as $key => $value) {
            if (\is_array($value) && \array_key_exists($field, $value)) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    /**
     * The keys that one rule key sets, without those of an earlier rule key.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array{0: string, 1: list<string>, 2: bool}>  $touches
     * @param  list<string>  $rest
     * @param  array<array-key, true>  $first
     * @return array<array-key, true>
     */
    private static function touched(array $node, array $touches, string $segment, array $rest, bool $skipsArray, array $first): array
    {
        $keys = [];

        foreach ($segment === '*' ? array_keys($node) : (\array_key_exists($segment, $node) ? [$segment] : []) as $key) {
            if (! isset($first[$key]) && self::sets($node[$key], $rest, $skipsArray && self::setsBelow($touches, (string) $key, $rest, $node[$key]))) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    /**
     * Does a deeper rule key set a value below the key? Laravel skips an
     * array only when an expanded rule key lies below it.
     *
     * @param  list<array{0: string, 1: list<string>, 2: bool}>  $touches
     * @param  list<string>  $rest
     */
    private static function setsBelow(array $touches, string $key, array $rest, mixed $value): bool
    {
        foreach ($touches as [$segment, $deeper]) {
            if (($segment === '*' || $segment === $key) && \count($deeper) > \count($rest) && self::sets($value, $deeper, false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does Laravel set a value at a path of the rest of the rule key? It
     * skips an array with rules below it, but sets null or an empty array.
     *
     * @param  list<string>  $segments
     */
    private static function sets(mixed $value, array $segments, bool $skipsArray): bool
    {
        if ($segments === []) {
            return ! $skipsArray || $value === null || $value === [];
        }

        if (! \is_array($value)) {
            return false;
        }

        $segment = array_shift($segments);

        if ($segment !== '*') {
            return \array_key_exists($segment, $value) && self::sets($value[$segment], $segments, $skipsArray);
        }

        foreach ($value as $child) {
            if (self::sets($child, $segments, $skipsArray)) {
                return true;
            }
        }

        return false;
    }
}
