<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\NotIn;
use Illuminate\Validation\Validator as BaseValidator;

/**
 * Finds which fields' rules Laravel reads to validate a field. Laravel reads
 * the field's own rules, and the rules of each field that a dependent rule
 * names: `after:start` reads the `date_format` of start, `required_if:flag,true`
 * reads the `boolean` of flag. So a failing item can send Laravel only the
 * fields that failed, plus the fields they name.
 *
 * A custom extension or a `ValidatorAwareRule` can read any rule through the
 * validator, so a rule set with one keeps all fields for an item that fails
 * a fast check. For an item that passes, only a rule that reads the rules of
 * other fields does: {@see self::readsOtherRules()}.
 *
 * @internal Implementation detail of `ItemValidator`, `ReferencedAttributes`, `OutsideItemReferences`, `OtherKeyReads` and `RuleSetFirstGate`.
 */
final readonly class FieldLocalRules
{
    /** @var array<string, int> studly names of the rules whose parameters name fields */
    private array $dependentRules;

    public function __construct()
    {
        $this->dependentRules = array_flip([...WildcardReferenceRewriter::dependentRules(), 'DateEquals']);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public static function canReadAnyField(array $rules): bool
    {
        foreach ($rules as $rule) {
            $parts = self::parts($rule);

            if ($parts === null) {
                return true;
            }

            foreach ($parts as [$name]) {
                if ($name !== '' && ! method_exists(BaseValidator::class, 'validate' . $name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Can a rule read the rules of another field through the validator? True
     * for a custom extension, and for a validator-aware rule object outside
     * `Illuminate\Validation\Rules` and this package's `Rules` namespace.
     * The rules in those two namespaces read only the rules of their own
     * field.
     *
     * @param  array<string, mixed>  $rules
     */
    private static function readsOtherRules(array $rules): bool
    {
        foreach ($rules as $rule) {
            $parts = \is_array($rule) ? $rule : [$rule];

            foreach ($parts as $part) {
                if ($part instanceof ValidatorAwareRule && ! self::isLaravelOrFluentRule($part)) {
                    return true;
                }
            }

            $named = \is_array($rule) ? array_filter($rule, static fn (mixed $part): bool => ! \is_object($part)) : $rule;

            foreach (self::parts($named) ?? [] as [$name]) {
                if ($name !== '' && ! method_exists(BaseValidator::class, 'validate' . $name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A subclass from another namespace counts as the application's own, and
     * so does an anonymous subclass, whose name starts with its parent's.
     */
    public static function isLaravelOrFluentRule(object $rule): bool
    {
        if (str_contains($rule::class, '@anonymous')) {
            return false;
        }

        return str_starts_with($rule::class, 'Illuminate\\Validation\\Rules\\')
            || str_starts_with($rule::class, 'SanderMuller\\FluentValidation\\Rules\\');
    }

    /**
     * The fields that the dependent rules in one field's rule name.
     *
     * @return list<string>
     */
    public function references(mixed $rule): array
    {
        $fields = [];
        // One part at a time after a null, so an object in a rule list hides only itself.
        $parts = self::parts($rule) ?? array_merge(...array_map(static fn (mixed $part): array => self::parts([$part]) ?? [], \is_array($rule) ? array_values($rule) : []));

        foreach ($parts as [$name, $parameters]) {
            if (isset($this->dependentRules[$name])) {
                $count = isset(WildcardReferenceRewriter::VALUE_CONDITIONALS[$name]) ? 1 : \count($parameters);
                $fields = [...$fields, ...\array_slice($parameters, 0, $count)];
            }
        }

        return $fields;
    }

    /** Can the rule name a field below another field? This test leaves out most rules without a parse. */
    public static function namesNestedField(mixed $rule): bool
    {
        foreach (\is_array($rule) ? $rule : [$rule] as $part) {
            if (\is_array($part) ? self::namesNestedField($part) : \is_string($part) && str_contains($part, '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The slow rules, plus the rules of each field they name that holds a
     * rule Laravel reads from it. Those fields may pass their fast checks,
     * but Laravel's validator for the slow rules still needs their rules.
     * All rules, when a slow rule can read the rules of any field.
     *
     * @param  array<string, mixed>  $slowRules
     * @param  array<string, mixed>  $rules  all rules of the item
     * @return array<string, mixed>
     */
    public static function withReadReferences(array $slowRules, array $rules): array
    {
        if ($slowRules === []) {
            return $slowRules;
        }

        if (self::readsOtherRules($slowRules)) {
            return $rules;
        }

        $readable = array_filter(array_diff_key($rules, $slowRules), self::hasRuleReadByDependents(...));

        if ($readable === []) {
            return $slowRules;
        }

        $fieldLocalRules = new self();
        $pending = array_keys($slowRules);

        while ($pending !== []) {
            $field = array_pop($pending);

            foreach ($fieldLocalRules->references($rules[$field] ?? null) as $reference) {
                if (isset($readable[$reference]) && ! isset($slowRules[$reference])) {
                    $slowRules[$reference] = $readable[$reference];
                    $pending[] = $reference;
                }
            }
        }

        return $slowRules;
    }

    /**
     * Whether a field's rule has a rule that Laravel reads when another
     * field names it: `date_format` for date comparisons, `boolean` for
     * conditions, and the numeric rules for size comparisons. True for an
     * object that may hold one.
     */
    public static function hasRuleReadByDependents(mixed $rule): bool
    {
        $parts = self::parts($rule);

        if ($parts === null) {
            return true;
        }

        foreach ($parts as [$name]) {
            if (\in_array($name, ['DateFormat', 'Boolean', 'Numeric', 'Integer', 'Decimal'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each rule as a studly name and its parameters, or null for an object
     * that may read the validator.
     *
     * @return list<array{0: string, 1: list<string>}>|null
     */
    public static function parts(mixed $rule): ?array
    {
        $parts = [];

        foreach (\is_array($rule) ? $rule : [$rule] as $part) {
            if (\is_string($part)) {
                foreach (\is_string($rule) ? explode('|', $part) : [$part] as $token) {
                    $pieces = explode(':', $token, 2);
                    $parts[] = [Str::studly(trim($pieces[0])), isset($pieces[1]) ? self::strings(str_getcsv($pieces[1], escape: '\\')) : []];
                }
            } elseif (\is_array($part) && isset($part[0]) && \is_string($part[0])) {
                $parts[] = [Str::studly(trim($part[0])), self::strings(\array_slice($part, 1))];
            } elseif (! self::isLocalObject($part)) {
                return null;
            }
        }

        return $parts;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }

    private static function isLocalObject(mixed $part): bool
    {
        return $part instanceof In
            || $part instanceof NotIn
            || $part instanceof Closure
            || ($part instanceof ValidationRule && ! $part instanceof ValidatorAwareRule);
    }
}
