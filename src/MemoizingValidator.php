<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation;

use Closure;
use Illuminate\Contracts\Validation\ParameterizedRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ValidationData;
use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\Internal\CustomRuleRuns;
use SanderMuller\FluentValidation\Internal\DataFreeExplode;
use SanderMuller\FluentValidation\Internal\ExpandedRulesNeeded;
use SanderMuller\FluentValidation\Internal\ItemMessageSources;
use SanderMuller\FluentValidation\Internal\LocalArrayCandidates;

/**
 * Validator subclass that memoizes string-rule parsing. Behaviour-identical
 * to {@see Validator} — pass/fail, messages, and order are byte-identical,
 * but on Laravel up to 13.49, see {@see removeAttribute()}.
 *
 * `ValidationRuleParser::parse('max:255')` → `['Max', ['255']]` is a pure,
 * context-free function of the rule string, but vanilla recomputes it
 * constantly: {@see getRule()} loops EVERY rule of an attribute and parses
 * each, and it is reached from many probes per pass (`hasRule`,
 * `isValidatable`, `requireParameterCount`, dependent-field checks…), so the
 * same string is re-parsed repeatedly within one `passes()` — roughly
 * O(rules²) per attribute. On a reused per-item validator (see
 * {@see Internal\ItemValidator}) it re-parses once per item on top of that.
 * Memoizing collapses the re-parses to a single hash hit.
 *
 * The memo is **static**: parsing has no instance/config state and no
 * invalidation trigger, so it is globally correct, shared across every
 * instance (and subclass — {@see OptimizedValidator} extends this class), and
 * stays warm for the worker's lifetime under Octane. Non-string rules
 * (arrays, `Rule` objects, `CompilableRules`) bypass the memo and parse live,
 * exactly as vanilla — they have no stable string key.
 *
 * `validateAttribute()`'s single parse-per-rule is left to vanilla: overriding
 * that long method to save one parse per rule isn't worth the fragility.
 */
class MemoizingValidator extends Validator
{
    /**
     * Soft cap on the parse cache. Rule strings normally converge to a small
     * fixed set per app, but apps that build rules from runtime values
     * (per-tenant `in:` lists, request-specific regexes, generated literals)
     * can grow the cache without bound on long-lived Octane workers. Above
     * this size we drop the cache to avoid worker bloat — correctness is
     * preserved, only the warm hit-rate resets. Mirrors
     * {@see FastCheckCompiler}'s compile-cache cap.
     */
    private const PARSE_CACHE_MAX = 1024;

    /**
     * Worker-global memo: rule string => parsed `[name, parameters]`.
     *
     * @var array<string, array<int, mixed>>
     */
    protected static array $parsedRuleCache = [];

    /**
     * The rules setData() explodes from the initial rules, kept when the
     * explode does not read the data: null before the first setData(), false
     * when it reads the data.
     *
     * @var array<array-key, mixed>|false|null
     */
    private array|false|null $rulesWithoutData = null;

    /**
     * Sets the rules for new data, as the validator got its rules for its
     * data. Null when the initial rules are the rules for any data, or after
     * code set other rules.
     *
     * @var (Closure(self, array<string, mixed>, bool): void)|null
     */
    private ?Closure $rulesForData = null;

    /** Whether code replaced the attribute names, which drops the names of the rules, see {@see withRulesForData()}. */
    private bool $attributeNamesReplaced = false;

    /**
     * Message templates by translator, locale, attribute type, rule and
     * attribute, for the custom and fallback messages in $messageSources.
     *
     * @var array<string, string>
     */
    private array $messageTemplates = [];

    /** @var array{0: array<array-key, mixed>, 1: array<array-key, mixed>}|null */
    private ?array $messageSources = null;

    /**
     * Gives the full path of an attribute of one wildcard item, so `:index`
     * and `:position` read the item's own index. For the fields without a
     * wildcard it gives the attribute itself, so that their custom rules wait.
     *
     * @var (Closure(string): string)|null
     */
    private ?Closure $placeholderAttribute = null;

    /** The runs of the custom rules in this validation by the engine of `RuleSet`. */
    private ?CustomRuleRuns $customRuleRuns = null;

    /** The attribute whose message getMessage() looks up. */
    private ?string $messageAttribute = null;

    /**
     * Whether a `validation.custom` line can name one item, such as
     * `addresses.1.postcode`, by translator and locale.
     *
     * @var array<string, bool>
     */
    private array $hasItemCustomLines = [];

    /** The messages and attribute names keyed as Laravel reads them for an item field. */
    private ?ItemMessageSources $itemSources = null;

