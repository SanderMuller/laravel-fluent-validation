<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Matches a name against the names of an item's fields, such as `mode` or
 * `tags.*`, as the per-item validator sees them.
 *
 * @internal Implementation detail of `OutsideItemReferences` and `WildcardGroupPasses`.
 */
final class ItemNames
{
    /** @param  list<string>  $itemNames */
    public static function match(string $name, array $itemNames): bool
    {
        foreach ($itemNames as $itemName) {
            if ($name === $itemName || (str_contains($itemName, '*') && preg_match('/^' . str_replace('\\*', '[^.]*', preg_quote($itemName, '/')) . '$/', $name) === 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The caller's messages or attribute names without the keys of a
     * top-level field that has an item field's name, such as the attribute
     * name `mode` or the message `mode.required`. Laravel applies them to the
     * top-level field only, but the per-item validator would apply them to
     * the item field. Keys with a `*`, and a message keyed by the field name
     * alone, stay. A bare name that an item field has never reaches
     * the per-item validator, see `OutsideItemReferences`.
     *
     * @param  array<string, string>  $values
     * @param  list<string>  $itemNames
     * @return array<string, string>
     */
    public static function withoutTopLevelKeys(array $values, array $itemNames, string $parent, bool $areMessages): array
    {
        if ($itemNames === []) {
            return $values;
        }

        foreach (array_keys($values) as $key) {
            if (str_contains($key, '*') || str_starts_with($key, $parent . '.')) {
                continue;
            }

            $field = $areMessages ? (str_contains($key, '.') ? substr($key, 0, (int) strrpos($key, '.')) : null) : $key;

            if ($field !== null && self::match($field, $itemNames)) {
                unset($values[$key]);
            }
        }

        return $values;
    }
}
