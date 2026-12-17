<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * Replaces the wildcards in a field that a rule names with the wildcard keys
 * of the attribute with the rule, mirroring how Laravel resolves a dependent
 * wildcard reference: `items.*.type` in a rule of `items.*.rows.*.code` is
 * `items.5.type` for `items.5.rows.0.code`.
 *
 * Laravel replaces the first `*` with the first wildcard key of the attribute,
 * and so on. A key is a wildcard key only where the rule key of the attribute
 * has a `*`, so the rule key `items.5.code` has none. This class replaces a
 * `*` only while the field and that rule key are the same, where the
 * positions give the same keys. Any other `*`, such as the second one of
 * `items.*.group.rows.*.type` for `items.0.subs.1.code`, stays in place, and
 * the caller leaves the rule to Laravel.
 *
 * @internal
 */
final class AttributeWildcards
{
    /** @var array<array-key, string>|null attribute => the first pattern that lists it, as `Validator::getPrimaryAttribute()` gives it */
    private ?array $patterns = null;

    /** @var array<string, array<string, array{list<string>, list<int>}>> by pattern and field */
    private array $sharedWildcards = [];

    /**
     * @param  array<array-key, array<array-key, int|string>>  $implicitAttributes  wildcard pattern => expanded attributes
     */
    public function __construct(private readonly array $implicitAttributes = []) {}

    public function resolve(string $attribute, string $field): string
    {
        // An escaped dot (`\.`) is part of a key, so the dot positions do not line up.
        if (! str_contains($field, '*') || str_contains($attribute, '\\.')) {
            return $field;
        }

        $pattern = ($this->patterns ??= $this->patternsByAttribute())[$attribute] ?? null;

        if ($pattern === null) {
            return $field;
        }

        [$segments, $positions] = $this->sharedWildcards[$pattern][$field] ??= $this->sharedWildcards($pattern, $field);
        $keys = explode('.', $attribute);

        foreach ($positions as $position) {
            $segments[$position] = $keys[$position];
        }

        return implode('.', $segments);
    }

    /**
     * Does Laravel throw when it runs a rule of the attribute that names the
     * field? It does when the attribute has wildcard keys, but fewer than the
     * field has wildcards.
     */
    public function hasTooFewKeys(string $attribute, string $field): bool
    {
        if (! str_contains($field, '*')) {
            return false;
        }

        // Each pattern has a wildcard.
        $pattern = ($this->patterns ??= $this->patternsByAttribute())[$attribute] ?? null;

        return $pattern !== null && substr_count($field, '*') > substr_count($pattern, '*');
    }

    /** @return array<array-key, string> */
    private function patternsByAttribute(): array
    {
        $patterns = [];

        foreach ($this->implicitAttributes as $pattern => $attributes) {
            $patterns += array_fill_keys($attributes, (string) $pattern);
        }

        return $patterns;
    }

    /** @return array{list<string>, list<int>} the segments of the field, and the positions of the `*` to replace */
    private function sharedWildcards(string $pattern, string $field): array
    {
        $patternSegments = explode('.', $pattern);
        $segments = explode('.', $field);
        $positions = [];

        foreach ($segments as $position => $segment) {
            if (($patternSegments[$position] ?? null) !== $segment) {
                break;
            }

            if ($segment === '*') {
                $positions[] = $position;
            }
        }

        return [$segments, $positions];
    }
}