    /** @var array{messages?: LocalArrayCandidates, attributes?: LocalArrayCandidates} */
    private array $localCandidates = [];

    /**
     * The values that each `in_array` rule reads, by the field it names.
     *
     * @var array<string, array<array-key, mixed>>
     */
    private array $inArrayFieldValues = [];

    /** @var array<array-key, mixed> the data the values come from */
    private array $inArrayData = [];

    /**
     * Clear the static parse cache. Used by tests that need a known cache
     * state; the Octane lifecycle is not a caller — workers tolerate the
     * cap-reset at runtime via {@see getRule()}.
     *
     * @internal Test-only.
     */
    public static function resetParseCache(): void
    {
        self::$parsedRuleCache = [];
    }

    /**
     * Sets the data, and reuses the rules the first call exploded when the
     * explode does not read the data, see {@see DataFreeExplode}.
     * Byte-identical to the parent otherwise.
     *
     * @param  array<array-key, mixed>  $data
     * @return $this
     */
    public function setData(array $data): static
    {
        if ($this->rulesForData instanceof Closure) {
            $rulesForData = $this->rulesForData;
            $this->data = $this->parseData($data);
            /** @var array<string, mixed> $data */
            $rulesForData($this, $data, ! $this->attributeNamesReplaced);
            // The closure sets the rules with setRules(), which drops it.
            $this->rulesForData = $rulesForData;

            return $this;
        }

        if (! is_array($this->rulesWithoutData)) {
            // parent::setData() calls setRules() with the same initial rules,
            // which clears the known result.
            $readsData = $this->rulesWithoutData === false;
            parent::setData($data);
            $this->rulesWithoutData = $readsData || ! DataFreeExplode::isPossible($this->initialRules, $this->placeholderAttribute instanceof Closure) ? false : $this->rules;

            return $this;
        }

        $this->data = $this->parseData($data);
        $this->rules = $this->rulesWithoutData;

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $rules
     * @return $this
     */
    public function setRules(array $rules): static
    {
        $this->rulesWithoutData = null;
        $this->rulesForData = null;

        return parent::setRules($rules);
    }

    /**
     * Gives setData() the rules for new data. Laravel explodes the initial
     * rules again for new data, which gives the wrong rules when they are
     * expanded for the data the validator was built with.
     *
     * @internal
     *
     * @param  Closure(self, array<string, mixed>, bool): void  $rulesForData  sets the rules for the data, which the validator already has, and the names of the rules unless code replaced the attribute names
     * @return $this
     */
    public function withRulesForData(Closure $rulesForData): static
    {
        $this->rulesForData = $rulesForData;

        return $this;
    }

    /**
     * Laravel's validator gets the names of the rules with the other
     * attribute names, so code that replaces those drops the names of the
     * rules, also for new data.
     *
     * @param  array<array-key, mixed>  $attributes
     * @return $this
     */
    public function setAttributeNames(array $attributes): static
    {
        $this->attributeNamesReplaced = true;

        return parent::setAttributeNames($attributes);
    }

    /**
     * Looks up the message template once per attribute, rule and attribute
     * type. The key also holds the translator, its locale and its fallback
     * locale, and the item's path when a message or custom line can name one
     * item.
     * A change of the custom or fallback messages drops the kept
     * templates. Translation lines added while the validator lives are not
     * seen.
     *
     * @param  string  $attribute
     * @param  string  $rule
     */
    protected function getMessage($attribute, $rule): mixed
    {
        if ($this->replacePlaceholderInString((string) $attribute) !== (string) $attribute) {
            // Laravel looks up the type of the attribute with and without the placeholder.
            return $this->messageFor((string) $attribute, (string) $rule);
        }

        $sources = [$this->customMessages, $this->fallbackMessages];

        if ($sources !== $this->messageSources) {
            $this->messageTemplates = [];
            $this->messageSources = $sources;
        }

        $translatorKey = spl_object_id($this->translator) . '|' . $this->translator->getLocale() . '|' . ($this->translator instanceof Translator ? $this->translator->getFallback() : '');
        // A message or line for one item gives each item its own message.
        $path = $this->placeholderAttribute instanceof Closure && ($this->itemSources?->hasItemMessages === true || ($this->hasItemCustomLines[$translatorKey] ??= $this->hasItemCustomLines())) ? $this->itemPath((string) $attribute) : '';
        $key = $translatorKey . '|' . $this->getAttributeType($attribute) . '|' . $rule . '|' . $attribute . '|' . $path;

        if (! isset($this->messageTemplates[$key])) {
            $message = $this->messageFor((string) $attribute, (string) $rule);

            if (! is_string($message)) {
                return $message;
            }

            $this->messageTemplates[$key] = $message;
        }

        return $this->messageTemplates[$key];
    }

    /** @return string */
    private function messageFor(string $attribute, string $rule): mixed
    {
        $this->messageAttribute = $attribute;

        try {
            return parent::getMessage($attribute, $rule);
        } finally {
            $this->messageAttribute = null;
        }
    }

    /**
     * Laravel looks up the `validation.custom` line of a wildcard item's field
     * by its full path, such as `addresses.0.postcode`.
     *
     * @param  array<array-key, mixed>|string  $keys
     */
    protected function getCustomMessageFromTranslator($keys): mixed
    {
        $keys = Arr::wrap($keys);

        if (! $this->placeholderAttribute instanceof Closure || $this->messageAttribute === null) {
            return parent::getCustomMessageFromTranslator($keys);
        }

        $prefix = 'validation.custom.' . $this->messageAttribute . '.';
        $itemPrefix = 'validation.custom.' . $this->itemPath($this->messageAttribute) . '.';
        $itemKeys = array_map(static fn (mixed $key): mixed => is_string($key) && str_starts_with($key, $prefix) ? $itemPrefix . substr($key, strlen($prefix)) : $key, $keys);
        $message = parent::getCustomMessageFromTranslator($itemKeys);

        $lastKey = Arr::last($keys);

        // Laravel returns the last key when no line matches.
        return $message === Arr::last($itemKeys) && is_string($lastKey) ? $lastKey : $message;
    }

    /**
     * Laravel looks up the `validation.attributes` line of a wildcard item's
     * field by its full path. A bare name of a top-level field keeps its name.
     *
     * @param  string  $name
     */
    protected function getAttributeFromTranslations($name): ?string
    {
        return parent::getAttributeFromTranslations($this->itemPath((string) $name));
    }

    /**
     * The full path of a field of the wildcard item, or the name as it is
     * for a name that is not a field of the item.
     */
    private function itemPath(string $name): string
    {
        if (! $this->placeholderAttribute instanceof Closure || ! isset($this->implicitAttributes[$this->getPrimaryAttribute($name)])) {
            return $name;
        }

        return ($this->placeholderAttribute)($name);
    }

    private function hasItemCustomLines(): bool
    {
        foreach (array_keys(Arr::dot((array) $this->translator->get('validation.custom'))) as $line) {
            if ($this->itemSources instanceof ItemMessageSources ? $this->itemSources->namesOneItem((string) $line) : preg_match('/(^|\.)\d+(\.|$)/', (string) $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Laravel looks up the caller's message for a wildcard item's field by
     * the field's full path.
     *
     * @param  string  $attribute
     * @param  string  $lowerRule
     * @param  array<array-key, mixed>|null  $source
     */
    protected function getFromLocalArray($attribute, $lowerRule, $source = null): mixed
    {
        if ((bool) $source) {
            return parent::getFromLocalArray($attribute, $lowerRule, $source);
        }

        [$path, $messages] = $this->itemSources instanceof ItemMessageSources
            ? [$this->itemPath((string) $attribute), $this->itemSources->messages]
            : [(string) $attribute, $this->customMessages];

        // All keys that Laravel can look up for this attribute and rule.
        $candidates = $this->localCandidates('messages', $messages, [$path . '.' . $lowerRule, (string) $lowerRule, $path, $path . '.' . Str::snake(class_basename((string) $lowerRule))]);

        return $candidates === [] ? null : parent::getFromLocalArray($path, $lowerRule, $candidates);
    }

    /**
     * The entries of the caller's messages or attribute names that can match
     * one of the keys. Laravel compares each key with every entry, so with an
     * entry for each item, each lookup costs O(n).
     *
     * @param  'messages'|'attributes'  $kind
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $keys
     * @return array<array-key, mixed>
     */
    private function localCandidates(string $kind, array $values, array $keys): array
    {
        if (($this->localCandidates[$kind] ?? null)?->values !== $values) {
            $this->localCandidates[$kind] = new LocalArrayCandidates($values);
        }

        return $this->localCandidates[$kind]->forKeys($keys);
    }

    /**
     * Laravel 13's check. Laravel 12 compares the attribute with each excluded
     * attribute, which costs O(n) for each attribute.
     *
     * @param  string  $attribute
     */
    protected function shouldBeExcluded($attribute): bool
    {
        $prefix = '';

        foreach (explode('.', (string) $attribute) as $segment) {
            $prefix .= $segment;

            if (isset($this->excludeAttributes[$prefix])) {
                return true;
            }

            $prefix .= '.';
        }

        return false;
    }

    /**
     * Laravel 13's exclusion. Laravel 12 makes the list unique again after each
     * exclusion, which costs O(n) for each exclusion.
     */
    protected function excludeAttribute(string $attribute): void
    {
        $this->excludeAttributes[$attribute] = $attribute;
    }

    public function passes(): bool
    {
        try {
            return parent::passes();
        } finally {
            unset($this->after['removeExcluded']);
        }
    }

    /**
     * Removes the excluded attributes after the loop, before the other after
     * hooks. Laravel up to 13.49 removes an attribute below an excluded one
     * while its loop runs, so a later rule reads the data without it.
     *
     * @param  string  $attribute
     */
    protected function removeAttribute($attribute): void
    {
        if ($this->shouldBeExcluded($attribute)) {
            $this->after = ['removeExcluded' => $this->removeExcludedAfterLoop(...)] + $this->after;
        } else {
            parent::removeAttribute($attribute);
        }
    }

    private function removeExcludedAfterLoop(): void
    {
        foreach (array_keys($this->rules) as $attribute) {
            if ($this->shouldBeExcluded((string) $attribute)) {
                parent::removeAttribute((string) $attribute);
            }
        }
    }

    /**
     * Laravel reads the values of the other field again for each attribute,
     * which costs O(n) for each attribute. This keeps the values until the
     * data changes. Newer versions of Laravel 13 keep them for the whole run.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  array<int, int|string>  $parameters
     */
    public function validateInArray($attribute, $value, $parameters): bool
    {
        if (! isset($parameters[0]) || property_exists(Validator::class, 'inArrayValueGroups')) {
            return parent::validateInArray($attribute, $value, $parameters);
        }

        if ($this->inArrayData !== $this->data) {
            $this->inArrayData = $this->data;
            $this->inArrayFieldValues = [];
        }

        $field = (string) $parameters[0];

        // Laravel 12 and the first versions of Laravel 13 also accept `1` for `'1'`, so Laravel decides a value that is not in the list.
        return in_array($value, $this->inArrayFieldValues[$field] ??= $this->valuesOf($field), true)
            || parent::validateInArray($attribute, $value, $parameters);
    }

    /**
     * The values of a field that can hold a `*`, as Laravel's in_array rule
     * reads them.
     *
     * @return array<array-key, mixed>
     */
    private function valuesOf(string $field): array
    {
        $data = ValidationData::extractDataFromPath(ValidationData::getLeadingExplicitAttributePath($field), $this->data);

        return Arr::where(Arr::dot($data), static fn (mixed $value, int|string $key): bool => Str::is($field, (string) $key));
    }

    /**
     * Laravel looks up the caller's name for a wildcard item's field by the
     * field's full path, and a rule object's label as an exact name.
     *
     * @param  string  $attribute
     * @param  array<array-key, mixed>|null  $source
     */
    protected function getAttributeFromLocalArray($attribute, $source = null): mixed
    {
        if ((bool) $source) {
            return parent::getAttributeFromLocalArray($attribute, $source);
        }

        if (! $this->itemSources instanceof ItemMessageSources) {
            return $this->attributeFromCandidates((string) $attribute, $this->customAttributes);
        }

        $callerAttributes = $this->itemSources->attributes;
        $ruleAttributes = $this->itemSources->ruleAttributes;

        if ($callerAttributes === [] && $ruleAttributes === []) {
            return null;
        }

        $path = $this->itemPath((string) $attribute);

        if (isset($callerAttributes[$path])) {
            return $callerAttributes[$path];
        }

        if ($path !== $attribute && $ruleAttributes !== [] && ($label = parent::getAttributeFromLocalArray($attribute, $ruleAttributes)) !== null) {
            return $label;
        }

        return $this->attributeFromCandidates($path, $callerAttributes);
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @return string|null
     */
    private function attributeFromCandidates(string $attribute, array $attributes): mixed
    {
        $candidates = $this->localCandidates('attributes', $attributes, [$attribute]);

        return $candidates === [] ? null : parent::getAttributeFromLocalArray($attribute, $candidates);
    }

    /**
     * Laravel calls this right before it runs a rule, with the parsed rule. A
     * custom rule on a field of a wildcard item must get the full path of the
     * field, so it runs here with that path, and Laravel does not run it
     * again. Laravel's own rule objects read their field in the data of the
     * item, and `WholeDataRules` leaves no other rule object to it. The
     * validator of the expanded rules has the full paths, and takes only the
     * errors of the rules that the engine ran.
     *
     * @param  object|string  $rule
     * @param  string  $attribute
     * @param  mixed  $value
     *
     * @throws ExpandedRulesNeeded when the rule puts an error on a field that it names itself
     */
    protected function isValidatable($rule, $attribute, $value): bool
    {
        $validatable = parent::isValidatable($rule, $attribute, $value);

        if (! $validatable || is_string($rule) || ! $this->customRuleRuns instanceof CustomRuleRuns) {
            return $validatable;
        }

        $customRule = $this->placeholderAttribute instanceof Closure
            ? $this->customRuleRuns->once($rule, $this->replacePlaceholderInString(($this->placeholderAttribute)($attribute)))
            : $this->customRuleRuns->kept($rule, $this->replacePlaceholderInString($attribute));

        if ($customRule === null) {
            return true;
        }

        $this->validateUsingCustomRule($attribute, $value, $customRule);

        if ($this->placeholderAttribute instanceof Closure && array_filter(array_keys($customRule->message()), is_string(...)) !== []) {
            throw new ExpandedRulesNeeded();
        }

        return false;
    }

    /**
     * @internal Set by the engine of `RuleSet`.
     *
     * @param  Closure(string): string  $placeholderAttribute
     */
    public function setPlaceholderAttribute(Closure $placeholderAttribute): void
    {
        $this->placeholderAttribute = $placeholderAttribute;
    }

    /** @internal Set by the engine of `RuleSet`, and by a validator that takes over from it. */
    public function setCustomRuleRuns(?CustomRuleRuns $runs): void
    {
        $this->customRuleRuns = $runs;
    }

    /** @internal Set by the per-item path of `RuleSet`. */
    public function setItemSources(ItemMessageSources $itemSources): void
    {
        if ($itemSources !== $this->itemSources) {
            // Which lines name one item depends on the group.
            $this->hasItemCustomLines = [];
        }

        $this->itemSources = $itemSources;
    }

    /**
     * @param  string  $message
     * @param  string  $attribute
     * @param  string  $placeholder
     */
    protected function replaceIndexOrPositionPlaceholder($message, $attribute, $placeholder, ?Closure $modifier = null): string
    {
        // Laravel returns the message as it is when it holds no placeholder.
        if (stripos($message, $placeholder) === false) {
            return $message;
        }

        if ($this->placeholderAttribute instanceof Closure) {
            $attribute = ($this->placeholderAttribute)($attribute);
        }

        return parent::replaceIndexOrPositionPlaceholder($message, $attribute, $placeholder, $modifier);
    }

    /**
     * Get a rule and its parameters for a given attribute, memoizing the parse
     * of string rules. Byte-identical to the parent otherwise.
     *
     * @param  string  $attribute
     * @param  string|array<array-key, mixed>  $rules
     * @return array<int, mixed>|null
     */
    protected function getRule($attribute, $rules): ?array
    {
        if (! array_key_exists($attribute, $this->rules)) {
            return null;
        }

        $rules = (array) $rules;

        /** @var array<int, mixed> $attributeRules */
        $attributeRules = $this->rules[$attribute];

        foreach ($attributeRules as $rule) {
            if (is_string($rule)) {
                $parsed = $this->memoizedParse($rule);
            } elseif (is_array($rule) || $rule instanceof ParameterizedRule) {
                // Array-form rules (e.g. ['Exists', ...]) and objects such as
                // Rule::requiredWith() parse to a string name and can match a
                // probe, so parse them live (no stable string key to memoize on).
                $parsed = ValidationRuleParser::parse(is_array($rule) ? $rule : $rule->toArray());
            } else {
                // Other Rule / CompilableRules objects parse to [$object, []] — the
                // name is the object, which can never equal a string rule-name
                // probe. Skipping is byte-identical to the parent, which would
                // parse then fail the in_array check below.
                continue;
            }

            [$name, $parameters] = $parsed;

            // Strict comparison (mandated by phpstan-strict-rules) is
            // behaviourally identical to the parent's loose `in_array` here:
            // both $name (a normalized rule name) and every element of $rules
            // are strings, so no type juggling can occur.
            if (in_array($name, $rules, true)) {
                return [$name, $parameters];
            }
        }

        return null;
    }

    /**
     * Parse a string rule once and cache it worker-wide.
     *
     * @return array<int, mixed>
     */
    private function memoizedParse(string $rule): array
    {
        if (! array_key_exists($rule, self::$parsedRuleCache)) {
            if (count(self::$parsedRuleCache) >= self::PARSE_CACHE_MAX) {
                self::$parsedRuleCache = [];
            }

            /** @var array<int, mixed> $freshParse */
            $freshParse = ValidationRuleParser::parse($rule);
            self::$parsedRuleCache[$rule] = $freshParse;
        }

        return self::$parsedRuleCache[$rule];
    }
}
