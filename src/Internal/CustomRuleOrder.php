<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\Rules\AnyOf;
use Illuminate\Validation\Rules\Can;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Runs the custom rules on the items of a validation in Laravel's order. The
 * engine of `RuleSet` first validates the items as if each custom rule passes,
 * see {@see CustomRuleRuns::wait()}. Laravel runs the same custom rules then,
 * because only an earlier failure on the same field can stop one.
 *
 * @internal Implementation detail of `RuleSet` and `EnginePass`.
 */
final class CustomRuleOrder
{
    /**
     * The rule objects of each wildcard rule key that can run code of the
     * application: custom rules, and Laravel's rules that can hold a closure
     * or a custom rule.
     *
     * @param  array<string, mixed>  $compiledRules
     * @return array<string, non-empty-list<object>>
     */
    public static function ruleObjects(array $compiledRules): array
    {
        $objects = [];

        foreach ($compiledRules as $key => $rule) {
            if (is_string($rule)) {
                continue;
            }

            foreach (is_array($rule) ? $rule : [$rule] as $part) {
                if (is_object($part) && str_contains((string) $key, '*') && (! FieldLocalRules::isLaravelOrFluentRule($part) || $part instanceof AnyOf || $part instanceof Can || $part instanceof Exists || $part instanceof Unique)) {
                    $objects[$key][] = $part;
                }
            }
        }

        return $objects;
    }

    /**
     * Can the engine run the custom rules in another order than Laravel, or
     * run one that Laravel does not reach? With one such field, the items are
     * in Laravel's order, unless Laravel puts some items last.
     *
     * @param  array<string, non-empty-list<object>>  $ruleObjects  {@see ruleObjects()}
     */
    public static function canDiffer(array $ruleObjects, bool $stopOnFirstFailure): bool
    {
        $keys = [];

        foreach ($ruleObjects as $key => $objects) {
            foreach ($objects as $object) {
                if (! FieldLocalRules::isLaravelOrFluentRule($object)) {
                    $keys[$key] = true;
                }
            }
        }

        return count($keys) > 1 || ($keys !== [] && ($stopOnFirstFailure || str_ends_with(array_key_first($keys), '*')));
    }

    /**
     * Runs the rules that wait. With stopOnFirstFailure it stops after the
     * first field with an error, as Laravel does.
     *
     * @param  array<string, list<string>>  $errors  the errors of the other rules
     * @param  list<string>  $wildcardKeys  the wildcard rule keys, in rule order
     * @param  array<string, mixed>  $data
     * @return list<string>|null the fields that fail a custom rule, or null when only Laravel knows which rules run next: more rules of such a field wait, or a rule put an error on a field that it names itself
     */
    public static function run(CustomRuleRuns $runs, array $errors, array $wildcardKeys, bool $stopOnFirstFailure, array $data): ?array
    {
        $waiting = $runs->waiting();
        $failed = [];
        $fields = $stopOnFirstFailure && $errors !== [] ? WildcardExpansionOrder::inDataOrder($waiting + $errors, $data) : $waiting;

        foreach (array_keys(WildcardErrorOrder::sort($fields, $wildcardKeys, $data)) as $path) {
            foreach ((array) ($waiting[$path] ?? []) as $id) {
                if (end($failed) === $path) {
                    return null;
                }

                $messages = $runs->runWaiting($id, $path);

                if (array_filter(array_keys($messages), is_string(...)) !== []) {
                    return null;
                }

                if ($messages !== []) {
                    $failed[] = $path;
                }
            }

            if ($stopOnFirstFailure && ($failed !== [] || isset($errors[$path]))) {
                break;
            }
        }

        return $failed;
    }
}
