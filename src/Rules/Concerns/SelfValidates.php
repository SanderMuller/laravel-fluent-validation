<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Rules\Concerns;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\NotIn;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use ReflectionMethod;
use ReflectionProperty;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;
use SanderMuller\FluentValidation\FastCheckCompiler;
use Stringable;

trait SelfValidates
{
    public bool $implicit = true;

    private const DATE_COMPARISON_RULES = ['after', 'after_or_equal', 'before', 'before_or_equal', 'date_equals'];

    private const FIELD_COMPARISON_RULES = [...self::DATE_COMPARISON_RULES, 'same', 'different', 'gt', 'gte', 'lt', 'lte'];

    protected \Illuminate\Validation\Validator $validator;

    /** @var array<array-key, mixed> */
    protected array $data = [];

    private ?\Illuminate\Validation\Validator $ownRuleKeysFor = null;

    private ?\Illuminate\Validation\Validator $fastChecksFor = null;

    /** @var array{factoryReplaceable?: bool, implicit?: bool, implicitWhenAbsent?: bool, value?: (Closure(mixed): bool)|false, fields?: array{string, array<string, string>}|false, item?: (Closure(mixed, array<array-key, mixed>): bool)|false, wildcardKey?: string|false} */
    private array $fastChecks = [];

    /** @var list<string> */
    private array $ownRuleKeys = [];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $key = $this->keyInData($attribute);
        $nestedRules = $this->buildNestedRules($key);

        if (! Arr::has($this->data, $key) && ! $this->runsOnAbsentField() && ! $this->hasFixedChild($nestedRules, $key)) {
            return;
        }

        if ($this->shouldExclude($attribute)) {
            return;
        }

        // A null value with `nullable` skips validation — but only when there
        // are no nested (`each()` / `children()`) rules. With nested rules,
        // defer to the inner validator so a required child behaves like native
        // Laravel (and the compiled HasFluentRules path): enforced on a null
        // parent rather than silently skipped. Wildcard `each()` still passes
        // (it expands to nothing over null); only fixed `children()` differ.
        if ($nestedRules === [] && $this->isNullable($value)) {
            return;
        }

        if ($nestedRules === [] && $this->passesFastCheck($value, $key)) {
            return;
        }

        // Presence rule objects run first, as in the compiled rules.
        [$presenceRules, $otherRules] = $this->splitPresenceRules($this->buildValidationRules());
        $rules = [$key => [...$presenceRules, ...$otherRules]] + $nestedRules;

        $innerValidator = $this->makeInnerValidator($rules, $attribute, $key);

        $this->shareWildcardKeys($innerValidator, $key, array_keys($nestedRules));

        $passes = $innerValidator->passes();

        if ($nestedRules !== []) {
            $this->shareNestedRuleKeys($innerValidator);
        }

        if ($passes) {
            return;
        }

