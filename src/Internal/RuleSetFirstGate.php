<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use DateTime;
use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Rules\ArrayRule;
use Illuminate\Validation\Rules\Date;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use Illuminate\Validation\Rules\StringRule;
use Illuminate\Validation\Rules\Unique;
use Stringable;

/**
 * Decides whether a pass in RuleSet's own engine is a pass in Laravel's
 * validator for the compiled rules of a form request.
 *
 * - RuleSet removes an excluded field before its rules run. Laravel runs the
 *   rules that come before the exclude rule, and they can add an error. A
 *   `required_if` or `prohibited_if` cannot when its condition never holds for
 *   an excluded field, see {@see ExcludeConditionExtractor::followsOtherRule()}.
 * - A rule object that reads the validator can see other rules in RuleSet,
 *   which validates the top-level fields and the items apart. Laravel's enum
 *   rule reads it only for its message.
 * - A request that fails runs its rules twice: once in RuleSet and once on
 *   the full path. A rule of the application can give another result the
 *   second time. The full path takes the errors of a closure or a
 *   `ValidationRule` that ran, but not those of another rule of the
 *   application, nor of one in a rule list with a `Rule::when()`, see
 *   {@see WholeDataRules::holdsApplicationCode()}. The closure of
 *   `Rule::forEach()` would run twice, and it can also return each rule above.
 * - A database or password rule can also run twice, see {@see RepeatableRules}.
 * - A field name without `*` in a wildcard rule, such as `same:code`, means
 *   the top-level field in Laravel. RuleSet reads it the same way in a string
 *   rule, except in a date rule, where a `date_format` can make it a literal
 *   date. A tuple or a rule object takes the full path.
 *
 * @internal Implementation detail of `HasFluentRules`.
 */
final class RuleSetFirstGate
{
    /** Rules that add no error before an exclude rule. */
    private const NO_ERROR = ['bail' => true, 'nullable' => true, 'sometimes' => true];

    /** Exclude rules that name a field and its values. */
    private const PLAIN_CONDITIONS = ['exclude_if' => true, 'exclude_unless' => true];

    /** Rules that read a parameter as a date when it parses as one, else as a field. */
    private const DATE_RULES = ['after' => true, 'after_or_equal' => true, 'before' => true, 'before_or_equal' => true, 'date_equals' => true];

    /** Laravel rule objects that run a callback to build their string. None of them names a field. */
    private const CALLBACK_RULES = [
        ExcludeIf::class => true, ExcludeUnless::class => true,
        ProhibitedIf::class => true, ProhibitedUnless::class => true,
        RequiredIf::class => true, RequiredUnless::class => true,
    ];

    /**
     * @param  array<string, mixed>  $compiledRules
     * @param  array<string, mixed>  $data
     */
    public static function allows(array $compiledRules, array $data = []): bool
    {
        $fieldLocalRules = new FieldLocalRules();
        $wholeDataRules = new WholeDataRules();
        $sourceRules = $compiledRules;
        $compiledRules = ReadableRules::withoutConditions($sourceRules, $data);

        foreach ($compiledRules as $key => $rule) {
            $key = (string) $key;
            $parts = self::parts($rule);
            $hasNoCondition = $rule === $sourceRules[$key];

            if (! self::allowsKey($key) || ! self::allowsParts($parts, $rule) || ! RepeatableRules::only($parts, $rule, $key) || $wholeDataRules->holdsApplicationCode($rule, exceptKept: $hasNoCondition) || (str_contains($key, '*') && self::namesTopLevelField($parts, $fieldLocalRules, $compiledRules))) {
                return false;
            }
        }

        return true;
    }

    /**
     * RuleSet expands the rules for a key such as `*` or `*.name`, and rejects
     * `items*`. A key with an escaped dot has segments that `RuleOrderedData`
     * cannot split.
     */
    private static function allowsKey(string $key): bool
    {
        return (! str_contains($key, '*') || str_contains($key, '.*')) && ! str_contains($key, '\\');
    }

    /**
     * @param  list<array{0: string, 1: mixed}>  $parts  {@see parts()}
     */
    private static function allowsParts(array $parts, mixed $rule): bool
    {
        $other = false;

        foreach ($parts as [$name, $part]) {
            if (! $part instanceof Password && ($part instanceof DataAwareRule || ($part instanceof ValidatorAwareRule && ! CustomRuleFastCheck::isLaravelEnumRule($part)) || $part instanceof CompilableRules)) {
                return false;
            }

            if (str_starts_with($name, 'exclude')) {
                if ($other && (! isset(self::PLAIN_CONDITIONS[$name]) || ExcludeConditionExtractor::followsOtherRule($rule))) {
                    return false;
                }

                continue;
            }

            $other = $other || ! isset(self::NO_ERROR[$name]);
        }

        return true;
    }

