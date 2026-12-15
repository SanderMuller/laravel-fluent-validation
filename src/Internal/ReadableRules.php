<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rules\ArrayRule;
use Illuminate\Validation\Rules\Date;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\StringRule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationRuleParser;
use Stringable;

/**
 * Writes the rule objects that Laravel reads as plain rules in their plain
 * form: `Rule::requiredWith('flag')` as `['required_with', 'flag']`,
 * `Rule::numeric()->same('flag')` as `numeric` and `same:flag`, and
 * `Rule::when()` as the rules its condition gives for the data. The per-item
 * engine looks for field names and rule names in plain rules only.
 *
 * Other objects stay: Laravel runs them as they are, or makes a string of
 * them that names no field, such as `in` and `Rule::requiredIf()`.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class ReadableRules
{
    /**
     * @param  array<string, mixed>  $compiledRules
     * @param  array<string, mixed>  $data  the data under validation: Laravel gives a condition all of it
     * @param  bool  $readsCustomObjects  false when Laravel still reads the rules: an object of the application can give other rules the second time
     * @return array<string, mixed>
     */
    public static function of(array $compiledRules, array $data, bool $readsCustomObjects = true): array
    {
        foreach ($compiledRules as $field => $rule) {
            // Most rules hold no object, so their list stays as it is.
            if (is_array($rule) ? array_filter($rule, is_object(...)) !== [] : ! is_string($rule)) {
                $compiledRules[$field] = self::plain(self::resolveConditions($rule, $data), $readsCustomObjects);
            }
        }

        return $compiledRules;
    }

    /**
     * Only `Rule::when()` as the rules its condition gives.
     *
     * @param  array<string, mixed>  $compiledRules
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withoutConditions(array $compiledRules, array $data): array
    {
        return array_map(static fn (mixed $rule): mixed => self::resolveConditions($rule, $data), $compiledRules);
    }

    /** @param  array<string, mixed>  $data */
    private static function resolveConditions(mixed $rule, array $data): mixed
    {
        foreach (is_array($rule) ? $rule : [$rule] as $part) {
            if ($part instanceof ConditionalRules) {
                return ValidationRuleParser::filterConditionalRules([$rule], $data)[0];
            }
        }

        return $rule;
    }

    private static function plain(mixed $rule, bool $readsCustomObjects): mixed
    {
        if (! is_array($rule)) {
            $parts = self::parts($rule, $readsCustomObjects);

            return $parts === [$rule] ? $rule : $parts;
        }

        $plain = [];

        foreach ($rule as $part) {
            array_push($plain, ...self::parts($part, $readsCustomObjects));
        }

        return $plain;
    }

    /**
     * The rules in one part of a rule list, as Laravel's rule parser reads them.
     *
     * @return list<mixed>
     */
    private static function parts(mixed $part, bool $readsCustomObjects): array
    {
        if (! $readsCustomObjects && is_object($part) && self::isCustom($part)) {
            return [$part];
        }

        return match (true) {
            $part instanceof ParameterizedRule => [$part->toArray()],
            $part instanceof ArrayRule, $part instanceof Date, $part instanceof Numeric, $part instanceof StringRule => explode('|', (string) $part),
            $part instanceof Stringable && self::isReadAsString($part) => [(string) $part],
            default => [$part],
        };
    }

    /** The name of an anonymous class starts with the name of its parent or interface. */
    private static function isCustom(object $part): bool
    {
        return ! str_starts_with($part::class, 'Illuminate\\Validation\\') || str_contains($part::class, '@anonymous');
    }

    /**
     * Does Laravel make a string of the application's own object? Not of one
     * that it runs: a `ValidationRule`, or an older rule class, which has a
     * passes() or an __invoke() method.
     */
    private static function isReadAsString(Stringable $part): bool
    {
        return self::isCustom($part)
            && ! $part instanceof ValidationRule
            && ! $part instanceof CompilableRules
            && ! $part instanceof Exists
            && ! $part instanceof Unique
            && ! method_exists($part, 'passes')
            && ! method_exists($part, '__invoke');
    }
}
