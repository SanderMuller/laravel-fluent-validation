<?php declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\RuleSet;

/**
 * A client chooses the keys of a list. Laravel stores a dot or an asterisk in
 * a key as a placeholder, and reads the `\.` in `items.a\.price` as an escaped
 * dot. The rules below such a key must still run.
 *
 * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> plain rules and the same rules as FluentRule objects
 */
function unusualKeyRules(): array
{
    return [
        'field of an item' => [
            ['items' => 'array', 'items.*.price' => 'required|integer'],
            ['items' => FluentRule::array(), 'items.*.price' => FluentRule::integer()->required()],
        ],
        'each()' => [
            ['items' => 'array', 'items.*.price' => 'required|integer'],
            ['items' => FluentRule::array()->each(['price' => FluentRule::integer()->required()])],
        ],
        'field with a dot in children()' => [
            ['items.*.detail' => 'array', 'items.*.detail.net\.price' => 'integer'],
            ['items.*.detail' => FluentRule::array()->children(['net\.price' => FluentRule::integer()])],
        ],
        'nested list' => [
            ['items' => 'array', 'items.*.lines' => 'array', 'items.*.lines.*.price' => 'required|integer'],
            ['items' => FluentRule::array(), 'items.*.lines' => FluentRule::array(), 'items.*.lines.*.price' => FluentRule::integer()->required()],
        ],
        'rule that reads another field' => [
            ['items' => 'array', 'items.*.type' => 'string', 'items.*.price' => 'different:items.*.type'],
            ['items' => FluentRule::array(), 'items.*.type' => FluentRule::string(), 'items.*.price' => FluentRule::field()->different('items.*.type')],
        ],
        'conditional exclude' => [
            ['items' => 'array', 'items.*.type' => 'string', 'items.*.price' => 'exclude_unless:items.*.type,paid|required|integer'],
            ['items' => FluentRule::array(), 'items.*.type' => FluentRule::string(), 'items.*.price' => FluentRule::integer()->excludeUnless('items.*.type', 'paid')->required()],
        ],
        'distinct' => [
            ['items' => 'array', 'items.*.price' => 'integer|distinct'],
            ['items' => FluentRule::array(), 'items.*.price' => FluentRule::integer()->distinct()],
        ],
    ];
}

/**
 * @param  Closure(): mixed  $validate
 * @return list<string>|string the names of the fields with an error, or 'passes'
 */
