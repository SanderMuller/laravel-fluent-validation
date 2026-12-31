<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Leaves out a `distinct` rule on a wildcard field when all values of the
 * field differ, so the per-item validators can check the other rules. Laravel
 * compares the value of each item with every other value, which needs all
 * items in one validator.
 *
 * It decides only for values whose loose and strict comparison agree: whole
 * numbers and strings that PHP does not read as another number. For any other
 * value, and for a duplicate, the rule stays and Laravel decides.
 *
 * @internal Implementation detail of `EngineRules`.
 */
final class DistinctValues
{
    private const RULES = ['distinct', 'distinct:strict', 'distinct:ignore_case'];

    /**
     * @param  array<string, mixed>  $rules  compiled
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withoutPassingRules(array $rules, array $data): array
    {
        foreach ($rules as $key => $rule) {
            $key = (string) $key;

            if (! str_contains($key, '*') || str_contains($key, '\\') || (\is_string($rule) && ! str_contains($rule, 'distinct'))) {
                continue;
            }

            $parts = \is_string($rule) ? explode('|', $rule) : $rule;

            if (! \is_array($parts)) {
                continue;
            }

            $otherParts = array_values(array_filter($parts, static fn (mixed $part): bool => ! \in_array($part, self::RULES, true)));

            if (\count($otherParts) === \count($parts)) {
                continue;
            }

            $seen = [];

            if (! self::addValues($data, explode('.', $key), \in_array('nullable', $parts, true), \in_array('distinct:ignore_case', $parts, true), $seen)) {
                continue;
            }

            // `bail` alone checks nothing.
            if ($otherParts === []) {
                $otherParts = ['bail'];
            }

            $rules[$key] = \is_string($rule) ? implode('|', array_filter($otherParts, is_string(...))) : $otherParts;
        }

        return $rules;
    }

    /**
     * Collects the values at the path. False for a duplicate, and for a value
     * or a parent that this class does not compare.
     *
     * @param  non-empty-list<string>  $path
     * @param  array<array-key, true>  $seen
     */
    private static function addValues(mixed $data, array $path, bool $nullable, bool $ignoreCase, array &$seen): bool
    {
        if (! \is_array($data)) {
            return ! \is_object($data);
        }

        $segment = array_shift($path);

        if ($segment !== '*') {
            if (! \array_key_exists($segment, $data)) {
                return true;
            }

            return $path === [] ? self::add([$data[$segment]], $nullable, $ignoreCase, $seen) : self::addValues($data[$segment], $path, $nullable, $ignoreCase, $seen);
        }

        if ($path === []) {
            return self::add($data, $nullable, $ignoreCase, $seen);
        }

        foreach ($data as $item) {
            if (! self::addValues($item, $path, $nullable, $ignoreCase, $seen)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<array-key, true>  $seen  PHP keeps the string '1' and the number 1 as one key, and they are equal for `distinct`
     */
    private static function add(array $values, bool $nullable, bool $ignoreCase, array &$seen): bool
    {
        foreach ($values as $value) {
            // Laravel does not run the rule for null, but `0` and '' equal null.
            $isSkipped = $value === null && $nullable;
            $key = $isSkipped ? '' : self::key($value, $ignoreCase);

            if ($key === null || (isset($seen[$key]) && ! $isSkipped)) {
                return false;
            }

            $seen[$key] = true;
        }

        return ! isset($seen[''], $seen[0]);
    }

    /** The value as an array key, or null for a value that this class does not compare. */
    private static function key(mixed $value, bool $ignoreCase): int|string|null
    {
        if (\is_int($value)) {
            return $value;
        }

        if (! \is_string($value) || (is_numeric($value) && (string) (int) $value !== $value)) {
            return null;
        }

        if (! $ignoreCase) {
            return $value;
        }

        // Only ASCII without a line break: Laravel compares the rest with a pattern.
        return preg_match('/\A[\x20-\x7E]*\z/', $value) === 1 ? strtolower($value) : null;
    }
}
