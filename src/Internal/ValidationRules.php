<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Support\Facades\Validator;

/**
 * The rules of one validation of a `RuleSet`, with the results of the
 * closures that Laravel's validator runs when it gets its rules.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final readonly class ValidationRules
{
    /**
     * @param  array<string, mixed>  $flat
     * @param  array<string, mixed>  $compiled  the flat rules, compiled
     */
    private function __construct(
        public array $flat,
        public array $compiled,
        public ConditionResults $conditions,
        public ConditionClosureResults $closureResults,
    ) {}

    /**
     * Runs the closures of `Rule::when()` first, as Laravel's validator does.
     *
     * @param  array<string, mixed>  $flat
     * @param  array<string, mixed>  $compiled  the flat rules, compiled
     * @param  array<array-key, mixed>  $data
     */
    public static function of(array $flat, array $compiled, array $data): self
    {
        $parsedData = static fn (): array => Validator::make([], [])->parseData($data);

        return new self($flat, $compiled, new ConditionResults($parsedData, $compiled), ConditionClosureResults::of($compiled, $parsedData));
    }
}
