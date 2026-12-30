<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Str;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\NestedRules;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;

/**
 * Finds an exclude rule in any form that Laravel reads.
 *
 * @internal Implementation detail of the exclude pre-evaluation and of the validated data.
 */
final class ExcludeRuleFinder
{
    /**
     * Can a rule exclude its attribute?
     *
     * @param  array<array-key, mixed>  $rules
     */
    public static function canExclude(array $rules): bool
    {
        foreach ($rules as $rule) {
            foreach (self::ruleParts($rule) as $part) {
                if (self::mayExclude($part)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A conditional or nested rule can add an exclude rule only at validation time. */
    private static function mayExclude(mixed $part): bool
    {
        if ($part instanceof ExcludeIf || $part instanceof ExcludeUnless || $part instanceof ConditionalRules || $part instanceof NestedRules) {
            return true;
        }

        // Laravel reads `exclude_if`, `excludeIf` and `ExcludeIf` as one rule.
        return \is_string($part) && str_starts_with(Str::studly(explode(':', $part, 2)[0]), 'Exclude');
    }

    /** @return list<mixed> */
    private static function ruleParts(mixed $rule): array
    {
        if (\is_string($rule)) {
            return explode('|', $rule);
        }

        if (! \is_array($rule)) {
            return [$rule];
        }

        // A tuple such as ['exclude_unless', 'items.*.type', 'box'] names its rule first.
        return array_map(
            static fn (mixed $part): mixed => \is_array($part) && \is_string($part[0] ?? null) ? $part[0] : $part,
            array_values($rule),
        );
    }
}
