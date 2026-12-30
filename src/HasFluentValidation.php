<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation;

use Illuminate\Contracts\Validation\CompilableRules;
use SanderMuller\FluentValidation\Internal\ArrayItemRules;

/**
 * Add this trait to Livewire components to enable FluentRule support.
 * Compiles FluentRule objects to native Laravel format, extracts
 * labels and messages before Livewire's validator sees them.
 *
 * Supports both flat wildcard keys and each()/children():
 *
 *     class EditUser extends Component
 *     {
 *         use HasFluentValidation;
 *
 *         public function rules(): array
 *         {
 *             return [
 *                 'name'  => FluentRule::string('Name')->required()->max(255),
 *                 'items' => FluentRule::array()->required()->each([
 *                     'name' => FluentRule::string()->required(),
 *                 ]),
 *             ];
 *         }
 *     }
 */
trait HasFluentValidation
{
    /**
     * Cached metadata from FluentRule objects (labels and messages).
     * Populated by getRules(), consumed by getMessages()/getValidationAttributes().
     *
     * @var array{messages: array<string, string>, attributes: array<string, string>}|null
     */
    private ?array $fluentMetadataCache = null;

    /** validateOnly() looks its field up in the wildcard keys, so only validate() groups them. */
    private bool $groupsWildcards = false;

    /**
     * Override Livewire's getRules() to return compiled rules with
     * wildcard keys preserved (e.g. items.*.name). This ensures
     * hasRuleFor(), validateOnly(), and rulesForModel() work correctly.
     *
     * Also extracts labels and messages from FluentRule objects for
     * getMessages() and getValidationAttributes().
     *
     * @return array<string, mixed>
     */
    public function getRules(): array
    {
        $ruleSet = $this->resolveFluentRuleSource();

        if ($ruleSet->isEmpty()) {
            $this->fluentMetadataCache = ['messages' => [], 'attributes' => []];

            return $this->mergeRulesFromOutside([]);
        }

        if (! $ruleSet->hasObjectRules()) {
            $this->fluentMetadataCache = ['messages' => [], 'attributes' => []];

            return $this->mergeRulesFromOutside($ruleSet->flattenRules());
        }

        // Flatten: expands each()/children() into wildcard keys
        // but does NOT expand wildcards against data.
        $flattened = $ruleSet->flattenRules();

        // Extract labels and messages before compiling away the objects
        [$messages, $attributes] = RuleSet::extractMetadata($flattened);
        $this->fluentMetadataCache = ['messages' => $messages, 'attributes' => $attributes];

        return $this->mergeRulesFromOutside(RuleSet::compile($flattened));
    }

    /**
     * Override Livewire's getMessages() to include messages extracted
     * from FluentRule objects (e.g. ->message('Name is required!')).
     *
     * @return array<string, string>
     */
    public function getMessages(): array
    {
        if ($this->fluentMetadataCache === null) {
            $this->getRules();
        }

        $result = $this->fluentMetadataCache !== null ? $this->fluentMetadataCache['messages'] : [];

        if (method_exists($this, 'messages')) { // @phpstan-ignore function.alreadyNarrowedType,function.impossibleType
            /** @var array<string, string> */
            $result = array_merge($result, (array) $this->messages()); // @phpstan-ignore argument.type
        } elseif (property_exists($this, 'messages')) { // @phpstan-ignore function.alreadyNarrowedType
            /** @var array<string, string> */
            $result = array_merge($result, (array) $this->messages); // @phpstan-ignore argument.type
        }

        // Merge messagesFromOutside (same as Livewire's native getMessages())
        /** @var list<mixed> $outside */
        $outside = property_exists($this, 'messagesFromOutside') ? $this->messagesFromOutside : []; // @phpstan-ignore function.alreadyNarrowedType

        foreach ($outside as $item) {
            /** @var array<string, string> */
            $result = array_merge($result, (array) value($item)); // @phpstan-ignore argument.type
        }

        return $result;
    }

