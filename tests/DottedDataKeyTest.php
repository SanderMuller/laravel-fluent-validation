<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\Contracts\FluentRuleContract;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Validated;
use SanderMuller\FluentValidation\WildcardExpander;

/**
 * A data key that contains a dot, such as `2.5`, is one key. Laravel keeps it
 * one key when it expands a wildcard; every entry point must do the same.
 *
 * @return array<string, array{0: array<string, string>, 1: array<string, mixed>}>
 */
function dottedDataKeyCases(): array
{
    return [
        'nested key, invalid value' => [['groups' => 'array', 'groups.*.options' => 'array', 'groups.*.options.*' => 'in:0,1'], ['groups' => [7 => ['options' => ['2.5' => '9', '3' => '0']]]]],
        'nested key, valid value' => [['groups' => 'array', 'groups.*.options' => 'array', 'groups.*.options.*' => 'in:0,1'], ['groups' => [7 => ['options' => ['2.5' => '1', '3' => '0']]]]],
        'outer key, invalid value' => [['groups' => 'array', 'groups.*.options' => 'array', 'groups.*.options.*' => 'in:0,1'], ['groups' => ['x.y' => ['options' => ['1' => '9']]]]],
        'dependent rule under an outer key' => [['rows' => 'array', 'rows.*.size' => 'same:rows.*.copy', 'rows.*.copy' => 'integer'], ['rows' => ['a.b' => ['size' => 1, 'copy' => 1], 'c' => ['size' => 1, 'copy' => 2]]]],
        'exclude rule under an outer key' => [['rows' => 'array', 'rows.*.flag' => 'string', 'rows.*.id' => 'exclude_unless:rows.*.flag,yes|integer'], ['rows' => ['a.b' => ['flag' => 'yes', 'id' => 'bad'], 'c' => ['flag' => 'no', 'id' => 'bad']]]],
        // Laravel does not resolve the dependent field under a dotted key, so it keeps the rule.
        'exclude rule under an outer key, condition not met' => [['rows' => 'array', 'rows.*.flag' => 'string', 'rows.*.id' => 'exclude_unless:rows.*.flag,yes|integer'], ['rows' => ['x.y' => ['flag' => 'no', 'id' => 'bad'], 'z' => ['flag' => 'no', 'id' => 'bad']]]],
        // Laravel excludes an attribute under such a key only since 12.77 and 13.47.
        'exclude rule with a top-level field, under an outer key' => [['rows' => 'array', 'rows.*.id' => 'exclude_unless:kind,b|integer'], ['kind' => 'a', 'rows' => ['a.b' => ['id' => 'bad'], 'c' => ['id' => 'bad']]]],
        'exclude rule with a top-level field, on the value of the key' => [['rows' => 'array', 'rows.*' => 'exclude_unless:kind,b|array'], ['kind' => 'a', 'rows' => ['a.b' => ['id' => 'x'], 'c' => ['id' => 'y']]]],
        'exclude rule with a top-level field, under a key with an asterisk' => [['rows' => 'array', 'rows.*.id' => 'exclude_unless:kind,b|integer'], ['kind' => 'a', 'rows' => ['c*d' => ['id' => 'bad']]]],
        'exclude rule with an item field, under a key with an asterisk' => [['rows' => 'array', 'rows.*.flag' => 'integer', 'rows.*.id' => 'exclude_if:rows.*.flag,1|integer'], ['rows' => ['c*d' => ['flag' => 1, 'id' => 'bad']]]],
        'exclude rule on a field with an escaped dot' => [['a\\.b' => 'exclude_if:kind,a|integer'], ['kind' => 'a', 'a.b' => 'bad']],
        'exclude rule on a field with an escaped dot, after its excluded parent' => [['o' => 'exclude_if:kind,a|array', 'o.a\\.b' => 'exclude_if:kind,a|integer'], ['kind' => 'a', 'o' => ['a.b' => 'bad']]],
        'exclude rule on a field with an escaped dot, before its excluded parent' => [['o.a\\.b' => 'exclude_if:kind,a|integer', 'o' => 'exclude_if:kind,a|array'], ['kind' => 'a', 'o' => ['a.b' => 'bad']]],
        'exclude rule on a field with an escaped dot, next to a wildcard rule' => [['a\\.b' => 'exclude_if:kind,a|string', 'rows.*' => 'integer'], ['kind' => 'a', 'a.b' => 'x', 'rows' => [1]]],
        'exclude rule on a nested field, next to a key with the same name' => [['o.x' => 'exclude_if:kind,a|string', 'rows.*' => 'integer'], ['kind' => 'a', 'o.x' => 'v', 'o' => ['x' => 'w'], 'rows' => [1]]],
        'exclude rule on a nested field, next to a nested key with the same name' => [['p.o.x' => 'exclude_if:kind,a|string', 'rows.*' => 'integer'], ['kind' => 'a', 'p' => ['o.x' => 'v', 'o' => ['x' => 'w']], 'rows' => [1]]],
        'exclude rule with an escaped dot in its condition' => [['c\\.d' => 'string', 'id' => 'exclude_unless:c\\.d,yes|integer'], ['c.d' => 'yes', 'id' => 'bad']],
        'exclude rule with an escaped dot in its condition, under a wildcard' => [['rows.*.id' => 'exclude_unless:c\\.d,yes|integer'], ['c.d' => 'yes', 'rows' => [['id' => 'bad'], ['id' => 1]]]],
        'dependent rule under a key with a comma' => [['rows' => 'array', 'rows.*.id' => 'same:rows.*.copy', 'rows.*.copy' => 'integer'], ['rows' => ['a.b,c' => ['id' => 1, 'copy' => 1]]]],
        'dependent rule under a key with a pipe' => [['rows' => 'array', 'rows.*.id' => 'same:rows.*.copy', 'rows.*.copy' => 'integer'], ['rows' => ['a.b|c' => ['id' => 1, 'copy' => 1]]]],
        'dotted key in a list item' => [['items' => 'array', 'items.*.first\.name' => 'required|string'], ['items' => [['first.name' => 'x']]]],
        'optional dotted key in a list item, invalid value' => [['items.*.first\\.name' => 'nullable|boolean'], ['items' => [['first.name' => 'x'], ['first.name' => true]]]],
        'item rule that names a top-level field with an escaped dot' => [['items.*.b' => 'required_with:x\\.y'], ['x.y' => 1, 'items' => [['a' => 1], ['b' => 1]]]],
        'item rule that names an item field with an escaped dot' => [['items.*.b' => 'required_with:items.*.x\\.y'], ['items' => [['x.y' => 1], ['b' => 1]]]],
        'key with an asterisk, valid value' => [['items' => 'array', 'items.*.name' => 'required|string'], ['items' => ['c*d' => ['name' => 'x']]]],
        'key with an asterisk, invalid value' => [['items' => 'array', 'items.*.name' => 'required|string'], ['items' => ['c*d' => ['name' => '']]]],
        'key with an asterisk, wildcard at the end' => [['items' => 'array', 'items.*' => 'integer'], ['items' => ['c*d' => 'x', 'e' => 1]]],
        'key with an asterisk next to a plain key' => [['items' => 'array', 'items.*.name' => 'string'], ['items' => ['c*d' => ['name' => 'x'], 'e' => ['name' => 'y']]]],
        'dependent rule under a key with an asterisk' => [['items' => 'array', 'items.*.id' => 'same:items.*.copy'], ['items' => ['c*d' => ['id' => 1, 'copy' => 2]]]],
        'key with a dot and an asterisk' => [['items' => 'array', 'items.*.name' => 'required'], ['items' => ['a.b*c' => ['name' => '']]]],
        'distinct across keys' => [['groups' => 'array', 'groups.*.options' => 'array', 'groups.*.options.*' => 'distinct'], ['groups' => [7 => ['options' => ['2.5' => 'a', '3' => 'a', '4' => 'b']]]]],
        'escaped dot in a list name, invalid item' => [['it\\.ems.*' => 'string'], ['it.ems' => ['a', 1]]],
        'escaped dot in a list name, valid items' => [['it\\.ems.*' => 'string'], ['it.ems' => ['a', 'b']]],
        'escaped dot in a list name, invalid field' => [['it\\.ems.*.a' => 'required|string'], ['it.ems' => [['a' => 1], []]]],
        'escaped dot in a list name, valid field' => [['it\\.ems.*.a' => 'required|string'], ['it.ems' => [['a' => 'x', 'b' => 1]]]],
        'escaped dot in a nested list name' => [['o.it\\.ems.*' => 'integer'], ['o' => ['it.ems' => ['x', 1]]]],
        'escaped dot in a list name with a rule on the list' => [['it\\.ems' => 'array|max:1', 'it\\.ems.*' => 'integer'], ['it.ems' => ['x', 2]]],
        'escaped dot in a list name, same' => [['it\\.ems.*.a' => 'same:it\\.ems.*.b'], ['it.ems' => [['a' => 1, 'b' => 2], ['a' => 3, 'b' => 3]]]],
        'escaped dot in a list name, required_with' => [['it\\.ems.*.a' => 'required_with:it\\.ems.*.b'], ['it.ems' => [['b' => 2], ['a' => 3]]]],
        'escaped dot in a list name, required_if' => [['it\\.ems.*.a' => 'required_if:it\\.ems.*.b,yes'], ['it.ems' => [['b' => 'yes'], ['b' => 'no']]]],
        'escaped dot in a list name, exclude_if' => [['it\\.ems.*.a' => 'exclude_if:it\\.ems.*.b,yes|integer', 'it\\.ems.*.b' => 'string'], ['it.ems' => [['a' => 'x', 'b' => 'yes'], ['a' => 'x', 'b' => 'no']]]],
        'escaped dot in a list name, exclude_if, valid' => [['it\\.ems.*.a' => 'exclude_if:it\\.ems.*.b,yes|integer', 'it\\.ems.*.b' => 'string'], ['it.ems' => [['a' => 'x', 'b' => 'yes'], ['a' => 1, 'b' => 'no']]]],
        'escaped dot in a list name, distinct' => [['it\\.ems.*' => 'distinct'], ['it.ems' => ['a', 'a', 'b']]],
        'escaped dot in a list name, second wildcard' => [['it\\.ems.*.tags.*' => 'integer'], ['it.ems' => [['tags' => ['x', 1]]]]],
        'escaped dot in a list name, second wildcard, valid' => [['it\\.ems.*.tags.*' => 'integer'], ['it.ems' => [['tags' => [2, 1]], ['tags' => []]]]],
        'escaped dot in a list name, required field missing' => [['it\\.ems.*.a' => 'required'], ['it.ems' => [[], ['a' => 1]]]],
        'escaped dots in a list name and a field' => [['a\\.b.*.c\\.d' => 'integer'], ['a.b' => [['c.d' => 'x'], ['c.d' => 1]]]],
        'escaped dots in a list name and a field, valid' => [['a\\.b.*.c\\.d' => 'integer', 'z' => 'nullable'], ['z' => 1, 'a.b' => [['c.d' => 2, 'e' => 1]]]],
        'escaped dot in a nested list name, required field' => [['o.it\\.ems.*.a' => 'required|integer'], ['o' => ['it.ems' => [['a' => 1], ['a' => 'x'], []]]]],
        'escaped dot in a list name next to a plain list' => [['items.*' => 'integer', 'it\\.ems.*' => 'integer'], ['items' => [1, 'x'], 'it.ems' => ['y', 2]]],
        'key that ends in a backslash, invalid value' => [['items.*' => 'array', 'items.*.w' => 'integer'], ['items' => ['a\\' => ['w' => 'bad']]]],
        'key that ends in a backslash, valid value' => [['items' => 'array', 'items.*.w' => 'integer'], ['items' => ['a\\' => ['w' => 1], 'b' => ['w' => 2]]]],
        'key that ends in a backslash, prohibited field' => [['items.*' => 'array', 'items.*.admin' => 'prohibited'], ['items' => ['a\\' => ['admin' => 1]]]],
        'key that ends in a backslash, required field missing' => [['items.*.w' => 'required'], ['items' => ['a\\' => ['v' => 1]]]],
        'key that ends in a backslash, same' => [['items.*.v' => 'same:items.*.w'], ['items' => ['a\\' => ['v' => 1, 'w' => 2]]]],
        'key that ends in a backslash, distinct' => [['items.*' => 'array', 'items.*.w' => 'integer|distinct'], ['items' => ['a\\' => ['w' => 'bad'], 'b' => ['w' => 'bad']]]],
        'key that ends in a backslash, two wildcards in a row' => [['items' => 'array', 'items.*.*' => 'integer'], ['items' => ['a\\' => ['w' => 'bad']]]],
        'key that ends in a backslash, excluded field' => [['items' => 'array', 'items.*.v' => 'exclude'], ['items' => ['a\\' => ['v' => 1, 'w' => 2]]]],
        'key that ends in a backslash, excluded field next to a valid one' => [['items.*.v' => 'exclude', 'items.*.w' => 'integer'], ['items' => ['a\\' => ['v' => 1, 'w' => 2]]]],
        'key that ends in a backslash, exclude_if with a top-level field' => [['items' => 'array', 'items.*.v' => 'exclude_if:flag,1'], ['flag' => 1, 'items' => ['c\\' => ['v' => 1, 'w' => 2]]]],
        'key that ends in a backslash, exclude_unless with a top-level field' => [['items.*' => 'array', 'items.*.v' => 'exclude_unless:flag,2'], ['flag' => 1, 'items' => ['c\\' => ['v' => 1, 'w' => 2]]]],
        'key that ends in a backslash, exclude_if next to two wildcards in a row' => [['items.*.v' => 'exclude_if:flag,1', 'items.*.*' => 'array'], ['flag' => 1, 'items' => ['c\\' => ['v' => 1]]]],
        'key that ends in a backslash, exclude_if below a key with a dot' => [['items.*.*' => 'exclude_if:flag,1', 'items.*' => 'required'], ['flag' => 1, 'items' => ['p.q' => ['p\\' => 1]]]],
        'key that ends in a backslash, next to a key with a dot' => [['items' => 'array', 'items.*.w' => 'integer'], ['items' => ['a\\' => ['w' => 'bad'], 'a.w' => ['w' => 5]]]],
        'key that ends in a backslash, wildcard at the end' => [['items' => 'array', 'items.*' => 'integer'], ['items' => ['a\\' => 'bad', 'b' => 1]]],
        'key that ends in two backslashes, below a second wildcard' => [['items.*.tags' => 'array', 'items.*.tags.*.w' => 'integer'], ['items' => [['tags' => ['a\\\\' => ['w' => 'bad']]]]]],
        'key that ends in a backslash, below an escaped list name' => [['it\\.ems.*.w' => 'integer', 'it\\.ems.*' => 'array'], ['it.ems' => ['a\\' => ['w' => 'bad']]]],
        'escaped dot in a list name, gt' => [['it\\.ems.*.a' => 'gt:it\\.ems.*.b'], ['it.ems' => [['a' => 1, 'b' => 2], ['a' => 3, 'b' => 1]]]],
    ];
}

