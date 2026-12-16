<?php declare(strict_types=1);

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Fluent;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as BaseValidator;
use SanderMuller\FluentValidation\Internal\UnconditionalRules;
use SanderMuller\FluentValidation\MemoizingValidator;
use SanderMuller\FluentValidation\OptimizedValidator;

/**
 * Parity suite for {@see MemoizingValidator}. The class memoizes string-rule
 * parsing inside `getRule()`; its ONLY contract is that output stays
 * byte-identical to the vanilla {@see BaseValidator}. A drift here means the
 * memo changed a verdict, a message, or the `validated()` payload — the same
 * class of silent bug the fast-check parity suite guards against.
 *
 * Each scenario is validated by both a vanilla and a memoizing validator built
 * from the SAME translator, data, and rules; we assert pass/fail, the full
 * message bag, failed-rule map, and (when passing) the validated payload all
 * match exactly. The grid is deliberately heavy on multi-rule attributes,
 * dependent fields, and wildcards — the sites where `getRule()` is probed
 * repeatedly and the memo does its work.
 */
beforeEach(function (): void {
    // Process-wide static; isolate each test so cap-count assertions start clean.
    MemoizingValidator::resetParseCache();
});

/**
 * @param  array<array-key, mixed>  $data
 * @param  array<array-key, mixed>  $rules
 * @return array{0: BaseValidator, 1: MemoizingValidator}
 */
function memoParityPair(array $data, array $rules): array
{
    // A shared translator with no messages loaded: both validators emit the
    // same raw `validation.*` keys, so message parity is about structure and
    // ordering, not human strings.
    $translator = new Translator(new ArrayLoader(), 'en');

    return [
        new BaseValidator($translator, $data, $rules),
        new MemoizingValidator($translator, $data, $rules),
    ];
}

function memoParseCacheCount(): int
{
    $property = new ReflectionProperty(MemoizingValidator::class, 'parsedRuleCache');
    /** @var array<string, mixed> $value */
    $value = $property->getValue();

    return count($value);
}

/** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
function memoParityScenarios(): iterable
{
    // Many string rules per attribute → getRule() is probed for each of
    // required/string/min/max/regex on every validation pass.
    yield 'multi-rule string attribute — passing' => [
        ['name' => 'alice'],
        ['name' => 'required|string|min:2|max:10|regex:/^[a-z]+$/'],
    ];
    yield 'multi-rule string attribute — failing several' => [
        ['name' => 'A1'],
        ['name' => 'required|string|min:5|max:10|regex:/^[a-z]+$/'],
    ];

    yield 'sometimes/nullable/bail probes' => [
        ['a' => null, 'b' => 'x'],
        ['a' => 'nullable|string|max:3', 'b' => 'sometimes|bail|string|min:1'],
    ];

    // Dependent rules exercise getRule() from the dependent-field checks.
    yield 'required_if active — failing' => [
        ['type' => 'company', 'vat' => ''],
        ['type' => 'required|in:person,company', 'vat' => 'required_if:type,company|string'],
    ];
    yield 'required_if inactive — passing' => [
        ['type' => 'person', 'vat' => ''],
        ['type' => 'required|in:person,company', 'vat' => 'required_if:type,company|string'],
    ];
    yield 'required_with + same — mismatch' => [
        ['password' => 'secret', 'password_confirmation' => 'other'],
        ['password' => 'required|string', 'password_confirmation' => 'required_with:password|same:password'],
    ];
    yield 'confirmed — passing' => [
        ['password' => 'secret', 'password_confirmation' => 'secret'],
        ['password' => 'required|string|confirmed'],
    ];
    yield 'gt/lte field refs — passing' => [
        ['min' => 3, 'max' => 9, 'val' => 5],
        ['min' => 'required|integer', 'max' => 'required|integer|gt:min', 'val' => 'required|integer|gt:min|lte:max'],
    ];
    yield 'exclude_if drops from validated' => [
        ['ship' => 'no', 'address' => 12345],
        ['ship' => 'required|in:yes,no', 'address' => 'exclude_if:ship,no|required|string'],
    ];

    // Wildcards: getRule() is probed per expanded index.
    yield 'wildcard array — passing' => [
        ['items' => [['name' => 'ab', 'qty' => 2], ['name' => 'cd', 'qty' => 5]]],
        ['items' => 'required|array|min:1', 'items.*.name' => 'required|string|max:5', 'items.*.qty' => 'required|integer|min:1'],
    ];
    yield 'wildcard array — one item failing' => [
        ['items' => [['name' => 'ab', 'qty' => 2], ['name' => 'toolong', 'qty' => 0]]],
        ['items' => 'required|array|min:1', 'items.*.name' => 'required|string|max:5', 'items.*.qty' => 'required|integer|min:1'],
    ];

    // Non-string rules bypass the memo and must parse live, identically.
    yield 'Rule object bypass — failing' => [
        ['role' => 'guest'],
        ['role' => ['required', Rule::in(['admin', 'editor'])]],
    ];
    yield 'closure rule bypass — failing' => [
        ['token' => 'nope'],
        ['token' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== 'ok') {
                $fail('The :attribute is not ok.');
            }
        }]],
    ];
    yield 'mixed string + Rule object + closure — passing' => [
        ['role' => 'admin', 'flag' => 'ok'],
        [
            'role' => ['required', 'string', Rule::in(['admin', 'editor'])],
            'flag' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== 'ok') {
                    $fail('bad');
                }
            }],
        ],
    ];
}

it('produces byte-identical output to the vanilla validator', function (array $data, array $rules): void {
    [$vanilla, $memoizing] = memoParityPair($data, $rules);

    $vanillaPasses = $vanilla->passes();
    $memoizingPasses = $memoizing->passes();

    expect($memoizingPasses)->toBe($vanillaPasses, 'pass/fail verdict drifted')
        ->and($memoizing->messages()
            ->toArray())
        ->toBe($vanilla->messages()
            ->toArray(), 'message bag drifted')
        ->and($memoizing->failed())
        ->toBe($vanilla->failed(), 'failed-rule map drifted');

    if ($vanillaPasses) {
        expect($memoizing->validated())->toBe($vanilla->validated(), 'validated() payload drifted');
    }
})->with(memoParityScenarios());

it('populates the parse cache for string rules and reuses it across validators', function (): void {
    expect(memoParseCacheCount())->toBe(0);

    [, $first] = memoParityPair(['name' => 'ab'], ['name' => 'required|string|max:5']);
    $first->passes();

    $countAfterFirst = memoParseCacheCount();
    expect($countAfterFirst)->toBeGreaterThan(0);

    // A second, independent validator over the same rule strings must not grow
    // the cache — the parses are already memoized worker-wide.
    [, $second] = memoParityPair(['name' => 'cd'], ['name' => 'required|string|max:5']);
    $second->passes();

    expect(memoParseCacheCount())->toBe($countAfterFirst);
});

it('shares one static parse cache with OptimizedValidator (not redeclared)', function (): void {
    // The memo must live on the base class so OptimizedValidator inherits the
    // same storage — a redeclared static would split the cache in two.
    $declaring = (new ReflectionProperty(OptimizedValidator::class, 'parsedRuleCache'))->getDeclaringClass();

    expect($declaring->getName())->toBe(MemoizingValidator::class);
});

/**
 * Pins the cap-reset at PARSE_CACHE_MAX = 1024, mirroring the FastCheckCompiler
 * cache contract. High rule-string variance (per-tenant `in:` lists, generated
 * regexes) relies on the drop to avoid unbounded growth on long-lived workers.
 */
