<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation;

use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Traits\Conditionable;
use Illuminate\Support\Traits\Macroable;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use InvalidArgumentException;
use IteratorAggregate;
use LogicException;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;
use SanderMuller\FluentValidation\Internal\DependentParameterKeys;
use SanderMuller\FluentValidation\Internal\DottedItemKeys;
use SanderMuller\FluentValidation\Internal\ExpandedRuleMerger;
use SanderMuller\FluentValidation\Internal\ExpandedValidatorSetup;
use SanderMuller\FluentValidation\Internal\FullPathRules;
use SanderMuller\FluentValidation\Internal\ItemErrorCollector;
use SanderMuller\FluentValidation\Internal\ItemGroupValidator;
use SanderMuller\FluentValidation\Internal\ItemMessageSources;
use SanderMuller\FluentValidation\Internal\ItemRuleCompiler;
use SanderMuller\FluentValidation\Internal\NativeValidatedData;
use SanderMuller\FluentValidation\Internal\OutsideItemReferences;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\Internal\ResolverStateValidator;
use SanderMuller\FluentValidation\Internal\RuleMetadata;
use SanderMuller\FluentValidation\Internal\RulesForData;
use SanderMuller\FluentValidation\Internal\TopLevelValidation;
use SanderMuller\FluentValidation\Internal\UnknownFields;
use SanderMuller\FluentValidation\Internal\ValidatedKeyOrder;
use SanderMuller\FluentValidation\Internal\ValidatorStateCopier;
use SanderMuller\FluentValidation\Internal\WildcardErrorOrder;
use SanderMuller\FluentValidation\Internal\WildcardExpansionOrder;
use SanderMuller\FluentValidation\Internal\WildcardGroupPasses;
use SanderMuller\FluentValidation\Internal\WildcardShape;
use SanderMuller\FluentValidation\Internal\WildcardValidatedData;
use SanderMuller\FluentValidation\Rules\ArrayRule;
use SanderMuller\FluentValidation\Rules\FieldRule;
use Traversable;

/**
 * TValidated is the shape `validate()` and `check()->validated()` return.
 * It stays `array<string, mixed>` unless a PHPStan extension narrows it from
 * the rules. Methods that change the field set reset it to the default.
 *
 * @template-covariant TValidated of array<string, mixed> = array<string, mixed>
 *
 * @implements Arrayable<string, mixed>
 * @implements IteratorAggregate<string, mixed>
 *
 * @phpstan-import-type ExcludedItem from WildcardValidatedData
 */
final class RuleSet implements Arrayable, IteratorAggregate
{
    use Conditionable;
    use Macroable;

    /** @var array<string, mixed> */
    private array $fields = [];

    private bool $failOnUnknownFields = false;

    private bool $dropUnknownFields = false;

    private bool $stopOnFirstFailure = false;

    private ?string $errorBag = null;

    private readonly ItemRuleCompiler $ruleCompiler;

    private readonly ItemErrorCollector $errorCollector;

    public function __construct()
    {
        $this->ruleCompiler = new ItemRuleCompiler();
        $this->errorCollector = new ItemErrorCollector();
    }