/**
 * The errors and, when there are none, the validated data.
 *
 * @param  Closure(): (ValidatorContract|Validated)  $makeValidator
 * @return array{0: list<string>, 1: array<array-key, mixed>|null}
 */
function dottedDataKeyResult(Closure $makeValidator): array
{
    $validator = $makeValidator();
    $errors = $validator->errors()->keys();
    sort($errors);

    return [$errors, $errors === [] ? $makeValidator()->validated() : null];
}

it('expands a wildcard over a key that contains a dot as one escaped key', function (): void {
    expect(WildcardExpander::expand('groups.*.options.*', ['groups' => ['x.y' => ['options' => ['2.5' => '1']]]]))
        ->toBe(['groups.x\.y.options.2\.5']);
});

it('expands one wildcard over a key that contains a dot as one escaped key', function (): void {
    expect(WildcardExpander::expand('rows.*.size', ['rows' => ['a.b' => [], 3 => 'x']]))
        ->toBe(['rows.a\.b.size', 'rows.3.size']);
});

it('validates data keys that contain a dot as native does', function (string $case, string $entryPoint): void {
    [$rules, $data] = dottedDataKeyCases()[$case];

    $expected = dottedDataKeyResult(static fn () => Validator::make($data, $rules));

    $actual = match ($entryPoint) {
        'prepare' => dottedDataKeyResult(static function () use ($rules, $data) {
            $prepared = RuleSet::from($rules)->prepare($data);

            return Validator::make($data, $prepared->rules, $prepared->messages, $prepared->attributes);
        }),
        'FluentValidator' => dottedDataKeyResult(static fn () => new class ($data, $rules) extends FluentValidator {}),
        'check' => dottedDataKeyResult(static fn () => RuleSet::from($rules)->check($data)),
        'check with full expansion' => dottedDataKeyResult(static fn () => RuleSet::from($rules)->dropUnknownFields()->check($data)),
        default => throw new LogicException($entryPoint),
    };

    expect($actual)->toEqual($expected);
})->with(function (): Generator {
    foreach (array_keys(dottedDataKeyCases()) as $case) {
        foreach (['prepare', 'FluentValidator', 'check', 'check with full expansion'] as $entryPoint) {
            // distinct needs the implicit attributes, which Validator::make() does not receive (see docs/11-ruleset.md).
            if (! str_contains($case, 'distinct') || $entryPoint !== 'prepare') {
                yield "{$case} / {$entryPoint}" => [$case, $entryPoint];
            }
        }
    }
});