it('caches up to the cap before resetting', function (): void {
    for ($i = 1; $i <= 1024; ++$i) {
        [, $validator] = memoParityPair(['f' => 'x'], ['f' => 'max:' . $i]);
        $validator->passes();
    }

    // count >= MAX is checked BEFORE insert, so the 1024th distinct parse fills
    // exactly to the cap without tripping the reset.
    expect(memoParseCacheCount())->toBe(1024);
});

it('drops the cache after the cap is exceeded', function (): void {
    for ($i = 1; $i <= 1024; ++$i) {
        [, $validator] = memoParityPair(['f' => 'x'], ['f' => 'max:' . $i]);
        $validator->passes();
    }

    // The 1025th distinct parse trips the pre-insert reset, then inserts one.
    [, $validator] = memoParityPair(['f' => 'x'], ['f' => 'max:1025']);
    $validator->passes();

    expect(memoParseCacheCount())->toBe(1);
});

/**
 * A translator with English and Dutch lines, so a stale message template
 * shows up as a message in the wrong language or of the wrong type.
 */
function memoMessageTranslator(): Translator
{
    $loader = new ArrayLoader();
    $loader->addMessages('en', 'validation', ['required' => 'en: :attribute required', 'min' => ['numeric' => 'en: :attribute at least :min', 'string' => 'en: :attribute at least :min characters']]);
    $loader->addMessages('nl', 'validation', ['required' => 'nl: :attribute verplicht', 'min' => ['numeric' => 'nl: :attribute minstens :min', 'string' => 'nl: :attribute minstens :min tekens']]);

    return new Translator($loader, 'en');
}

/**
 * @param  array<array-key, mixed>  $data
 * @param  array<array-key, mixed>  $rules
 * @param  Closure(BaseValidator): mixed  $between
 */
function assertMessageParityAcrossPasses(array $data, array $rules, Closure $between): void
{
    $nativeTranslator = memoMessageTranslator();
    $memoTranslator = memoMessageTranslator();
    $native = new BaseValidator($nativeTranslator, $data, $rules);
    $memoizing = new MemoizingValidator($memoTranslator, $data, $rules);

    expect($memoizing->passes())->toBe($native->passes())
        ->and($memoizing->errors()->toArray())->toBe($native->errors()->toArray());

    $between($native);
    $between($memoizing);

    expect($memoizing->passes())->toBe($native->passes())
        ->and($memoizing->errors()->toArray())->toBe($native->errors()->toArray());
}

it('looks up the message again after the custom messages change', function (): void {
    assertMessageParityAcrossPasses(
        ['name' => ''],
        ['name' => 'required'],
        static fn (BaseValidator $validator) => $validator->setCustomMessages(['name.required' => 'Name is needed.']),
    );
});

it('looks up the message again after the fallback messages change', function (): void {
    assertMessageParityAcrossPasses(
        ['name' => ''],
        ['name' => 'required'],
        static fn (BaseValidator $validator) => $validator->setFallbackMessages(['required' => 'Fallback: :attribute']),
    );
});

it('looks up the message again after the locale changes', function (): void {
    assertMessageParityAcrossPasses(
        ['name' => '', 'age' => 1],
        ['name' => 'required', 'age' => 'numeric|min:5'],
        static fn (BaseValidator $validator) => $validator->getTranslator()->setLocale('nl'),
    );
});

it('keeps the message of each attribute type apart for one rule', function (): void {
    assertMessageParityAcrossPasses(
        ['age' => 1, 'code' => 'ab', 'count' => '2'],
        ['age' => 'numeric|min:5', 'code' => 'string|min:5', 'count' => 'integer|min:5'],
        static fn (BaseValidator $validator) => $validator->setData(['age' => 'ab', 'code' => 'ab', 'count' => 2]),
    );
});

it('looks up the message again when new rules change the attribute type', function (): void {
    assertMessageParityAcrossPasses(
        ['age' => 'abc'],
        ['age' => 'string|min:5'],
        static fn (BaseValidator $validator) => $validator->setRules(['age' => 'numeric|min:5'])->setData(['age' => 3]),
    );
});

