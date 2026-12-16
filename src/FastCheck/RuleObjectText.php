<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Illuminate\Contracts\Validation\CompilableRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Stringable;

/**
 * Decides whether the text of a rule object is the whole rule, so that a rule
 * list can hold the text in place of the object.
 *
 * The text of an `exists` or `unique` rule does not hold its query closures,
 * which also `whereIn()` and `whereNotIn()` add, and Laravel reads a where
 * value such as `!1` or `NULL` in the text as an operator. The text of an
 * object that Laravel runs, a `ValidationRule` or an older rule class with a
 * passes() or an __invoke() method, can be anything.
 *
 * @internal Implementation detail of `EmailRule`, `ExcludeRuleStripper`, `OptimizedValidator` and `ReadableRules`.
 */
final class RuleObjectText
{
    /**
     * @phpstan-assert-if-true Stringable $rule
     */
    public static function isWholeRule(mixed $rule): bool
    {
        if ($rule instanceof Exists || $rule instanceof Unique) {
            return (fn (): bool => $this->wheres === [] && $this->using === [])->call($rule);
        }

        return $rule instanceof Stringable
            && ! $rule instanceof ValidationRule
            && ! $rule instanceof CompilableRules
            && ! method_exists($rule, 'passes')
            && ! method_exists($rule, '__invoke');
    }
}
