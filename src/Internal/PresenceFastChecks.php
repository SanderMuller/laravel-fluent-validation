<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Validation\Rules\Unique;
use SanderMuller\FluentValidation\PrecomputedPresenceVerifier;

/**
 * Passes an item whose `exists` and `unique` rules are the only ones without
 * a fast check, when the batched query has the answer for each value. Laravel
 * validates every other item, and gives the errors.
 *
 * @internal Implementation detail of `ItemValidator`.
 *
 * @phpstan-import-type RuleMeta from DatabaseRuleMeta
 */
final class PresenceFastChecks
{
    /** @var array<string, (Closure(array<array-key, mixed>): bool)|null> per set of reduced rules */
    private array $checks = [];

    public function __construct(
        private readonly ItemRuleCompiler $compiler,
        private readonly PrecomputedPresenceVerifier $verifier,
    ) {}

    /**
     * Whether the item passes its slow rules. False can also mean that
     * Laravel has to tell.
     *
     * @param  string  $key  the same for the items with the same rules
     * @param  array<string, mixed>  $slowRules
     * @param  array<string, mixed>  $rules  all rules of the item
     * @param  array<array-key, mixed>  $itemData
     */
    public function pass(string $key, array $slowRules, array $rules, array $itemData): bool
    {
        if (! \array_key_exists($key, $this->checks)) {
            $this->checks[$key] = $this->check($slowRules, $rules);
        }

        $check = $this->checks[$key];

        return $check instanceof Closure && $check($itemData);
    }

    /**
     * @param  array<string, mixed>  $slowRules
     * @param  array<string, mixed>  $rules
     * @return (Closure(array<array-key, mixed>): bool)|null
     */
    private function check(array $slowRules, array $rules): ?Closure
    {
        $checks = [];

        foreach ($slowRules as $field => $rule) {
            [$databaseRules, $otherRules] = AttributeDatabaseRules::split($rule);
            $otherRules = PlainRuleJoiner::join($otherRules);

            if ($otherRules === null) {
                return null;
            }

            $slowRules[$field] = $otherRules;
            $isNullable = \in_array('nullable', explode('|', $otherRules), true);

            foreach ($databaseRules as $databaseRule) {
                $meta = DatabaseRuleMeta::extract($databaseRule);
                $lookup = $meta === null || ! $this->asksLikeLaravel($meta) ? null : $this->verifier->queryLookup($meta['connection'], $meta['table'], $meta['column'], $meta['conditions'], $meta['ignore'], $meta['idColumn']);

                if ($lookup === null) {
                    return null;
                }

                $checks[] = $this->lookupCheck((string) $field, $isNullable, $lookup, $databaseRule instanceof Unique);
            }
        }

        $otherRules = array_filter($slowRules, static fn (mixed $rule): bool => $rule !== '');
        $fastChecks = array_intersect_key($this->compiler->buildFastChecks(array_replace($rules, $slowRules))[0], $otherRules);

        return \count($fastChecks) === \count($otherRules) ? $this->all([...array_values($fastChecks), ...$checks]) : null;
    }

    /**
     * Whether Laravel passes the ignored id and the conditions to the
     * verifier as they are. It reads both from the text of the rule, where a
     * quote, a backslash or a space can change them.
     *
     * @param  RuleMeta  $meta
     */
    private function asksLikeLaravel(array $meta): bool
    {
        if ($meta['ignore'] !== null && (preg_match('/\A[\w-]+\z/', $meta['ignore']) !== 1 || strtolower($meta['ignore']) === 'null')) {
            return false;
        }

        foreach ($meta['conditions'] as $column => $value) {
            if (preg_match('/\A[\w.]+\z/', $column) !== 1 || preg_match('/\A!?[\w.@:-]*\z/', $value) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Laravel runs the rule for a null without `nullable`, and not for an
     * absent field or a blank string. The other rules of the field decide
     * whether those pass.
     *
     * @param  array{queried: array<string, true>, found: array<string, true>}  $lookup
     * @return Closure(array<array-key, mixed>): bool
     */
    private function lookupCheck(string $field, bool $isNullable, array $lookup, bool $isUnique): Closure
    {
        return static function (array $itemData) use ($field, $isNullable, $lookup, $isUnique): bool {
            foreach (ItemPathValues::of($itemData, $field) as $value) {
                if ($value === null && $isNullable) {
                    continue;
                }

                if (! \is_string($value) && ! \is_int($value)) {
                    return false;
                }

                if (\is_string($value) && trim($value) === '') {
                    continue;
                }

                $key = PresenceValue::ofScalar($value);

                if (! isset($lookup['queried'][$key]) || isset($lookup['found'][$key]) === $isUnique) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * @param  list<Closure(array<array-key, mixed>): bool>  $checks
     * @return Closure(array<array-key, mixed>): bool
     */
    private function all(array $checks): Closure
    {
        return static function (array $itemData) use ($checks): bool {
            foreach ($checks as $check) {
                if (! $check($itemData)) {
                    return false;
                }
            }

            return true;
        };
    }
}