it('matches native when setData changes the data', function (array $rules, array $first, array $second): void {
    $translator = new Translator(new ArrayLoader(), 'en');
    $native = new BaseValidator($translator, $first, $rules);
    $memoizing = new MemoizingValidator($translator, $first, $rules);

    foreach ([$first, $second, $first] as $data) {
        $native->setData($data);
        $memoizing->setData($data);

        expect($memoizing->passes())->toBe($native->passes())
            ->and($memoizing->getRules())->toBe($native->getRules())
            ->and($memoizing->errors()->toArray())->toBe($native->errors()->toArray());

        if ($native->passes()) {
            expect($memoizing->validated())->toBe($native->validated());
        }
    }
})->with([
    'string rules' => [['name' => 'required|string', 'age' => 'nullable|integer|min:1'], ['name' => 'a', 'age' => 3], ['name' => '', 'age' => 0]],
    'array rules' => [['name' => ['required', 'string'], 'tags' => ['array']], ['name' => 'a', 'tags' => []], ['tags' => 'x']],
    'a wildcard key' => [['items' => 'array', 'items.*.id' => 'required|integer'], ['items' => [['id' => 1]]], ['items' => [['id' => 1], ['id' => 'x'], []]]],
    'a rule object' => [['name' => ['required', Rule::in(['a', 'b'])]], ['name' => 'a'], ['name' => 'c']],
    'a rule tuple' => [['name' => ['required', ['in', 'a', 'b']], 'code' => [['required_if', 'name', 'c'], 'nullable']], ['name' => 'a'], ['name' => 'c']],
    'a conditional rule' => [['name' => 'nullable', 'code' => [Rule::when(fn (Fluent $input): bool => $input['name'] === 'x', ['required'])]], ['name' => 'y'], ['name' => 'x']],
]);

it('gives each set of data only the messages of its own custom rules, as native does', function (array $rules): void {
    $translator = new Translator(new ArrayLoader(), 'en');
    $native = new BaseValidator($translator, [], $rules);
    $memoizing = new MemoizingValidator($translator, [], $rules);

    foreach (['a', 'b', 'c', 'd'] as $value) {
        $native->setData(['name' => $value]);
        $memoizing->setData(['name' => $value]);

        expect($memoizing->passes())->toBe($native->passes())
            ->and($memoizing->errors()->toArray())->toBe($native->errors()->toArray())
            ->and($native->errors()->toArray())->toBe(['name' => ["{$value} is wrong."]]);
    }
})->with([
    'a closure' => [['name' => [static fn (string $attribute, string $value, Closure $fail) => $fail("{$value} is wrong.")]]],
    'a rule object' => [['name' => [new class implements ValidationRule {
        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            $fail((is_string($value) ? $value : '') . ' is wrong.');
        }
    }]]],
]);

it('matches native when setRules or sometimes changes the rules between setData calls', function (): void {
    $translator = new Translator(new ArrayLoader(), 'en');
    $data = ['name' => '', 'age' => 'x'];
    $native = new BaseValidator($translator, $data, ['name' => 'required']);
    $memoizing = new MemoizingValidator($translator, $data, ['name' => 'required']);
    $steps = [
        static fn (BaseValidator $validator) => $validator->setData($data),
        static fn (BaseValidator $validator) => $validator->setRules(['age' => 'integer']),
        static fn (BaseValidator $validator) => $validator->setData(['age' => 'y']),
        static fn (BaseValidator $validator) => $validator->sometimes('name', 'required', static fn (): bool => true),
        static fn (BaseValidator $validator) => $validator->setData(['age' => 1]),
    ];

    foreach ($steps as $step) {
        $step($native);
        $step($memoizing);

        expect($memoizing->getRules())->toBe($native->getRules())
            ->and($memoizing->passes())->toBe($native->passes())
            ->and($memoizing->errors()->toArray())->toBe($native->errors()->toArray());
    }
});

