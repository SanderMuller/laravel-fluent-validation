<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Puts RuleSet's validated data in the key order of Laravel's validated(),
 * except for the items of a list, which can keep the order of the input, see
 * {@see RuleOrderTouches::moveItems()}.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class ValidatedKeyOrder
{
    /** The most plans {@see self::$plans} keeps. */
    private const PLANS_CACHE_SIZE = 64;

    /** @var array<string, RuleOrderPlan> */
    private static array $plans = [];

    /**
     * @param  array<array-key, mixed>  $validated
     * @param  array<array-key, mixed>  $compiledRules  the rules before the wildcard expansion, in rule order
     * @param  bool  $dropsUnknownFields  whether RuleSet leaves out the keys no rule validates, whatever the factory does
     * @return array<array-key, mixed>
     */
    public static function of(array $validated, array $compiledRules, bool $dropsUnknownFields): array
    {
        $excludesUnvalidated = $dropsUnknownFields || NativeValidatedData::factoryExcludesUnvalidatedKeys();
        $signature = self::signature($compiledRules, $excludesUnvalidated);

        if ($signature === null) {
            return $validated;
        }

        if (! isset(self::$plans[$signature]) && \count(self::$plans) >= self::PLANS_CACHE_SIZE) {
            self::$plans = [];
        }

        return RuleOrderedData::withPlan($validated, self::$plans[$signature] ??= RuleOrderedData::planFor($compiledRules, $excludesUnvalidated), keepsItems: true);
    }

    /**
     * What decides the order: each rule key and its string rules. Null for a
     * rule key with an escaped dot or a partial wildcard, which RuleOrderedData
     * does not read.
     *
     * @param  array<array-key, mixed>  $compiledRules
     */
    private static function signature(array $compiledRules, bool $excludesUnvalidated): ?string
    {
        $signature = $excludesUnvalidated ? '1' : '0';

        foreach ($compiledRules as $key => $rules) {
            if (str_contains((string) $key, '\\') || PartialWildcards::isIn((string) $key)) {
                return null;
            }

            $strings = \is_array($rules) ? array_filter($rules, is_string(...)) : (\is_string($rules) ? [$rules] : []);
            $signature .= "\0" . $key . "\1" . implode('|', $strings);
        }

        return $signature;
    }
}
