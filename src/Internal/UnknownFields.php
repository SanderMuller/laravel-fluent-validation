<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;

/**
 * The check for unknown fields of Laravel's form request, for a rule set.
 * Each input key that no rule key matches gets the `validation.prohibited`
 * message, which an after hook adds to the errors of the rules.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class UnknownFields
{
    /** @var array<string, list<string>>|null */
    private ?array $errors = null;

    /**
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $ruleKeys
     */
    private function __construct(
        private readonly array $input,
        private readonly array $ruleKeys,
    ) {}

    /**
     * Laravel checks the body of a request, without the query string.
     *
     * @param  array<array-key, mixed>|Request  $data
     * @param  list<string>  $ruleKeys
     */
    public static function of(array|Request $data, array $ruleKeys): self
    {
        if ($data instanceof Request) {
            $data = $data->isJson() ? $data->json()->all() : $data->request->all();
        }

        return new self(Arr::except($data, ['_token', '_method']), $ruleKeys);
    }

    /**
     * The message of each unknown field, keyed by the field.
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors ??= $this->findErrors();
    }

    /**
     * Adds the messages to a validator that ran, and the hook that adds them
     * again when the validator runs again.
     */
    private function addTo(Validator $validator): void
    {
        $this->addErrors($validator);
        $this->hookInto($validator);
    }

    /**
     * Adds the messages to the validator of a failure of the rules. The
     * message of the exception counts the errors of the unknown fields too.
     *
     * @throws ValidationException
     */
    public function rethrow(ValidationException $validationException): never
    {
        $this->addTo($validationException->validator);

        if ($this->errors() === []) {
            throw $validationException;
        }

        $exception = $validationException::class;

        throw new $exception($validationException->validator);
    }

    /**
     * Throws the exception of the validator, as Laravel's form request does.
     *
     * @throws ValidationException
     */
    public function throwFor(BaseValidator $validator): never
    {
        $exception = $validator->getException();

        throw new $exception($validator);
    }

    public function hookInto(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->addErrors($validator);
        });
    }

    private function addErrors(Validator $validator): void
    {
        foreach ($this->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $validator->errors()->add($field, $message);
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function findErrors(): array
    {
        $ruleKeys = array_flip($this->ruleKeys);
        $patterns = [];

        foreach ($this->ruleKeys as $ruleKey) {
            if (str_contains($ruleKey, '*')) {
                // A wildcard also matches a key with an escaped dot, as in Laravel.
                $patterns[] = '/^' . str_replace('\*', '(?:[^.\\\\]|\\\\.)+', preg_quote($ruleKey, '/')) . '$/';
            }
        }

        $errors = [];

        foreach (self::dotKeys($this->input) as $inputKey) {
            if (! $this->isKnown($inputKey, $ruleKeys, $patterns)) {
                $field = str_replace('\.', '.', $inputKey);
                $message = trans('validation.prohibited', ['attribute' => str_replace('_', ' ', $field)]);
                $errors[$field][] = \is_string($message) ? $message : 'validation.prohibited';
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, int>  $ruleKeys
     * @param  list<string>  $patterns
     */
    private function isKnown(string $inputKey, array $ruleKeys, array $patterns): bool
    {
        if (isset($ruleKeys[$inputKey])) {
            return true;
        }

        if (str_ends_with($inputKey, '_confirmation') && isset($ruleKeys[substr($inputKey, 0, -13)])) {
            return true;
        }

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $inputKey) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The keys of the input in dot notation, with the dots in a key escaped.
     * An empty array is a field of its own.
     *
     * @param  array<array-key, mixed>  $input
     * @return list<string>
     */
    private static function dotKeys(array $input, string $prefix = ''): array
    {
        $keys = [];

        foreach ($input as $key => $value) {
            $key = $prefix . str_replace('.', '\.', (string) $key);

            if (\is_array($value) && $value !== []) {
                array_push($keys, ...self::dotKeys($value, $key . '.'));
            } else {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