it('looks up the message again after the fallback locale changes', function (): void {
    $messages = [];

    foreach ([BaseValidator::class, MemoizingValidator::class] as $class) {
        $translator = memoMessageTranslator();
        $translator->setLocale('de');
        $translator->setFallback('en');
        $validator = new $class($translator, [], ['name' => 'required']);
        $validator->passes();
        $translator->setFallback('nl');
        $validator->setData([]);
        $validator->passes();
        $messages[$class] = $validator->errors()->first('name');
    }

    expect($messages[MemoizingValidator::class])->toBe($messages[BaseValidator::class])->toBe('nl: name verplicht');
});

it('matches native for an escaped-dot attribute whose nested value changes type', function (): void {
    $rules = ['a\.b' => 'max:1'];
    $messages = ['a.b.max' => ['file' => 'File message', 'string' => 'String message']];
    $results = [];

    foreach ([BaseValidator::class, MemoizingValidator::class] as $class) {
        $validator = new $class(memoMessageTranslator(), ['a.b' => 'xx', 'a' => ['b' => 'str']], $rules, $messages);
        $validator->passes();
        $first = $validator->errors()->toArray();
        $validator->setData(['a.b' => 'xx', 'a' => ['b' => UploadedFile::fake()->create('x.txt', 5)]]);
        $validator->passes();
        $results[$class] = [$first, $validator->errors()->toArray()];
    }

    expect($results[MemoizingValidator::class])->toBe($results[BaseValidator::class]);
});

it('explodes unconditional rules as native does', function (array $data, array $rules, bool $expectsLaravel = false): void {
    $translator = new Translator(new ArrayLoader(), 'en');
    $native = new BaseValidator($translator, $data, $rules);
    $exploded = UnconditionalRules::explode($native->getData(), $rules);
    $implicitAttributes = new ReflectionProperty(BaseValidator::class, 'implicitAttributes');

    expect($exploded)->toBe($expectsLaravel ? null : ['rules' => $native->getRules(), 'implicitAttributes' => $implicitAttributes->getValue($native)]);
})->with([
    'array rules with keys' => [['name' => 'x'], ['name' => [2 => 'required', 'b' => 'string'], 'tags' => 'array|max:3']],
    'nested wildcards' => [['items' => [['tags' => ['a', 'b']], ['tags' => []]]], ['items.*.tags.*' => ['string', ['in', 'a', 'b']], 'items.*' => 'array']],
    'repeated rules with tuples and in rules' => [['items' => [['t' => 'a'], ['t' => 'b']]], [
        'items.0.t' => ['bail', ['exclude_unless', 'items.0.k', 'a'], 'string', Rule::in(['a', 'b']), Rule::notIn(['c'])],
        'items.1.t' => ['bail', ['exclude_unless', 'items.1.k', 'a'], 'string', Rule::in(['a', 'b']), Rule::notIn(['c'])],
        'items.2.t' => ['bail', ['exclude_unless', 'items.2.k', 'a'], 'string', Rule::in(['a', 'b']), Rule::notIn(['c'])],
        'items.0.u' => 'nullable|string',
        'items.1.u' => 'nullable|string',
        'items.0.v' => [],
        'items.1.v' => ['required|string'],
    ]],
    'a rule object next to plain rules' => [['name' => 'x'], ['name' => 'string', 'code' => ['required', Rule::unique('users')]]],
    'an escaped dot' => [['a.b' => 'x', 'a' => ['b' => 'y']], ['a\.b' => ['string'], 'a.b' => 'string'], true],
    'a conditional rule' => [['name' => 'x'], ['code' => Rule::when(false, ['required'])], true],
    'a conditional rule in a list' => [['name' => 'x'], ['name' => ['nullable', Rule::when(true, ['string'], ['integer'])]], true],
    'an Arrayable rule' => [['name' => 'x'], ['name' => new class implements Arrayable {
        public function toArray(): array
        {
            return ['required', 'string'];
        }
    }], true],
]);

