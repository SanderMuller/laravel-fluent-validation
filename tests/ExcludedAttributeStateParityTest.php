<?php declare(strict_types=1);

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;

/**
 * The state of a validator that ran, read in the given order. Laravel
 * removes the data and rules of an excluded attribute while it runs, so
 * the first read sees the same state as a later one.
 *
 * @param  list<string>  $order
 * @return array<string, mixed>
 */
function excludedAttributeState(BaseValidator $validator, array $order): array
{
    $state = [];

    foreach ($order as $read) {
        $state[$read] = match ($read) {
            'data' => $validator->getData(),
            'valid' => $validator->valid(),
            'rules' => $validator->getRules(),
            'failed' => $validator->failed(),
            'errors' => $validator->errors()->toArray(),
            default => throw new InvalidArgumentException($read),
        };
    }

    try {
        $state['validated'] = $validator->validated();
    } catch (ValidationException) {
        $state['validated'] = 'fails';
    }

    return $state;
}

/**
 * @return array<string, array{array<string, string>, array<string, mixed>}>
 */
function excludedAttributeCases(): array
{
    return [
        'a field passes after an exclude rule' => [
            ['flag' => 'nullable', 'other' => 'exclude_if:flag,1|string', 'name' => 'string'],
            ['flag' => 1, 'other' => 'x', 'name' => 'n'],
        ],
        'items pass after an exclude rule' => [
            ['items' => 'array', 'items.*.type' => 'required|string', 'items.*.extra' => 'exclude_unless:items.*.type,keep|required|integer'],
            ['items' => [['type' => 'keep', 'extra' => 1], ['type' => 'drop', 'extra' => 'x']]],
        ],
        'a field fails before an exclude rule' => [
            ['title' => 'required', 'other' => 'exclude_if:flag,1|string', 'flag' => 'nullable'],
            ['flag' => 1, 'other' => 'x'],
        ],
        'a field fails after an exclude rule' => [
            ['other' => 'exclude_if:flag,1|string', 'title' => 'required', 'flag' => 'nullable'],
            ['flag' => 1, 'other' => 'x'],
        ],
        'a field fails before excluded items' => [
            ['title' => 'required', 'items' => 'array', 'items.*.type' => 'required|string', 'items.*.extra' => 'exclude_unless:items.*.type,keep|required|integer'],
            ['items' => [['type' => 'keep', 'extra' => 1], ['type' => 'drop', 'extra' => 'x']]],
        ],
        'an item fails before an excluded item' => [
            ['items' => 'array', 'items.*.type' => 'required|string', 'items.*.extra' => 'exclude_unless:items.*.type,keep|required|integer'],
            ['items' => [['type' => 5], ['type' => 'drop', 'extra' => 'x']]],
        ],
        'a rule fails before the exclude rule of its field' => [
            ['a' => 'required|exclude_if:b,1', 'b' => 'nullable'],
            ['b' => 1],
        ],
    ];
}

/**
 * The validator of each entry point of the package, after it ran.
 *
 * @param  array<string, string>  $rules
 * @param  array<string, mixed>  $data
 */
function excludedAttributeValidator(string $entryPoint, array $rules, array $data, bool $stopOnFirstFailure): BaseValidator
{
    if ($entryPoint === 'rule set') {
        $ruleSet = RuleSet::from($rules);

        if ($stopOnFirstFailure) {
            $ruleSet->stopOnFirstFailure();
        }

        $validator = $ruleSet->check($data)->validator();
    } elseif ($entryPoint === 'FluentValidator') {
        $validator = (new class ($data, $rules) extends FluentValidator {})->stopOnFirstFailure($stopOnFirstFailure);
        $validator->passes();
    } else {
        $request = bootFormRequest(new class extends FormRequest {
            use HasFluentRules;

            /** @var array<string, string> */
            public static array $testRules = [];

            /** @return array<string, string> */
            public function rules(): array
            {
                return self::$testRules;
            }
        }, $data);
        $request::$testRules = $rules;
        (fn (): bool => $this->stopOnFirstFailure = $stopOnFirstFailure)->call($request);

        try {
            $request->validateResolved();
        } catch (ValidationException) {
        }

        $validator = (fn (): mixed => $this->validator)->call($request);
    }

    assert($validator instanceof BaseValidator);

    return $validator;
}

it('removes the data and rules of an excluded attribute as Laravel does', function (string $entryPoint, string $case, bool $stopOnFirstFailure, string $firstRead): void {
    [$rules, $data] = excludedAttributeCases()[$case];
    $order = $firstRead === 'data' ? ['data', 'valid', 'rules', 'failed', 'errors'] : ['failed', 'errors', 'rules', 'valid', 'data'];
    $laravel = Validator::make($data, $rules)->stopOnFirstFailure($stopOnFirstFailure);
    $laravel->passes();

    expect(excludedAttributeState(excludedAttributeValidator($entryPoint, $rules, $data, $stopOnFirstFailure), $order))
        ->toBe(excludedAttributeState($laravel, $order));
})->with([
    'rule set',
    'FluentValidator',
    'form request',
])->with(array_keys(excludedAttributeCases()))->with([
    'all errors' => false,
    'stop on first failure' => true,
])->with([
    'data first' => 'data',
    'failed rules first' => 'failed rules',
]);

it('keeps the data that code sets after a run, as Laravel does', function (string $entryPoint, string $case): void {
    [$rules, $data] = excludedAttributeCases()[$case];
    $laravel = Validator::make($data, $rules);
    $laravel->passes();

    $validator = excludedAttributeValidator($entryPoint, $rules, $data, false);

    expect($validator->setData($data)->getData())->toBe($laravel->setData($data)->getData());
})->with([
    'rule set',
    'FluentValidator',
    'form request',
])->with(['a field passes after an exclude rule', 'items pass after an exclude rule', 'a field fails before an exclude rule']);
