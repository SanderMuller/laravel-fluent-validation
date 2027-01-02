<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation;

use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Validator;
use ReflectionMethod;
use ReflectionNamedType;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;
use SanderMuller\FluentValidation\Internal\ConditionClosureResults;
use SanderMuller\FluentValidation\Internal\ConditionResults;
use SanderMuller\FluentValidation\Internal\CustomRuleRuns;
use SanderMuller\FluentValidation\Internal\EnginePass;
use SanderMuller\FluentValidation\Internal\ImplicitAttributes;
use SanderMuller\FluentValidation\Internal\OptimizedRules;
use SanderMuller\FluentValidation\Internal\PreparesOptimizedRules;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\Internal\ReferencedAttributes;
use SanderMuller\FluentValidation\Internal\RuleSetFirstGate;
use SanderMuller\FluentValidation\Internal\RulesForData;
use SanderMuller\FluentValidation\Internal\ValidatorStateCopier;

/**
 * Add this trait to a FormRequest to enable FluentRule features:
 * each()/children() flattening, wildcard expansion, label/message
 * extraction, rule compilation, implicit attribute mapping, and
 * per-attribute fast-check optimization for wildcard rules.
 *
 *     class StorePostRequest extends FormRequest
 *     {
 *         use HasFluentRules;
 *
 *         public function rules(): array
 *         {
 *             return [
 *                 'name'  => FluentRule::string('Full Name')->required()->max(255),
 *                 'items' => FluentRule::array()->required()->each([
 *                     'name' => FluentRule::string()->required(),
 *                 ]),
 *             ];
 *         }
 *     }
 */
trait HasFluentRules
{
    use PreparesOptimizedRules;

    /**
     * Memoized schema()-vs-rules() precedence per concrete class. The winner is
     * fixed by where each method is declared, which never changes at runtime,
     * so it is resolved by reflection once per class. Bounded by the number of
     * FormRequest classes, so it needs no eviction.
     *
     * @var array<class-string, bool>
     */
    private static array $schemaOutranksRulesByClass = [];

    /**
     * Fallback so a request that defines only `schema()` still answers
     * `rules()` — returning what the builder produced (the raw field map, the
     * same shape a hand-written `rules()` would return) so tooling or interop
     * expecting a `rules()` method keeps working. A consumer-defined `rules()`
     * overrides this and it never runs; its signature must stay compatible
     * (`public`, returning `array` or `RuleSet`). Returns `[]` when there is no
     * FluentSchema-typed `schema()`.
     *
     * @return array<string, mixed>|RuleSet
     */
    public function rules(): array|RuleSet
    {
        if (! method_exists($this, 'schema') || ! $this->schemaExpectsFluentSchema()) {
            return [];
        }

        // Resolve schema()'s FluentSchema (and any other typed dependency) from
        // the global container. This can be called before the request is
        // resolved (when its own container isn't set yet), and schema() has no
        // request-scoped dependencies, so the app container is enough — in a
        // booted app it is the same instance the request would hold anyway.
        /** @var array<string, mixed>|RuleSet $schema */
        $schema = Container::getInstance()->call([$this, 'schema']);

        return $schema;
    }

    /**
     * Whether the request's `schema()` method is the FluentSchema builder hook
     * (its first parameter is typed FluentSchema) rather than a coincidental,
     * unrelated `schema()`. Called only after method_exists() confirms the
     * method, so reflecting it is safe.
     */
    private function schemaExpectsFluentSchema(): bool
    {
        $parameters = (new ReflectionMethod($this, 'schema'))->getParameters();
        $firstType = ($parameters[0] ?? null)?->getType();

        return $firstType instanceof ReflectionNamedType
            && $firstType->getName() === FluentSchema::class;
    }

    /**
     * Merge the already-resolved rule sets from schema() and rules() into one.
     * The more specific declaration wins each shared field (see
     * {@see schemaOutranksRules()}), so a base class or trait can define shared
     * fields via one method and each implementor override or extend them via
     * the other. Neither source is dropped and a collision never throws.
     * Sources are resolved by the caller (where method existence is proven), so
     * this never references a method the using class may not declare.
     */
    private function mergeSchemaAndRules(mixed $schema, mixed $rules): RuleSet
    {
        /** @var array<string, mixed>|RuleSet $schema */
        $schemaSet = $schema instanceof RuleSet ? $schema : RuleSet::from($schema);
        /** @var array<string, mixed>|RuleSet $rules */
        $rulesSet = $rules instanceof RuleSet ? $rules : RuleSet::from($rules);

        // RuleSet::merge lets the argument override the receiver on shared keys,
        // so merge the loser as the base and overlay the winner on top.
        return $this->schemaOutranksRules()
            ? $rulesSet->merge($schemaSet)
            : $schemaSet->merge($rulesSet);
    }

