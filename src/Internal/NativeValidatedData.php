<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Factory;
use Illuminate\Validation\NestedRules;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\NotIn;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use Stringable;

/**
 * Gives the keys and values of Laravel's `Validator::validated()` when it
 * leaves out the array keys no rule validates, without running a rule.
 * Laravel expands each wildcard rule over the data first, which costs more
 * than the per-item validation of a large array. The keys keep the order of
 * the input.
 *
 * @internal Implementation detail of `EngineRules`.
 */
final class NativeValidatedData
{
    /** The most rule trees {@see self::tree()} keeps. */
    private const TREE_CACHE_SIZE = 64;

    /** @var array<string, RuleKeyNode> */
    private static array $trees = [];

    /**
     * The validated data, or null when the factory keeps unvalidated array
     * keys. Laravel shapes the data when a rule or data key takes a form this
     * class does not read: an escaped dot, a dot in a data key below a
     * wildcard, a conditional rule, nested rules or an object above a field.
     *
     * @param  array<string, mixed>  $rules  compiled, the rules Laravel ran
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $topLevelExcluded  the attributes the top-level validator excluded
     * @param  array<string, array<int|string, ExcludedFieldTree|bool>>  $excludedFields  per parent, per item index; true when the whole item is excluded
     * @param  list<string>  $wholeGroups  {@see WholeGroups}
     * @return array<array-key, mixed>|null
     */
    public static function of(array $rules, array $data, array $topLevelExcluded, array $excludedFields, array $wholeGroups): ?array
    {
        if (! self::factoryExcludesUnvalidatedKeys()) {
            return null;
        }

        $tree = self::hasObjectAbove($rules, $data) ? null : self::tree($topLevelExcluded === [] ? self::withWholeGroups($rules, $wholeGroups) : $rules);
        // Laravel removes an excluded attribute and its rule first.
        $data = self::without(WildcardValidatedData::withoutExcluded($data, $excludedFields), $topLevelExcluded);
        $excluded = ExcludedFieldTree::forData($topLevelExcluded, $excludedFields);
        $pruned = $tree instanceof RuleKeyNode ? RuleKeyPruner::prune($tree, $data, $excluded) : null;

        return $pruned ?? WildcardValidatedData::shapedByLaravel($rules, $data, $excluded);
    }

    /**
     * Is there an object where a rule key needs an array, such as `a` for the
     * key `a.b`? Laravel reads the property and returns an array. The items
     * of a wildcard do not count.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<array-key, mixed>  $data
     */
    public static function hasObjectAbove(array $rules, array $data): bool
    {
        foreach (array_keys($rules) as $key) {
            $key = (string) $key;

            if (! str_contains($key, '.') || str_contains($key, '*')) {
                continue;
            }

            $value = $data;

            foreach (\array_slice(explode('.', $key), 0, -1) as $segment) {
                $value = $value[$segment] ?? null;

                if (! \is_array($value)) {
                    break;
                }
            }

            if (\is_object($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rules with one rule for each whole group, which keeps its items
     * without a look at their keys.
     *
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $parents
     * @return array<string, mixed>
     */
    private static function withWholeGroups(array $rules, array $parents): array
    {
        foreach ($parents as $parent) {
            $rules = array_filter($rules, static fn (int|string $key): bool => ! str_starts_with((string) $key, $parent . '.*'), ARRAY_FILTER_USE_KEY);
            $rules[$parent] = '';
        }

        return $rules;
    }

    /**
     * The tree of the rule keys, kept per key and `array` flag, or null for
     * a rule this class does not read.
     *
     * @param  array<string, mixed>  $rules
     */
    private static function tree(array $rules): ?RuleKeyNode
    {
        $signature = '';

        foreach ($rules as $key => $rule) {
            $isArray = self::isArrayRule($rule);

            if ($isArray === null || str_contains((string) $key, '\\')) {
                return null;
            }

            $signature .= $key . ($isArray ? "\0a\0" : "\0f\0");
        }

        if (isset(self::$trees[$signature])) {
            return self::$trees[$signature];
        }

        if (\count(self::$trees) >= self::TREE_CACHE_SIZE) {
            self::$trees = [];
        }

        $keys = [];

        foreach ($rules as $key => $rule) {
            $keys[] = [explode('.', (string) $key), self::isArrayRule($rule) === true];
        }

        return self::$trees[$signature] = RuleKeyNode::of($keys);
    }

    /**
     * The data without the attributes. `Arr::forget()` would first remove a
     * data key with a dot, such as `a.b`, for the field `b` of `a`. Laravel
     * already removed a field of an object, which the data still holds.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $data
     * @param  list<string>  $attributes
     * @return array<TKey, mixed>
     */
    private static function without(array $data, array $attributes): array
    {
        foreach ($attributes as $attribute) {
            $path = explode('.', $attribute);
            $head = array_shift($path);
            $value = $data[$head] ?? null;

            if ($path === []) {
                unset($data[$head]);
            } elseif (\is_array($value)) {
                $data[$head] = self::withoutPath($value, $path);
            }
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  non-empty-list<string>  $path
     * @return array<array-key, mixed>
     */
    private static function withoutPath(array $data, array $path): array
    {
        $key = array_shift($path);
        $value = $data[$key] ?? null;

        if ($path === []) {
            unset($data[$key]);
        } elseif (\is_array($value)) {
            $data[$key] = self::withoutPath($value, $path);
        }

        return $data;
    }

    /**
     * Does the validation factory leave out unvalidated array keys? That is
     * Laravel's default.
     */
    public static function factoryExcludesUnvalidatedKeys(): bool
    {
        $factory = Validator::getFacadeRoot();

        if ($factory instanceof Factory) {
            return (fn (): bool => $this->excludeUnvalidatedArrayKeys)->call($factory);
        }

        return Validator::make([], [])->excludeUnvalidatedArrayKeys;
    }

    /**
     * The rule objects that never give `array` or `list`. The first six run a
     * callback of the application when Laravel makes a string of them, and an
     * enum rule throws for a class that does not exist.
     */
    private const OTHER_RULES = [
        RequiredIf::class => true, RequiredUnless::class => true,
        ExcludeIf::class => true, ExcludeUnless::class => true,
        ProhibitedIf::class => true, ProhibitedUnless::class => true,
        Enum::class => true, In::class => true, NotIn::class => true,
    ];

    /**
     * Does the rule hold `array` or `list` as Laravel reads it? Null for a
     * rule this class does not read.
     */
    private static function isArrayRule(mixed $rule): ?bool
    {
        if ($rule instanceof ConditionalRules || $rule instanceof NestedRules) {
            return null;
        }

        $parts = \is_string($rule) ? explode('|', $rule) : (\is_array($rule) ? $rule : [$rule]);

        foreach ($parts as $part) {
            if (! \is_string($part) && ($part instanceof ConditionalRules || $part instanceof NestedRules)) {
                return null;
            }

            $name = \is_string($part) ? $part : ($part instanceof Stringable && ! isset(self::OTHER_RULES[$part::class]) ? (string) $part : null);

            if ($name === 'array' || $name === 'list') {
                return true;
            }
        }

        return false;
    }
}
