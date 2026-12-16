<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Support\Str;
use ValueError;

/**
 * Replaces each `*` in the parameters of a dependent rule with the wildcard
 * keys of the attribute, so `exclude_if:items.*.type,a` on `items.1.size`
 * becomes `exclude_if:items.1.type,a`. Laravel does this itself only when the
 * validator knows the wildcard pattern of the attribute, and a validator that
 * `Validator::make()` builds from the output of `RuleSet::prepare()` does not.
 *
 * Mirrors `Validator::getExplicitKeys()` and `replaceAsterisksInParameters()`:
 * the first pattern that lists the attribute gives the keys, and every
 * parameter starts again at the first key.
 *
 * @internal
 */
final class DependentParameterKeys
{
    /** With fewer attributes, a template costs more than it saves. */
    private const ATTRIBUTES_FOR_TEMPLATE = 4;

    /** @var array<string, int>|null the dependent rules of Laravel, by studly name */
    private ?array $dependentRules = null;

    /** @param  array<string, mixed>  $data */
    private function __construct(private readonly array $data) {}

    /**
     * @param  array<string, mixed>  $rules  compiled rules, keyed by expanded attribute
     * @param  array<string, list<string>>  $implicitAttributes  wildcard pattern => expanded attributes
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function resolve(array $rules, array $implicitAttributes, array $data): array
    {
        $resolver = new self($data);
        $resolved = [];

        foreach ($implicitAttributes as $pattern => $attributes) {
            // A key may hold an escaped dot (`\.`), as WildcardExpander writes it.
            $regex = '/^' . str_replace('\*', '((?:[^.\\\\]|\\\\.)*)', preg_quote($pattern, '/')) . '/';
            $keyCount = count($attributes) < self::ATTRIBUTES_FOR_TEMPLATE ? null : substr_count($pattern, '*');
            $source = null;
            $keyedRule = null;

            foreach ($attributes as $attribute) {
                if (isset($resolved[$attribute]) || ! isset($rules[$attribute])) {
                    continue;
                }

                $resolved[$attribute] = true;

                // The attributes of a pattern have the same rule, unless another rule key names one of them too.
                if ($rules[$attribute] !== $source) {
                    $source = $rules[$attribute];
                    $keyedRule = $resolver->keyedRule($attribute, $source, $keyCount);
                }

                if ($keyedRule instanceof Closure && preg_match($regex, $attribute, $keys) === 1) {
                    $rules[$attribute] = $keyedRule(array_values(array_slice($keys, 1))) ?? $source;
                }
            }
        }

        return $rules;
    }

    /**
     * Gives the rule for the wildcard keys of an attribute, or null when they
     * do not change it. Null when no keys change the rule.
     *
     * @param  int|null  $keyCount  the number of keys, to make a template
     * @return (Closure(list<string>): mixed)|null
     */
    private function keyedRule(string $attribute, mixed $rule, ?int $keyCount): ?Closure
    {
        if (is_string($rule) && strpbrk($rule, '*%') === false) {
            return null;
        }

        // A rule object can hold the wildcard too, such as Rule::requiredWith('items.*.type').
        $plain = ReadableRules::of([$attribute => $rule], $this->data)[$attribute];
        $resolve = $this->resolver($plain);

        return $keyCount === null ? $resolve : DependentRuleTemplate::make($plain, $resolve, $keyCount);
    }

    /** @return Closure(list<string>): mixed */
    private function resolver(mixed $rule): Closure
    {
        return function (array $keys) use ($rule): mixed {
            $resolved = $this->resolveRule($rule, $keys);

            return $resolved === $rule ? null : $resolved;
        };
    }

    /** @param  list<string>  $keys */
    private function resolveRule(mixed $rule, array $keys): mixed
    {
        if (is_string($rule)) {
            if (strpbrk($rule, '*%') === false) {
                return $rule;
            }

            $parts = array_map(fn (string $part): string => $this->resolveString($part, $keys), explode('|', $rule));

            // Laravel splits a rule string on `|` again, so a key with a pipe needs the list form.
            return str_contains(implode('', $keys), '|') ? $parts : implode('|', $parts);
        }

        if (! is_array($rule)) {
            return $rule;
        }

        foreach ($rule as $index => $part) {
            if (is_string($part)) {
                $rule[$index] = $this->resolveString($part, $keys);
            } elseif (is_array($part) && isset($part[0]) && is_string($part[0]) && $this->isDependent($part[0])) {
                // ['exclude_if', 'items.*.type', 'a'] => ['exclude_if', 'items.1.type', 'a']
                $rule[$index] = $this->formatAll($part, $keys);
            }
        }

        return $rule;
    }

    /**
     * One rule in string form, such as `exclude_if:items.*.type,a`.
     *
     * @param  list<string>  $keys
     */
    private function resolveString(string $rule, array $keys): string
    {
        $pieces = explode(':', $rule, 2);

        if (! isset($pieces[1]) || strpbrk($pieces[1], '*%') === false || ! $this->isDependent($pieces[0])) {
            return $rule;
        }

        $parameters = array_map(static fn (?string $parameter): string => self::quote(self::format($parameter ?? '', $keys)), $this->parameters($pieces[1]));

        return $pieces[0] . ':' . implode(',', $parameters);
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     * @param  list<string>  $keys
     * @return array<array-key, mixed>
     */
    private function formatAll(array $parameters, array $keys): array
    {
        // A loop, because a callback for each parameter costs more.
        foreach ($parameters as $index => $parameter) {
            if (is_string($parameter) && strpbrk($parameter, '*%') !== false) {
                $parameters[$index] = self::format($parameter, $keys);
            }
        }

        return $parameters;
    }

    private function isDependent(string $rule): bool
    {
        $this->dependentRules ??= array_flip(WildcardReferenceRewriter::dependentRules());

        return isset($this->dependentRules[Str::studly(trim($rule))]);
    }

    /**
     * The same as Laravel's str_getcsv(); explode() is faster when nothing is quoted.
     *
     * @return list<string|null>
     */
    private function parameters(string $parameters): array
    {
        return str_contains($parameters, '"') ? str_getcsv($parameters, escape: '\\') : explode(',', $parameters);
    }

    /**
     * Laravel reads the parameters with str_getcsv(), so a key with a comma or
     * a quote needs quotes to stay one parameter.
     */
    private static function quote(string $parameter): string
    {
        return strpbrk($parameter, ',"') === false ? $parameter : '"' . str_replace('"', '""', $parameter) . '"';
    }

    /**
     * Laravel throws for a `%` that is no format, but only when it runs the
     * rule. Here the rule may never run, so the `%` stays.
     *
     * @param  list<string>  $keys
     */
    private static function format(string $parameter, array $keys): string
    {
        if (! str_contains($parameter, '%')) {
            return self::replaceAsterisks($parameter, $keys);
        }

        try {
            return vsprintf(str_replace('*', '%s', $parameter), $keys);
        } catch (ValueError) {
            return self::replaceAsterisks($parameter, $keys);
        }
    }

    /**
     * Laravel uses vsprintf(), which also reads a `%` in the parameter. This
     * replaces only the `*` characters, and leaves any `*` without a key.
     *
     * @param  list<string>  $keys
     */
    public static function replaceAsterisks(string $parameter, array $keys): string
    {
        $offset = 0;

        foreach ($keys as $key) {
            $position = strpos($parameter, '*', $offset);

            if ($position === false) {
                break;
            }

            $parameter = substr_replace($parameter, $key, $position, 1);
            $offset = $position + strlen($key);
        }

        return $parameter;
    }
}
