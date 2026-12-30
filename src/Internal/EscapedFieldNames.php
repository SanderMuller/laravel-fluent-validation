<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Laravel looks up the label and messages of a field with an escaped dot
 * (`rows.a\.b`) or an asterisk placeholder by its decoded name (`rows.a.b`,
 * `rows.c*d`).
 *
 * @internal
 */
final class EscapedFieldNames
{
    /**
     * Keys the rules by the decoded field names. When another rule already has
     * the decoded name, the escaped field is left out, so it does not give its
     * metadata to that rule.
     *
     * @template TRule
     *
     * @param  array<array-key, TRule>  $rules
     * @return array<array-key, TRule>
     */
    public static function decode(array $rules): array
    {
        $keys = implode("\n", array_keys($rules));
        $hasAsterisk = str_contains($keys, '__asterisk__');

        if (! $hasAsterisk && ! str_contains($keys, '\\.')) {
            return $rules;
        }

        $search = $hasAsterisk ? ['\\.', AsteriskPlaceholder::value()] : ['\\.'];
        $replace = $hasAsterisk ? ['.', '*'] : ['.'];

        foreach ($rules as $field => $rule) {
            $decoded = str_replace($search, $replace, (string) $field);

            if ($decoded !== (string) $field) {
                unset($rules[$field]);
                $rules[$decoded] ??= $rule;
            }
        }

        return $rules;
    }

    /**
     * The data keys of a rule key: the parts between the dots that are not
     * escaped, with each `\.` decoded to a dot.
     *
     * @return list<string>
     */
    public static function segments(string $ruleKey): array
    {
        if (! str_contains($ruleKey, '\\')) {
            return explode('.', $ruleKey);
        }

        return array_map(static fn (string $segment): string => str_replace("\0", '.', $segment), explode('.', str_replace('\\.', "\0", $ruleKey)));
    }

    /**
     * Whether Laravel can read one of the paths, made from the keys of the
     * data, as another field. A data key that ends in a backslash gives `a\.b`
     * for its field `b`, which Laravel reads as the one key `a.b`. True also
     * when such a key is elsewhere in the data.
     *
     * @param  list<string>  $paths
     * @param  array<array-key, mixed>  $data
     */
    public static function canBeMisread(array $paths, array $data): bool
    {
        // A dot in a data key gives a `\.` too.
        return str_contains(implode("\n", $paths), '\\.') && self::hasKeyEndingInBackslash($data);
    }

    /** @param  array<array-key, mixed>  $data */
    private static function hasKeyEndingInBackslash(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (\is_string($key) && str_ends_with($key, '\\')) {
                return true;
            }

            if (\is_array($value) && self::hasKeyEndingInBackslash($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The keys of an attribute of Laravel's validator in an ExcludedFieldTree.
     * The attribute holds a dot or an asterisk in a data key as a placeholder.
     *
     * @return non-empty-list<string>
     */
    public static function treeKeys(string $attribute): array
    {
        $keys = array_map(static fn (string $key): string => $key === '*' ? ExcludedFieldTree::EVERY_KEY : $key, explode('.', $attribute));

        if (! str_contains($attribute, '__dot__') && ! str_contains($attribute, '__asterisk__')) {
            return $keys;
        }

        $asterisk = AsteriskPlaceholder::value();
        $dot = str_replace('__asterisk__', '__dot__', $asterisk);

        return str_replace([$dot, $asterisk], ['.', '*'], $keys);
    }
}
