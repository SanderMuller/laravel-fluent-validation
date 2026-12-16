<?php declare(strict_types=1);

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

/**
 * @return array<string, array{rules: array<string, string>, data: array<string, mixed>, messages?: array<string, string>, attributes?: array<string, string>}>
 */
function unknownFieldCases(): array
{
    return [
        'an unknown field next to a failing rule' => [
            'rules' => ['name' => 'required|string'],
            'data' => ['extra' => 1],
        ],
        'only unknown fields' => [
            'rules' => ['name' => 'string'],
            'data' => ['name' => 'n', 'extra' => 1, 'unknown_field' => 2],
        ],
        'a confirmation field' => [
            'rules' => ['password' => 'required|confirmed'],
            'data' => ['password' => 'x', 'password_confirmation' => 'x', 'other_confirmation' => 1],
        ],
        'the token and method fields' => [
            'rules' => ['name' => 'string'],
            'data' => ['name' => 'n', '_token' => 't', '_method' => 'PUT'],
        ],
        'custom messages and attribute names' => [
            'rules' => ['name' => 'string'],
            'data' => ['name' => 'n', 'extra' => 1],
            'messages' => ['extra.prohibited' => 'Not allowed.', 'prohibited' => 'Never allowed.'],
            'attributes' => ['extra' => 'extra field'],
        ],
        'unknown fields in failing items' => [
            'rules' => ['title' => 'string', 'items' => 'array', 'items.*.name' => 'string'],
            'data' => ['items' => [['name' => 'a', 'x' => 1], ['name' => 5]], 'extra' => 1],
        ],
        'keys with a dot' => [
            'rules' => ['items' => 'array', 'items.*' => 'integer', 'a\.b' => 'integer'],
            'data' => ['a.b' => 1, 'x.y' => 2, 'items' => ['k.l' => 1]],
        ],
        'empty arrays' => [
            'rules' => ['tags' => 'array'],
            'data' => ['tags' => [], 'meta' => []],
        ],
        'several failing rules' => [
            'rules' => ['name' => 'required', 'age' => 'required|integer'],
            'data' => ['age' => 'x', 'extra' => 1],
        ],
    ];
}

/**
 * The errors of Laravel's form request with its check for unknown fields,
 * and its validator, which ran.
 *
 * @param  array{rules: array<string, string>, data: array<string, mixed>, messages?: array<string, string>, attributes?: array<string, string>}  $case
 */
function unknownFieldFormRequestValidator(array $case, bool $stopOnFirstFailure): BaseValidator
{
    $request = bootFormRequest(new class extends FormRequest {
        /** @var array<string, string> */
        public static array $testRules = [];

        /** @var array<string, string> */
        public static array $testMessages = [];

        /** @var array<string, string> */
        public static array $testAttributes = [];

        /** @return array<string, string> */
        public function rules(): array
        {
            return self::$testRules;
        }

        /** @return array<string, string> */
        public function messages(): array
        {
            return self::$testMessages;
        }

        /** @return array<string, string> */
        public function attributes(): array
        {
            return self::$testAttributes;
        }
    }, $case['data']);
    $request::$testRules = $case['rules'];
    $request::$testMessages = $case['messages'] ?? [];
    $request::$testAttributes = $case['attributes'] ?? [];
    (fn (): bool => $this->stopOnFirstFailure = $stopOnFirstFailure)->call($request);
    FormRequest::failOnUnknownFields();

    try {
        $request->validateResolved();
    } catch (ValidationException) {
    } finally {
        FormRequest::failOnUnknownFields(false);
    }

    $validator = (fn (): mixed => $this->validator)->call($request);
    assert($validator instanceof BaseValidator);

    return $validator;
}

