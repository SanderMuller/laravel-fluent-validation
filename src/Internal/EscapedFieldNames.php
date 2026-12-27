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
     * The data keys of an attribute of Laravel's validator, which holds a dot
     * or an asterisk in a data key as a placeholder.
     *
     * @return non-empty-list<string>
     */
    public static function dataKeys(string $attribute): array
    {
        $keys = explode('.', $attribute);

        if (! str_contains($attribute, '__dot__') && ! str_contains($attribute, '__asterisk__')) {
            return $keys;
        }

        $asterisk = AsteriskPlaceholder::value();
        $dot = str_replace('__asterisk__', '__dot__', $asterisk);

        return array_map(static fn (string $key): string => str_replace([$dot, $asterisk], ['.', '*'], $key), $keys);
    }
}