    /** @return self<array<string, mixed>> */
    public static function make(): self
    {
        return new self();
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return self<array<string, mixed>>
     */
    public static function from(array $rules): self
    {
        $ruleSet = new self();
        $ruleSet->fields = $rules;

        return $ruleSet;
    }

    /**
     * Build a RuleSet from a callback that receives a {@see FluentSchema}
     * builder, so field starters chain off one injected instance instead of
     * the repeated `FluentRule::` static prefix:
     *
     *     RuleSet::define(fn (FluentSchema $rules) => [
     *         'name'  => $rules->string()->required()->max(255),
     *         'email' => $rules->email()->required(),
     *     ])->validate($data);
     *
     * @param  Closure(FluentSchema): array<string, mixed>  $callback
     * @return self<array<string, mixed>>
     */
    public static function define(Closure $callback): self
    {
        return self::from($callback(new FluentSchema()));
    }

    /** @return self<array<string, mixed>> */
    public function field(string $name, mixed $rule): self
    {
        $this->fields[$name] = $rule;

        return $this;
    }

    /**
     * @param  RuleSet<array<string, mixed>>|array<string, mixed>  $rules
     * @return self<array<string, mixed>>
     */
    public function merge(self|array $rules): self
    {
        $this->fields = array_merge(
            $this->fields,
            $rules instanceof self ? $rules->fields : $rules,
        );

        return $this;
    }

    /**
     * @param  string|list<string>  ...$fields  Pass either as variadic strings
     *                                           (`->only('a', 'b')`) or as a single
     *                                           array (`->only(['a', 'b'])`) — matches
     *                                           Collection::only / Arr::only semantics.
     * @return self<array<string, mixed>>
     */
    public function only(string|array ...$fields): self
    {
        $flat = array_merge(...array_map(static fn (string|array $entry): array => is_array($entry) ? $entry : [$entry], $fields));
        $this->fields = array_intersect_key($this->fields, array_flip($flat));

        return $this;
    }

    /**
     * @param  string|list<string>  ...$fields  Accepts variadic strings or a single array (matches `only()`).
     * @return self<array<string, mixed>>
     */
    public function except(string|array ...$fields): self
    {
        $flat = array_merge(...array_map(static fn (string|array $entry): array => is_array($entry) ? $entry : [$entry], $fields));
        $this->fields = array_diff_key($this->fields, array_flip($flat));

        return $this;
    }

    /**
     * Collection-style alias of field().
     *
     * @return self<array<string, mixed>>
     */
    public function put(string $field, mixed $rule): self
    {
        return $this->field($field, $rule);
    }

    /**
     * Read a single field's stored rule (uncompiled), or `$default` when absent.
     */
    public function get(string $field, mixed $default = null): mixed
    {
        return $this->fields[$field] ?? $default;
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }

    /**
     * Whether any top-level field rule is an object (typically a FluentRule).
     * Mirrors the cheap `is_object` pre-check consumers use to decide if
     * compilation / metadata extraction is needed at all.
     */
    public function hasObjectRules(): bool
    {
        return array_filter($this->fields, is_object(...)) !== [];
    }

    /**
     * Read-modify-write a single field's rule. The stored rule is cloned (when
     * an object) before being passed to the callback, so mutations through
     * chain methods like `->rule(new X)` don't bleed back to prior captures
     * of the original.
     *
     *     $ruleSet->modify('email', fn (FluentRule $rule) => $rule->rule(new AllowedEducationEmail()));
     *
     * Throws when the field is not already in the rule set — use `put()` to
     * add new fields. The throw differentiates `modify` from `put` semantically:
     * silently creating missing keys would conflate the two.
     *
     * @param Closure(mixed): mixed $callback Receives the clone, returns the replacement rule.
     * @return self<array<string, mixed>>
     *
     * @throws LogicException When `$field` is not in the rule set.
     */
    public function modify(string $field, Closure $callback): self
    {
        if (! array_key_exists($field, $this->fields)) {
            throw new LogicException(
                "Field [{$field}] is not in the rule set — use put() to add new fields.",
            );
        }

        $original = $this->fields[$field];
        $clone = is_object($original) ? clone $original : $original;
        $this->fields[$field] = $callback($clone);

        return $this;
    }

    /**
     * Sugar for extending the keyed `each()` shape of an `ArrayRule` field —
     * later-wins merge, mirroring the `mergeEachRules` primitive. The common
     * subclass-extends-parent shape collapses from
     *
     *     parent::rules()->modify(self::ANSWERS, fn (ArrayRule $r) =>
     *         $r->mergeEachRules(['id' => FluentRule::numeric()->nullable()])
     *     );
     *
     * to
     *
     *     parent::rules()->modifyEach(self::ANSWERS, [
     *         'id' => FluentRule::numeric()->nullable(),
     *     ]);
     *
     * If strict add-only behaviour is required (collision throws), use the
     * primitive `modify($field, fn ($r) => $r->addEachRule($key, $rule))`.
     *
     * @param  array<string, ValidationRule>  $rules
     * @return self<array<string, mixed>>
     *
     * @throws LogicException When `$field` is not in the rule set, when the
     *                         stored rule is not an `ArrayRule`, or when the
     *                         stored rule's `each()` is list-shaped (a
     *                         `CannotExtendListShapedEach` bubbles out of
     *                         `mergeEachRules`).
     */
    public function modifyEach(string $field, array $rules): self
    {
        return $this->modify($field, static function (mixed $rule) use ($field, $rules): ValidationRule {
            if (! $rule instanceof ArrayRule) {
                throw new LogicException(
                    "Field [{$field}] is not an ArrayRule — modifyEach() only applies to array() rules.",
                );
            }

            return $rule->mergeEachRules($rules);
        });
    }

    /**
     * Sugar for extending the `children()` shape of a `FieldRule` — later-wins
     * merge, mirroring `FieldRule::mergeChildRules()`.
     *
     * Currently `FieldRule`-only; `ArrayRule` also exposes a `children()`
     * method but not the `add*` / `merge*` helpers as of 1.24.0 (no
     * consumer demand surfaced). Falls through to `modify()` with the
     * primitive if you need to extend an `ArrayRule`'s `children()`.
     *
     * @param  array<string, ValidationRule>  $rules
     * @return self<array<string, mixed>>
     *
     * @throws LogicException When `$field` is not in the rule set or the
     *                         stored rule is not a `FieldRule`.
     */
    public function modifyChildren(string $field, array $rules): self
    {
        return $this->modify($field, static function (mixed $rule) use ($field, $rules): ValidationRule {
            if (! $rule instanceof FieldRule) {
                throw new LogicException(
                    "Field [{$field}] is not a FieldRule — modifyChildren() only applies to FluentRule::field() rules. For ArrayRule::children() extension, use modify(\$field, fn (\$r) => \$r->children([...]))."
                );
            }

            return $rule->mergeChildRules($rules);
        });
    }

    /**
     * Reject input keys that are not present in the rule set, as Laravel's
     * form request does with `failOnUnknownFields()`. Each unknown field gets
     * the `validation.prohibited` message after the errors of the rules.
     *
     * @return self<TValidated>
     */
    public function failOnUnknownFields(): self
    {
        $this->failOnUnknownFields = true;

        return $this;
    }

    /**
     * Silently drop unvalidated array sub-keys from the `validated()` output.
     *
     * Lenient counterpart to {@see failOnUnknownFields()}: where that rejects
     * unknown keys with a "prohibited" error, this strips them. Maps to
     * Laravel's `Validator::$excludeUnvalidatedArrayKeys`.
     *
     * Top-level keys outside the rule set are already excluded from
     * `validated()`; this flag adds the same behavior to nested array shapes
     * declared via `children()`, `each()`, or dotted rule keys.
     *
     * If both flags are set, `failOnUnknownFields()` wins — unknown keys
     * trigger a validation error before the drop ever applies.
     *
     * @return self<TValidated>
     */
    public function dropUnknownFields(): self
    {
        $this->dropUnknownFields = true;

        return $this;
    }

    /**
     * Stop validating remaining fields after the first failure.
     *
     * @return self<TValidated>
     */
    public function stopOnFirstFailure(): self
    {
        $this->stopOnFirstFailure = true;

        return $this;
    }

    /**
     * Route the thrown `ValidationException` into a named error bag.
     *
     * Mirrors `Validator::validateWithBag($name, ...)` — useful when multiple
     * forms share a page and each needs its own error bag so their messages
     * don't collide. The bag only applies to the exception thrown by
     * `validate()` on failure; `check()`'s `Validated` result is unaffected
     * (it never throws, and the `MessageBag` it exposes has no "default" name).
     *
     *     RuleSet::from($rules)->withBag('updatePassword')->validate($input);
     *
     * @return self<TValidated>
     */
    public function withBag(string $name): self
    {
        $this->errorBag = $name;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->flatten();
    }

    /**
     * Collection-style alias of `toArray()`. Catches the muscle-memory
     * `->all()` reach that two devs in one downstream audit hit independently;
     * aliasing is friction-free vs throwing `BadMethodCallException`.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->flatten();
    }

    /**
     * Spread support: `[...$ruleSet, 'extra' => $rule]` works without an
     * explicit `->toArray()` call. Matches the Collection / Arrayable
     * sibling shape.
     *
     * @return Traversable<string, mixed>
     */
    public function getIterator(): Traversable
    {
        yield from $this->flatten();
    }

    /**
     * Dump the compiled rules for debugging and terminate execution.
     */
    public function dd(mixed ...$args): never
    {
        dd($this->dump(), ...$args);
    }

    /**
     * Dump the compiled rules for debugging.
     *
     * @return array{rules: array<string, array<mixed>>, messages: array<string, string>, attributes: array<string, string>}
     */
    public function dump(): array
    {
        $flat = $this->flatten();
        [$messages, $attributes] = self::extractMetadata($flat);

        return [
            'rules' => self::compileToArrays($flat),
            'messages' => $messages,
            'attributes' => $attributes,
        ];
    }

    /**
     * Prepare rules for a Validator in one call. Handles flatten, expand,
     * extract metadata, and compile in the correct order.
     *
     * Designed for custom Validator subclasses:
     *
     *     $p = RuleSet::from($rules)->prepare($data);
     *     parent::__construct($translator, $data, $p->rules, $p->messages, $p->attributes);
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $flatRules  Pre-computed flatten() result
     */
    public function prepare(array $data, ?array $flatRules = null): PreparedRules
    {
        $prepared = $this->prepareForImplicitAttributes($data, $flatRules);

        return new PreparedRules(
            rules: DependentParameterKeys::resolve($prepared->rules, $prepared->implicitAttributes),
            messages: $prepared->messages,
            attributes: $prepared->attributes,
            implicitAttributes: $prepared->implicitAttributes,
        );
    }

    /**
     * {@see prepare()} without replacing the wildcards in the parameters of
     * dependent rules, for a validator that receives `implicitAttributes`:
     * Laravel then replaces them itself, and equal rules keep equal strings.
     *
     * @internal Used by {@see FluentValidator} and {@see HasFluentRules}.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $flatRules  Pre-computed flatten() result
     */
    public function prepareForImplicitAttributes(array $data, ?array $flatRules = null): PreparedRules
    {
        [$expanded, $implicitAttributes] = $this->expand($data, $flatRules);
        [$messages, $attributes] = self::extractMetadata($expanded);

        return new PreparedRules(
            rules: self::compile($expanded),
            messages: $messages,
            attributes: $attributes,
            implicitAttributes: $implicitAttributes,
        );
    }

    /**
     * Validate and return a Validated result object. Does not throw on failure.
     * Use when you want errors-as-data (import rows, batch jobs, conditional logic).
     *
     *     $result = RuleSet::from($rules)->check($row->toArray());
     *     if ($result->fails()) {
     *         Log::warning('...', $result->errors()->all());
     *         return null;
     *     }
     *     $validated = $result->validated();
     *
     * Uses the full optimization engine: fast-check closures, conditional
     * pre-evaluation, batched DB validation, O(n) wildcard expansion. When the
     * validation factory makes a subclass of Laravel's validator, it validates
     * with that class and without fast checks, as Laravel does.
     *
     * Accepts a `Request` for ad-hoc controller validation — the package
     * calls `$request->all()` internally, keeping the unsafe read scoped
     * to the library boundary for static-analysis purposes.
     *
     * @param  array<string, mixed>|Request  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return Validated<TValidated>
     */
    public function check(array|Request $data, array $messages = [], array $attributes = []): Validated
    {
        $input = $data;
        $data = $this->normalizeInput($data);

        try {
            $validated = $this->validate($input, $messages, $attributes);

            return new Validated(
                passes: true,
                validated: $validated,
                errors: new MessageBag(),
                validator: fn (): ValidatorContract => $this->resultValidator($data, $messages, $attributes, [], $validated),
            );
        } catch (ValidationException $validationException) {
            // `validated()` and `safe()` throw when `passes` is false, so
            // the empty array never reaches a caller as TValidated.
            /** @var Validated<TValidated> */
            return new Validated(
                passes: false,
                validated: [],
                errors: $validationException->validator->errors(),
                validator: $validationException->validator,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function expandWildcards(array $data): array
    {
        return $this->expand($data)[0];
    }

    /**
     * Validate data against the rule set with full optimization.
     *
     * Accepts a `Request` for ad-hoc controller validation — the package
     * calls `$request->all()` internally, keeping the unsafe read scoped
     * to the library boundary for static-analysis purposes.
     *
     * @param  array<string, mixed>|Request  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return TValidated
     *
     * @throws ValidationException
     */
    public function validate(array|Request $data, array $messages = [], array $attributes = []): array
    {
        $unknownFields = $this->failOnUnknownFields ? UnknownFields::of($data, array_map(strval(...), array_keys($this->flatten()))) : null;
        $data = $this->normalizeInput($data);

        if ($this->errorBag !== null) {
            // Trap every ValidationException from the inner pipeline and
            // stamp the error bag before rethrowing. Mirrors Laravel's
            // `Validator::validateWithBag`.
            try {
                /** @var TValidated */
                return $this->runValidateInternal($data, $messages, $attributes, $unknownFields);
            } catch (ValidationException $validationException) {
                $validationException->errorBag = $this->errorBag;

                throw $validationException;
            }
        }

        // The validator returns `array<string, mixed>`. TValidated is the
        // shape a PHPStan extension infers from the rules; that extension
        // must match what the validator returns (no casts, unknown keys dropped).
        /** @var TValidated */
        return $this->runValidateInternal($data, $messages, $attributes, $unknownFields);
    }

    /**
     * Normalize a public entry-point's `$data` argument. Routing `Request`
     * through `->all()` here keeps the unsafe-input read scoped to the
     * package boundary, so callers can use `RuleSet::validate($request)`
     * without tripping static-analysis rules against `$request->all()`.
     *
     * @param  array<string, mixed>|Request  $data
     * @return array<string, mixed>
     */
    private function normalizeInput(array|Request $data): array
    {
        if (! $data instanceof Request) {
            return $data;
        }

        $normalized = [];
        foreach ($data->all() as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    private function runValidateInternal(array $data, array $messages, array $attributes, ?UnknownFields $unknownFields): array
    {
        $validated = $unknownFields instanceof UnknownFields
            ? $this->validateKnownFields($data, $messages, $attributes, $unknownFields)
            : $this->validateInternal($data, $messages, $attributes);

        return ValidatedKeyOrder::of($validated, self::compile($this->flatten()), $this->dropUnknownFields);
    }

    /**
     * Laravel's form request adds the errors of unknown fields with an after
     * hook, so they come after the errors of the rules, see {@see UnknownFields}.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validateKnownFields(array $data, array $messages, array $attributes, UnknownFields $unknownFields): array
    {
        try {
            $validated = $this->validateInternal($data, $messages, $attributes);
        } catch (ValidationException $validationException) {
            $unknownFields->rethrow($validationException);
        }

        if ($unknownFields->errors() !== []) {
            $unknownFields->throwFor($this->resultValidator($data, $messages, $attributes, $unknownFields->errors(), unknownFields: $unknownFields));
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validateInternal(array $data, array $messages, array $attributes): array
    {
        [$topRules, $wildcardGroups, $wildcardKeys] = $this->separateRules();

        [$ruleMessages, $ruleAttributes] = self::extractMetadata($topRules);
        $messages += $ruleMessages;
        $attributes += $ruleAttributes;

        // Item validators cannot run the hooks of a resolver once, and a copy
        // of a validator does not have the rules of a resolver's class.
        if (! LaravelValidatorClass::isMadeByFactory()) {
            return ResolverStateValidator::validate($this->flatten(), $this->prepareForImplicitAttributes(...), $data, $messages, $attributes, $this->stopOnFirstFailure, $this->dropUnknownFields)
                ?? $this->validateStandard($data, $messages, $attributes, $wildcardGroups, withResolverClass: true);
        }

        if ($wildcardGroups === []) {
            $compiled = self::compile($topRules);
            $fastValidated = TopLevelValidation::fastValidated($this->ruleCompiler, $data, $compiled);

            if ($fastValidated !== null) {
                return $fastValidated;
            }

            /** @var array<string, mixed> */
            return $this->withOptions(Validator::make($data, $compiled, $messages, $attributes))->validate();
        }

        $topCompiled = self::compile($topRules);

        if (WildcardShape::needsFullExpansion(array_map(strval(...), array_keys($topRules)), $wildcardKeys)) {
            return $this->validateStandard($data, $messages, $attributes, $wildcardGroups);
        }

        $fail = fn (array $errors): never => throw new ValidationException($this->resultValidator($data, $messages, $attributes, $errors));
        $topValidated = TopLevelValidation::fastValidated($this->ruleCompiler, $data, $topCompiled);
        $topErrors = [];
        $topExcluded = [];

        if ($topValidated === null) {
            [$topValidated, $topErrors, $topExcluded] = TopLevelValidation::run($data, $topCompiled, $messages, $attributes, $this->stopOnFirstFailure, $fail);
        }

        $uncoveredGroups = WildcardValidatedData::uncovered($topCompiled, $wildcardGroups);

        $fallbackResult = null;
        $excludedFields = [];
        // Laravel also drops the rules below an attribute an exclude rule removed.
        $groups = TopLevelValidation::groupsToValidate($wildcardGroups, $topExcluded);
        $allErrors = $this->validateWildcardGroups($groups, $data, $messages, $attributes, $fallbackResult, $uncoveredGroups, $excludedFields, $wildcardKeys, $topExcluded);

        if ($fallbackResult !== null) {
            return $fallbackResult;
        }

        $errors = WildcardErrorOrder::merge($topErrors, $allErrors, $wildcardKeys, $this->stopOnFirstFailure, $data);

        if ($errors !== []) {
            $fail($errors);
        }

        // The top-level validator returns a group's parent whole, so it
        // cannot leave out the keys no wildcard rule validates.
        return NativeValidatedData::of($topCompiled + self::compile(TopLevelValidation::standardRules($this->flatten(), $wildcardGroups)), $data, $topExcluded, $excludedFields)
            ?? WildcardValidatedData::add(WildcardValidatedData::withoutExcluded($topValidated, $excludedFields), $uncoveredGroups, $data);
    }

    /**
     * The validator of a result of the engine. It has the errors or the
     * validated data, and builds the rules of the full path when code reads
     * them, see {@see PrevalidatedValidator}.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  array<string, list<string>>  $errors
     * @param  array<array-key, mixed>  $validated
     */
    private function resultValidator(array $data, array $messages, array $attributes, array $errors, array $validated = [], ?UnknownFields $unknownFields = null): BaseValidator
    {
        $flatRules = $this->flatten();
        $base = Validator::make([], []);

        if (! ValidatorStateCopier::canReplace($base, $data)) {
            // The class of a custom resolver can have rules that a copy does not have.
            $validator = $this->standardValidator($data, $messages, $attributes, $flatRules, withResolverClass: true);
            $unknownFields?->hookInto($validator);
            $validator->passes();

            return $validator;
        }

        $rulesForData = fn (array $data): PreparedRules => $this->prepareForImplicitAttributes($data, $flatRules);
        $fullPath = static function (PrevalidatedValidator $validator) use ($rulesForData, $flatRules, $data): void {
            FullPathRules::apply($validator, $rulesForData($data), array_keys($flatRules), $data);
            RulesForData::set($validator, $rulesForData);
        };
        $validator = $this->withOptions(PrevalidatedValidator::ofResult($base, $data, $validated, self::compile($flatRules), $messages, $attributes, $fullPath, $errors));
        $unknownFields?->hookInto($validator);

        return $validator;
    }

    /**
     * Gives a validator the stop and unknown field options of the rule set.
     *
     * @template TValidator of BaseValidator
     *
     * @param  TValidator  $validator
     * @return TValidator
     */
    private function withOptions(BaseValidator $validator): BaseValidator
    {
        $validator->stopOnFirstFailure($this->stopOnFirstFailure);
        $validator->excludeUnvalidatedArrayKeys = $this->dropUnknownFields || $validator->excludeUnvalidatedArrayKeys;

        return $validator;
    }

    /**
     * Split flattened rules into top-level rules and wildcard groups, and
     * list the wildcard rule keys in rule order.
     *
     * @param  array<string, mixed>|null  $flatRules  Pre-computed flatten() result to avoid re-processing
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: list<string>}
     */
    private function separateRules(?array $flatRules = null): array
    {
        $flat = $flatRules ?? $this->flatten();
        $topRules = [];
        /** @var array<string, array<string, mixed>> $wildcardGroups */
        $wildcardGroups = [];
        $wildcardKeys = [];

        foreach ($flat as $field => $rule) {
            $field = strval($field);

            if (! str_contains($field, '*')) {
                $topRules[$field] = $rule;

                continue;
            }

            // A '*' outside a '.*' segment (the typo 'items*' for 'items.*', or a
            // root-level '*' / '*.foo') computes an empty parent and is silently
            // dropped — applying no validation. Root wildcards are not part of the
            // typed API surface (check() takes array<string, mixed>, not a root
            // list), so every well-formed wildcard key contains '.*'. Fail fast
            // with a corrective hint instead of silently skipping.
            if (! str_contains($field, '.*')) {
                throw new InvalidArgumentException(
                    "Malformed wildcard rule key [{$field}]: a wildcard segment must be written as '.*' "
                    . "(e.g. 'items.*.name'). Did you mean '" . str_replace('*', '.*', $field) . "'?"
                );
            }

            $starPos = (int) strpos($field, '.*');
            $parent = substr($field, 0, $starPos);
            $child = substr($field, $starPos + 2);
            $child = $child === '' ? '*' : ltrim($child, '.');
            $wildcardGroups[$parent][$child] = $rule;
            $wildcardKeys[] = $field;
        }

        return [$topRules, $wildcardGroups, $wildcardKeys];
    }

    /**
     * Validate all wildcard groups per-item with fast-check optimization.
     *
     * @param  array<string, array<string, mixed>>  $wildcardGroups
    /**
     * @param  array<string, array<string, mixed>>  $wildcardGroups
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  array<string, mixed>|null  $fallbackResult  Set when full expansion fallback is used
     * @param  array<string, array<string, mixed>>  $uncoveredGroups  {@see WildcardValidatedData::uncovered()}
     * @param  array<string, array<int|string, ExcludedItem>>  $excludedFields  {@see WildcardValidatedData::withoutExcluded()}
     * @param  list<string>  $wildcardKeys  the wildcard rule keys, in rule order
     * @param  list<string>  $topExcluded  the attributes the top-level validator excluded
     * @return array<string, list<string>>
     *
     * @throws ValidationException
     */
    private function validateWildcardGroups(
        array  $wildcardGroups,
        array  $data,
        array  $messages,
        array  $attributes,
        ?array &$fallbackResult = null,
        array  $uncoveredGroups = [],
        array  &$excludedFields = [],
        array  $wildcardKeys = [],
        array  $topExcluded = [],
    ): array {
        /** @var array<string, list<string>> $allErrors */
        $allErrors = [];

        foreach ($wildcardGroups as $parent => $groupRules) {
            $items = data_get($data, $parent, []);
            if (! is_array($items)) {
                continue;
            }

            $items = TopLevelValidation::withoutExcludedItems($items, $parent, $topExcluded);

            if ($items === []) {
                continue;
            }

            $passes = WildcardGroupPasses::for($groupRules, $parent, $messages, $attributes, $data, $this->stopOnFirstFailure, self::compile(...));

            // Per-item validators can't strip cross-item unknown keys, read
            // fields outside the item, skip the rules below an attribute a
            // top-level exclude rule removed inside an item, or report the fields an exclude
            // rule removed; fall back to the single fully-expanded validator then.
            if ($passes === null || $this->dropUnknownFields || TopLevelValidation::excludesInsideItem($topExcluded, $parent) || OutsideItemReferences::exist($groupRules, $parent, $data) || WildcardValidatedData::excludesFields($uncoveredGroups, $parent) || DottedItemKeys::exist($items)) {
                $fallbackResult = $this->validateStandard($data, $messages, $attributes, $wildcardGroups);

                return [];
            }

            // Only the last pass can exclude a field, see WildcardGroupPasses.
            $excluded = [];

            foreach ($passes as [$itemRules, $itemMessages, $itemAttributes, $isScalar, $references, $sources]) {
                $excluded = [];
                $allErrors += $this->validateItems($items, $itemRules, $itemMessages, $itemAttributes, $parent, $isScalar, $excluded, $references, $sources);
            }

            $excludedFields[$parent] = $excluded;

            if ($this->stopOnFirstFailure && WildcardErrorOrder::holdsFirstRule($allErrors, $wildcardKeys)) {
                break;
            }
        }

        return $allErrors;
    }

    /**
     * Validate individual items in a wildcard group.
     *
     * @param  array<int|string, mixed>  $items
     * @param  array<string, mixed>  $itemRules
     * @param  array<string, string>  $itemMessages
     * @param  array<string, string>  $itemAttributes
     * @param  array<int|string, ExcludedItem>  $excludedFields  {@see ItemGroupValidator::validate()}
     * @param  list<string>  $references  the item fields that a wildcard reference names
     * @return array<string, list<string>>
     */
    private function validateItems(array $items, array $itemRules, array $itemMessages, array $itemAttributes, string $parent, bool $isScalar, array &$excludedFields = [], array $references = [], ?ItemMessageSources $sources = null): array
    {
        // With stopOnFirstFailure a group stops at an error on its first rule key.
        $stopAt = $this->stopOnFirstFailure ? (string) array_key_first($itemRules) : null;

        return (new ItemGroupValidator($this->ruleCompiler, $this->errorCollector, $stopAt, $references, $sources))
            ->validate($items, $itemRules, $itemMessages, $itemAttributes, $parent, $isScalar, $excludedFields);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  array<string, array<string, mixed>>  $wildcardGroups  the groups to validate
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validateStandard(array $data, array $messages, array $attributes, array $wildcardGroups, bool $withResolverClass = false): array
    {
        /** @var array<string, mixed> */
        return $this->standardValidator($data, $messages, $attributes, TopLevelValidation::standardRules($this->flatten(), $wildcardGroups), $withResolverClass)
            ->validate();
    }

    /**
     * A validator with the expanded rules, as Laravel makes it.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  array<string, mixed>  $flatRules
     */
    private function standardValidator(array $data, array $messages, array $attributes, array $flatRules, bool $withResolverClass): BaseValidator
    {
        [$rules, $implicitAttributes] = $this->expand($data, $flatRules);

        [$ruleMessages, $ruleAttributes] = self::extractMetadata($rules);
        $messages += $ruleMessages;
        $attributes += $ruleAttributes;

        $validator = $this->withOptions(ExpandedValidatorSetup::make($data, self::compile($rules), $implicitAttributes, $messages, $attributes, $withResolverClass));

        RulesForData::setFor(
            $validator,
            fn (array $data): PreparedRules => $this->prepareForImplicitAttributes($data, $flatRules),
            static fn (): PreparedRules => new PreparedRules(self::compile($flatRules), ...self::extractMetadata($flatRules)),
        );

        return $validator;
    }

    /**
     * Expand wildcard rules against `$data` and return the rules paired with
     * implicit-attributes metadata. Returns the awkward tuple shape
     * `[$rules, $implicitAttributes]`; user code should reach for
     * `expandWildcards()` (rules only) or `prepare()` (full PreparedRules
     * payload) instead.
     *
     * @internal Used by {@see prepare()}, {@see validate()}, and the
     *     compile pipeline. Not covered by the package's BC promise.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $flatRules  Pre-computed flatten() result
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>}
     */
    public function expand(array $data, ?array $flatRules = null): array
    {
        $flatRules ??= $this->flatten();
        // Laravel keeps each explicit key at its place, before the attributes
        // a wildcard adds. An explicit key after the wildcard key replaces
        // the wildcard rules, one before it gets them added.
        $rules = array_filter($flatRules, static fn (string $field): bool => ! str_contains($field, '*'), ARRAY_FILTER_USE_KEY);
        $implicitAttributes = [];

        foreach ($flatRules as $field => $rule) {
            $field = strval($field);

            if (! str_contains($field, '*')) {
                $rules[$field] = $rule;

                continue;
            }

            $paths = WildcardExpansionOrder::ofPaths(WildcardExpander::expand($field, $data), $field, $data);

            if ($paths !== []) {
                $implicitAttributes[$field] = $paths;
            }

            ExpandedRuleMerger::mergeInto($rules, $paths, $rule);
        }

        return [$rules, $implicitAttributes];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function compile(array $rules): array
    {
        // Expanded wildcard fields share their rule objects.
        $compiled = [];

        foreach ($rules as $field => $rule) {
            if (is_object($rule)) {
                $rules[$field] = $compiled[spl_object_id($rule)] ??= self::compileObject($rule);
            }
        }

        return $rules;
    }

    private static function compileObject(object $rule): mixed
    {
        return method_exists($rule, 'compiledRules') ? $rule->compiledRules() : $rule;
    }

    /**
     * Compile rules to array format, guaranteed to return arrays per field.
     * Useful when passing rules to APIs that expect array<string, array<mixed>>
     * (e.g., Livewire's $this->validate()).
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, array<mixed>>
     */
    /**
     * Compile rules and extract labels/messages for use with Livewire's validate().
     * Returns [rules, messages, attributes] matching validate()'s parameter order.
     *
     * Usage in Filament components:
     *   [$rules, $messages, $attributes] = RuleSet::compileWithMetadata($this->rules());
     *   $this->validate($rules, $messages, $attributes);
     *
     * @param  array<string, mixed>  $rules
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: array<string, string>}
     */
    public static function compileWithMetadata(array $rules): array
    {
        $ruleSet = self::from($rules);
        $flattened = $ruleSet->flattenRules();
        [$messages, $attributes] = self::extractMetadata($flattened);

        return [self::compile($flattened), $messages, $attributes];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, array<mixed>>
     */
    public static function compileToArrays(array $rules): array
    {
        $compiled = self::compile($rules);

        /** @var array<string, array<mixed>> $result */
        $result = [];

        foreach ($compiled as $field => $rule) {
            if (is_string($rule)) {
                $result[$field] = explode('|', $rule);
            } elseif (is_array($rule)) {
                $result[$field] = $rule;
            } else {
                $result[$field] = [$rule];
            }
        }

        return $result;
    }

    /**
     * Extract labels and per-rule messages from rule objects before compilation.
     *
     * @param  array<array-key, mixed>  $rules  PHP stores a numeric path such as `0` as an int key
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    public static function extractMetadata(array $rules): array
    {
        return RuleMetadata::extract($rules);
    }

    /**
     * Flatten rules with wildcard keys preserved (e.g. items.*.name).
     * Unlike prepare(), this does NOT expand wildcards against data.
     *
     * @return array<string, mixed>
     */
    public function flattenRules(): array
    {
        return $this->flatten();
    }

    /** @return array<string, mixed> */
    private function flatten(): array
    {
        $rules = [];

        foreach ($this->fields as $field => $rule) {
            // PHP stores a key such as '1' as an integer.
            self::flattenRule(strval($field), $rule, $rules);
        }

        return $rules;
    }

    /** @param  array<string, mixed>  $rules */
    private static function flattenRule(string $prefix, mixed $rule, array &$rules): void
    {
        // Get nested rule definitions if the rule supports them.
        $eachListRule = $rule instanceof ArrayRule ? $rule->getEachListRule() : null;
        $eachKeyedRules = $rule instanceof ArrayRule ? $rule->getEachKeyedRules() : null;

        /** @var array<string, mixed>|null $childRules */
        $childRules = is_object($rule) && method_exists($rule, 'getChildRules') ? $rule->getChildRules() : null;

        if (! $eachListRule instanceof ValidationRule && $eachKeyedRules === null && $childRules === null) {
            $rules[$prefix] = $rule;

            return;
        }

        // Store the parent rule, stripped of nested definitions to prevent double-validation.
        $rules[$prefix] = $rule instanceof ArrayRule ? $rule->withoutEachRules() : $rule;

        // each() → wildcard paths: items.*.name
        if ($eachListRule instanceof ValidationRule) {
            self::flattenRule($prefix . '.*', $eachListRule, $rules);
        } elseif ($eachKeyedRules !== null) {
            foreach ($eachKeyedRules as $field => $fieldRule) {
                self::flattenRule($prefix . '.*.' . $field, $fieldRule, $rules);
            }
        }

        // children() → fixed paths: search.value, answer.email_address
        foreach ($childRules ?? [] as $field => $fieldRule) {
            self::flattenRule($prefix . '.' . $field, $fieldRule, $rules);
        }
    }
}
