<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\Factory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\Rule;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\Internal\PrevalidatedValidator;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Differential test: random wildcard rule sets and random items, validated
// by RuleSet, by a FluentFormRequest and by native Laravel. The error keys must match. Fixed seeds
// keep every run the same; a failure prints the seed, rules and data.
//
// exclude_* rules are left out: RuleSet removes an excluded field before any
// of its rules run, while Laravel still runs the rules before the exclude
// rule in the list. That difference is older than this test.
// =========================================================================

const DIFFERENTIAL_RULE_PARTS = [
    'string', 'numeric', 'integer', 'boolean', 'array', 'email', 'date', 'url', 'uuid',
    'alpha', 'alpha_dash', 'alpha_num', 'accepted', 'declined',
    'required', 'nullable', 'sometimes', 'bail', 'filled', 'present',
    'min:1', 'min:3', 'max:2', 'max:10', 'min:0.5', 'max:1.5', 'between:1,10', 'between:2,4', 'size:3', 'digits:2', 'digits_between:1,3',
    'in:a,b', 'in:b,c', 'in:"a,b"', 'not_in:a', 'not_in:b,c', 'regex:/^a/', 'regex:/^(a|b)$/', 'not_regex:/z/',
    'date_format:Y-m-d', 'date_format:d/m/Y', 'after:2025-01-01', 'before:2026-01-01', 'after_or_equal:2025-01-01', 'date_equals:2025-06-01',
    'required_if:items.*.type,a', 'required_if:items.*.flag,true', 'required_unless:items.*.type,b',
    'required_with:items.*.other', 'required_without:items.*.other',
    'prohibited_if:items.*.type,a', 'prohibited_unless:items.*.flag,false',
    'same:items.*.other', 'different:items.*.other', 'gt:items.*.n', 'gte:items.*.n', 'lt:items.*.n',
    'after:items.*.other', 'confirmed',
    'accepted_if:items.*.type,a', 'declined_if:items.*.flag,true', 'missing_if:items.*.type,c', 'present_if:items.*.type,a',
];

const DIFFERENTIAL_TUPLES = [['required_if', 'items.*.type', 'a'], ['required_with', 'items.*.other']];

const DIFFERENTIAL_VALUES = [
    null, '', 'a', 'b', 'c', 'abc', 'a,b', '5', 5, 5.5, '99', 99, 0, '0', '1', true, false, [], ['x'], ['x', 'y', 'z'],
    0.2, 1.7, '2020-01-01', '2025-06-01', '2026-06-01', '01/12/2025', 'test@example.com', 'https://x.test', '12', 'ab',
];

/**
 * @template T
 *
 * @param  non-empty-list<T>  $list
 * @return T
 */
function differentialPick(Randomizer $random, array $list): mixed
{
    return $list[$random->getInt(0, count($list) - 1)];
}

/**
 * A plain custom rule, and one that declares itself implicit.
 *
 * @return list<ValidationRule>
 */
function differentialCustomRules(): array
{
    return [
        new class implements ValidationRule {
            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                if ($value === 'b' || $value === null) {
                    $fail('The :attribute is not allowed.');
                }
            }
        },
        new class implements ValidationRule {
            public bool $implicit = true;

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                if ($value === null || $value === '') {
                    $fail('The :attribute is needed.');
                }
            }
        },
    ];
}

