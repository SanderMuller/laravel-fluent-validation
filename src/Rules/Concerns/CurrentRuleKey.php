<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Rules\Concerns;

use Illuminate\Validation\InvokableValidationRule;
use Illuminate\Validation\Validator;
use ReflectionProperty;
use WeakMap;

/**
 * Finds the rule key that a validator runs now. The attribute name does not
 * tell it, because two data keys can give the same name.
 *
 * @internal Collaborator of {@see SelfValidates}.
 */
final class CurrentRuleKey
{
    /** @var WeakMap<Validator, array<string, list<string>>>|null */
    private static ?WeakMap $encodedKeys = null;

    /**
     * The rule key that gives this attribute name and holds the wrapper that
     * the validator runs now. Laravel makes a wrapper for each key, and only
     * shares one between keys after `sometimes()` or `appendRules()`. Null when
     * the validator runs another rule, as when a custom rule calls this one.
     *
     * @param  string  $hash  the placeholder hash of Laravel's validator
     */
    public static function find(Validator $validator, object $rule, string $attribute, string $hash): ?string
    {
        $current = (new ReflectionProperty(Validator::class, 'currentRule'))->getValue($validator);

        if (! $current instanceof InvokableValidationRule || $current->invokable() !== $rule) {
            return null;
        }

        /** @var array<array-key, list<mixed>> $rules */
        $rules = $validator->getRules();
        self::$encodedKeys ??= new WeakMap();

        return self::holding($current, [$attribute], $rules)
            ?? self::holding($current, self::$encodedKeys[$validator][$attribute] ?? [], $rules)
            // There is no map yet, or the rules changed since.
            ?? self::holding($current, (self::$encodedKeys[$validator] = self::encodedKeys($rules, $hash))[$attribute] ?? [], $rules);
    }

    /**
     * @param  list<string>  $keys
     * @param  array<array-key, list<mixed>>  $rules
     */
    private static function holding(InvokableValidationRule $current, array $keys, array $rules): ?string
    {
        foreach ($keys as $key) {
            if (\in_array($current, $rules[$key] ?? [], true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The rule keys with a placeholder, by the attribute name that they give.
     *
     * @param  array<array-key, list<mixed>>  $rules
     * @return array<string, list<string>>
     */
    private static function encodedKeys(array $rules, string $hash): array
    {
        $keys = [];

        foreach (array_keys($rules) as $key) {
            if (\is_string($key) && str_contains($key, $hash)) {
                $keys[str_replace(['__dot__' . $hash, '__asterisk__' . $hash], ['.', '*'], $key)][] = $key;
            }
        }

        return $keys;
    }
}