it('validates data keys that contain a dot in a form request as native does', function (string $case): void {
    [$rules, $data] = dottedDataKeyCases()[$case];

    $request = new class extends FormRequest {
        use HasFluentRules;

        /** @var array<string, string> */
        public static array $fluentRules = [];

        /** @return array<string, string> */
        public function rules(): array
        {
            return self::$fluentRules;
        }
    };
    $request::$fluentRules = $rules;
    $request = $request::createFrom(Request::create('/import', 'POST', $data));
    $request->setContainer(app())->setRedirector(resolve(Redirector::class));

    try {
        $request->validateResolved();
        $actual = [[], $request->validated()];
    } catch (ValidationException $validationException) {
        $errors = array_keys($validationException->errors());
        sort($errors);
        $actual = [$errors, null];
    }

    expect($actual)->toEqual(dottedDataKeyResult(static fn () => Validator::make($data, $rules)));
})->with(array_keys(dottedDataKeyCases()));

it('names an item field with an escaped dot by its full path in RuleSet messages', function (): void {
    $rules = ['items.*.first\\.name' => 'required'];
    $data = ['items' => [['id' => 1]]];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())
        ->toBe(validator($data, $rules)->errors()->toArray())
        ->toBe(['items.0.first.name' => ['The items.0.first.name field is required.']]);
});

