<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\FastCheck;

use Closure;
use Illuminate\Support\Str;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Validator as BaseValidator;
use Throwable;

/**
 * Checks for rules that read only the value and their own parameters. Each
 * check calls Laravel's method for the rule, so it gives the answer of the
 * installed Laravel version.
 *
 * @internal
 */
final class LaravelValueRules
{
    /** Per rule, the fewest parameters it needs. With fewer, Laravel throws or a check of `RuleConfigBuilder` covers it. */
    private const RULES = [
        'array' => 1, 'ascii' => 0, 'boolean' => 1, 'contains' => 1, 'decimal' => 1, 'doesnt_contain' => 1, 'doesnt_end_with' => 1, 'doesnt_start_with' => 1,
        'email' => 1, 'encoding' => 1, 'ends_with' => 1, 'hex_color' => 0, 'ipv4' => 0, 'ipv6' => 0, 'json' => 0, 'list' => 0, 'lowercase' => 0,
        'mac_address' => 0, 'max_digits' => 1, 'min_digits' => 1, 'multiple_of' => 1, 'numeric' => 1, 'required_array_keys' => 1, 'starts_with' => 1,
        'timezone' => 0, 'uppercase' => 0, 'url' => 1,
    ];

    /** The modes of `email` that give the same answer each time. A `dns` lookup does not, and a class can be code of the application. */
    private const EMAIL_MODES = ['rfc', 'strict', 'spoof', 'filter', 'filter_unicode'];

    private static ?BaseValidator $validator = null;

    /** @return (Closure(mixed): bool)|null */
    public static function check(string $part): ?Closure
    {
        $pieces = explode(':', $part, 2);
        $name = $pieces[0];

        if (! isset(self::RULES[$name])) {
            return null;
        }

        $parameters = isset($pieces[1]) ? str_getcsv($pieces[1], escape: '\\') : [];

        if (\count($parameters) < self::RULES[$name] || ($name === 'email' && array_diff($parameters, self::EMAIL_MODES) !== [])) {
            return null;
        }

        $method = 'validate' . Str::studly($name);
        $validator = self::$validator ??= new BaseValidator(new Translator(new ArrayLoader(), 'en'), [], []);

        $validate = [$validator, $method];

        // The validator has `__call`, so is_callable() alone accepts each name.
        if (! method_exists($validator, $method) || ! \is_callable($validate)) {
            return null;
        }

        return static function (mixed $value) use ($validate, $parameters): bool {
            try {
                return $validate('', $value, $parameters) === true;
            } catch (Throwable) {
                // Laravel throws it again, for the attribute.
                return false;
            }
        };
    }

    /**
     * Laravel measures a number by its value, not by its length, when the
     * field has one of its numeric rules.
     */
    public static function isNumericRule(string $part): bool
    {
        return str_starts_with($part, 'decimal:') || str_starts_with($part, 'numeric:');
    }
}
