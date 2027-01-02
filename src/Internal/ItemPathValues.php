<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Reads the values of an item field such as `sku`, `product.id` or
 * `lines.*.product_id`. Laravel escapes literal dots in data keys, so a dot
 * only ever names a nested value.
 *
 * @internal
 */
final class ItemPathValues
{
    /**
     * @param  array<array-key, mixed>  $item
     * @return list<mixed>  without the fields that are absent
     */
    public static function of(array $item, string $field): array
    {
        if (strpbrk($field, '.*\\') === false) {
            return \array_key_exists($field, $item) ? [$item[$field]] : [];
        }

        $values = [$item];

        foreach (str_contains($field, '\\') ? [] : explode('.', $field) as $segment) {
            $next = [];

            foreach ($values as $value) {
                if (! \is_array($value)) {
                    continue;
                }

                if ($segment === '*') {
                    array_push($next, ...array_values($value));
                } elseif (\array_key_exists($segment, $value)) {
                    $next[] = $value[$segment];
                }
            }

            $values = $next;
        }

        return str_contains($field, '\\') ? [] : $values;
    }
}
