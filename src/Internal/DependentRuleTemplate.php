<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;

/**
 * A rule with a mark at each place of a wildcard key, so that the rule of an
 * attribute needs only a replacement of the marks.
 *
 * @internal Implementation detail of `DependentParameterKeys`.
 */
final readonly class DependentRuleTemplate
{
    /**
     * A closure that gives the rule for the wildcard keys of an attribute.
     * Null when the template shows that no keys change the rule.
     *
     * @param  Closure(list<string>): mixed  $resolve  the same, without a template
     * @return (Closure(list<string>): mixed)|null
     */
    public static function make(mixed $rule, Closure $resolve, int $keyCount): ?Closure
    {
        if (self::holdsFormat($rule)) {
            return $resolve;
        }

        $marks = array_map(static fn (int $key): string => "\0{$key}\0", range(1, $keyCount));
        $template = $resolve($marks);

        if ($template === null) {
            return null;
        }

        $fill = \is_array($template) ? self::filledList($template, $marks) : self::filledString($template, $marks);

        // A comma or a quote in a key needs quotes, a pipe needs a list, and a NUL can look like a mark.
        return static fn (array $keys): mixed => strpbrk(implode('', $keys), "\0,\"|") === false ? $fill($keys) : $resolve($keys);
    }

    /**
     * @param  list<string>  $marks
     * @return Closure(list<string>): mixed
     */
    private static function filledString(mixed $template, array $marks): Closure
    {
        return static fn (array $keys): mixed => \is_string($template) ? str_replace($marks, $keys, $template) : $template;
    }

    /** Can a string in the rule be a `%` format, or hold the character of the marks? */
    private static function holdsFormat(mixed $rule): bool
    {
        foreach (\is_array($rule) ? $rule : [$rule] as $part) {
            if (\is_array($part) ? self::holdsFormat($part) : \is_string($part) && strpbrk($part, "%\0") !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $template
     * @param  list<string>  $marks
     * @return Closure(list<string>): array<array-key, mixed>
     */
    private static function filledList(array $template, array $marks): Closure
    {
        $strings = self::withMark($template);
        $tuples = [];

        foreach (array_filter($template, is_array(...)) as $index => $tuple) {
            $parameters = self::withMark($tuple);

            if ($parameters !== []) {
                $tuples[$index] = [$tuple, $parameters];
            }
        }

        return static function (array $keys) use ($template, $marks, $strings, $tuples): array {
            foreach ($strings as $index => $string) {
                $template[$index] = str_replace($marks, $keys, $string);
            }

            foreach ($tuples as $index => [$tuple, $parameters]) {
                $template[$index] = array_replace($tuple, str_replace($marks, $keys, $parameters));
            }

            return $template;
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, string>
     */
    private static function withMark(array $values): array
    {
        return array_filter($values, static fn (mixed $value): bool => \is_string($value) && str_contains($value, "\0"));
    }
}