it('fails on unknown fields as the form request of Laravel does', function (string $case, bool $stopOnFirstFailure): void {
    if (version_compare(app()->version(), '13', '<')) {
        $this->markTestSkipped('Laravel 12 has no failOnUnknownFields().');
    }

    $laravel = unknownFieldFormRequestValidator(unknownFieldCases()[$case], $stopOnFirstFailure);
    ['rules' => $rules, 'data' => $data] = unknownFieldCases()[$case];
    $ruleSet = RuleSet::from($rules)->failOnUnknownFields();

    if ($stopOnFirstFailure) {
        $ruleSet->stopOnFirstFailure();
    }

    $result = $ruleSet->check($data, unknownFieldCases()[$case]['messages'] ?? [], unknownFieldCases()[$case]['attributes'] ?? []);
    $validator = $result->validator();
    assert($validator instanceof BaseValidator);

    expect($result->errors()->toArray())->toBe($laravel->errors()->toArray())
        ->and($validator->failed())->toBe($laravel->failed())
        ->and($validator->valid())->toBe($laravel->valid())
        ->and($validator->passes())->toBe($laravel->passes())
        ->and($validator->errors()->toArray())->toBe($laravel->errors()->toArray());
})->with(array_keys(unknownFieldCases()))->with([
    'all errors' => false,
    'stop on first failure' => true,
]);

it('fails on unknown fields of each() and children() as Laravel does on the flattened rules', function (): void {
    $data = ['items' => [['name' => 'a', 'x' => 1]], 'meta' => ['a' => 'b', 'c' => 'd'], 'tags' => ['t', 5]];

    $errors = RuleSet::from([
        'items' => FluentRule::array()->each(['name' => FluentRule::string()]),
        'meta' => FluentRule::array()->children(['a' => FluentRule::string()]),
        'tags' => FluentRule::array()->each(FluentRule::string()),
    ])->failOnUnknownFields()->check($data)->errors()->toArray();

    expect($errors)->toBe([
        'tags.1' => ['The tags.1 field must be a string.'],
        'items.0.x' => ['The items.0.x field is prohibited.'],
        'meta.c' => ['The meta.c field is prohibited.'],
    ]);
});

it('checks the body of a request for unknown fields, as the form request of Laravel does', function (string $body): void {
    $request = $body === 'json'
        ? Request::create('/test?page=2', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['name' => 'n', 'extra' => 1]))
        : Request::create('/test?page=2', 'POST', ['name' => 'n', 'extra' => 1]);

    $errors = RuleSet::from(['name' => 'string'])->failOnUnknownFields()->check($request)->errors()->toArray();

    expect($errors)->toBe(['extra' => ['The extra field is prohibited.']]);
})->with(['form', 'json']);

it('counts the unknown fields in the message of the exception, as the form request of Laravel does', function (string $case): void {
    if (version_compare(app()->version(), '13', '<')) {
        $this->markTestSkipped('Laravel 12 has no failOnUnknownFields().');
    }

    $laravel = unknownFieldFormRequestValidator(unknownFieldCases()[$case], false);
    ['rules' => $rules, 'data' => $data] = unknownFieldCases()[$case];

    try {
        RuleSet::from($rules)->failOnUnknownFields()->validate($data);
        $message = 'passes';
    } catch (ValidationException $validationException) {
        $message = $validationException->getMessage();
    }

    expect($message)->toBe($laravel->passes() ? 'passes' : (new ValidationException($laravel))->getMessage());
})->with(['an unknown field next to a failing rule', 'unknown fields in failing items', 'only unknown fields']);

it('leaves an excluded field of an object in the data out like native Laravel', function (): void {
    $rules = ['order.meta' => 'required', 'order.meta.secret' => 'exclude', 'items.*' => 'integer'];
    $data = static fn (): array => ['order' => ['meta' => collect(['note' => 'n', 'secret' => 1])], 'items' => [1]];

    expect(RuleSet::from($rules)->validate($data()))
        ->toEqual(validator($data(), $rules)->validate())
        ->toEqual(['order' => ['meta' => collect(['note' => 'n'])], 'items' => [1]]);
});
