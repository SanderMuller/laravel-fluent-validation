<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Arr;

/**
 * The order in which Laravel expands the attributes of one wildcard rule key:
 * the order of the data. Laravel up to 13.49 lists the items that hold a
 * non-empty array after the others for a key that ends in `*`. The package
 * gives the order of the data on each version.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class DataOrder
{
    /**
     * Sorts a list by its attributes, in the order of the data.
     *
     * @template TValue
     *
     * @param  array<string, TValue>  $byAttribute
     * @param  array<array-key, mixed>  $data
     * @return array<string, TValue>
     */
    public static function sort(array $byAttribute, array $data): array
    {
        $positions = ['' => array_flip(array_keys($data))];
        $order = [];

        foreach (array_keys($byAttribute) as $attribute) {
            $parent = '';
            $order[$attribute] = '';

            foreach (explode('.', $attribute) as $segment) {
                $positions[$parent] ??= array_flip(array_keys((array) Arr::get($data, $parent)));
                $order[$attribute] .= sprintf('%010d', $positions[$parent][$segment] ?? count($positions[$parent]));
                $parent = ltrim($parent . '.' . $segment, '.');
            }
        }

        uksort($byAttribute, static fn (string $a, string $b): int => strcmp($order[$a], $order[$b]));

        return $byAttribute;
    }
}
