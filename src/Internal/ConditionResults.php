<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Validation\ConditionalRules;
use SanderMuller\FluentValidation\PreparedRules;
use WeakMap;

/**
 * Runs the closures of each `Rule::when()` once per rule key in a
 * validation, as Laravel's validator does when it gets its rules. The rule
 * key then holds a `Rule::when()` with the result, which runs no closure, so
 * each later step of the same validation reads the same rules.
 *
 * @internal Implementation detail of `FluentValidator` and `HasFluentRules`.
 */
final class ConditionResults
{
    /** @var WeakMap<ConditionalRules, array<string, ConditionalRules>> the result per rule key */
    private WeakMap $results;

    /** @var array<array-key, mixed>|null */
    private ?array $data = null;

    private readonly bool $holdsConditions;

    /**
     * @param  Closure(): array<array-key, mixed>  $parsedData  gives the data as Laravel's validator has it
     * @param  array<string, mixed>|null  $compiledRules  the rules before the wildcard expansion, if known: the expanded rules hold a `Rule::when()` only when these do, because the expansion resolves one that `Rule::forEach()` gives
     */
    public function __construct(private readonly Closure $parsedData, ?array $compiledRules = null)
    {
        $this->results = new WeakMap();
        $this->holdsConditions = $compiledRules === null || $this->withConditions($compiledRules, []) !== [];

        if ($compiledRules !== null) {
            // Laravel runs them for each rule key, also for one that matches no data.
            $this->rules($compiledRules);
        }
    }

    /**
     * @param  array<string, mixed>  $rules  compiled rules
     * @param  array<string, list<string>>  $implicitAttributes  the attributes of each wildcard rule key
     * @return array<string, mixed>
     */
    public function rules(array $rules, array $implicitAttributes = []): array
    {
        if (! $this->holdsConditions) {
            return $rules;
        }

        $ruleKeys = null;

        foreach ($this->withConditions($rules, $implicitAttributes) as $attribute) {
            $ruleKeys ??= $this->ruleKeys($implicitAttributes);
            $ruleKey = $ruleKeys[$attribute] ?? (string) $attribute;
            $rule = $rules[$attribute];

            if ($rule instanceof ConditionalRules) {
                $rules[$attribute] = $this->result($rule, $ruleKey);

                continue;
            }

            if (! is_array($rule)) {
                continue;
            }

            foreach ($rule as $index => $part) {
                if ($part instanceof ConditionalRules) {
                    $rule[$index] = $this->result($part, $ruleKey);
                }
            }

            $rules[$attribute] = $rule;
        }

        return $rules;
    }

    public function prepared(PreparedRules $prepared): PreparedRules
    {
        $rules = $this->rules($prepared->rules, $prepared->implicitAttributes);

        return $rules === $prepared->rules ? $prepared : new PreparedRules($rules, $prepared->messages, $prepared->attributes, $prepared->implicitAttributes);
    }

    /**
     * The attributes whose rules hold a `Rule::when()`. The attributes of a
     * wildcard rule key have the rules of the first one.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, list<string>>  $implicitAttributes
     * @return list<string>
     */
    private function withConditions(array $rules, array $implicitAttributes): array
    {
        $attributes = [];
        $expanded = [];

        foreach ($implicitAttributes as $keyAttributes) {
            if ($keyAttributes !== [] && $this->holdsCondition($rules[$keyAttributes[0]] ?? null)) {
                array_push($attributes, ...array_values(array_filter($keyAttributes, static fn (string $attribute): bool => array_key_exists($attribute, $rules))));
            }

            $expanded[] = $keyAttributes;
        }

        $others = $expanded === [] ? $rules : array_diff_key($rules, array_fill_keys(array_merge(...$expanded), true));

        foreach ($others as $attribute => $rule) {
            if ($this->holdsCondition($rule)) {
                $attributes[] = $attribute;
            }
        }

        return $attributes;
    }

    private function holdsCondition(mixed $rule): bool
    {
        if (! is_array($rule)) {
            return $rule instanceof ConditionalRules;
        }

        foreach ($rule as $part) {
            if ($part instanceof ConditionalRules) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<string>>  $implicitAttributes
     * @return array<string, string>
     */
    private function ruleKeys(array $implicitAttributes): array
    {
        $ruleKeys = [];

        foreach ($implicitAttributes as $ruleKey => $attributes) {
            foreach ($attributes as $attribute) {
                $ruleKeys[$attribute] = (string) $ruleKey;
            }
        }

        return $ruleKeys;
    }

    private function result(ConditionalRules $rule, string $ruleKey): ConditionalRules
    {
        $results = $this->results[$rule] ?? [];

        if (isset($results[$ruleKey])) {
            return $results[$ruleKey];
        }

        $this->data ??= ($this->parsedData)();
        $passes = (bool) $rule->passes($this->data);
        $rules = $passes ? $rule->rules($this->data) : $rule->defaultRules($this->data);
        // A result that ConditionalRules reads again, such as a string, keeps the rule as it is.
        $result = is_array($rules) || (is_object($rules) && ! $rules instanceof Closure)
            ? new ConditionalRules($passes, $passes ? $rules : [], $passes ? [] : $rules)
            : $rule;

        $results[$ruleKey] = $result;
        $this->results[$rule] = $results;

        return $result;
    }
}