    /**
     * @param  list<array{0: string, 1: mixed}>  $parts  {@see parts()}
     * @param  array<array-key, mixed>  $compiledRules
     */
    private static function namesTopLevelField(array $parts, FieldLocalRules $fieldLocalRules, array $compiledRules): bool
    {
        foreach ($parts as [$name, $rule]) {
            // RuleSet reads a bare name in a string rule as Laravel does, see OutsideItemReferences.
            if (\is_string($rule) && ! isset(self::DATE_RULES[$name])) {
                continue;
            }

            $reads = self::asLaravelReads($rule);

            if ($reads === null) {
                return true;
            }

            foreach ($reads as $read) {
                foreach ($fieldLocalRules->references([$read]) as $field) {
                    if (! str_contains($field, '*') && (! isset(self::DATE_RULES[self::name($read)]) || ! self::isLiteralDate($field, self::dateFormat($parts), $compiledRules))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether Laravel and RuleSet both read a date rule's parameter as the
     * same literal date. With a `date_format` rule, Laravel parses it in the
     * `date_format` of a field with the same name: a top-level field in
     * Laravel, a field of the item in RuleSet.
     *
     * @param  array<array-key, mixed>  $compiledRules
     */
    private static function isLiteralDate(string $value, ?string $format, array $compiledRules): bool
    {
        if ($format === null) {
            return DateLikePaths::parses($value);
        }

        foreach (array_keys($compiledRules) as $key) {
            $key = (string) $key;

            if ($key === $value || str_ends_with($key, '.*.' . $value)) {
                return false;
            }
        }

        return DateTime::createFromFormat('!' . $format, $value) !== false || DateLikePaths::parses($value);
    }

    /**
     * The first `date_format` parameter, as Laravel's `getDateFormat()` reads it.
     *
     * @param  list<array{0: string, 1: mixed}>  $parts  {@see parts()}
     */
    private static function dateFormat(array $parts): ?string
    {
        foreach ($parts as [, $rule]) {
            foreach (self::asLaravelReads($rule) ?? [] as $read) {
                if (self::name($read) !== 'date_format') {
                    continue;
                }

                if (\is_string($read)) {
                    return str_getcsv(explode(':', $read, 2)[1] ?? '', escape: '\\')[0];
                }

                return \is_array($read) && \is_string($read[1] ?? null) ? $read[1] : null;
            }
        }

        return null;
    }

    /**
     * The rules in one part as Laravel's rule parser reads them, so a field
     * name inside a tuple or a Laravel rule object is found too. Null when
     * only user code can tell: a tuple with an object parameter.
     *
     * @return list<mixed>|null
     */
    private static function asLaravelReads(mixed $part): ?array
    {
        if (\is_array($part)) {
            return self::tupleAsLaravelReads($part);
        }

        // The text of the enum rule lists its cases, and names no field. RepeatableRules refuses a database rule that reads one.
        if (! $part instanceof Stringable || $part instanceof Exists || $part instanceof Unique || isset(self::CALLBACK_RULES[$part::class]) || CustomRuleFastCheck::isLaravelEnumRule($part)) {
            return [$part];
        }

        if ($part instanceof ParameterizedRule) {
            return self::tupleAsLaravelReads($part->toArray());
        }

        if ($part instanceof ArrayRule || $part instanceof Date || $part instanceof Numeric || $part instanceof StringRule) {
            return explode('|', (string) $part);
        }

        return [(string) $part];
    }

    /**
     * @param  array<mixed>  $tuple
     * @return list<mixed>|null
     */
    private static function tupleAsLaravelReads(array $tuple): ?array
    {
        foreach ($tuple as $value) {
            if (\is_object($value)) {
                return null;
            }
        }

        return [array_map(static fn (mixed $value): mixed => \is_scalar($value) || $value === null ? (string) $value : $value, $tuple)];
    }

    /**
     * The name and the rule of each part, with an empty name for an object.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private static function parts(mixed $rule): array
    {
        $parts = [];

        foreach (\is_array($rule) ? $rule : [$rule] as $part) {
            // Splitting a regex on `|` only gives names that are no exclude rule.
            foreach (\is_string($part) ? explode('|', $part) : [$part] as $single) {
                $parts[] = [self::name($single), $single];
            }
        }

        return $parts;
    }

    private static function name(mixed $part): string
    {
        $part = \is_array($part) ? ($part[0] ?? null) : $part;

        return \is_string($part) ? strtolower(trim(explode(':', $part, 2)[0])) : '';
    }
}
