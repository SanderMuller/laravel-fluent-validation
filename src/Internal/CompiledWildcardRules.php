<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\NestedRules;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationData;
use ReflectionProperty;
use stdClass;

/**
 * Expands a wildcard key with `Rule::forEach()`, as Laravel's rule parser
 * does: the closure gets the value of each attribute, and can return rules
 * for the attribute or, by key, for the fields below it.
 *
 * @internal Implementation detail of `RuleSet::expand()`.
 */
final class CompiledWildcardRules
{
    /**
     * @param  array<string, mixed>  $rules  gets the rules of each attribute
     * @param  array<string, list<string>>  $implicitAttributes  gets the wildcard keys that the closure returns
     * @param  list<string>  $paths  the attributes that the rule key expands to
     * @param  array<array-key, mixed>  $data
     */
    public static function mergeInto(array &$rules, array &$implicitAttributes, string $ruleKey, array $paths, CompilableRules $rule, array $data): void
    {
        if ($paths === []) {
            return;
        }

        // Laravel's parser reads the data with a placeholder for a dot in a key, where a path has `\.`.
        $validator = Validator::make([], []);
        $placeholder = (string) array_key_first($validator->parseData(['.' => null]));
        $data = $validator->parseData($data);
        $values = ValidationData::initializeAndGatherData(str_replace('\\.', $placeholder, $ruleKey), $data);

        foreach ($paths as $path) {
            $attribute = str_replace('\\.', $placeholder, $path);
            /** @var stdClass&object{rules: array<string, mixed>, implicitAttributes: array<string, list<string>>} $compiled */
            $compiled = self::compile($rule, $attribute, $values, Arr::get($data, Str::beforeLast($attribute, '.')));

            foreach ($compiled->rules as $field => $fieldRules) {
                ExpandedRuleMerger::mergeInto($rules, [str_replace($placeholder, '\\.', $field)], $fieldRules);
            }

            foreach ($compiled->implicitAttributes as $pattern => $fields) {
                foreach ($fields as $field) {
                    $implicitAttributes[str_replace($placeholder, '\\.', $pattern)][] = str_replace($placeholder, '\\.', $field);
                }
            }
        }
    }

    /**
     * NestedRules::compile(), but the rule parser gets only the data of the
     * attribute. Laravel gives it all values and builds the nested array from
     * them again for each attribute, so its cost grows with the square of the
     * number of items. The closure still gets all values.
     *
     * @param  array<array-key, mixed>  $values  of all attributes
     */
    private static function compile(CompilableRules $rule, string $attribute, array $values, mixed $context): object
    {
        $value = $values[$attribute] ?? null;

        // Another class can compile in its own way.
        if ($rule::class !== NestedRules::class) {
            return $rule->compile($attribute, $value, $values, $context);
        }

        /** @var callable(mixed, string, array<array-key, mixed>, mixed): array<array-key, mixed> $callback */
        $callback = (new ReflectionProperty(NestedRules::class, 'callback'))->getValue($rule);
        // Not `$callback()`: Laravel has no strict types here, so PHP converts the value to the type of the parameter.
        $rules = $callback(...)->__invoke($value, $attribute, $values, $context);

        return Rule::compile($attribute, $rules, self::readsAllValues($rules) ? $values : [$attribute => $value]);
    }

    /**
     * Whether the rules hold a Rule::when() or a nested Rule::forEach(), whose
     * closures get the values that the rule parser has.
     */
    private static function readsAllValues(mixed $rules): bool
    {
        if (! \is_array($rules)) {
            return $rules instanceof ConditionalRules || $rules instanceof CompilableRules;
        }

        foreach ($rules as $rule) {
            if (self::readsAllValues($rule)) {
                return true;
            }
        }

        return false;
    }
}