it('uses the fluent label and message for a key that contains a dot or an asterisk', function (string $entryPoint, string $key): void {
    $rules = ['rows' => FluentRule::array()->each(FluentRule::integer(label: 'row value')->message('Give :attribute as a number.'))];
    $data = ['rows' => [$key => 'bad']];

    $errors = match ($entryPoint) {
        'prepare' => (static function () use ($rules, $data) {
            $prepared = RuleSet::from($rules)->prepare($data);

            return Validator::make($data, $prepared->rules, $prepared->messages, $prepared->attributes)->errors();
        })(),
        'FluentValidator' => (new class ($data, $rules) extends FluentValidator {})->errors(),
        'check' => RuleSet::from($rules)->check($data)->errors(),
        'check with full expansion' => RuleSet::from($rules)->dropUnknownFields()->check($data)->errors(),
        default => throw new LogicException($entryPoint),
    };

    // The same rules on a key without a dot give the messages to expect.
    $expected = RuleSet::from($rules)->check(['rows' => ['ab' => 'bad']])->errors()->get('rows.ab');

    expect($errors->toArray())->toBe(["rows.{$key}" => $expected]);
})->with(['prepare', 'FluentValidator', 'check', 'check with full expansion'])->with(['a.b', 'c*d']);

it('uses the fluent label and message for a field below a key that ends in a backslash', function (string $entryPoint): void {
    $rules = ['rows' => FluentRule::array()->each(['w' => FluentRule::string(label: 'row value')->message('Give :attribute as text.')])];
    $data = ['rows' => ['a\\' => ['w' => 5]]];

    $errors = match ($entryPoint) {
        'prepare' => (static function () use ($rules, $data) {
            $prepared = RuleSet::from($rules)->prepare($data);

            return Validator::make($data, $prepared->rules, $prepared->messages, $prepared->attributes)->errors();
        })(),
        'expandWildcards' => Validator::make($data, RuleSet::compile(RuleSet::from($rules)->expandWildcards($data)), ['string' => 'Give row value as text.'])->errors(),
        'FluentValidator' => (new class ($data, $rules) extends FluentValidator {})->errors(),
        'check' => RuleSet::from($rules)->check($data)->errors(),
        'check with full expansion' => RuleSet::from($rules)->dropUnknownFields()->check($data)->errors(),
        default => throw new LogicException($entryPoint),
    };

    expect($errors->toArray())->toBe(['rows.a\\.w' => ['Give row value as text.']]);
})->with(['prepare', 'expandWildcards', 'FluentValidator', 'check', 'check with full expansion']);