it('excludes an attribute and the attributes below it, and not an attribute that only shares its prefix, as native does', function (bool $tenthHasName): void {
    $items = array_fill(0, 11, ['skip' => false, 'name' => 'x']);
    $items[1] = ['skip' => true];
    $items[10] = $tenthHasName ? ['skip' => false, 'name' => 'x'] : ['skip' => false];
    $rules = ['items' => 'array', 'items.*' => 'exclude_if:items.*.skip,true|array', 'items.*.name' => 'required|string'];

    [$native, $memoizing] = memoParityPair(['items' => $items], $rules);

    expect($native->fails())->toBe(! $tenthHasName)
        ->and($memoizing->fails())->toBe($native->fails())
        ->and($memoizing->errors()->toArray())->toBe($native->errors()->toArray());

    if ($tenthHasName) {
        expect($native->validated()['items'])->not->toHaveKey(1)
            ->and($memoizing->validated())->toBe($native->validated());
    }
})->with([
    'tenth item fails' => [false],
    'all items pass' => [true],
]);

it('finds the custom message of an attribute as native does', function (array $data, array $rules, array $messages): void {
    $translator = new Translator(new ArrayLoader(), 'en');
    $native = new BaseValidator($translator, $data, $rules, $messages);
    $memoizing = new MemoizingValidator($translator, $data, $rules, $messages);

    expect($native->fails())->toBeTrue()
        ->and($memoizing->errors()->toArray())->toBe($native->errors()->toArray());
})->with([
    'a message for each item' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric'], ['items.0.n.numeric' => 'First.', 'items.1.n.numeric' => 'Second.']],
    'a wildcard message before a message for one item' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric'], ['items.*.n.numeric' => 'Any.', 'items.1.n.numeric' => 'Second.']],
    'a message for one item before a wildcard message' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric'], ['items.1.n.numeric' => 'Second.', 'items.*.n.numeric' => 'Any.']],
    'messages by rule for one attribute' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric|min:5'], ['items.0.n' => ['numeric' => 'By rule.']]],
    'a message for a rule' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric'], ['numeric' => 'Generic.', 'items.0.n.numeric' => 'First.']],
    'a message for an item of a top-level list' => [[['n' => 'x'], ['n' => 'y']], ['*.n' => 'numeric'], ['0.n.numeric' => 'First.']],
    'a message with an integer key' => [['x', 'y'], ['*' => 'numeric'], ['1' => 'Second.']],
]);

it('finds the custom attribute name of an attribute as native does', function (array $data, array $rules, array $attributes): void {
    $translator = new Translator(new ArrayLoader(), 'en');
    $messages = ['numeric' => 'The :attribute is not a number.'];
    $native = new BaseValidator($translator, $data, $rules, $messages, $attributes);
    $memoizing = new MemoizingValidator($translator, $data, $rules, $messages, $attributes);

    expect($native->fails())->toBeTrue()
        ->and($memoizing->errors()->toArray())->toBe($native->errors()->toArray());
})->with([
    'a name for each item' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric'], ['items.0.n' => 'first', 'items.1.n' => 'second']],
    'a name for each item of another field' => [['items' => [['n' => 'x', 'c' => 1], ['n' => 'y', 'c' => 2]]], ['items.*.n' => 'numeric'], ['items.0.c' => 'first', 'items.1.c' => 'second']],
    'a wildcard name before a name for one item' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric'], ['items.*.n' => 'any', 'items.1.n' => 'second']],
    'two wildcard names' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric'], ['*.*.n' => 'first', 'items.*.n' => 'second']],
    'a null name before a wildcard name' => [['items' => [['n' => 'x'], ['n' => 'y']]], ['items.*.n' => 'numeric'], ['items.0.n' => null, 'items.*.n' => 'any']],
    'a name with an integer key' => [['x', 'y'], ['*' => 'numeric'], ['1' => 'second']],
]);
