<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;

final class SetDataResolverValidator extends BaseValidator {}

/**
 * The rules of the package, and the same rules and messages in Laravel.
 *
 * @return array{array<string, mixed>, array<string, string>, array<string, string>}
 */
function setDataRules(string $rules): array
{
    return match ($rules) {
        'string rules' => [
            ['items' => 'array', 'items.*.type' => 'required|string'],
            ['items' => 'array', 'items.*.type' => 'required|string'],
            [],
        ],
        'fluent rules' => [
            ['items' => FluentRule::array()->each(['type' => FluentRule::string()->required()->message('Each item needs a type.')])],
            ['items' => 'array', 'items.*.type' => 'string|required'],
            ['items.*.type.required' => 'Each item needs a type.'],
        ],
        default => throw new InvalidArgumentException($rules),
    };
}

/**
 * @return array<string, mixed>
 */
function setDataNewData(string $data): array
{
    return match ($data) {
        'fewer items' => ['items' => [['type' => 'a']]],
        'more items' => ['items' => [['type' => 'a'], ['type' => 5], []]],
        'no items' => [],
        'other values' => ['items' => [['type' => 5], ['type' => 'b']]],
        default => throw new InvalidArgumentException($data),
    };
}

/**
 * The validator of an entry point of the package that gets new data, before
 * or after it runs, after the run on the new data.
 *
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $newData
 * @param  (Closure(BaseValidator): mixed)|null  $beforeNewData  changes the validator before it gets the new data
 */
function setDataValidator(string $entryPoint, array $rules, array $data, array $newData, ?Closure $beforeNewData = null): BaseValidator
{
    $beforeNewData ??= static fn (): null => null;

    if ($entryPoint === 'FluentValidator before the run') {
        $validator = new class ($data, $rules) extends FluentValidator {};
        $beforeNewData($validator);
        $validator->setData($newData);
        $validator->passes();

        return $validator;
    }

    if ($entryPoint === 'FluentValidator after the run') {
        $validator = new class ($data, $rules) extends FluentValidator {};
        $validator->passes();
        $beforeNewData($validator);
        $validator->setData($newData);
        $validator->passes();

        return $validator;
    }

    if ($entryPoint === 'rule set validate() after the run') {
        try {
            RuleSet::from($rules)->validate(['items' => [['type' => 5], ['type' => 'b']]]);
        } catch (ValidationException $validationException) {
            $validator = $validationException->validator;
        }

        assert(isset($validator) && $validator instanceof BaseValidator);
        $beforeNewData($validator);
        $validator->setData($newData);
        $validator->passes();

        return $validator;
    }

    if ($entryPoint === 'rule set after the run') {
        $validator = RuleSet::from($rules)->check($data)->validator();
        assert($validator instanceof BaseValidator);
        $beforeNewData($validator);
        $validator->setData($newData);
        $validator->passes();

        return $validator;
    }

    $request = bootFormRequest(new class extends FormRequest {
        use HasFluentRules;

        /** @var array<string, mixed> */
        public static array $testRules = [];

        /** @var array<string, mixed> */
        public static array $newData = [];

        /** @var Closure(BaseValidator): mixed */
        public static Closure $beforeNewData;

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return self::$testRules;
        }

        public function withValidator(BaseValidator $validator): void
        {
            (self::$beforeNewData)($validator);
            $validator->setData(self::$newData);
        }
    }, $data);
    $request::$testRules = $rules;
    $request::$newData = $newData;
    $request::$beforeNewData = $beforeNewData;

    try {
        $request->validateResolved();
    } catch (ValidationException) {
    }

    $validator = (fn (): mixed => $this->validator)->call($request);
    assert($validator instanceof BaseValidator);

    return $validator;
}

/**
 * The state of the validator of the entry point after it validated new data,
 * and the state of Laravel's validator.
 *
 * @return array{list<mixed>, list<mixed>}
 */
function setDataStates(string $entryPoint, string $rules, string $newData): array
{
    [$packageRules, $laravelRules, $laravelMessages] = setDataRules($rules);
    $data = ['items' => [['type' => 'a'], ['type' => 'b']]];
    $laravel = Validator::make($data, $laravelRules, $laravelMessages);

    if ($entryPoint !== 'FluentValidator before the run' && $entryPoint !== 'form request') {
        $laravel->passes();
    }

    $laravel->setData(setDataNewData($newData));
    $laravel->passes();

    $validator = setDataValidator($entryPoint, $packageRules, $data, setDataNewData($newData));

    return [
        [$validator->errors()->toArray(), $validator->failed(), $validator->getData()],
        [$laravel->errors()->toArray(), $laravel->failed(), $laravel->getData()],
    ];
}

it('validates new data with the rules of its own items, as Laravel does', function (string $entryPoint, string $rules, string $newData): void {
    [$actual, $expected] = setDataStates($entryPoint, $rules, $newData);

    expect($actual)->toBe($expected);
})->with([
    'FluentValidator before the run',
    'FluentValidator after the run',
    'rule set after the run',
    'rule set validate() after the run',
    'form request',
])->with(['string rules', 'fluent rules'])->with(['fewer items', 'more items', 'no items', 'other values']);

it('validates new data with the rules of its own items with a resolver, as Laravel does', function (string $resolver, string $entryPoint, string $rules, string $newData): void {
    Validator::resolver(static function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use ($resolver): BaseValidator {
        if ($resolver === 'the class of a resolver') {
            return new SetDataResolverValidator($translator, $data, $rules, $messages, $attributes);
        }

        return (new BaseValidator($translator, $data, $rules, $messages, $attributes))->after(static function (): void {});
    });

    [$actual, $expected] = setDataStates($entryPoint, $rules, $newData);

    expect($actual)->toBe($expected);
})->with(['the class of a resolver', 'a resolver with an after hook'])->with([
    'rule set after the run',
    'rule set validate() after the run',
    'form request',
])->with(['string rules', 'fluent rules'])->with(['fewer items', 'more items', 'no items', 'other values']);

it('keeps the attribute names that code set before new data, as Laravel does', function (string $entryPoint, string $change): void {
    $data = ['name' => 'abc', 'items' => [['x' => 'aa']]];
    $newData = ['name' => 'abcd', 'items' => [['x' => 'bb'], ['x' => 'cc']]];
    $changeNames = static fn (BaseValidator $validator): BaseValidator => $change === 'replaces'
        ? $validator->setAttributeNames(['name' => 'Naam'])
        : $validator->addCustomAttributes(['name' => 'Naam']);
    $laravel = Validator::make($data, ['name' => 'string|max:2', 'items' => 'array', 'items.*.x' => 'string|max:1'], [], ['name' => 'Full name', 'items.*.x' => 'Thing']);

    if ($entryPoint !== 'FluentValidator before the run' && $entryPoint !== 'form request') {
        $laravel->passes();
    }

    $changeNames($laravel)->setData($newData)->passes();
    $validator = setDataValidator($entryPoint, [
        'name' => FluentRule::string()->label('Full name')->max(2),
        'items' => FluentRule::array()->each(['x' => FluentRule::string()->label('Thing')->max(1)]),
    ], $data, $newData, $changeNames);

    expect($validator->errors()->toArray())->toBe($laravel->errors()->toArray());
})->with([
    'FluentValidator before the run',
    'FluentValidator after the run',
    'rule set after the run',
    'form request',
])->with(['code replaces the names' => 'replaces', 'code adds names' => 'adds']);
