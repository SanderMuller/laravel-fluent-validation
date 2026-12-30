<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Finds rule sets the per-item validator cannot split by item. Laravel
 * merges the rules of every key that expands to one attribute, so such rule
 * sets need Laravel's fully expanded validator. A rule on `items.*` next to
 * field rules splits: see `WildcardGroupPasses`.
 *
 * @internal Implementation detail of `EngineRules`.
 */
final class WildcardShape
{
    /**
     * Soft cap on the result cache. A rule set built from request data could
     * otherwise grow it without bound on a long-lived worker.
     */
    private const CACHE_MAX = 256;

    /** @var array<string, bool> */
    private static array $results = [];

    /**
     * @param  list<string>  $topKeys
     * @param  list<string>  $wildcardKeys  the wildcard rule keys, in rule order
     */
    public static function needsFullExpansion(array $topKeys, array $wildcardKeys): bool
    {
        $key = serialize([$topKeys, $wildcardKeys]);

        if (isset(self::$results[$key])) {
            return self::$results[$key];
        }

        if (\count(self::$results) >= self::CACHE_MAX) {
            self::$results = [];
        }

        return self::$results[$key] = self::splitsBadly($topKeys, $wildcardKeys);
    }

    /**
     * @param  list<string>  $topKeys
     * @param  list<string>  $wildcardKeys
     */
    private static function splitsBadly(array $topKeys, array $wildcardKeys): bool
    {
        foreach ($wildcardKeys as $key) {
            // A key such as `*.name` or `*.lines.*.price` has no field that holds the items.
            if (str_starts_with($key, '*')) {
                return true;
            }

            // `items.*.*` puts a wildcard directly below the item.
            if (str_starts_with(substr($key, (int) strpos($key, '.*') + 2), '.*')) {
                return true;
            }

            // The per-item validator reads the items with `data_get()`, and
            // the fields of an item by their path. Both split an escaped dot,
            // such as in `it\.ems.*` and `items.*.first\.name`.
            if (str_contains($key, '\\')) {
                return true;
            }

            // In the data of one item, Laravel reads the text before the first
            // `*` as a whole name, so `foo_*` matches nothing there.
            if (PartialWildcards::isIn($key)) {
                return true;
            }
        }

        return self::hasIntegerKey($topKeys, $wildcardKeys) || self::overlap($wildcardKeys) || self::expandsTo($topKeys, $wildcardKeys);
    }

    /**
     * PHP stores a key such as `1` as an integer, which the per-item
     * validator does not read.
     *
     * @param  list<string>  $topKeys
     * @param  list<string>  $wildcardKeys
     */
    private static function hasIntegerKey(array $topKeys, array $wildcardKeys): bool
    {
        foreach ([...$topKeys, ...array_map(static fn (string $key): string => substr($key, 0, (int) strpos($key, '.*')), $wildcardKeys)] as $key) {
            if ((string) (int) $key === $key) {
                return true;
            }
        }

        return false;
    }

    /** Can one attribute match both keys? A segment with a `*` counts as a match for any segment. */
    public static function keysOverlap(string $a, string $b): bool
    {
        return self::segmentsOverlap(explode('.', $a), explode('.', $b));
    }

    /**
     * Can one attribute match two of the keys?
     *
     * @param  list<string>  $keys
     */
    private static function overlap(array $keys): bool
    {
        $segments = array_map(static fn (string $key): array => explode('.', $key), $keys);
        $count = \count($segments);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if (self::segmentsOverlap($segments[$i], $segments[$j])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Is a top-level key one of the attributes a wildcard key expands to?
     *
     * @param  list<string>  $topKeys
     * @param  list<string>  $wildcardKeys
     */
    private static function expandsTo(array $topKeys, array $wildcardKeys): bool
    {
        $wildcardSegments = array_map(static fn (string $key): array => explode('.', $key), $wildcardKeys);

        foreach ($topKeys as $topKey) {
            $segments = explode('.', $topKey);

            foreach ($wildcardSegments as $wildcard) {
                if (self::segmentsOverlap($segments, $wildcard)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function segmentsOverlap(array $a, array $b): bool
    {
        if (\count($a) !== \count($b)) {
            return false;
        }

        foreach ($a as $depth => $segment) {
            if ($segment !== $b[$depth] && ! str_contains($segment, '*') && ! str_contains($b[$depth], '*')) {
                return false;
            }
        }

        return true;
    }
}
