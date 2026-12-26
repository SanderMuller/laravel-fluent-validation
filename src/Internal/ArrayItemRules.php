<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\ValidationRuleParser;
use SanderMuller\FluentValidation\WildcardExpander;
use stdClass;

/**
 * The wildcard rules of one array, such as `items.*.sku` and `items.*.qty`, as
 * one rule for `items.*`. Laravel flattens all data and matches every key of
 * it again for each wildcard rule, which is slow for a large array. With this
 * rule it does that once, and gets the rules of all items from compile().
 *
 * @internal Implementation detail of `HasFluentValidation`.
 */
final readonly class ArrayItemRules implements CompilableRules
{
    /** @param  array<string, mixed>  $rules  by wildcard key */
    private function __construct(private string $array, private array $rules) {}

    /**
     * Groups successive wildcard rules of the same array. The rules that
     * Laravel or Livewire must read by their own key stay as they are.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function group(array $rules, array $data): array
    {
        $runs = [];
        $arrays = [];
        $run = 0;

        foreach ($rules as $key => $rule) {
            $array = self::arrayOf(strval($key), $rule, $data);

            if ($array !== ($arrays[$run] ?? null)) {
                $run++;
            }

            $runs[$run][$key] = $rule;
            $arrays[$run] = $array;
        }

        $grouped = [];

        foreach ($runs as $run => $runRules) {
            $key = $arrays[$run] . '.*';
            $isFree = isset($runRules[$key]) || ! self::hasRuleForItem($rules, $arrays[$run] ?? '');
            $grouped += $arrays[$run] !== null && $isFree && ! isset($grouped[$key]) ? [$key => new self($arrays[$run], $runRules)] : $runRules;
        }

        return $grouped;
    }

    /**
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  mixed  $data
     * @param  mixed  $context
     */
    public function compile($attribute, $value, $data = null, $context = null): stdClass
    {
        // Laravel calls this for each item. The first item gives the rules of
        // all items, as Laravel orders the rules by rule key and not by item.
        if (! is_array($context) || Str::afterLast($attribute, '.') !== (string) array_key_first($context)) {
            return (object) ['rules' => [], 'implicitAttributes' => []];
        }

        $arrayData = [];
        Arr::set($arrayData, $this->array, $context);
        /** @var array<string, mixed> $arrayData */
        $rules = [];
        $implicitAttributes = [];

        foreach ($this->rules as $key => $rule) {
            // Laravel makes no rules for the fields of an object.
            if (self::crossesObject($arrayData, explode('.', $key))) {
                return (new ValidationRuleParser($arrayData))->explode($this->rules);
            }

            $implicitAttributes[$key] = WildcardExpansionOrder::ofPaths(WildcardExpander::expand($key, $arrayData), $key, $arrayData);
            ExpandedRuleMerger::mergeInto($rules, $implicitAttributes[$key], $rule);
        }

        return (object) ['rules' => $rules, 'implicitAttributes' => $implicitAttributes];
    }

    /**
     * Whether a rule such as `items.0` or `*.*` is for an item of the array.
     * Laravel would take the key of the group for the wildcard key of that rule.
     *
     * @param  array<string, mixed>  $rules
     */
    private static function hasRuleForItem(array $rules, string $array): bool
    {
        $segments = array_map(static fn (string $segment): string => '(?:' . preg_quote($segment, '/') . '|[^.]*\*[^.]*)', explode('.', $array));

        return preg_grep('/^' . implode('\.', $segments) . '\.(?:\\\\\.|[^.])+$/D', array_keys($rules)) !== [];
    }

    /**
     * The key of the array that the first wildcard of a rule key is for. Null
     * when the rule must keep its key.
     *
     * @param  array<string, mixed>  $data
     */
    private static function arrayOf(string $key, mixed $rule, array $data): ?string
    {
        if (preg_match('/^([^*\\\\]+)\.\*(?:\.(?:\*|[^.*\\\\]+))*$/D', $key, $matches) !== 1) {
            return null;
        }

        // Laravel compiles these with the data of the whole component.
        foreach (is_array($rule) ? $rule : [$rule] as $part) {
            if ($part instanceof ConditionalRules || $part instanceof CompilableRules) {
                return null;
            }
        }

        // Livewire reports a missing property, and names the attributes of a model, by rule key.
        $property = $data[Str::before($key, '.')] ?? null;

        return $property === null || $property instanceof Model ? null : $matches[1];
    }

    /** @param  list<string>  $segments */
    private static function crossesObject(mixed $value, array $segments): bool
    {
        if (! is_array($value) || $segments === []) {
            return is_object($value) && $segments !== [];
        }

        $segment = array_shift($segments);

        foreach ($segment === '*' ? $value : [$value[$segment] ?? null] as $child) {
            if (self::crossesObject($child, $segments)) {
                return true;
            }
        }

        return false;
    }
}