    private function schemaOutranksRules(): bool
    {
        return self::$schemaOutranksRulesByClass[$this::class] ??= $this->resolveSchemaOutranksRules();
    }

    /**
     * Whether schema()'s declaration outranks rules()' on a shared field. Each
     * method resolves to one live definition on this object's linear ancestor
     * chain, so the deeper (more-derived) declaring class wins — a concrete
     * request beats the abstract base or trait it inherits the other method
     * from. When both resolve to the same class (e.g. one pulled from a trait,
     * the other defined in the class body), a body definition outranks a trait
     * import; if neither or both come from a trait the tie is genuine and
     * schema() wins (preserving the pre-merge precedence for that shape).
     */
    private function resolveSchemaOutranksRules(): bool
    {
        $schemaClass = (new ReflectionMethod($this, 'schema'))->getDeclaringClass();
        $rulesClass = (new ReflectionMethod($this, 'rules'))->getDeclaringClass();

        if ($schemaClass->getName() !== $rulesClass->getName()) {
            return $schemaClass->isSubclassOf($rulesClass->getName());
        }

        // schema() wins the same-class tie unless it is the trait import and
        // rules() is the more-specific body definition.
        if (! $this->methodImportedFromTrait('schema')) {
            return true;
        }

        return $this->methodImportedFromTrait('rules');
    }

    /**
     * Best-effort check of whether the resolved $method lives in a trait rather
     * than the declaring class's own body, by comparing the method's source
     * file to the class's. If the file can't be determined, it is treated as
     * body-level.
     */
    private function methodImportedFromTrait(string $method): bool
    {
        $reflection = new ReflectionMethod($this, $method);
        $classFile = $reflection->getDeclaringClass()->getFileName();
        $methodFile = $reflection->getFileName();

        return $classFile !== false && $methodFile !== false && $methodFile !== $classFile;
    }

    /**
     * Whether the consumer declared their own rules(), as opposed to inheriting
     * this trait's fallback. The fallback lives in this file, so a rules()
     * resolved to any other file is consumer-defined and counts as a rule
     * source; the fallback does not (it just re-exposes schema()).
     */
    private function definesOwnRules(): bool
    {
        return (new ReflectionMethod($this, 'rules'))->getFileName() !== __FILE__;
    }

    /**
     * Get a validated input container, with the package's file() and files().
     *
     * @param  array<string>|null  $keys
     * @return ($keys is null ? ValidatedInput : array<string, mixed>)
     */
    public function safe(?array $keys = null)
    {
        return \is_array($keys) ? parent::safe($keys) : new ValidatedInput(parent::safe()->all());
    }

    protected function createDefaultValidator(ValidationFactory $factory): Validator
    {
        $ruleSet = $this->fluentRuleSet();
        $flatRules = $ruleSet->flattenRules();

        /** @var array<string, mixed> $data */
        $data = $this->validationData();

        /** @var Validator $base */
        $base = $factory->make([], []);
        $compiled = RuleSet::compile($flatRules);
        $parsedData = static fn (): array => $base->parseData($data);
        // The fast path and the full path read the same results.
        $conditions = new ConditionResults($parsedData, $compiled);
        $closureResults = ConditionClosureResults::of($compiled, $parsedData);

        return $closureResults->runWith(function () use ($factory, $base, $ruleSet, $flatRules, $compiled, $data, $conditions, $closureResults): Validator {
            if (! ValidatorStateCopier::canReplace($base, $data)) {
                return $this->fullPathValidator($factory, null, $ruleSet, $flatRules, $data, $conditions, $closureResults);
            }

            return $this->prevalidatedValidator($factory, $base, $ruleSet, $flatRules, $compiled, $data, $conditions, $closureResults)
                ?? $this->fullPathValidator($factory, $base, $ruleSet, $flatRules, $data, $conditions, $closureResults);
        });
    }

    /**
     * The flattened rules, so Laravel's check for unknown fields knows the
     * fields of `each()`, `children()`, a `RuleSet` and `schema()`.
     *
     * @return array<string, mixed>
     */
    protected function validationRules(): array
    {
        return $this->fluentRuleSet()->flattenRules();
    }

