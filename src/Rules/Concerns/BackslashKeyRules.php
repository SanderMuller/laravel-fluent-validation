<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Rules\Concerns;

use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;
use stdClass;

/**
 * Sets the rules of an inner validator for a data key that ends in a
 * backslash. Laravel's setRules() reads the `\.` after such a key as an
 * escaped dot, so it would validate another field.
 *
 * @internal
 */
final class BackslashKeyRules
{
    /**
     * @param  array<string, mixed>  $rules
     * @param  string  $key  the data key that each rule key starts with
     * @param  array<array-key, mixed>  $data  parsed data
     */
    public static function set(Validator $validator, array $rules, string $key, array $data): Validator
    {
        (function () use ($rules, $key, $data): void {
            $encoded = [];

            foreach ($rules as $ruleKey => $rule) {
                $encoded[$key . str_replace('\\.', '__dot__' . static::$placeholderHash, substr($ruleKey, \strlen($key)))] = $rule;
            }

            /** @var stdClass&object{rules: array<array-key, mixed>, implicitAttributes: array<array-key, mixed>} $response */
            $response = (new ValidationRuleParser($data))->explode(ValidationRuleParser::filterConditionalRules($encoded, $data));

            $this->data = $data;
            $this->initialRules = $encoded;
            $this->rules = $response->rules;
            $this->implicitAttributes = $response->implicitAttributes;
        })->call($validator);

        return $validator;
    }
}