    /**
     * Override Livewire's getValidationAttributes() to include labels
     * extracted from FluentRule objects (e.g. FluentRule::string('Full Name')).
     *
     * @return array<string, string>
     */
    public function getValidationAttributes(): array
    {
        if ($this->fluentMetadataCache === null) {
            $this->getRules();
        }

        $result = $this->fluentMetadataCache !== null ? $this->fluentMetadataCache['attributes'] : [];

        if (method_exists($this, 'validationAttributes')) { // @phpstan-ignore function.alreadyNarrowedType,function.impossibleType
            /** @var array<string, string> */
            $result = array_merge($result, (array) $this->validationAttributes()); // @phpstan-ignore argument.type
        } elseif (property_exists($this, 'validationAttributes')) { // @phpstan-ignore function.alreadyNarrowedType
            /** @var array<string, string> */
            $result = array_merge($result, (array) $this->validationAttributes); // @phpstan-ignore argument.type
        }

        // Merge validationAttributesFromOutside (same as Livewire's native getValidationAttributes())
        /** @var list<mixed> $outside */
        $outside = property_exists($this, 'validationAttributesFromOutside') ? $this->validationAttributesFromOutside : []; // @phpstan-ignore function.alreadyNarrowedType

        foreach ($outside as $item) {
            /** @var array<string, string> */
            $result = array_merge($result, (array) value($item)); // @phpstan-ignore argument.type
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function validate(mixed $rules = null, mixed $messages = [], mixed $attributes = []): mixed
    {
        $rules = $this->toNullableArray($rules);
        $this->groupsWildcards = true;

        if ($rules === null) {
            // Livewire validates the form objects only when it receives no rules.
            /** @var array<string, mixed> */
            return parent::validate(null, ...$this->callerMessagesAndAttributes($messages, $attributes));
        }

        [$compiledRules, $compiledMessages, $compiledAttributes] = $this->compileFluentRules(
            $rules,
            $this->toStringMap($messages),
            $this->toStringMap($attributes),
        );

        /** @var array<string, mixed> */
        return parent::validate($compiledRules, $compiledMessages, $compiledAttributes);
    }

    /**
     * @return array<string, mixed>
     */
    public function validateOnly(mixed $field, mixed $rules = null, mixed $messages = [], mixed $attributes = [], mixed $dataOverrides = []): mixed
    {
        $rules = $this->toNullableArray($rules);
        $this->groupsWildcards = false;

        if ($rules === null) {
            // Livewire gives rules it receives to the form object of the field.
            [$messages, $attributes] = $this->callerMessagesAndAttributes($messages, $attributes);

            /** @var array<string, mixed> */
            return parent::validateOnly($field, null, $messages, $attributes, $dataOverrides);
        }

        [$compiledRules, $compiledMessages, $compiledAttributes] = $this->compileFluentRules(
            $rules,
            $this->toStringMap($messages),
            $this->toStringMap($attributes),
        );

        /** @var array<string, mixed> */
        return parent::validateOnly($field, $compiledRules, $compiledMessages, $compiledAttributes, $dataOverrides);
    }

    /**
     * Livewire reads the messages and attributes of the component itself, but
     * only when the caller gives none. Otherwise the caller's go on top.
     *
     * @return array{0: array<mixed>, 1: array<mixed>}
     */
    private function callerMessagesAndAttributes(mixed $messages, mixed $attributes): array
    {
        $messages = \is_array($messages) ? $messages : [];
        $attributes = \is_array($attributes) ? $attributes : [];

        // The rules can have changed since the last call.
        $this->fluentMetadataCache = null;

        return [
            $messages === [] ? [] : array_merge($this->getMessages(), $messages),
            $attributes === [] ? [] : array_merge($this->getValidationAttributes(), $attributes),
        ];
    }

    /**
     * Groups the wildcard rules of validate(), so that Laravel expands them faster.
     *
     * @return array{0: array<string, mixed>, 1: mixed, 2: mixed}
     */
    protected function providedOrGlobalRulesMessagesAndAttributes(mixed $rules, mixed $messages, mixed $attributes): array
    {
        $groupsWildcards = $this->groupsWildcards;
        $this->groupsWildcards = false;

        /** @var array{0: array<string, mixed>, 1: mixed, 2: mixed} $provided */
        $provided = parent::providedOrGlobalRulesMessagesAndAttributes($rules, $messages, $attributes);

        // An early Laravel 12 release has no such interface.
        if ($groupsWildcards && interface_exists(CompilableRules::class)) {
            /** @var array<string, mixed> $data */
            $data = $this->getDataForValidation($provided[0]);
            $provided[0] = ArrayItemRules::group($provided[0], $data);
        }

        return $provided;
    }

    /**
     * Merge with Livewire's rulesFromOutside (same as parent::getRules()).
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function mergeRulesFromOutside(array $rules): array
    {
        /** @var list<mixed> $outside */
        $outside = property_exists($this, 'rulesFromOutside') ? $this->rulesFromOutside : []; // @phpstan-ignore function.alreadyNarrowedType

        if ($outside === []) {
            return $rules;
        }

        /** @var array<string, mixed> $rulesFromOutside */
        $rulesFromOutside = array_merge_recursive(
            ...array_map(
                /** @return array<string, mixed> */
                static fn (mixed $i): array => (array) value($i),
                $outside,
            ),
        );

        return array_merge($rules, $rulesFromOutside);
    }

    /**
     * Resolve rules from the rules() method or $rules property,
     * matching Livewire's own fallback order. Preserves a caller-returned
     * RuleSet as-is so downstream code can reuse it without a
     * toArray()/from() round-trip.
     */
    private function resolveFluentRuleSource(): RuleSet
    {
        if (method_exists($this, 'rules')) { // @phpstan-ignore function.alreadyNarrowedType
            $rules = $this->rules();
        } elseif (property_exists($this, 'rules')) { // @phpstan-ignore function.alreadyNarrowedType
            $rules = $this->rules;
        } else {
            return RuleSet::make();
        }

        if ($rules instanceof RuleSet) {
            return $rules;
        }

        return RuleSet::from($this->toNullableArray($rules) ?? []);
    }

    /** @return array<string, mixed>|null */
    private function toNullableArray(mixed $value): ?array
    {
        if (! \is_array($value)) {
            return null;
        }

        $result = [];

        foreach ($value as $k => $v) {
            if (\is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    /** @return array<string, string> */
    private function toStringMap(mixed $value): array
    {
        if (! \is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $k => $v) {
            if (\is_string($k) && \is_string($v)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    /**
     * Compile FluentRule objects to native format and extract labels/messages.
     * The wildcards stay in the keys: `distinct` and validateOnly() need them.
     *
     * @param  array<string, mixed>|null  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array{0: array<string, mixed>|null, 1: array<string, string>, 2: array<string, string>}
     */
    protected function compileFluentRules(?array $rules, array $messages, array $attributes): array
    {
        // If no rules passed (null), resolve from rules() method or $rules
        // property. An explicitly empty array `[]` must NOT fall back to
        // the component's rules, as Livewire throws for $this->validate([]).
        $ruleSet = $rules !== null ? RuleSet::from($rules) : $this->resolveFluentRuleSource();

        if ($ruleSet->isEmpty()) {
            return [$rules, $messages, $attributes];
        }

        $hasFluentRules = $ruleSet->hasObjectRules();

        if (! $hasFluentRules) {
            return [$rules, $messages, $attributes];
        }

        $flatRules = $ruleSet->flattenRules();

        [$ruleMessages, $ruleAttributes] = RuleSet::extractMetadata($flatRules);

        return [
            RuleSet::compile($flatRules),
            array_merge($ruleMessages, $messages),
            array_merge($ruleAttributes, $attributes),
        ];
    }
}