function unusualKeyOutcome(Closure $validate): array|string
{
    try {
        $validate();
    } catch (ValidationException $validationException) {
        $fields = array_map(strval(...), $validationException->validator->errors()->keys());
        sort($fields);

        return $fields;
    }

    return 'passes';
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return list<string>|string
 */
function unusualKeyOutcomeOf(string $entryPoint, array $rules, array $data): array|string
{
    return unusualKeyOutcome(match ($entryPoint) {
        'RuleSet::validate()' => static fn (): array => RuleSet::from($rules)->validate($data),
        'prepare()' => static fn (): array => Validator::make($data, RuleSet::from($rules)->prepare($data)->rules)->validate(),
        'expandWildcards()' => static fn (): array => Validator::make($data, RuleSet::compile(RuleSet::from($rules)->expandWildcards($data)))->validate(),
        'form request' => static fn () => createFormRequest($rules, $data)->validateResolved(),
        'FluentValidator' => static fn (): array => (new class ($data, $rules) extends FluentValidator {})->validate(),
        default => static fn (): array => Validator::make($data, $rules)->validate(),
    });
}

it('runs the rules below an unusual data key as Laravel does', function (string $case, string $entryPoint, string $key): void {
    [$rules, $fluentRules] = unusualKeyRules()[$case];

    $items = [
        'invalid price' => ['price' => 'paid', 'type' => 'paid', 'detail' => ['net.price' => 'bad'], 'lines' => [$key => ['price' => 'bad']]],
        'missing price' => ['type' => 'paid', 'lines' => [$key => []]],
        'excluded price' => ['price' => 'bad', 'type' => 'free', 'lines' => []],
        'valid price' => ['price' => 1, 'type' => 'paid', 'detail' => ['net.price' => 1], 'lines' => [$key => ['price' => 1]]],
    ];

    foreach ($items as $name => $item) {
        $data = ['items' => [$key => $item, 'plain' => ['price' => 2, 'type' => 'paid', 'lines' => [['price' => 2]]]]];
        $expected = unusualKeyOutcomeOf('Laravel', $rules, $data);

        // Laravel excludes a field below such a key only since 12.77 and 13.47.
        if ($case === 'conditional exclude' && $name === 'excluded price' && $expected !== 'passes') {
            continue;
        }

        expect(unusualKeyOutcomeOf($entryPoint, $fluentRules, $data))->toBe($expected, $name);

        if ($name === 'invalid price') {
            expect($expected)->not->toBe('passes');
        }
    }
})->with(array_keys(unusualKeyRules()))->with([
    'RuleSet::validate()',
    'prepare()',
    'expandWildcards()',
    'form request',
    'FluentValidator',
    "Laravel's validator",
])->with([
    'dot' => ['a.b'],
    'asterisk' => ['c*d'],
    'only an asterisk' => ['*'],
    'trailing backslash' => ['a\\'],
    'two trailing backslashes' => ['a\\\\'],
    'backslash before a dot' => ['a\\.b'],
]);

it('checks both fields when a data key with a dot and a nested field have the same name', function (string $entryPoint, array $items): void {
    /** @var array<string, mixed> $items */
    $rules = ['items.*' => FluentRule::field(), 'items.*.price' => FluentRule::integer(), 'items.*.b.price' => FluentRule::integer()->max(5)];

    expect(unusualKeyOutcomeOf($entryPoint, $rules, ['items' => $items]))->toBe(['items.a.b.price']);
})->with([
    'prepare()',
    'form request',
    'FluentValidator',
    "Laravel's validator",
])->with([
    'invalid below the key with a dot' => [['a.b' => ['price' => 'bad'], 'a' => ['b' => ['price' => 1]]]],
    'invalid in the nested field' => [['a.b' => ['price' => 9], 'a' => ['b' => ['price' => 9]]]],
]);

it('keeps the label and the message of a field below an unusual data key', function (string $key): void {
    $rules = ['items.*.price' => FluentRule::integer('Price')->required()->max(5, message: ':attribute is too high')];

    expect(Validator::make(['items' => [$key => []]], $rules)->errors()->toArray())->toBe(["items.{$key}.price" => ['The Price field is required.']])
        ->and(Validator::make(['items' => [$key => ['price' => 6]]], $rules)->errors()->toArray())->toBe(["items.{$key}.price" => ['Price is too high']]);
})->with(['a.b', 'c*d', 'a\\']);

it('finds the unusual keys of new data when a validator is used again', function (): void {
    $validator = Validator::make(['items' => ['a' => ['price' => 1]]], ['items.*.price' => FluentRule::integer()]);

    expect($validator->passes())->toBeTrue()
        ->and($validator->setData(['items' => ['a.b' => ['price' => 'bad']]])->passes())->toBeFalse()
        ->and($validator->setData(['items' => ['a.b' => ['price' => 1]]])->passes())->toBeTrue();
});

it('gives the result of Laravel for a rule key that starts with a wildcard and has a second one', function (string $entryPoint, array $data): void {
    /** @var array<string, mixed> $data */
    $rules = ['items.*.name' => 'string', '*.lines.*.price' => 'required|integer'];

    expect(unusualKeyOutcomeOf($entryPoint, $rules, $data))->toBe(unusualKeyOutcomeOf('Laravel', $rules, $data));
})->with(['RuleSet::validate()', 'prepare()', 'form request', 'FluentValidator'])->with([
    'invalid field' => [['order' => ['lines' => [['price' => 1], ['price' => 'bad']]]]],
    'missing field' => [['order' => ['lines' => [[]]]]],
    'valid field' => [['order' => ['lines' => [['price' => 1, 'other' => 2]]]]],
    'invalid field below a key with a dot' => [['order' => ['lines' => ['a.b' => ['price' => 'bad']]]]],
    'invalid field in the other list' => [['items' => [['name' => 1]], 'order' => ['lines' => [['price' => 1]]]]],
]);