        $this->forwardErrors($innerValidator, $attribute, $nestedRules !== [], $fail);
    }

    /**
     * Whether a fast check proves the value passes, so the inner validator
     * cannot fail. A rule the fast check cannot compile goes to the inner
     * validator, and so does a value that fails, for the error message. When
     * the factory makes a subclass of Laravel's validator, every value goes
     * there: a fast check does not have the rules and hooks of that class.
     */
    private function passesFastCheck(mixed $value, string $key): bool
    {
        $compiled = $this->compiledRules();

        if (! is_string($compiled)) {
            return false;
        }

        $this->startFastChecksForThisRun();

        if (! ($this->fastChecks['factoryReplaceable'] ??= LaravelValidatorClass::isMadeByFactory())) {
            return false;
        }

        $check = $this->fastChecks['value'] ??= FastCheckCompiler::compile(self::withoutSometimes($compiled)) ?? false;

        if ($check !== false) {
            return $check($value);
        }

        $fields = $this->fastChecks['fields'] ??= $this->referencedFields(self::withoutSometimes($compiled));

        if ($fields === false) {
            return false;
        }

        $check = $this->fastChecks['item'] ??= FastCheckCompiler::compileWithItemContext($fields[0]) ?? false;

        if ($check === false) {
            return false;
        }

        $values = $this->referencedValues($fields[1], $key);

        if ($values === null) {
            return false;
        }

        // Laravel compares two arrays as it stores them, with a placeholder for
        // a dot or an asterisk in a key. $value has the original keys.
        return $check(is_array($value) ? Arr::get($this->data, $key) : $value, $values);
    }

    /**
     * Laravel runs no rule on an absent field with `sometimes`, and such a
     * field does not need a check here. A present field ignores `sometimes`.
     */
    private static function withoutSometimes(string $compiled): string
    {
        return implode('|', array_diff(explode('|', $compiled), ['sometimes']));
    }

    /**
     * Keeps the compiled checks for one validation run only: a date rule such
     * as `after:today` compiles the date in, and the resolver can change.
     */
    private function startFastChecksForThisRun(): void
    {
        $validator = $this->validator ?? null;

        if ($validator === null || $this->fastChecksFor !== $validator) {
            $this->fastChecksFor = $validator;
            $this->fastChecks = [];
        }
    }

    /**
     * The rules with each field they compare with renamed to `_ref<n>`, and
     * each field under that name. False when no rule compares with a field.
     *
     * @return array{string, array<string, string>}|false
     */
    private function referencedFields(string $compiled): array|false
    {
        $fields = [];
        $parts = explode('|', $compiled);

        foreach ($parts as $position => $part) {
            [$name, $field] = array_pad(explode(':', $part, 2), 2, null);

            if ($field === null || ! in_array($name, self::FIELD_COMPARISON_RULES, true) || str_contains($field, ',')) {
                continue;
            }

            // An escaped dot names a data key that holds a dot, which
            // Arr::get() cannot read, and Laravel can throw for a `%`: the
            // inner validator decides it.
            if (strpbrk($field, '\\%') !== false) {
                return false;
            }

            // A date rule reads a parameter that parses as a date as a date.
            if (in_array($name, self::DATE_COMPARISON_RULES, true) && strtotime($field) !== false) {
                continue;
            }

            $reference = '_ref' . count($fields);
            $fields[$reference] = $field;
            $parts[$position] = $name . ':' . $reference;
        }

        return $fields === [] ? false : [implode('|', $parts), $fields];
    }

    /**
     * The value of each referenced field. A `*` in a field takes this
     * attribute's key, as Laravel does. Null when a field cannot be decided
     * here.
     *
     * @param  array<string, string>  $fields
     * @param  string  $key  the attribute as Laravel stores it, see keyInData()
     * @return array<string, mixed>|null
     */
    private function referencedValues(array $fields, string $key): ?array
    {
        $indexes = null;
        $values = [];

        foreach ($fields as $reference => $field) {
            $path = $field;

            if (str_contains($field, '*')) {
                $indexes ??= $this->ownWildcardIndexes($key);

                if ($indexes === null || substr_count($field, '*') > count($indexes)) {
                    return null;
                }

                $path = vsprintf(str_replace('*', '%s', $field), $indexes);
            }

            $values[$reference] = Arr::get($this->data, $path);
        }

        return $values;
    }

    /**
     * The data keys that a `*` in a reference stands for; null when that cannot
     * be decided here.
     *
     * @return list<string>|null
     */
    private function ownWildcardIndexes(string $key): ?array
    {
        $wildcardKey = $this->fastChecks['wildcardKey'] ??= $this->ownWildcardKey() ?? false;

        if ($wildcardKey === false) {
            return null;
        }

        $indexes = $this->wildcardIndexes($wildcardKey, $key);

        return $indexes === [] ? null : $indexes;
    }

    /**
     * The wildcard key that Laravel reads the indexes from: the first one that
     * expanded into the attribute, which can be the key of another rule. Null
     * when that can differ per attribute, and when this rule object sits under
     * no or several keys.
     */
    private function ownWildcardKey(): ?string
    {
        $ruleKeys = $this->ownRuleKeys();

        if (count($ruleKeys) !== 1 || ! str_contains($ruleKeys[0], '*')) {
            return null;
        }

        /** @var array<string, list<int|string>> $outerKeys */
        $outerKeys = (new ReflectionProperty($this->validator, 'implicitAttributes'))->getValue($this->validator);
        $candidates = array_values(array_filter(array_keys($outerKeys), fn (string $outerKey): bool => $this->canExpandAlike($outerKey, $ruleKeys[0])));

        return count($candidates) === 1 || ($candidates[0] ?? null) === $ruleKeys[0] ? $candidates[0] : null;
    }

    /** Whether two rule keys can expand into the same attribute. */
    private function canExpandAlike(string $first, string $second): bool
    {
        $firstSegments = explode('.', $first);
        $secondSegments = explode('.', $second);

        if (count($firstSegments) !== count($secondSegments)) {
            return false;
        }

        foreach ($firstSegments as $position => $segment) {
            if ($segment !== $secondSegments[$position] && ! str_contains($segment . $secondSegments[$position], '*')) {
                return false;
            }
        }

        return true;
    }

    private function shareNestedRuleKeys(\Illuminate\Validation\Validator $innerValidator): void
    {
        if (isset($this->validator) && $this->validator->excludeUnvalidatedArrayKeys) {
            /** @var array<string, list<mixed>> $innerRules */
            $innerRules = $innerValidator->getRules();

            NestedRuleKeys::add($this->validator, $innerRules);
        }
    }

    /**
     * The attribute as a key in the parsed data. Laravel's parseData() replaces
     * a `.` or `*` inside a data key with a placeholder, and gives a rule object
     * the attribute without them, so `items.a.b.name` can be the key
     * `items.a__dot__<hash>b.name`. The rule key decides which dots belong to a
     * data key: a `*` stands for one data key, and a fixed key is a nested path.
     */
    private function keyInData(string $attribute): string
    {
        static $placeholderHash = null;
        $placeholderHash ??= new ReflectionProperty(\Illuminate\Validation\Validator::class, 'placeholderHash');

        $hash = $placeholderHash->getValue();

        if (! is_string($hash)) {
            return $attribute;
        }

        foreach ($this->ownRuleKeys() as $ruleKey) {
            $key = $this->keyForRuleKey($ruleKey, $attribute, $hash);

            if ($key !== null) {
                return $key;
            }
        }

        return $this->encodePath($this->data, explode('.', $attribute), $hash)[0];
    }

    /**
     * The keys of the outer validator's rules that hold this rule object.
     *
     * @return list<string>
     */
    private function ownRuleKeys(): array
    {
        if (! isset($this->validator)) {
            return [];
        }

        if ($this->ownRuleKeysFor === $this->validator) {
            return $this->ownRuleKeys;
        }

        /** @var array<array-key, mixed> $initialRules */
        $initialRules = (new ReflectionProperty(\Illuminate\Validation\Validator::class, 'initialRules'))->getValue($this->validator);
        $keys = [];

        foreach ($initialRules as $key => $rules) {
            if ($rules === $this || (is_array($rules) && in_array($this, $rules, true))) {
                $keys[] = (string) $key;
            }
        }

        $this->ownRuleKeysFor = $this->validator;

        return $this->ownRuleKeys = $keys;
    }

    /**
     * The data key that the rule key expanded into this attribute, if it fits.
     * A data key can hold a dot, so each `*` can match more than one segment.
     * The first split whose path up to the segment of the last `*` is in the data
     * wins, with the text after that `*` in the segment, such as `_id` in `*_id`.
     */
    private function keyForRuleKey(string $ruleKey, string $attribute, string $hash): ?string
    {
        if ($this->isOwnDataKey($ruleKey, $attribute, $hash)) {
            return $attribute;
        }

        $dot = '__dot__' . $hash;
        $parts = explode('*', $ruleKey);
        $decoded = array_map(static fn (string $part): string => str_replace(['\\.', $dot, '__asterisk__' . $hash], ['.', '.', '*'], $part), $parts);
        $encoded = array_map(static fn (string $part): string => str_replace('\\.', $dot, $part), $parts);

        if (count($parts) === 1) {
            return $decoded[0] === $attribute ? $encoded[0] : null;
        }

        if (! str_starts_with($attribute, $decoded[0])) {
            return null;
        }

        $first = null;

        foreach ($this->splits(substr($attribute, strlen($decoded[0])), array_slice($decoded, 1)) as $captures) {
            $key = $encoded[0];
            $throughLastWildcard = '';

            foreach ($captures as $position => $capture) {
                $key .= $this->encodeKey($capture, $hash);
                $throughLastWildcard = $key . Str::before($encoded[$position + 1], '.');
                $key .= $encoded[$position + 1];
            }

            if (Arr::has($this->data, $throughLastWildcard)) {
                return $key;
            }

            $first ??= $key;
        }

        return $first;
    }

    /**
     * Whether the attribute is its own data key: the rule key has at most one
     * `*` and no escaped dot, so it splits the attribute one way only, and the
     * part the `*` takes holds no `.` or `*` to encode.
     */
    private function isOwnDataKey(string $ruleKey, string $attribute, string $hash): bool
    {
        if (str_contains($ruleKey, '\\') || str_contains($ruleKey, $hash) || substr_count($ruleKey, '*') > 1) {
            return false;
        }

        $star = strpos($ruleKey, '*');

        if ($star === false) {
            return $ruleKey === $attribute;
        }

        $prefix = substr($ruleKey, 0, $star);
        $suffix = substr($ruleKey, $star + 1);
        $captureLength = strlen($attribute) - strlen($prefix) - strlen($suffix);

        return $captureLength >= 0
            && str_starts_with($attribute, $prefix)
            && str_ends_with($attribute, $suffix)
            && strpbrk(substr($attribute, strlen($prefix), $captureLength), '.*') === false;
    }

    /**
     * Each way to split the text into one capture for each `*`, where every
     * capture is followed by the fixed part after that `*`.
     *
     * @param  list<string>  $fixedParts  the parts after each `*`
     * @return iterable<list<string>>
     */
    private function splits(string $text, array $fixedParts): iterable
    {
        $fixed = $fixedParts[0];

        if (count($fixedParts) === 1) {
            if ($fixed === '' || str_ends_with($text, $fixed)) {
                yield [substr($text, 0, strlen($text) - strlen($fixed))];
            }

            return;
        }

        for ($at = strpos($text, $fixed); $at !== false; $at = strpos($text, $fixed, $at + 1)) {
            foreach ($this->splits(substr($text, $at + strlen($fixed)), array_slice($fixedParts, 1)) as $rest) {
                yield [substr($text, 0, $at), ...$rest];
            }
        }
    }

    /**
     * The encoded path of the segments, and whether the data has it. When the
     * data does not have it, the path follows the data as far as it can.
     *
     * @param  list<string>  $segments
     * @return array{string, bool}
     */
    private function encodePath(mixed $data, array $segments, string $hash): array
    {
        if ($segments === []) {
            return ['', true];
        }

        $partial = null;

        for ($take = 1; is_array($data) && $take <= count($segments); $take++) {
            $key = $this->encodeKey(implode('.', array_slice($segments, 0, $take)), $hash);

            if (! array_key_exists($key, $data)) {
                continue;
            }

            [$tail, $found] = $this->encodePath($data[$key], array_slice($segments, $take), $hash);
            $path = $tail === '' ? $key : $key . '.' . $tail;

            if ($found) {
                return [$path, true];
            }

            $partial ??= $path;
        }

        return [$partial ?? implode('.', array_map(fn (string $segment): string => $this->encodeKey($segment, $hash), $segments)), false];
    }

    private function encodeKey(string $key, string $hash): string
    {
        return str_replace(['.', '*'], ['__dot__' . $hash, '__asterisk__' . $hash], $key);
    }

    /**
     * Build the inner validator on the data the outer validator already parsed.
     * Validator::make() would parse it again, which walks the whole data for
     * every item and makes a wildcard array cost O(n²). Data from anywhere else,
     * such as a direct setData() call, still gets parsed. The check is free in
     * the common case: `===` returns at once when both hold the same array.
     *
     * @param  array<string, mixed>  $rules
     * @param  string  $key  the attribute as a key in the parsed data, which each rule key starts with
     */
    private function makeInnerValidator(array $rules, string $attribute, string $key): \Illuminate\Validation\Validator
    {
        $messages = $this->buildMessages($attribute);
        $attributes = $this->buildAttributes($attribute);

        if (str_contains($key . '.', '\\.')) {
            return self::withoutAfterHooks(BackslashKeyRules::set(Validator::make([], [], $messages, $attributes), $rules, $key, $this->data));
        }

        if (! isset($this->validator) || $this->data !== $this->validator->getData()) {
            return self::withoutAfterHooks(Validator::make($this->data, $rules, $messages, $attributes));
        }

        /** @var \Illuminate\Validation\Validator $validator */
        $validator = Validator::make([], [], $messages, $attributes);

        (new ReflectionProperty($validator, 'data'))->setValue($validator, $this->data);

        return self::withoutAfterHooks($validator->setRules($rules));
    }

    /**
     * A resolver's class can add after hooks when it is made. The outer
     * validator runs them once, so the inner validator must not.
     */
    private static function withoutAfterHooks(\Illuminate\Validation\Validator $validator): \Illuminate\Validation\Validator
    {
        (new ReflectionProperty($validator, 'after'))->setValue($validator, []);

        return $validator;
    }

    /**
     * Give the inner validator the wildcard keys of the outer validator, each
     * with the attribute it has for this item. Laravel uses them to replace the
     * `*` in a parameter such as `after:events.*.start_date`, and it shows the
     * raw name (`0.sort_order`, not `0.sort order`) only for these attributes.
     * A fixed child key from `children()` gets its wildcard key too, because the
     * outer validator never expanded it. The outer formatter for these names is
     * shared too.
     *
     * Only this item's attribute is shared, not the full list of the outer
     * validator, so a lookup in the inner validator does not grow with the
     * number of items.
     *
     * @param  list<string>  $nestedKeys
     */
    private function shareWildcardKeys(\Illuminate\Validation\Validator $innerValidator, string $attribute, array $nestedKeys): void
    {
        if (! isset($this->validator)) {
            return;
        }

        $formatter = (new ReflectionProperty($this->validator, 'implicitAttributesFormatter'))->getValue($this->validator);

        if ($formatter !== null) {
            /** @var callable(string): string $formatter */
            $innerValidator->setImplicitAttributesFormatter($formatter);
        }

        /** @var array<string, list<int|string>> $outerKeys */
        $outerKeys = (new ReflectionProperty($this->validator, 'implicitAttributes'))->getValue($this->validator);
        $match = $this->wildcardKeyOf($attribute, $outerKeys);

        if ($match === null) {
            return;
        }

        [$wildcardKey, $outerAttribute] = $match;
        $shared = [$wildcardKey => [$outerAttribute]];

        foreach ($nestedKeys as $nestedKey) {
            if (! str_contains($nestedKey, '*') && str_starts_with($nestedKey, $attribute . '.')) {
                $shared[$wildcardKey . substr($nestedKey, strlen($attribute))] = [$nestedKey];
            }
        }

        $indexes = $this->wildcardIndexes($wildcardKey, $attribute);

        foreach (array_keys($outerKeys) as $key) {
            $expanded = $this->expandForThisItem($key, $indexes);

            if ($expanded !== null) {
                $shared[$key] ??= [$expanded];
            }
        }

        $property = new ReflectionProperty($innerValidator, 'implicitAttributes');

        /** @var array<string, list<int|string>> $innerKeys */
        $innerKeys = $property->getValue($innerValidator);
        $property->setValue($innerValidator, $this->underWildcardKey($innerKeys, $attribute, $wildcardKey) + $shared);
    }

    /**
     * The inner validator expanded `each()` under the concrete attribute
     * (`groups.0.rows.*`). A reference such as `groups.*.rows.*.start` needs the
     * full wildcard key (`groups.*.rows.*`) to find both indexes.
     *
     * @param  array<string, list<int|string>>  $innerKeys
     * @return array<string, list<int|string>>
     */
    private function underWildcardKey(array $innerKeys, string $attribute, string $wildcardKey): array
    {
        $keys = [];

        foreach ($innerKeys as $key => $attributes) {
            $keys[str_starts_with($key, $attribute . '.') ? $wildcardKey . substr($key, strlen($attribute)) : $key] = $attributes;
        }

        return $keys;
    }

    /**
     * The attribute that a wildcard key has for this item's indexes, when the
     * data has it. Laravel expands a wildcard only over the keys in the data, so
     * `other.*.start_date` has no `other.0.start_date` when `other` has no `0`.
     *
     * @param  list<string>  $indexes
     */
    private function expandForThisItem(string $key, array $indexes): ?string
    {
        $segments = explode('.', $key);
        $used = 0;
        $last = null;

        foreach ($segments as $position => $segment) {
            if ($segment === '*') {
                if (! isset($indexes[$used])) {
                    return null;
                }

                $segments[$position] = $indexes[$used++];
                $last = $position;
            }
        }

        if ($last === null || ! Arr::has($this->data, implode('.', array_slice($segments, 0, $last + 1)))) {
            return null;
        }

        return implode('.', $segments);
    }

    /**
     * The wildcard key that the outer validator expanded into this attribute,
     * and the attribute as that validator stores it.
     *
     * The attribute is matched against each key's pattern, not searched in the
     * key's list of attributes, so the cost does not grow with the number of
     * items. A key that fits counts only when the data has the attribute, as
     * Laravel expands a wildcard only over the keys in the data. A key with a
     * `*` inside a segment is the exception, see hasWildcardInsideSegment().
     * A top-level `*` stores integer keys, and PHP makes a key an integer only
     * when it is the canonical form of one (`1`, `-1`, not `01`).
     *
     * @param  array<string, list<int|string>>  $outerKeys
     * @return array{string, int|string}|null
     */
    private function wildcardKeyOf(string $attribute, array $outerKeys): ?array
    {
        $stored = (string) (int) $attribute === $attribute ? (int) $attribute : $attribute;

        foreach ($outerKeys as $wildcardKey => $attributes) {
            $pattern = str_replace('\\*', '([^\\.]*)', preg_quote($wildcardKey, '/'));

            if (preg_match('/^' . $pattern . '$/', $attribute, $matches) !== 1) {
                continue;
            }

            $expanded = $this->hasWildcardInsideSegment($wildcardKey)
                ? in_array($stored, $attributes, true)
                : $this->expandForThisItem($wildcardKey, array_values(array_slice($matches, 1))) === $attribute;

            if ($expanded) {
                return [$wildcardKey, $stored];
            }
        }

        return null;
    }

    /**
     * A key such as `items.*_name` has a `*` inside a segment. The data check in
     * expandForThisItem() works on whole segments only, so such a key falls
     * back to a search in the outer list.
     */
    private function hasWildcardInsideSegment(string $wildcardKey): bool
    {
        foreach (explode('.', $wildcardKey) as $segment) {
            if ($segment !== '*' && str_contains($segment, '*')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The values that the `*` segments of the wildcard key have in this
     * attribute, as Laravel's Validator::getExplicitKeys() finds them.
     *
     * @return list<string>
     */
    private function wildcardIndexes(string $wildcardKey, string $attribute): array
    {
        $pattern = str_replace('\\*', '([^\\.]*)', preg_quote($wildcardKey, '/'));

        if (preg_match('/^' . $pattern . '/', $attribute, $matches) !== 1) {
            return [];
        }

        return array_values(array_slice($matches, 1));
    }

    /** @return array<string, string> */
    private function buildMessages(string $attribute): array
    {
        /** @var array<string, string> $messages */
        $messages = $this->validator->customMessages ?? [];

        foreach ($this->getCustomMessages() as $ruleName => $message) {
            $messages[$ruleName === '' ? $attribute : $attribute . '.' . $ruleName] = $message;
        }

        return $messages;
    }

    /** @return array<string, string> */
    private function buildAttributes(string $attribute): array
    {
        /** @var array<string, string> $attributes */
        $attributes = $this->validator->customAttributes ?? [];

        if ($this->getLabel() !== null) {
            $attributes[$attribute] = $this->getLabel();
        }

        return $attributes;
    }

    private function forwardErrors(
        \Illuminate\Validation\Validator $innerValidator,
        string $attribute,
        bool $hasNestedRules,
        Closure $fail,
    ): void {
        /** @var array<string, list<string>> $errors */
        $errors = $innerValidator->errors()->toArray();

        foreach ($errors as $errorAttribute => $errorMessages) {
            foreach ($errorMessages as $errorMessage) {
                if ($hasNestedRules && $errorAttribute !== $attribute) {
                    $this->validator->errors()->add($errorAttribute, $errorMessage);
                } else {
                    $fail($errorMessage);
                }
            }
        }

        $this->forwardFailedRuleIdentifiers($innerValidator);
    }

    /**
     * Copy failed rule identifiers from the inner validator to the outer
     * so assertHasErrors(['field' => 'rule']) and $validator->failed() work.
     */
    private function forwardFailedRuleIdentifiers(\Illuminate\Validation\Validator $innerValidator): void
    {
        /** @var array<string, array<string, list<mixed>>> $failedRules */
        $failedRules = $innerValidator->failed();

        if ($failedRules === []) {
            return;
        }

        $prop = new ReflectionProperty($this->validator, 'failedRules');

        /** @var array<string, array<string, list<mixed>>> $existing */
        $existing = $prop->getValue($this->validator);

        foreach ($failedRules as $failedAttribute => $rules) {
            /** @var array<string, list<mixed>> $rules */
            foreach ($rules as $rule => $params) {
                $existing[$failedAttribute][$rule] = $params;
            }
        }

        $prop->setValue($this->validator, $existing);
    }

    private function isNullable(mixed $value): bool
    {
        return is_null($value)
            && in_array('nullable', $this->constraints, true)
            && ! $this->hasImplicitRule();
    }

    /**
     * Whether Laravel runs one of the field's own rules when the field is
     * absent: an exclude rule, or an implicit rule without `sometimes`.
     * `filled` always passes then, so it does not count.
     */
    private function runsOnAbsentField(): bool
    {
        foreach ($this->constraints as $constraint) {
            if (str_starts_with((string) $constraint, 'exclude')) {
                return true;
            }
        }

        foreach ($this->rules as $rule) {
            if ($rule instanceof ExcludeIf || $rule instanceof ExcludeUnless) {
                return true;
            }
        }

        return ! in_array('sometimes', $this->constraints, true) && $this->hasImplicitRule(isAbsent: true);
    }

    /**
     * Whether a nested rule key is a fixed path, as `children()` makes it.
     * Laravel runs its rules when the parent is absent. A `*` from `each()`
     * then expands to nothing.
     *
     * @param  array<string, mixed>  $nestedRules
     */
    private function hasFixedChild(array $nestedRules, string $key): bool
    {
        foreach (array_keys($nestedRules) as $nestedKey) {
            if (! str_contains(substr($nestedKey, strlen($key)), '*')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a rule can be implicit. Laravel runs an implicit rule, such as
     * `required` or `accepted`, on an absent field and on a null value, also
     * with `nullable`. The inner validator then gives the native result.
     */
    private function hasImplicitRule(bool $isAbsent = false): bool
    {
        $this->startFastChecksForThisRun();

        return $this->fastChecks[$isAbsent ? 'implicitWhenAbsent' : 'implicit'] ??= $this->findsImplicitRule($isAbsent ? ['filled'] : []);
    }

    /** @param  list<string>  $ignored  constraints that do not count */
    private function findsImplicitRule(array $ignored): bool
    {
        // The validator also knows the rules of Validator::extendImplicit().
        $validator = $this->validator ?? Validator::make([], []);
        $isImplicit = new ReflectionMethod(\Illuminate\Validation\Validator::class, 'isImplicit');

        foreach (array_diff($this->constraints, $ignored) as $constraint) {
            if ($isImplicit->invoke($validator, Str::studly(trim(explode(':', (string) $constraint, 2)[0]))) === true) {
                return true;
            }
        }

        foreach ($this->rules as $rule) {
            // ConditionalRules, from whenInput(), can add any rule.
            if ($rule instanceof RequiredIf || $rule instanceof RequiredUnless || $rule instanceof ConditionalRules || ($rule->implicit ?? false) === true) {
                return true;
            }

            if (! $rule instanceof Stringable && $isImplicit->invoke($validator, $rule) === true) {
                return true;
            }
        }

        return false;
    }

    private function shouldExclude(string $attribute): bool
    {
        // Check ExcludeIf/ExcludeUnless rule objects (closure/bool variant)
        foreach ($this->rules as $rule) {
            if ($rule instanceof ExcludeIf || $rule instanceof ExcludeUnless) {
                $resolved = (string) $rule;

                if ($resolved === 'exclude') {
                    $this->validator->addFailure($attribute, 'Exclude');

                    return true;
                }
            }
        }

        // Check string-based exclude constraints
        foreach ($this->constraints as $constraint) {
            if ($constraint === 'exclude') {
                $this->validator->addFailure($attribute, 'Exclude');

                return true;
            }
        }

        return false;
    }

    public function canCompile(): bool
    {
        return $this->rules === [];
    }

    /** @var string|list<string|object>|null */
    protected string|array|null $compiledCache = null;

    public function __clone(): void
    {
        $this->compiledCache = null;
        $this->fastChecksFor = null;
        $this->fastChecks = [];
    }

    /**
     * Compile to native Laravel format. Returns a pipe-joined string
     * when possible (faster for Laravel to parse), or an array when
     * non-stringable object rules are present. Memoized since rule
     * objects are immutable after construction.
     *
     * @return string|list<string|object>
     */
    public function compiledRules(): string|array
    {
        return $this->compiledCache ??= $this->buildCompiledRules();
    }

    /**
     * Get the compiled rules as an array. Useful for debugging and testing.
     *
     * @return list<string|object>
     */
    public function toArray(): array
    {
        $compiled = $this->compiledRules();

        if (is_array($compiled)) {
            return $compiled;
        }

        return $compiled === '' ? [] : explode('|', $compiled);
    }

    /**
     * Dump the compiled rules and terminate execution.
     */
    public function dd(mixed ...$args): never
    {
        dd($this->toArray(), ...$args);
    }

    /**
     * Dump the compiled rules.
     */
    public function dump(mixed ...$args): static
    {
        dump($this->toArray(), ...$args);

        return $this;
    }

    /** @return string|list<string|object> */
    private function buildCompiledRules(): string|array
    {
        $rules = $this->buildValidationRules();

        // Try to produce a pipe-joined string for fastest Laravel parsing.
        // Only In and NotIn are safe to stringify — Exists/Unique/Dimensions
        // can have closure-based wheres that are silently dropped by __toString().
        /** @var list<string> $stringified */
        $stringified = [];
        $allStringifiable = true;

        foreach ($rules as $rule) {
            if (is_string($rule)) {
                $stringified[] = $rule;
            } elseif ($rule instanceof Stringable && $this->isSafeToStringify($rule)) {
                $stringified[] = (string) $rule;
            } else {
                $allStringifiable = false;
                break;
            }
        }

        if ($allStringifiable && ! self::anyContainsPipe($stringified)) {
            // Skip the pipe-join when a rule token contains a literal `|` — e.g.
            // `regex:/^(a|b)$/`. Laravel's parser splits string rules on `|`, so
            // joining would corrupt the pattern; the array form below is parsed
            // element-by-element and keeps it intact.
            /** @var list<string> $stringified — all elements are strings (either originally or via __toString) */
            return implode('|', $stringified);
        }

        // Presence modifiers (ExcludeIf, RequiredIf, etc.) must run before
        // type constraints. Other object rules (closures, custom ValidationRule)
        // run after constraints so bail/type checks can stop validation first.
        // An object that stands in for a string constraint keeps its place.
        $presenceRules = [];
        $constraints = [];
        $otherRules = [];

        foreach ($rules as $rule) {
            if (is_string($rule) || $this->isConstraintObject($rule)) {
                $constraints[] = $rule;
            } elseif ($this->isPresenceModifier($rule)) {
                $presenceRules[] = $rule;
            } else {
                $otherRules[] = $rule;
            }
        }

        return [...$presenceRules, ...$constraints, ...$otherRules];
    }

    /**
     * Whether an object rule replaces a string constraint, so it must keep
     * that constraint's position. BooleanRule::allowWords() uses this.
     */
    protected function isConstraintObject(object $rule): bool
    {
        return false;
    }

    /**
     * Does any compiled rule token contain a literal `|`? Such a token (e.g. a
     * `regex:/^(a|b)$/` pattern) cannot be safely pipe-joined — Laravel's parser
     * would split it. Rules with one fall back to array form instead.
     *
     * @param  list<string>  $rules
     */
    private function anyContainsPipe(array $rules): bool
    {
        foreach ($rules as $rule) {
            if (str_contains($rule, '|')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only In and NotIn are safe to stringify — they hold scalar value lists.
     * Exists, Unique, and Dimensions can have closure-based wheres or callbacks
     * that are silently dropped by __toString().
     */
    private function isSafeToStringify(object $rule): bool
    {
        return $rule instanceof In
            || $rule instanceof NotIn;
    }

    private function isPresenceModifier(object $rule): bool
    {
        return $rule instanceof ExcludeIf || $rule instanceof ExcludeUnless
            || $rule instanceof RequiredIf || $rule instanceof RequiredUnless
            || $rule instanceof ProhibitedIf || $rule instanceof ProhibitedUnless;
    }

    /** @return list<string|object> */
    protected function buildValidationRules(): array
    {
        return [...$this->rules, ...$this->constraints];
    }

    /**
     * The rules split into the presence rule objects, which run first as in
     * buildCompiledRules(), and the rest, each in their own order.
     *
     * @param  list<string|object>  $rules
     * @return array{list<string|object>, list<string|object>}
     */
    protected function splitPresenceRules(array $rules): array
    {
        $presenceRules = [];
        $otherRules = [];

        foreach ($rules as $rule) {
            if (is_object($rule) && $this->isPresenceModifier($rule)) {
                $presenceRules[] = $rule;
            } else {
                $otherRules[] = $rule;
            }
        }

        return [$presenceRules, $otherRules];
    }

    /** @return array<string, mixed> */
    public function buildNestedRules(string $attribute): array
    {
        return [];
    }

    public function setValidator(\Illuminate\Validation\Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    /** @param  array<array-key, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }
}