/**
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function differentialCase(int $seed): array
{
    $random = new Randomizer(new Mt19937($seed));
    $rules = [];

    foreach (['type', 'flag', 'other', 'n', 'f1', 'f2'] as $field) {
        if ($random->getInt(0, 3) === 0) {
            continue;
        }

        $list = [];

        for ($count = $random->getInt(1, 4); $count > 0; $count--) {
            $list[] = match ($random->getInt(0, 19)) {
                0 => differentialPick($random, [Rule::in(['a', 'b']), Rule::in(['a,b', 'c']), Rule::notIn(['b']), ...differentialCustomRules()]),
                1 => differentialPick($random, DIFFERENTIAL_TUPLES),
                default => differentialPick($random, DIFFERENTIAL_RULE_PARTS),
            };
        }

        $plain = array_filter($list, static fn (mixed $part): bool => ! is_string($part) || str_contains($part, '|')) === [];
        $rules["items.*.{$field}"] = $plain && $random->getInt(0, 1) === 1 ? implode('|', array_filter($list, is_string(...))) : $list;
    }

    $items = [];

    for ($count = $random->getInt(1, 3); $count > 0; $count--) {
        $item = [];

        foreach (['type', 'flag', 'other', 'n', 'f1', 'f2', 'f1_confirmation'] as $field) {
            if ($random->getInt(0, 2) !== 0) {
                $item[$field] = differentialPick($random, DIFFERENTIAL_VALUES);
            }
        }

        $items[] = $item;
    }

    return [$rules, ['items' => $items]];
}

it('reports the same error keys as native for random rule sets', function (int $from): void {
    for ($seed = $from; $seed < $from + 50; $seed++) {
        [$rules, $data] = differentialCase($seed);

        try {
            $native = validator($data, $rules)->errors()->keys();
        } catch (Throwable) {
            continue;
        }

        $fluent = RuleSet::from($rules)->check($data)->errors()->keys();
        sort($native);
        sort($fluent);

        expect($fluent)->toBe($native, sprintf(
            "seed %d\nrules %s\ndata %s",
            $seed,
            json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ));
    }
})->with(array_map(static fn (int $chunk): int => $chunk * 50, range(0, 19)));

final class DifferentialFormRequest extends FluentFormRequest
{
    /** @var array<string, mixed> */
    public static array $testRules = [];

    /** @var array<string, string> */
    public static array $testMessages = [];

    /** @var array<string, string> */
    public static array $testAttributes = [];

    /** @return array<string, mixed> */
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
}

it('reports the same error keys as native for random rule sets in a form request', function (int $from): void {
    for ($seed = $from; $seed < $from + 50; $seed++) {
        [$rules, $data] = differentialCase($seed);

        try {
            $native = validator($data, $rules)->errors()->keys();
        } catch (Throwable) {
            continue;
        }

        DifferentialFormRequest::$testRules = $rules;
        $instance = DifferentialFormRequest::createFrom(Request::create('/t', 'POST', $data));
        $instance->setContainer(app());
        $instance->setRedirector(resolve(Redirector::class));
        $factory = resolve(Factory::class);
        $fluent = (fn () => $this->createDefaultValidator($factory))->call($instance)->errors()->keys();
        sort($native);
        sort($fluent);

        expect($fluent)->toBe($native, sprintf(
            "seed %d\nrules %s\ndata %s",
            $seed,
            json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ));
    }
})->with(array_map(static fn (int $chunk): int => $chunk * 50, range(0, 19)));