it("validates the fields below a key that ends in a backslash with a fluent rule in Laravel's validator", function (string $key, array $fluentRules, array $rules, bool $passes): void {
    /** @var array<string, mixed> $fluentRules */
    /** @var array<string, mixed> $rules */
    $data = ['items' => [$key => ['a.b' => 'xy', 'w' => 'xy', 'v' => 'xy']]];

    $validator = Validator::make($data, $fluentRules);
    $native = Validator::make($data, $rules);

    expect($native->passes())->toBe($passes)
        ->and($validator->passes())->toBe($passes)
        ->and($validator->errors()->toArray())->toBe($native->errors()->toArray());
})->with(['a\\', '\\', 'a\\\\', 'a.b\\', 'a*\\'])->with([
    'each()' => [['items' => FluentRule::array()->each(['w' => FluentRule::string()->min(3)])], ['items' => 'array', 'items.*.w' => 'string|min:3'], false],
    'each(), valid' => [['items' => FluentRule::array()->each(['w' => FluentRule::string()->min(2)])], ['items' => 'array', 'items.*.w' => 'string|min:2'], true],
    'a wildcard key' => [['items.*.w' => FluentRule::string()->min(3)], ['items.*.w' => 'string|min:3'], false],
    'same()' => [['items.*.w' => FluentRule::string()->same('items.*.v')], ['items.*.w' => 'string|same:items.*.v'], true],
    'children()' => [
        ['items.*' => FluentRule::array()->children(['a\\.b' => FluentRule::string()->min(3), 'w' => FluentRule::string()->min(3)])],
        ['items.*' => 'array', 'items.*.a\\.b' => 'string|min:3', 'items.*.w' => 'string|min:3'],
        false,
    ],
    'children(), valid' => [
        ['items.*' => FluentRule::array()->children(['a\\.b' => FluentRule::string()->required()])],
        ['items.*' => 'array', 'items.*.a\\.b' => 'required|string'],
        true,
    ],
]);

