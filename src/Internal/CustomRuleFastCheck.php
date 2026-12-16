<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\Rules\Enum;
use SanderMuller\FluentValidation\FastCheckCompiler;

/**
 * Fast-checks a flat field whose rule list mixes fast-checkable strings with
 * plain `ValidationRule` objects, such as `['required', 'string', new
 * MinWords(100)]`. The check calls the `validate()` of each such object as
 * Laravel's InvokableValidationRule does, and only when Laravel would run
 * it: the field is present, not a blank string, and not null under
 * `nullable`.
 *
 * An item that fails goes to Laravel for its messages, so an object rule
 * runs twice for that item.
 *
 * Objects that read the validator or its data (`DataAwareRule`,
 * `ValidatorAwareRule`) and implicit rules (an `implicit` property, as
 * InvokableValidationRule::make() reads it) stay with Laravel.
 *
 * Laravel's own `Enum` rule is the exception: it is fast-checked through
 * its `passes()`. It is validator-aware only for its message, and a failed
 * item gets that from Laravel. A subclass can read the validator, so it
 * stays with Laravel.
 *
 * @internal Implementation detail of `ItemRuleCompiler::buildFastChecks` and `OptimizedValidator::buildFastChecks`.
 */
final class CustomRuleFastCheck
{
    /**
     * @param  array<string, mixed>  $rules
     * @param  ItemPath|null  $path  the path of the item that the rules validate, null for top-level fields
     * @return array{0: array<string, Closure(array<string, mixed>): bool>, 1: array<string, mixed>} checks keyed by field, then the other rules
     */
    public static function split(array $rules, ?ItemPath $path = null): array
    {
        $checks = [];

        foreach ($rules as $field => $rule) {
            $check = is_array($rule) ? self::build((string) $field, $rule, $path) : null;

            if ($check instanceof Closure) {
                $checks[$field] = $check;
                unset($rules[$field]);
            }
        }

        return [$checks, $rules];
    }

    /**
     * A check of one value for a rule list of strings and Laravel's own
     * `Enum` rule, such as `['required', 'string', new Enum(Status::class)]`,
     * for the fast checks of the optimized validator. The check gets the
     * value without its key. It takes only a list with `required`, so a
     * missing field and null both fail it and go to Laravel.
     *
     * @return (Closure(mixed): bool)|null
     */
    public static function enumValueCheck(mixed $rule): ?Closure
    {
        if (! is_array($rule) || ! in_array('required', $rule, true)) {
            return null;
        }

        $strings = [];
        $enums = [];

        foreach ($rule as $part) {
            if (is_string($part) && ! str_contains($part, '|')) {
                $strings[] = $part;
            } elseif (self::isLaravelEnumRule($part)) {
                $enums[] = $part;
            } else {
                return null;
            }
        }

        $valueCheck = FastCheckCompiler::compile(implode('|', $strings));

        if (! $valueCheck instanceof Closure) {
            return null;
        }

        return static function (mixed $value) use ($valueCheck, $enums): bool {
            if (! $valueCheck($value)) {
                return false;
            }

            foreach ($enums as $enum) {
                if (! $enum->passes('', $value)) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * @param  array<int|string, mixed>  $rule
     * @return (Closure(array<string, mixed>): bool)|null
     */
    private static function build(string $field, array $rule, ?ItemPath $path): ?Closure
    {
        if (str_contains($field, '.') || str_contains($field, '*')) {
            return null;
        }

        $parts = self::partition($rule);

        if ($parts === null) {
            return null;
        }

        [$strings, $objects] = $parts;
        $valueCheck = $strings === [] ? static fn (mixed $value): bool => true : FastCheckCompiler::compile(implode('|', $strings));

        if ($objects === [] || ! $valueCheck instanceof Closure) {
            return null;
        }

        return self::check($field, $valueCheck, $objects, in_array('nullable', $strings, true), $path);
    }

    /**
     * @param  Closure(mixed): bool  $valueCheck
     * @param  list<ValidationRule|Enum>  $objects
     * @return Closure(array<string, mixed>): bool
     */
    private static function check(string $field, Closure $valueCheck, array $objects, bool $nullable, ?ItemPath $path): Closure
    {
        return static function (array $data) use ($field, $valueCheck, $objects, $nullable, $path): bool {
            $value = $data[$field] ?? null;

            if (! $valueCheck($value)) {
                return false;
            }

            // Laravel's isValidatable() for a non-implicit rule.
            if (! array_key_exists($field, $data) || (is_string($value) && trim($value) === '') || ($value === null && $nullable)) {
                return true;
            }

            foreach ($objects as $object) {
                // Laravel's enum rule does not read the attribute, so it needs no path.
                $passes = $object instanceof Enum
                    ? $object->passes($field, $value)
                    : self::passes($object, $path instanceof ItemPath ? $path->of($field) : $field, $value);

                if (! $passes) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * @param  array<int|string, mixed>  $rule
     * @return array{0: list<string>, 1: list<ValidationRule|Enum>}|null strings and objects, or null for any other part
     */
    private static function partition(array $rule): ?array
    {
        $strings = [];
        $objects = [];

        foreach ($rule as $part) {
            if (is_string($part) && ! str_contains($part, '|')) {
                $strings[] = $part;
            } elseif (self::isPlainRule($part) || self::isLaravelEnumRule($part)) {
                $objects[] = $part;
            } else {
                return null;
            }
        }

        return [$strings, $objects];
    }

    /**
     * @phpstan-assert-if-true ValidationRule $rule
     */
    private static function isPlainRule(mixed $rule): bool
    {
        return $rule instanceof ValidationRule
            && ! $rule instanceof DataAwareRule
            && ! $rule instanceof ValidatorAwareRule
            && (! property_exists($rule, 'implicit') || $rule->implicit === false);
    }

    /**
     * @phpstan-assert-if-true Enum $rule
     */
    private static function isLaravelEnumRule(mixed $rule): bool
    {
        return $rule instanceof Enum && $rule::class === Enum::class;
    }

    private static function passes(ValidationRule $rule, string $attribute, mixed $value): bool
    {
        $failed = false;

        $rule->validate($attribute, $value, static function (string $attribute, ?string $message = null) use (&$failed): PotentiallyTranslatedString {
            $failed = true;

            return new PotentiallyTranslatedString($message ?? $attribute, Container::getInstance()->make(Translator::class));
        });

        return ! $failed;
    }
}