    /**
     * The rules of `schema()` and `rules()` as one rule set.
     */
    private function fluentRuleSet(): RuleSet
    {
        // schema(FluentSchema $rules) — the builder shape — and rules() are both
        // rule sources. schema() detection keys off the FluentSchema-typed first
        // parameter (not just the method name), so an unrelated schema() method
        // (e.g. one returning a JSON/DB schema) is never hijacked. rules() counts
        // only when the consumer declared their own (definesOwnRules()); the
        // trait's fallback rules() just re-exposes schema() and must not trigger
        // a merge. When both are present they are merged rather than one shadowing
        // the other — the more specific declaration wins each shared field (see
        // mergeSchemaAndRules()), so an abstract base or trait can supply one
        // method and a concrete request the other. Each source is resolved by the
        // container.
        $hasSchema = method_exists($this, 'schema') && $this->schemaExpectsFluentSchema();
        $hasRules = $this->definesOwnRules();

        /** @var array<string, mixed>|RuleSet $rules */
        $rules = match (true) {
            $hasSchema && $hasRules => $this->mergeSchemaAndRules(
                $this->container->call([$this, 'schema']),
                $this->container->call([$this, 'rules']),
            ),
            $hasSchema => $this->container->call([$this, 'schema']),
            $hasRules => $this->container->call([$this, 'rules']),
            default => [],
        };

        // Auto-unwrap: rules() may return either a plain array or a RuleSet
        // (the latter pattern lets callers chain ->only/->except/->merge
        // before returning, eliminating a terminal ->toArray() call).
        return $rules instanceof RuleSet ? $rules : RuleSet::from($rules);
    }

    /**
     * The validator of the full path: it expands the wildcard rules, and
     * removes the rules that it can decide before Laravel runs. Builds on
     * `$into`, the validator of {@see self::prevalidatedValidator()}, when the
     * request fails in RuleSet or code needs the rules. Without `$base`, the
     * factory makes the validator of a custom resolver, and the form request
     * adds no fast checks. A `$base` with the state of a custom resolver is
     * made again with the messages and attribute names, so the resolver gets
     * them.
     *
     * @param  Validator|null  $base  the validator of the factory to copy the setup of
     * @param  array<string, mixed>  $flatRules
     * @param  array<string, mixed>  $data
     * @param  ConditionClosureResults  $closureResults  the results of the closures of rule objects such as `Rule::requiredIf()`, for the rules that an exclude rule removes
     */
    private function fullPathValidator(ValidationFactory $factory, ?Validator $base, RuleSet $ruleSet, array $flatRules, array $data, ConditionResults $conditions, ConditionClosureResults $closureResults, ?PrevalidatedValidator $into = null): Validator
    {
        $prepared = $conditions->prepared($ruleSet->prepareForImplicitAttributes($data, $flatRules));

        // Pre-exclude rules whose exclude_unless/exclude_if conditions
        // don't match the actual data. This happens before the validator
        // gets its rules, so excluded rules are never parsed.
        $dependents = ReferencedAttributes::withDependents($prepared->rules, $prepared->implicitAttributes, $data);
        $preparedRules = $this->preExcludeRules($prepared, $data, $dependents);

        $fastCheckMaps = $this->buildFastCheckMaps($prepared, $preparedRules, array_keys($flatRules), $dependents);
        $preExcluded = \count($preparedRules) < \count($prepared->rules);

        $messages = $this->messages() + $prepared->messages;
        $attributes = $this->attributes() + $prepared->attributes;

        if ($base instanceof Validator && LaravelValidatorClass::hasResolverState($base)) {
            // The resolver gets the messages and attribute names, as on Laravel's path.
            $base = $factory->make([], [], $messages, $attributes);
        }

        if ($into instanceof PrevalidatedValidator) {
            $validator = $into->withFullPathRules($preparedRules, $prepared->messages, $prepared->attributes)
                ->withFastChecks(...$fastCheckMaps)
                ->withExcludedRules($prepared->rules, $preparedRules, $closureResults);
        } elseif (! $base instanceof Validator) {
            // Only an OptimizedValidator takes the pre-excluded attributes,
            // so this validator gets every rule, the excluded ones too.
            /** @var Validator $validator */
            $validator = $factory->make($data, $prepared->rules, $messages, $attributes);
            RulesForData::setNative($validator, new PreparedRules(RuleSet::compile($flatRules), ...RuleSet::extractMetadata($flatRules)));
        } elseif ($fastCheckMaps[0] !== [] || $fastCheckMaps[3] !== [] || $preExcluded) {
            $validator = $this->makeOptimizedValidator($base, $data, $preparedRules, $messages, $attributes);
            $validator->withFastChecks(...$fastCheckMaps)
                ->withExcludedRules($prepared->rules, $preparedRules, $closureResults);
        } else {
            $validator = new MemoizingValidator($base->getTranslator(), $data, $preparedRules, $messages, $attributes);
            ValidatorStateCopier::copy($base, $validator);
        }

        if ($prepared->implicitAttributes !== []) {
            ImplicitAttributes::set($validator, $prepared->implicitAttributes);
        }

        if ($validator instanceof MemoizingValidator) {
            RulesForData::set($validator, static fn (array $data): PreparedRules => $ruleSet->prepareForImplicitAttributes($data, $flatRules));
        }

        // Code got `$into` before, and can have changed its option.
        if (! $into instanceof PrevalidatedValidator) {
            $validator->stopOnFirstFailure($this->stopOnFirstFailure);
        }

        $this->applyBatchPresenceVerifier($validator, $prepared, $preparedRules, $data);

        if ($this->isPrecognitive()) {
            $validator->setRules(
                $this->filterPrecognitiveRules($validator->getRulesWithoutPlaceholders())
            );
        }

        return $validator;
    }

