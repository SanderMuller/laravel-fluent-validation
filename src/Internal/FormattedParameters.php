<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Laravel gives each parameter of a dependent rule on a wildcard attribute to
 * vsprintf(), with a `%s` for each `*` and the wildcard keys of the attribute.
 * For a field such as `items.*.type` that only fills in the keys. In a value
 * it also replaces a `*`, and in any parameter a `%` starts a format: `50%%`
 * becomes `50%`, and `50%` throws. Only Laravel runs a rule with such a
 * parameter, because it throws when it reaches the rule, and not before.
 *
 * @internal
 */
final class FormattedParameters
{
    /**
     * @param  array<array-key, mixed>  $values  the parameters that name no field
     * @param  list<string>  $fields  the parameters that name a field
     */
    public static function exist(array $values, array $fields = []): bool
    {
        foreach ($values as $value) {
            if (\is_string($value) && strpbrk($value, '*%') !== false) {
                return true;
            }
        }

        foreach ($fields as $field) {
            if (str_contains($field, '%')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether only Laravel reads the parameters of a `unique` rule as it does:
     * it also replaces `[id]` with the value of the top-level field `id`.
     *
     * @param  array<array-key, mixed>  $parameters
     */
    public static function existInUnique(array $parameters): bool
    {
        foreach ($parameters as $parameter) {
            if (\is_string($parameter) && str_contains($parameter, '[')) {
                return true;
            }
        }

        return self::exist($parameters);
    }
}
