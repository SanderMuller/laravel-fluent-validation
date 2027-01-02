<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\Unique;
use SanderMuller\FluentValidation\BatchDatabaseChecker;

/**
 * Decides whether the database and password rules of a field can run a second
 * time. They do when a request fails and only Laravel can give its errors.
 * A second run must not repeat a query per item or a request to another
 * server, nor run code of the application.
 *
 * @internal Implementation detail of `RuleSetFirstGate`.
 */
final class RepeatableRules
{
    /**
     * @param  list<array{0: string, 1: mixed}>  $parts  the name and the rule of each part
     * @param  mixed  $rule  the compiled rule of the field
     */
    public static function only(array $parts, mixed $rule, string $key): bool
    {
        $isWildcard = str_contains($key, '*');
        $databaseRules = 0;

        foreach ($parts as [$name, $part]) {
            if ($part instanceof Password && ($isWildcard || ! self::isLocalPassword($part))) {
                return false;
            }

            if ($name === 'exists' || $name === 'unique' || $part instanceof Exists || $part instanceof Unique) {
                $databaseRules++;
            }

            if (($part instanceof Exists || $part instanceof Unique) && $part->queryCallbacks() !== []) {
                return false;
            }
        }

        return $databaseRules === 0 || ! $isWildcard || self::areBatched($rule, $databaseRules);
    }

    private static function isLocalPassword(Password $rule): bool
    {
        return $rule::class === Password::class
            && (fn (): bool => ! $this->uncompromised && $this->customRules === [])->call($rule);
    }

    private static function areBatched(mixed $rule, int $count): bool
    {
        $databaseRules = AttributeDatabaseRules::of($rule);

        return \count($databaseRules) === $count && array_filter($databaseRules, BatchDatabaseChecker::isBatchable(...)) === $databaseRules;
    }
}