it("compares with a field of the same item in Laravel's validator, whatever the data key holds", function (string $key, Closure $fluentRule, string $rule, array $item, bool $passes): void {
    $data = ['items' => [$key => $item]];

    $validator = Validator::make($data, ['items.*.a' => $fluentRule()]);
    $native = Validator::make($data, ['items.*.a' => $rule]);

    expect($native->passes())->toBe($passes)
        ->and($validator->errors()->toArray())->toBe($native->errors()->toArray());
})->with(['a', 'c*d', '*', 'a.b', 'a\\', 'a.b*c'])->with([
    'different()' => [fn (): FluentRuleContract => FluentRule::string()->different('items.*.b'), 'string|different:items.*.b', ['a' => 'x', 'b' => 'x'], false],
    'different(), valid' => [fn (): FluentRuleContract => FluentRule::string()->different('items.*.b'), 'string|different:items.*.b', ['a' => 'x', 'b' => 'y'], true],
    'different(), equal arrays whose keys hold a dot and an asterisk' => [fn (): FluentRuleContract => FluentRule::field()->different('items.*.b'), 'different:items.*.b', ['a' => ['x.y' => ['p*q' => 1]], 'b' => ['x.y' => ['p*q' => 1]]], false],
    'same(), equal arrays whose keys hold a dot and an asterisk' => [fn (): FluentRuleContract => FluentRule::field()->same('items.*.b'), 'same:items.*.b', ['a' => ['x.y' => ['p*q' => 1]], 'b' => ['x.y' => ['p*q' => 1]]], true],
    'same() on null' => [fn (): FluentRuleContract => FluentRule::field()->same('items.*.b'), 'same:items.*.b', ['a' => null, 'b' => 'x'], false],
    'after()' => [fn (): FluentRuleContract => FluentRule::date()->after('items.*.b'), 'date|after:items.*.b', ['a' => '2024-01-01', 'b' => '2025-01-01'], false],
    'after(), valid' => [fn (): FluentRuleContract => FluentRule::date()->after('items.*.b'), 'date|after:items.*.b', ['a' => '2025-01-01', 'b' => '2024-01-01'], true],
]);

it("runs the rule of a wildcard inside a segment in Laravel's validator, whatever the data key holds", function (string $key, string $ruleKey, array $item, bool $passes): void {
    $data = ['items' => [$key => $item]];

    $validator = Validator::make($data, [$ruleKey => FluentRule::string()]);
    $native = Validator::make($data, [$ruleKey => ['string']]);

    expect($native->passes())->toBe($passes)
        ->and($validator->errors()->toArray())->toBe($native->errors()->toArray());
})->with(['a', 'c*d', 'a.b', 'a.b.c', 'a.b*c'])->with([
    'text after the last wildcard' => ['items.*.*_id', ['x_id' => 5], false],
    'text after the last wildcard, valid' => ['items.*.*_id', ['x_id' => 'x'], true],
    'text after the last wildcard, field with a dot' => ['items.*.*_id', ['x.y_id' => 5], false],
    'text around the last wildcard' => ['items.*.x*_id', ['x_y_id' => 5], false],
    'text before the last wildcard' => ['items.*.id_*', ['id_x' => 5], false],
    'escaped dot after the last wildcard' => ['items.*.*_x\\.id', ['w_x.id' => 5], false],
    'field below the last wildcard' => ['items.*.*_row.id', ['x_row' => ['id' => 5]], false],
]);