/**
 * A case of {@see differentialCase()} where some fields start with an
 * exclude rule, as a tuple or as a string.
 *
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function differentialExcludeCase(int $seed): array
{
    [$rules, $data] = differentialCase($seed);
    $random = new Randomizer(new Mt19937($seed + 100_000));

    foreach ($rules as $key => $rule) {
        if ($random->getInt(0, 1) === 0) {
            continue;
        }

        $exclude = differentialPick($random, [
            ['exclude_unless', 'items.*.type', 'a'],
            ['exclude_if', 'items.*.flag', 'true'],
            'exclude_unless:items.*.type,a,b',
            'exclude_if:items.*.type,c',
        ]);
        $rules[$key] = [$exclude, ...(is_string($rule) ? explode('|', $rule) : (is_array($rule) ? $rule : [$rule]))];
    }

    // Laravel puts the keys without a wildcard before the attributes a wildcard adds.
    foreach (['top' => 'nullable|string', 'items.0.n' => 'nullable'] as $key => $rule) {
        if ($random->getInt(0, 1) === 1) {
            $position = $random->getInt(0, count($rules));
            $rules = array_slice($rules, 0, $position, true) + [$key => $rule] + array_slice($rules, $position, null, true);
        }
    }

    if ($random->getInt(0, 1) === 1) {
        $data['top'] = 'x';
    }

    return [$rules, $data];
}

it('gives the same errors and validated data as native when the form request passes in RuleSet first', function (bool $exclude): void {
    $prevalidated = 0;

    for ($seed = 0; $seed < 3000; $seed++) {
        [$rules, $data] = $exclude ? differentialExcludeCase($seed) : differentialCase($seed);

        try {
            $nativeValidator = validator($data, $rules);
            $native = $nativeValidator->fails() ? ['errors' => $nativeValidator->errors()->keys()] : ['validated' => $nativeValidator->validated()];
        } catch (Throwable) {
            continue;
        }

        DifferentialFormRequest::$testRules = $rules;
        $instance = DifferentialFormRequest::createFrom(Request::create('/t', 'POST', $data));
        $instance->setContainer(app());
        $instance->setRedirector(resolve(Redirector::class));
        $factory = resolve(Factory::class);
        $validator = (fn () => $this->createDefaultValidator($factory))->call($instance);
        $fluent = $validator->fails() ? ['errors' => $validator->errors()->keys()] : ['validated' => $validator->validated()];

        // A pass in RuleSet must be a pass in Laravel, and a pass in Laravel
        // must stay one. The other differential tests cover the errors.
        $isPrevalidated = $validator::class === PrevalidatedValidator::class;

        if (! $isPrevalidated && isset($native['errors'])) {
            continue;
        }

        $prevalidated += $isPrevalidated ? 1 : 0;

        expect($fluent)->toBe($native, sprintf(
            "seed %d\nrules %s\ndata %s",
            $seed,
            json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ));
    }

    // The RuleSet-first path must run often enough for the comparison to mean something.
    expect($prevalidated)->toBeGreaterThan(40);
})->with(['without exclude rules' => [false], 'with leading exclude rules' => [true]]);

final class DifferentialNativeRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return DifferentialFormRequest::$testRules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return DifferentialFormRequest::$testMessages;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return DifferentialFormRequest::$testAttributes;
    }
}

it('gives the same messages and failed rules as native when the form request fails in RuleSet first', function (int $from): void {
    $fromEngine = 0;
    $random = new Randomizer(new Mt19937($from));

    for ($seed = $from; $seed < $from + 200; $seed++) {
        [$rules, $data] = $seed % 2 === 0 ? differentialCase($seed) : differentialExcludeCase($seed);
        DifferentialFormRequest::$testRules = ['name' => 'required|string|min:2', 'items' => 'array|min:2', ...$rules];
        DifferentialFormRequest::$testMessages = differentialPick($random, [[], ['required' => 'Give :attribute.'], ['items.*.f1.required' => 'Item :position needs f1.', 'items.0.f2.string' => 'First f2.']]);
        DifferentialFormRequest::$testAttributes = differentialPick($random, [[], ['items.*.f1' => 'field one', 'name' => 'the name'], ['items.1.f2' => 'f2 of item :index']]);
        $data['name'] = differentialPick($random, ['ab', 'a', null]);
        $results = [];

        foreach ([DifferentialNativeRequest::class, DifferentialFormRequest::class] as $class) {
            $request = $class::createFrom(Request::create('/t', 'POST', $data));
            $request->setContainer(app());
            $request->setRedirector(resolve(Redirector::class));
            $factory = resolve(Factory::class);

            try {
                $validator = (fn () => $this->createDefaultValidator($factory))->call($request);
                $errors = $validator->errors()->toArray();
                $fromEngine += $validator::class === PrevalidatedValidator::class && $errors !== [] && (fn (): bool => $this->rules === [])->call($validator) ? 1 : 0;
                $results[] = [$errors, $validator->failed()];
            } catch (Throwable $throwable) {
                $results[] = $throwable::class;
            }
        }

        expect($results[1])->toBe($results[0], sprintf(
            "seed %d\nrules %s\ndata %s",
            $seed,
            json_encode(DifferentialFormRequest::$testRules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ));
    }

    // The engine must give the errors often enough for the comparison to mean something.
    expect($fromEngine)->toBeGreaterThan(80);
})->with(array_map(static fn (int $chunk): int => $chunk * 200, range(0, 7)));
