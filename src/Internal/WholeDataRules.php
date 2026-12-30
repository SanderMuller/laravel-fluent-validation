<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\AnyOf;
use Illuminate\Validation\Rules\Can;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\Unique;
use SanderMuller\FluentValidation\FastCheck\LaravelValidatorClass;

/**
 * Finds the rules of the application that can read more than the attribute
 * and the value. The validator of one wildcard item has only the data and
 * the rules of the item, so a wildcard rule set with such a rule needs the
 * validator of the expanded rules.
 *
 * That is a rule object that gets the data or the validator, a closure that
 * takes the validator as its fourth argument, and a rule of
 * `Validator::extend()`, which always gets it. An older rule class, with a
 * passes() method, counts too: the validator of an item cannot give it the
 * full path of its field.
 *
 * @internal Implementation detail of `WildcardGroupPasses`, `EngineRules` and `RuleSetFirstGate`.
 */
final readonly class WholeDataRules
{
    /** @var array<string, true> the studly names of the rules of `Validator::extend()` */
    private array $extensions;

    public function __construct()
    {
        $extensions = [];

        foreach (LaravelValidatorClass::extensionNames() as $name) {
            $extensions[Str::studly($name)] = true;
        }

        $this->extensions = $extensions;
    }

    /**
     * Does the rule of a field hold one? A list that holds one object twice
     * counts too: Laravel runs it twice, and the engine once for a field.
     */
    public function existIn(mixed $rule): bool
    {
        $objects = [];

        foreach ($this->parts($rule) as $part) {
            if (\is_object($part) ? \in_array($part, $objects, true) || $this->getsMoreThanValue($part) : $this->isExtension($part)) {
                return true;
            }

            if (\is_object($part)) {
                $objects[] = $part;
            }
        }

        return false;
    }

    /**
     * Does the rule of a field hold code of the application: a closure, a rule
     * object of a class outside Laravel and this package, or a rule of
     * `Validator::extend()`? Such a rule can give another result on a second
     * run, for example when it uses up a token.
     *
     * @param  bool  $exceptKept  leave out a closure or a `ValidationRule` that {@see existIn()} does not find: the engine keeps its errors, see {@see CustomRuleRuns}
     */
    public function holdsApplicationCode(mixed $rule, bool $exceptKept = false): bool
    {
        foreach ($this->parts($rule) as $part) {
            if ($exceptKept && ($part instanceof Closure || $part instanceof ValidationRule)) {
                continue;
            }

            if (\is_object($part) ? ! FieldLocalRules::isLaravelOrFluentRule($part) : $this->isExtension($part)) {
                return true;
            }
        }

        return $exceptKept && $this->existIn($rule);
    }

    /**
     * Can a rule object of Laravel run code of the application in another
     * order than Laravel does? The custom rules of items can wait for their
     * turn, see {@see CustomRuleOrder}, but the code in such an object cannot.
     *
     * @param  array<string, non-empty-list<object>>  $ruleObjects  {@see CustomRuleOrder::ruleObjects()}
     */
    public function changeOrder(array $ruleObjects): bool
    {
        $inLaravelRule = false;
        $count = 0;

        foreach (array_merge(...array_values($ruleObjects)) as $object) {
            $isLaravelRule = FieldLocalRules::isLaravelOrFluentRule($object);

            if (! $isLaravelRule || $this->runsApplicationCode($object)) {
                $inLaravelRule = $inLaravelRule || $isLaravelRule;
                $count++;
            }
        }

        return $inLaravelRule && $count > 1;
    }

    /** Does a rule object of Laravel run code of the application? */
    private function runsApplicationCode(object $laravelRule): bool
    {
        if ($laravelRule instanceof Exists || $laravelRule instanceof Unique) {
            return $laravelRule->queryCallbacks() !== [];
        }

        if (! $laravelRule instanceof AnyOf) {
            return $laravelRule instanceof Can;
        }

        $found = false;
        $rules = (fn (): array => $this->rules)->call($laravelRule);
        array_walk_recursive($rules, function (mixed $rule) use (&$found): void {
            $found = $found || (\is_object($rule)
                ? ! $this->isLaravelRule($rule) || $this->runsApplicationCode($rule)
                : \is_string($rule) && array_filter(explode('|', $rule), $this->isExtension(...)) !== []);
        });

        return $found;
    }

    /**
     * The rules of a field. A string can hold only a rule of `Validator::extend()`.
     *
     * @return array<array-key, mixed>
     */
    private function parts(mixed $rule): array
    {
        if (\is_string($rule)) {
            return $this->extensions === [] ? [] : explode('|', $rule);
        }

        return \is_array($rule) ? $rule : [$rule];
    }

    /**
     * Is the rule a class of Laravel itself? The name of an anonymous
     * subclass starts with the name of its parent.
     */
    private function isLaravelRule(object $rule): bool
    {
        return str_starts_with($rule::class, 'Illuminate\\Validation\\Rules\\') && ! str_contains($rule::class, '@anonymous');
    }

    private function getsMoreThanValue(object $rule): bool
    {
        if ($rule instanceof Closure) {
            return CustomRuleFastCheck::takesValidator($rule);
        }

        if (! $this->isLaravelRule($rule)) {
            return $rule instanceof DataAwareRule || $rule instanceof ValidatorAwareRule || method_exists($rule, 'passes');
        }

        // Laravel runs the rules of their rules() method in a validator of their own, which does not know the path of the item.
        return ($rule instanceof Email || $rule instanceof File || $rule instanceof Password)
            && $this->holdCustomRule((fn (): array => $this->customRules)->call($rule));
    }

    /** @param  array<array-key, mixed>  $rules */
    private function holdCustomRule(array $rules): bool
    {
        foreach ($rules as $rule) {
            if (\is_object($rule) ? ! $this->isLaravelRule($rule) || $this->getsMoreThanValue($rule) : $this->isExtension($rule)) {
                return true;
            }
        }

        return false;
    }

    /** @param  mixed  $rule  one rule: `name:a,b` or `['name', 'a', 'b']` */
    private function isExtension(mixed $rule): bool
    {
        $name = \is_array($rule) ? $rule[0] ?? null : $rule;

        return $this->extensions !== [] && \is_string($name) && isset($this->extensions[Str::studly(trim(explode(':', $name, 2)[0]))]);
    }
}
