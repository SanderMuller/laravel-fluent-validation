<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\ClosureValidationRule;
use Illuminate\Validation\InvokableValidationRule;
use Stringable;

/**
 * The custom rules that ran in one validation by the engine of `RuleSet`,
 * with their errors. More than one validator can need the result of a rule:
 * the fast check of an item, Laravel's validator of that item, and the
 * validator of the expanded rules. A rule runs once for a field, because a
 * second run can give another result, for example for a rule that uses up a
 * token.
 *
 * Laravel runs the rules field by field, and the engine runs them item by
 * item. Two rules can share a value, so the rules on the items wait here until
 * {@see CustomRuleOrder} runs them in Laravel's order. In a form request, the
 * rules without a wildcard wait too, for {@see waitingPass()}.
 *
 * @internal Implementation detail of `RuleSet` and `PrevalidatedValidator`.
 */
final class CustomRuleRuns
{
    /** @var array<int, array<string, array<array-key, string>>> the messages by id of the rule and full path of the field, keyed as Laravel's rule classes key them */
    private array $messages = [];

    /** @var array<string, int|list<int>>|null the ids of the rules that wait by full path, in rule order, or null when a rule runs at once */
    private ?array $waiting = null;

    /** @var array<int, ValidationRule|callable-object> the rules that wait, by id */
    private array $rules = [];

    /** @var array<string, mixed> the values for the rules that wait, by full path */
    private array $values = [];

    /** From now on a rule waits for {@see runWaiting()}, and its value passes until then. */
    public function wait(): void
    {
        $this->waiting = [];
    }

    /**
     * The ids of the rules that wait, by full path.
     *
     * @return array<string, int|list<int>>
     */
    public function waiting(): array
    {
        return $this->waiting ?? [];
    }

    /**
     * Runs a rule that waits.
     *
     * @return array<array-key, string>  {@see messages()}
     */
    public function runWaiting(int $id, string $path): array
    {
        return $this->messages[$id][$path] = $this->run($this->rules[$id], $path, $this->values[$path]);
    }

    /**
     * Runs the rules that wait, in the order in which they came, until one
     * fails. From then on a rule runs at once.
     */
    public function waitingPass(): bool
    {
        $waiting = $this->waiting ?? [];
        $this->waiting = null;

        foreach ($waiting as $path => $ids) {
            foreach ((array) $ids as $id) {
                if ($this->runWaiting($id, (string) $path) !== []) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The messages of a custom rule for a field, empty when the value passes
     * or the rule waits.
     *
     * @param  ValidationRule|callable-object  $rule
     * @param  string  $path  the full path of the field
     * @return array<array-key, string>
     */
    public function messages(object $rule, string $path, mixed $value): array
    {
        $id = spl_object_id($rule);

        if ($this->waiting !== null && ! isset($this->messages[$id][$path])) {
            $ids = $this->waiting[$path] ?? null;

            if ($ids === null) {
                // One rule for a field is common, and a list of it would take six times the memory.
                $this->waiting[$path] = $id;
                $this->values[$path] = $value;
                $this->rules[$id] = $rule;
            } elseif (! \in_array($id, (array) $ids, true)) {
                $this->waiting[$path] = [...(array) $ids, $id];
                $this->rules[$id] = $rule;
            }

            return [];
        }

        return $this->messages[$id][$path] ??= $this->run($rule, $path, $value);
    }

    /**
     * Laravel's rule, as one that gives the errors of the run for this field,
     * or null when it did not run.
     */
    public function kept(object $rule, string $path): ClosureValidationRule|InvokableValidationRule|null
    {
        $custom = match (true) {
            $rule instanceof ClosureValidationRule => $rule->callback,
            $rule instanceof InvokableValidationRule => $rule->invokable(),
            default => null,
        };

        return $custom !== null && isset($this->messages[spl_object_id($custom)][$path]) ? $this->once($rule, $path) : null;
    }

    /**
     * Laravel's rule, as one that gets the full path of the field and gives
     * the errors of a run for this field, if there was one. When code runs the
     * validator again, the rule runs again. Null for a rule of another class.
     */
    public function once(object $rule, string $path): ClosureValidationRule|InvokableValidationRule|null
    {
        if ($rule instanceof ClosureValidationRule) {
            $callback = $rule->callback;
            $runs = $this;

            return new ClosureValidationRule(static function (string $attribute, mixed $value, Closure $fail) use ($callback, $path, &$runs): void {
                if (! $runs instanceof self) {
                    // Not `$callback()`, for the reason in run().
                    $callback->__invoke($path, $value, $fail);

                    return;
                }

                $messages = $runs->messages($callback, $path, $value);
                // When code runs the validator again, the closure runs again.
                $runs = null;

                foreach ($messages as $key => $message) {
                    \is_string($key) ? $fail($key, $message) : $fail($message);
                }
            });
        }

        return $rule instanceof InvokableValidationRule ? new ItemFieldRule($rule, $path, $this) : null;
    }

    /**
     * @param  ValidationRule|callable-object  $rule
     * @return array<array-key, string>
     */
    private function run(object $rule, string $path, mixed $value): array
    {
        $errors = [];

        // Laravel also takes a number or an object with text as the message.
        $fail = static function (string|int|float|Stringable $attribute, string|int|float|Stringable|null $message = null) use (&$errors): PotentiallyTranslatedString {
            $error = new PotentiallyTranslatedString((string) ($message ?? $attribute), Container::getInstance()->make(Translator::class));
            // With one argument, that is the message for the field itself.
            $errors[] = [$message === null ? null : (string) $attribute, $error];

            return $error;
        };

        // With `$rule()`, the strict types of this file would stop PHP from converting
        // the value to the type of a closure's parameter, as it does in Laravel.
        $rule instanceof ValidationRule ? $rule->validate($path, $value, $fail) : $rule(...)->__invoke($path, $value, $fail);

        $messages = [];

        foreach ($errors as [$key, $error]) {
            if ($key === null) {
                $messages[] = $error->toString();
            } else {
                $messages[$key] = $error->toString();
            }
        }

        return $messages;
    }
}