    /**
     * A validator that first validates with RuleSet's own engine, which takes
     * each item without an expansion of the wildcard rules. When the request
     * fails there, the engine gives the errors, or the rules of the full path
     * do, see {@see EnginePass}. Null for a precognitive request, for a resolver that changes Laravel's
     * validator, when no rule has a wildcard, or when {@see RuleSetFirstGate}
     * does not allow the rules. Code that reads or changes the
     * rules, such as a hook of the request, gets the rules of the full path.
     *
     * @param  array<string, mixed>  $flatRules
     * @param  array<string, mixed>  $compiledRules  the flat rules, compiled
     * @param  array<string, mixed>  $data
     * @param  ConditionClosureResults  $closureResults  the results of the closures of rule objects such as `Rule::requiredIf()`, for the engine and the full path
     */
    private function prevalidatedValidator(ValidationFactory $factory, Validator $base, RuleSet $ruleSet, array $flatRules, array $compiledRules, array $data, ConditionResults $conditions, ConditionClosureResults $closureResults): ?PrevalidatedValidator
    {
        if ($this->isPrecognitive() || LaravelValidatorClass::hasResolverState($base)) {
            return null;
        }

        if (! str_contains(implode("\n", array_keys($flatRules)), '*')) {
            return null;
        }

        $compiled = $conditions->rules($compiledRules);

        if (! RuleSetFirstGate::allows($compiled, $data)) {
            return null;
        }

        $validator = PrevalidatedValidator::make(
            $base,
            $data,
            static fn (CustomRuleRuns $runs, bool $stopOnFirstFailure, ?array $names): array|MessageBag|null => $closureResults->runWith(static fn (): array|MessageBag|null => EnginePass::validate($flatRules, $compiled, $data, $runs, $stopOnFirstFailure, $names)),
            $compiled,
            $this->messages(),
            $this->attributes(),
            function (PrevalidatedValidator $validator) use ($factory, $base, $ruleSet, $flatRules, $data, $conditions, $closureResults): void {
                $closureResults->runWith(fn (): Validator => $this->fullPathValidator($factory, $base, $ruleSet, $flatRules, $data, $conditions, $closureResults, $validator));
            },
        );

        return $validator->stopOnFirstFailure($this->stopOnFirstFailure);
    }

    /**
     * Create an OptimizedValidator with the same setup the factory provides
     * (extensions, container, presence verifier, excludeUnvalidatedArrayKeys)
     * without mutating the shared factory's resolver. Octane-safe.
     *
     * @param  Validator  $base  a validator of the factory without data or rules, so the factory did not parse them
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    private function makeOptimizedValidator(
        Validator $base,
        array $data,
        array $rules,
        array $messages,
        array $attributes,
    ): OptimizedValidator {
        $optimized = new OptimizedValidator(
            $base->getTranslator(),
            $data,
            [],
            $messages,
            $attributes,
        );

        ValidatorStateCopier::copy($base, $optimized);

        return OptimizedRules::set($optimized, $rules);
    }
}