it("validates each of two data keys that give the same attribute name in Laravel's validator", function (string $ruleKey, array $first, array $second, Closure $fluentRule, string $rule, bool $reversed): void {
    $items = ['a' => $first, 'a.b' => $second];
    $data = ['items' => $reversed ? array_reverse($items) : $items];

    $validator = Validator::make($data, [$ruleKey => $fluentRule()]);
    $native = Validator::make($data, [$ruleKey => $rule]);

    expect($native->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe($native->errors()->keys());
})->with([
    'field in one of them' => ['items.*.*.id', ['b.x' => ['z' => 1]], ['x' => ['id' => 5]], fn (): FluentRuleContract => FluentRule::string(), 'string'],
    'field in one of them, wildcard inside a segment' => ['items.*.*_row.id', ['b.x_row' => ['z' => 1]], ['x_row' => ['id' => 5]], fn (): FluentRuleContract => FluentRule::string(), 'string'],
    'required field missing in one of them' => ['items.*.*.id', ['b.x' => ['z' => 1]], ['x' => ['id' => 'ok']], fn (): FluentRuleContract => FluentRule::string()->required(), 'required|string'],
    'one valid value' => ['items.*.*.id', ['b.x' => ['id' => 'ok']], ['x' => ['id' => 5]], fn (): FluentRuleContract => FluentRule::string(), 'string'],
    'one valid array whose keys hold a dot' => ['items.*.*', ['b.x' => ['p.q' => ['r.s' => 1]]], ['x' => ['p.q' => 1, 't' => 2]], fn (): FluentRuleContract => FluentRule::array()->max(1), 'array|max:1'],
    'missing in one of them and null in the other' => ['items.*.*.id', ['b.x' => ['z' => '1']], ['x' => ['id' => null, 'z' => '0']], fn (): FluentRuleContract => FluentRule::field()->requiredIf('items.*.*.z', '1'), 'required_if:items.*.*.z,1'],
    'same value, different field to compare with' => ['items.*.*.id', ['b.x' => ['id' => 1, 'z' => 1]], ['x' => ['id' => 1, 'z' => 2]], fn (): FluentRuleContract => FluentRule::field()->same('items.*.*.z'), 'same:items.*.*.z'],
    'null in one of them' => ['items.*.*.id', ['b.x' => ['z' => 1]], ['x' => ['id' => null]], fn (): FluentRuleContract => FluentRule::string(), 'string'],
])->with(['in order' => false, 'reversed' => true]);

it("validates each of two data keys that give the same attribute name, however Laravel's validator gets the rule", function (Closure $makeValidator, bool $reversed): void {
    $items = ['a' => ['b.x' => ['id' => 'ok']], 'a.b' => ['x' => ['id' => 5]]];
    $data = ['items' => $reversed ? array_reverse($items) : $items];

    foreach (['string', FluentRule::string()] as $rule) {
        $validator = $makeValidator($data, $rule);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->keys())->toBe(['items.a.b.x.id']);
    }
})->with([
    'sometimes()' => fn (array $data, FluentRuleContract|string $rule): ValidatorContract => Validator::make($data, ['items' => ['array']])->sometimes('items.*.*.id', [$rule], static fn (): bool => true),
    'Rule::forEach()' => fn (array $data, FluentRuleContract|string $rule): ValidatorContract => Validator::make($data, ['items.*.*.id' => Rule::forEach(static fn (): array => [$rule])]),
    'Rule::when()' => fn (array $data, FluentRuleContract|string $rule): ValidatorContract => Validator::make($data, ['items.*.*.id' => Rule::when(true, [$rule])]),
    'new data after a run' => function (array $data, FluentRuleContract|string $rule): ValidatorContract {
        $validator = Validator::make(['items' => ['q' => ['r' => ['id' => 'ok']]]], ['items.*.*.id' => $rule]);
        $validator->passes();

        return $validator->setData($data);
    },
])->with(['in order' => false, 'reversed' => true]);

it('reads the right field when a second validator gets the parsed rules of the first', function (): void {
    $data = ['a.b' => 'ok', 'a' => ['b' => 5]];
    $first = Validator::make($data, ['a\\.b' => FluentRule::string()]);

    expect($first->passes())->toBeTrue()
        ->and(Validator::make($data, ['a.b' => array_values($first->getRules())[0]])->errors()->keys())->toBe(['a.b']);
});

