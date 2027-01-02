<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rules\Unique;

/**
 * Finds wildcard groups whose rules name a field that the per-item validator
 * cannot read as Laravel does. The per-item validator sees only the item's
 * data and reads a bare name such as `after:order_date` as a sibling. Laravel
 * reads the top-level field, so the reading differs when the top-level data
 * or an item has that field. The name also differs in messages when an item
 * field has that name.
 * A path into another wildcard (`same:other.*.x`), and a sibling path whose
 * stripped name Laravel parses as a date (`after:items.*.now` becomes
 * `after:now`) or reads as a number (`gt:rows.*.0` becomes `gt:0`), also
 * change meaning per item. Laravel throws for a path with more wildcards than
 * the rule key has, and formats the parameters that
 * {@see FormattedParameters} finds. `in_array` always reads its path from
 * the full data, and {@see OtherKeyReads} finds the fields whose rules have
 * another key. RuleSet validates such a group with full expansion.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class OutsideItemReferences
{
    /** Rules that Laravel first reads as a date, then as a field. */
    public const DATE_RULES = ['After' => true, 'AfterOrEqual' => true, 'Before' => true, 'BeforeOrEqual' => true, 'DateEquals' => true];

    /** Rules that Laravel reads a numeric parameter of as a number, and not as a field. */
    private const SIZE_RULES = ['Gt' => true, 'Gte' => true, 'Lt' => true, 'Lte' => true];

    /**
     * The result of {@see resolvedPathParsesAsDate()} per field, for the
     * call of {@see existWithPrefix()} that runs: two rules often name the
     * same field.
     *
     * @var array<string, bool>
     */
    private static array $resolvedDates = [];

    /**
     * The studly names of the rules whose parameters name fields. `unique` is
     * a dependent rule, but its parameters are a table and a column.
     *
     * @var array<string, int>|null
     */
    private static ?array $fieldRules = null;

    /**
     * @param  array<string, mixed>  $groupRules  the group's rules before the per-item rewrite
     * @param  array<array-key, mixed>  $data  the data under validation
     * @param  array<string, mixed>  $topRules  compiled
     */
    public static function exist(array $groupRules, string $parent, array $data, array $topRules = []): bool
    {
        $prefix = $parent . '.*.';

        if (OwnItemReferences::only($groupRules, $prefix, self::fieldRules())) {
            return false;
        }

        if (OtherKeyReads::fromGroup($groupRules, $parent, $topRules)) {
            return true;
        }

        $items = data_get($data, $parent);

        return self::existWithPrefix($groupRules, $prefix, $data, \is_array($items) ? $items : [], self::fieldKeys($groupRules));
    }

    /** @return array<string, int> */
    private static function fieldRules(): array
    {
        return self::$fieldRules ??= array_diff_key(array_flip([...WildcardReferenceRewriter::dependentRules(), 'DateEquals']), ['Unique' => true]);
    }

    /**
     * The group's rule keys without the `*` of a rule on the item itself: a
     * scalar item has no field with a bare name.
     *
     * @param  array<string, mixed>  $groupRules
     * @return list<string>
     */
    private static function fieldKeys(array $groupRules): array
    {
        return array_values(array_filter(array_map(strval(...), array_keys($groupRules)), static fn (string $key): bool => $key !== '*'));
    }

    /**
     * Does the rule on `items.*` name another field? Laravel reads a field
     * of the item there too, which a validator of the item value alone
     * cannot see.
     *
     * @param  array<string, mixed>  $itemRule
     * @param  array<array-key, mixed>  $data
     */
    public static function fromItemRule(array $itemRule, array $data): bool
    {
        return self::existWithPrefix($itemRule, null, $data, [], []);
    }

    /**
     * @param  array<string, mixed>  $groupRules
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $items  the items whose fields the per-item validator reads
     * @param  list<string>  $ruleKeys  the group's rule keys, relative to the item
     */
    private static function existWithPrefix(array $groupRules, ?string $prefix, array $data, array $items, array $ruleKeys): bool
    {
        self::$resolvedDates = [];
        $fieldRules = self::fieldRules();
        $parts = [];
        $others = [];

        foreach (self::ruleParts($groupRules) as $ruleKey => [$name, $parameters]) {
            $fields = match (true) {
                ! isset($fieldRules[$name]) => [],
                isset(WildcardReferenceRewriter::VALUE_CONDITIONALS[$name]) => \array_slice($parameters, 0, 1),
                default => $parameters,
            };

            if (self::onlyLaravelReads($name, $parameters, $fields)) {
                return true;
            }

            if ($fields === []) {
                continue;
            }

            $parts[] = [$name, $parameters];

            foreach ($fields as $parameter) {
                $field = trim($parameter);

                // The per-item rewrite strips the prefix of a dependent rule's
                // field. The per-item checks split an escaped dot in a field.
                if ($prefix === null || ! str_starts_with($field, $prefix) || str_contains($field, '\\.')) {
                    $others[] = [$name, $field];
                } elseif (OwnItemReferences::hasMoreWildcards(substr($field, \strlen($prefix)), $ruleKey) || self::becomesNumber($name, substr($field, \strlen($prefix))) || self::becomesDate($name, $field, $prefix, $data)) {
                    return true;
                }
            }
        }

        // Most rules name only fields of the item, which need no item names.
        $itemNames = $prefix === null || $others === [] ? [] : self::itemNames($parts, $prefix, $ruleKeys);

        foreach ($others as [$name, $field]) {
            if (self::isOutside($name, $field, $data, $items, $itemNames)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $parameters
     * @param  list<string>  $fields  the parameters that name a field
     */
    private static function onlyLaravelReads(string $name, array $parameters, array $fields): bool
    {
        return $name === 'InArray'
            || ($name === 'Unique' && FormattedParameters::existInUnique($parameters))
            || ($fields !== [] && FormattedParameters::exist(\array_slice($parameters, \count($fields)), $fields));
    }

    /**
     * Does a size rule read the name of an item field as a number? A `*` in
     * the name becomes the key of a row, such as `1.*`.
     */
    public static function becomesNumber(string $name, string $itemField): bool
    {
        return isset(self::SIZE_RULES[$name]) && is_numeric(str_replace('*', '0', $itemField));
    }

    /**
     * Does a date rule read the name of an item field as a date, with or
     * without the prefix?
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function becomesDate(string $name, string $field, string $prefix, array $data): bool
    {
        return isset(self::DATE_RULES[$name])
            && (DateLikePaths::parses(substr($field, \strlen($prefix))) || (self::$resolvedDates[$field] ??= self::resolvedPathParsesAsDate($field, $data)));
    }

    /**
     * The names the per-item validator gives to the item's fields: the rule
     * keys, and the fields that a wildcard reference names. A bare name that
     * is one of them gets the label and the path of the item field there.
     *
     * @param  list<array{0: string, 1: list<string>}>  $parts
     * @param  list<string>  $ruleKeys
     * @return list<string>
     */
    private static function itemNames(array $parts, string $prefix, array $ruleKeys): array
    {
        $names = $ruleKeys;

        foreach ($parts as [, $parameters]) {
            foreach ($parameters as $parameter) {
                $parameter = trim($parameter);

                if (str_starts_with($parameter, $prefix)) {
                    $names[] = substr($parameter, \strlen($prefix));
                }
            }
        }

        return $names;
    }

    /**
     * The rules of each rule key, with the key.
     *
     * @param  array<string, mixed>  $groupRules
     * @return iterable<string, array{0: string, 1: list<string>}>
     */
    private static function ruleParts(array $groupRules): iterable
    {
        foreach ($groupRules as $ruleKey => $rule) {
            foreach (self::partsOf($rule) as $part) {
                yield (string) $ruleKey => $part;
            }
        }
    }

    /** @return iterable<array{0: string, 1: list<string>}> */
    private static function partsOf(mixed $rule): iterable
    {
        if (\is_object($rule) && method_exists($rule, 'compiledRules')) {
            $rule = $rule->compiledRules();
        }

        // One part at a time, so an object in a rule list hides only itself.
        // A part without parameters names no field.
        foreach (\is_array($rule) ? $rule : [$rule] as $part) {
            if ($part instanceof Unique) {
                yield from FieldLocalRules::parts([(string) $part]) ?? [];
            } elseif (! \is_string($part) || str_contains($part, ':')) {
                yield from FieldLocalRules::parts(\is_array($rule) ? [$part] : $part) ?? [];
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $items
     * @param  list<string>  $itemNames
     */
    private static function isOutside(string $name, string $field, array $data, array $items, array $itemNames): bool
    {
        if (isset(self::DATE_RULES[$name]) && DateLikePaths::parses($field)) {
            return false;
        }

        return str_contains($field, '*') || str_contains($field, '\\.') || Arr::has($data, $field) || self::anItemHas($items, $field) || ItemNames::match($field, $itemNames);
    }

    /** @param  array<array-key, mixed>  $items */
    private static function anItemHas(array $items, string $field): bool
    {
        foreach ($items as $item) {
            if (\is_array($item) && Arr::has($item, $field)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does a path that Laravel resolves with the keys of the data parse as a
     * date, such as `x.now.from` for `x.*.from`?
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function resolvedPathParsesAsDate(string $field, array $data): bool
    {
        $star = (int) strrpos($field, '*');
        $suffix = substr($field, $star + 1);

        if (! DateLikePaths::mayParse($field, $suffix)) {
            return false;
        }

        foreach (self::resolvedPrefixes(explode('.', substr($field, 0, $star + 1)), $data) as $path) {
            if (DateLikePaths::parses($path . $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The paths of the data that the segments match, with each `*` replaced
     * by a key.
     *
     * @param  list<string>  $segments
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private static function resolvedPrefixes(array $segments, array $data): array
    {
        $nodes = [['', $data]];

        foreach ($segments as $segment) {
            $next = [];

            foreach ($nodes as [$path, $node]) {
                foreach (self::children($node, $segment) as $key => $child) {
                    $next[] = [$path === '' ? (string) $key : $path . '.' . $key, $child];
                }
            }

            $nodes = $next;
        }

        return array_column($nodes, 0);
    }

    /**
     * The children of a node that a segment matches: all for `*`.
     *
     * @return array<array-key, mixed>
     */
    private static function children(mixed $node, string $segment): array
    {
        if (! \is_array($node) || $segment === '*') {
            return \is_array($node) ? $node : [];
        }

        return \array_key_exists($segment, $node) ? [$segment => $node[$segment]] : [];
    }
}
