<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

/**
 * A quick test before the exact one of {@see OutsideItemReferences}. It
 * settles most groups, because their rules name a field of the item by its
 * wildcard path, such as `items.*.type`, or name no field.
 *
 * @internal Implementation detail of `OutsideItemReferences`.
 */
final class OwnItemReferences
{
    /** @var array<string, string> the studly name per rule name, because the same few names come back for each field */
    private static array $studlyNames = [];

    /**
     * Does each rule name no field, or one field by the wildcard path of the
     * item, with a rule key of its own? False also when only the exact test
     * can tell: for a date rule whose field may read as a date, a rule with
     * more fields, and a rule object without a rule list.
     *
     * @param  array<string, mixed>  $groupRules  the group's rules before the per-item rewrite
     * @param  array<string, int>  $fieldRules  studly names of the rules whose parameters name fields
     */
    public static function only(array $groupRules, string $prefix, array $fieldRules): bool
    {
        foreach ($groupRules as $key => $rule) {
            if (! \is_array($rule) && ! \is_string($rule)) {
                return false;
            }

            foreach (\is_array($rule) ? $rule : explode('|', $rule) as $part) {
                // A rule without parameters names no field.
                if ((\is_string($part) ? str_contains($part, ':') : \is_array($part) || $part instanceof Unique) && ! self::staysInItem($part, $prefix, $fieldRules, $groupRules, (string) $key)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Does a field have more wildcards than the rule key that names it, both
     * relative to the item? Laravel then has too few keys for the wildcards,
     * and throws when it runs the rule.
     */
    public static function hasMoreWildcards(string $field, string $ruleKey): bool
    {
        // The rule key `*` is the item itself.
        return substr_count($field, '*') > ($ruleKey === '*' ? 0 : substr_count($ruleKey, '*'));
    }

    /**
     * @param  string|array<array-key, mixed>|Unique  $part  a rule with parameters, as a string, a tuple or an object
     * @param  array<string, int>  $fieldRules
     * @param  array<string, mixed>  $groupRules
     */
    private static function staysInItem(string|array|Unique $part, string $prefix, array $fieldRules, array $groupRules, string $ruleKey): bool
    {
        if ($part instanceof Unique) {
            return ! FormattedParameters::existInUnique([(string) $part]);
        }

        [$name, $field] = \is_string($part) ? explode(':', $part, 2) : [$part[0] ?? null, $part[1] ?? null];

        if (! \is_string($name)) {
            return false;
        }

        $name = self::$studlyNames[$name] ??= Str::studly(trim($name));

        if (! isset($fieldRules[$name])) {
            return $name !== 'InArray' && ($name !== 'Unique' || ! FormattedParameters::existInUnique((array) $part));
        }

        $isDateRule = isset(OutsideItemReferences::DATE_RULES[$name]);

        if (! \is_string($field)) {
            return false;
        }

        if (! str_starts_with($field, $prefix)) {
            // A plain date such as `after:2025-01-01` names no field.
            return $isDateRule && \is_string($part) && preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d)\z/', $field) === 1;
        }

        $start = \strlen($prefix);
        $itemField = substr($field, $start, \is_string($part) ? strcspn($field, ',', $start) : null);

        return isset($groupRules[$itemField])
            && (! $isDateRule || ! DateLikePaths::mayParse($prefix, $itemField))
            && ! OutsideItemReferences::becomesNumber($name, $itemField)
            && (! str_contains($itemField, '*') || ! self::hasMoreWildcards($itemField, $ruleKey))
            && ! self::isFormatted($part, $field, $itemField, $start)
            && (isset(WildcardReferenceRewriter::VALUE_CONDITIONALS[$name])
                || (\is_string($part) ? ! str_contains($field, ',') : \count($part) === 2));
    }

    /**
     * @param  string|array<array-key, mixed>  $part
     * @param  string  $field  with the values after it, when the part is a string
     */
    private static function isFormatted(string|array $part, string $field, string $itemField, int $start): bool
    {
        if (\is_array($part)) {
            return FormattedParameters::exist(\array_slice($part, 2), [$itemField]);
        }

        // One call settles most strings.
        return strpbrk(substr($field, $start), '*%') !== false
            && FormattedParameters::exist([substr($field, $start + \strlen($itemField))], [$itemField]);
    }
}
