<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use SanderMuller\FluentValidation\FastCheckCompiler;

/**
 * Builds the fast check of a field below a nested wildcard, such as
 * `rows.*.end` in an item, whose rule names other fields. Laravel reads
 * `rows.*.start`, and the field of `confirmed`, from the row that holds the
 * attribute. It reads `start` from the item: a bare name is never a field of
 * the row.
 *
 * @internal Implementation detail of `ItemRuleCompiler::buildFastChecks`.
 */
final class NestedFieldCheck
{
    /**
     * The check, or null when Laravel checks the field. That is a rule that
     * does not compile, one that names fields of both the row and the item,
     * and a dotted path below the row.
     *
     * @param  array<string, mixed>  $itemRules
     * @return (Closure(array<array-key, mixed>): bool)|null
     */
    public static function for(string $parent, string $child, string $rule, array $itemRules): ?Closure
    {
        if (str_contains($child, '.')) {
            return null;
        }

        $prefix = $parent . '.*.';
        $references = (new FieldLocalRules())->references($rule);
        $inRow = array_filter($references, static fn (string $field): bool => str_starts_with($field, $prefix));

        if ($inRow === [] && ! \in_array('confirmed', explode('|', $rule), true)) {
            $check = self::compile($rule, null);

            return $check instanceof Closure ? self::eachRow($parent, $child, $check, readsRow: false) : null;
        }

        $rowRules = [];

        foreach ($references as $field) {
            $name = str_starts_with($field, $prefix) ? substr($field, \strlen($prefix)) : null;

            // The check would read a name such as `now` as a date, where Laravel reads the field.
            if ($name === null || DateLikePaths::parses($name)) {
                return null;
            }

            $rowRules[$name] = $itemRules[$field] ?? null;
        }

        $check = self::rowCheck((new WildcardReferenceRewriter($prefix))->rewriteString($rule), $child, $rowRules);

        return $check instanceof Closure ? self::eachRow($parent, $child, $check, readsRow: true) : null;
    }

    /**
     * @param  Closure(mixed, array<array-key, mixed>): bool  $check
     * @param  bool  $readsRow  whether the check reads the named fields from the row or from the item
     * @return Closure(array<array-key, mixed>): bool
     */
    private static function eachRow(string $parent, string $child, Closure $check, bool $readsRow): Closure
    {
        return static function (array $data) use ($parent, $child, $check, $readsRow): bool {
            $rows = $data[$parent] ?? null;

            if (! \is_array($rows)) {
                return true;
            }

            /** @var array<string, mixed> $row */
            foreach ($rows as $row) {
                if (! \is_array($row) || ! $check($row[$child] ?? null, $readsRow ? $row : $data)) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * The check of a rule that names only fields of the row. The value of
     * another field of the row decides what a rule such as `required_if`
     * becomes, so each outcome has a check of its own.
     *
     * @param  array<string, mixed>  $rowRules  the rules of the named fields
     * @return (Closure(mixed, array<array-key, mixed>): bool)|null
     */
    private static function rowCheck(string $rule, string $child, array $rowRules): ?Closure
    {
        $parts = explode('|', $rule);
        $conditionals = [];

        foreach ($parts as $index => $part) {
            [$name, $parameters] = [...explode(':', $part, 2), ''];

            if (isset(ConditionalEvaluationPhase::PRESENCE_RULES[$name])) {
                $conditionals[$index] = [$name, str_getcsv($parameters, escape: '\\')];
            }
        }

        if ($conditionals === []) {
            return self::compile($rule, $child);
        }

        // The check reads the fields of one row, so no name has a wildcard to replace.
        $wildcards = new AttributeWildcards();
        $outcome = static function (array $row) use ($parts, $conditionals, $child, $rowRules, $wildcards): ?string {
            foreach ($conditionals as $index => [$name, $parameters]) {
                $part = ConditionalEvaluationPhase::presenceRule($name, $child, $parameters, $row, $rowRules, $wildcards);

                if ($part === null) {
                    return null;
                }

                $parts[$index] = $part;
            }

            return implode('|', array_filter($parts, static fn (string $part): bool => $part !== ''));
        };

        // Whether Laravel must decide depends on the rules alone, so an empty row shows it.
        if ($outcome([]) === null || ! self::compile(implode('|', array_diff_key($parts, $conditionals)), $child) instanceof Closure) {
            return null;
        }

        $checks = [];

        return static function (mixed $value, array $row) use ($outcome, $child, &$checks): bool {
            $rule = (string) $outcome($row);
            $check = $checks[$rule] ??= self::compile($rule, $child) ?? static fn (): bool => false;

            return $check($value, $row);
        };
    }

    /**
     * @param  string|null  $child  the name that `confirmed` adds `_confirmation` to
     * @return (Closure(mixed, array<array-key, mixed>): bool)|null
     */
    private static function compile(string $rule, ?string $child): ?Closure
    {
        $valueCheck = $rule === '' ? static fn (): bool => true : FastCheckCompiler::compile($rule);

        return $valueCheck instanceof Closure
            ? static fn (mixed $value, array $_fields): bool => $valueCheck($value)
            : FastCheckCompiler::compileWithItemContext($rule, $child) ?? FastCheckCompiler::compileWithPresenceConditionals($rule);
    }
}
