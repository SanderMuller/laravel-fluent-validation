<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation;

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Validation\DatabasePresenceVerifier;
use SanderMuller\FluentValidation\Internal\ConditionClosureResults;
use SanderMuller\FluentValidation\Internal\ConditionResults;
use SanderMuller\FluentValidation\Internal\ImplicitAttributes;
use SanderMuller\FluentValidation\Internal\OptimizedRules;
use SanderMuller\FluentValidation\Internal\PreparesOptimizedRules;
use SanderMuller\FluentValidation\Internal\ReferencedAttributes;
use SanderMuller\FluentValidation\Internal\RulesForData;
use SanderMuller\FluentValidation\Internal\ValidatorStateCopier;

/**
 * Base class for custom Validators that use FluentRules.
 * Handles the full prepare() pipeline automatically:
 * flatten, expand, compile, extract metadata, set implicit attributes.
 *
 *     class JsonImportValidator extends FluentValidator
 *     {
 *         public function __construct(array $data, protected ?User $user = null)
 *         {
 *             parent::__construct($data, $this->buildRules());
 *         }
 *     }
 *
 * Extends {@see OptimizedValidator}, so it picks up the same optimizations as
 * the `HasFluentRules` trait: O(n) wildcard expansion, pre-evaluation of
 * conditional rules (`exclude_unless`/`exclude_if` removed up front,
 * `required_if`/`required_unless` resolved per item), and fast-check closures
 * for wildcard patterns — instead of handing fully-expanded rules to a plain
 * `Illuminate\Validation\Validator` and paying its O(n²) conditional
 * resolution.
 */
abstract class FluentValidator extends OptimizedValidator
{
    use PreparesOptimizedRules;

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     */
    public function __construct(
        array $data,
        array $rules,
        array $messages = [],
        array $attributes = [],
    ) {
        $ruleSet = RuleSet::from($rules);
        $flatRules = $ruleSet->flattenRules();
        $compiledRules = RuleSet::compile($flatRules);
        $parsedData = fn (): array => $this->parseData($data);
        $conditions = new ConditionResults($parsedData, $compiledRules);

        $closureResults = ConditionClosureResults::of($compiledRules, $parsedData);
        [$prepared, $preparedRules, $fastCheckMaps] = $closureResults->runWith(function () use ($ruleSet, $flatRules, $conditions, $data): array {
            $prepared = $conditions->prepared($ruleSet->prepareForImplicitAttributes($data, $flatRules));

            // Remaining conditionals (required_if/_unless) are pre-evaluated later
            // by OptimizedValidator::passes(); this only drops the exclude_* ones.
            $dependents = ReferencedAttributes::withDependents($prepared->rules, $prepared->implicitAttributes, $data);
            $preparedRules = $this->preExcludeRules($prepared, $data, $dependents);

            return [$prepared, $preparedRules, $this->buildFastCheckMaps($prepared, $preparedRules, array_keys($flatRules), $dependents)];
        });

        parent::__construct(
            resolve(Translator::class),
            $data,
            [],
            $messages + $prepared->messages,
            $attributes + $prepared->attributes,
        );

        ValidatorStateCopier::addFactorySetup($this);
        $closureResults->runWith(fn (): OptimizedValidator => OptimizedRules::set($this, $preparedRules));

        $this->withFastChecks(...$fastCheckMaps)
            ->withExcludedRules($prepared->rules, $preparedRules, $closureResults);
        RulesForData::set($this, static fn (array $data): PreparedRules => $ruleSet->prepareForImplicitAttributes($data, $flatRules));

        if ($prepared->implicitAttributes !== []) {
            ImplicitAttributes::set($this, $prepared->implicitAttributes);
        }

        if (app()->bound('validation.presence')) {
            $this->setPresenceVerifier(resolve(DatabasePresenceVerifier::class));
        }

        // Batch exists/unique queries for wildcard items into single whereIn
        // lookups, replacing the per-row verifier set above when applicable.
        $this->applyBatchPresenceVerifier($this, $prepared, $preparedRules, $data);
    }
}