it("validates two wildcards inside a segment in Laravel's validator, next to a nested field with the same name", function (): void {
    $data = ['items' => ['a.b' => ['x1-2' => 5], 'a' => ['b' => ['x1-2' => 'ok']]]];

    $validator = Validator::make($data, ['items.*.x*-*' => FluentRule::string()]);
    $native = Validator::make($data, ['items.*.x*-*' => ['string']]);

    expect($native->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe($native->errors()->keys());
});

it("requires a missing field below a wildcard in Laravel's validator when the data key holds a dot", function (): void {
    $data = ['items' => ['a.b' => ['x' => ['z' => '1']]]];

    $validator = Validator::make($data, ['items.*.*.id' => FluentRule::field()->requiredIf('items.*.*.z', '1')]);
    $native = Validator::make($data, ['items.*.*.id' => ['required_if:items.*.*.z,1']]);

    expect($native->fails())->toBeTrue()
        ->and($validator->errors()->toArray())->toBe($native->errors()->toArray());
});

it('keeps the label of a nested field when a literal dotted field decodes to the same name', function (string $entryPoint): void {
    $rules = ['rows' => FluentRule::array()->children([
        'a' => FluentRule::array()->children(['b' => FluentRule::integer(label: 'nested value')]),
        'a\\.b' => FluentRule::integer(label: 'literal value'),
    ])];
    $data = ['rows' => ['a' => ['b' => 'bad'], 'a.b' => 5]];

    $errors = $entryPoint === 'prepare'
        ? (static function () use ($rules, $data) {
            $prepared = RuleSet::from($rules)->prepare($data);

            return Validator::make($data, $prepared->rules, $prepared->messages, $prepared->attributes)->errors();
        })()
        : RuleSet::from($rules)->check($data)->errors();

    expect($errors->first('rows.a.b'))->toContain('nested value');
})->with(['prepare', 'check']);

it('does not give the label of a literal dotted field to a nested field without a label', function (string $entryPoint): void {
    $rules = ['rows' => 'array', 'rows.a.b' => 'integer', 'rows.a\\.b' => FluentRule::integer(label: 'literal only')];
    $data = ['rows' => ['a' => ['b' => 'bad'], 'a.b' => 5]];

    $errors = $entryPoint === 'prepare'
        ? (static function () use ($rules, $data) {
            $prepared = RuleSet::from($rules)->prepare($data);

            return Validator::make($data, $prepared->rules, $prepared->messages, $prepared->attributes)->errors();
        })()
        : RuleSet::from($rules)->check($data)->errors();

    expect($errors->first('rows.a.b'))->toBe(Validator::make($data, ['rows.a.b' => ['integer']])->errors()->first('rows.a.b'));
})->with(['prepare', 'check']);

it('validates a key with an asterisk before any validator sets the placeholder hash', function (): void {
    Illuminate\Validation\Validator::flushState();

    $data = ['items' => ['c*d' => ['name' => '']]];

    $prepared = RuleSet::from(['items.*.name' => 'required|string'])->prepare($data);

    expect(Validator::make($data, $prepared->rules)->errors()->keys())->toBe(['items.c*d.name']);
});

it('names a field below a data key with a dot or an asterisk in a message as Laravel does', function (array $rules, array $data): void {
    /** @var array<string, mixed> $rules */
    /** @var array<string, mixed> $data */
    expect(RuleSet::from($rules)->check($data)->errors()->toArray())
        ->toBe(Validator::make($data, $rules)->errors()->toArray())
        ->not->toBeEmpty();
})->with([
    'a field below a second wildcard' => [['items.*.tags.*.w' => 'required'], ['items' => [['tags' => ['x.y' => ['v' => 1]]]]]],
    'a key with an asterisk' => [['items.*.tags.*.w' => 'required'], ['items' => [['tags' => ['a*b' => ['v' => 1]]]]]],
    'the order of the errors' => [['items.*.tags.*.w' => 'integer', 'items.*.tags.*' => 'array'], ['items' => [['tags' => ['x.y' => ['w' => 'bad'], 'z' => 'bad']], ['tags' => ['q' => ['w' => 'bad']]]]]],
    'a third wildcard' => [['items.*.a.*.b.*.w' => 'integer'], ['items' => [['a' => [['b' => ['x.y' => ['w' => 'bad']]]]]]]],
    'a wildcard below a nested field' => [['items.*.meta.tags.*' => 'integer'], ['items' => [['meta' => ['tags' => ['x.y' => 'bad', 'z' => 'bad']]]]]],
]);

it('runs a closure rule once for each value when a nested data key holds a dot', function (): void {
    $fields = [];
    $rules = ['items.*.tags.*.w' => ['string', function (string $attribute, mixed $value, Closure $fail) use (&$fields): void {
        $fields[] = $attribute;

        if ($value === 'bad') {
            $fail('The :attribute is bad.');
        }
    }]];
    $data = ['items' => [['tags' => ['x.y' => ['w' => 'bad'], 'z' => ['w' => 'good']]], ['tags' => [['w' => 'bad']]]]];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())->toBe([
        'items.0.tags.x.y.w' => ['The items.0.tags.x.y.w is bad.'],
        'items.1.tags.0.w' => ['The items.1.tags.0.w is bad.'],
    ])->and($fields)->toBe(['items.0.tags.x.y.w', 'items.0.tags.z.w', 'items.1.tags.0.w']);
});
