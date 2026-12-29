<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Rules\Concerns;

use Illuminate\Validation\InvokableValidationRule;
use Illuminate\Validation\Validator;
use ReflectionMethod;
use WeakMap;

/**
 * Laravel stores a dot or an asterisk in a data key as a placeholder, but
 * gives a rule object the name with the placeholders decoded. Only the stored
 * attribute finds the value of `items.a.b.price` below the data key `a.b`.
 *
 * @internal
 */
final class StoredAttributes
{
    /** @var WeakMap<Validator, array{rules: array<array-key, mixed>, stored: array<string, list<string>>}>|null */
    private static ?WeakMap $cache = null;

    /**
     * The attributes that hold this rule object and have this name. That is
     * more than one when the data has the key `a.b` and the key `a` with a `b`.
     *
     * @return non-empty-list<string>
     */
    public static function of(Validator $validator, string $name, object $rule): array
    {
        $rules = $validator->getRules();
        $stored = self::storedByName($validator, $rules)[$name] ?? [];

        if ($stored === []) {
            return [$name];
        }

        if (isset($rules[$name])) {
            $stored[] = $name;
        }

        $own = array_values(array_filter($stored, static fn (string $attribute): bool => self::holds((array) $rules[$attribute], $rule)));

        return $own === [] ? $stored : $own;
    }

    /** Decodes the placeholders that this validator put in the text. */
    public static function decode(Validator $validator, string $text): string
    {
        /** @var string $decoded */
        $decoded = (new ReflectionMethod($validator, 'replacePlaceholderInString'))->invoke($validator, $text);

        return $decoded;
    }

    /**
     * @param  array<array-key, mixed>  $rules
     * @return array<string, list<string>>
     */
    private static function storedByName(Validator $validator, array $rules): array
    {
        self::$cache ??= new WeakMap();

        // The rules change with setData() and when a field is excluded.
        if (isset(self::$cache[$validator]) && self::$cache[$validator]['rules'] === $rules) {
            return self::$cache[$validator]['stored'];
        }

        $stored = [];
        $attributes = implode("\n", array_keys($rules));

        if (self::decode($validator, $attributes) !== $attributes) {
            foreach (array_keys($rules) as $attribute) {
                $name = self::decode($validator, (string) $attribute);

                if ($name !== (string) $attribute) {
                    $stored[$name][] = (string) $attribute;
                }
            }
        }

        self::$cache[$validator] = ['rules' => $rules, 'stored' => $stored];

        return $stored;
    }

    /** @param  array<array-key, mixed>  $rules */
    private static function holds(array $rules, object $rule): bool
    {
        foreach ($rules as $candidate) {
            if ($candidate === $rule || ($candidate instanceof InvokableValidationRule && $candidate->invokable() === $rule)) {
                return true;
            }
        }

        return false;
    }
}
