<?php declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Laravel puts the wildcard keys of an attribute into each parameter of a
// dependent rule with vsprintf(). That also changes a value: `a*` becomes
// `a0`, `50%%` becomes `50%`, and `50%` throws a ValueError.
// =========================================================================

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 * @return array<string, Closure(): mixed>
 */
function wildcardParameterEntryPoints(array $rules, array $data): array
{
    return [
        'Laravel' => static fn (): array => validator($data, $rules)->validate(),
        'RuleSet' => static fn (): array => RuleSet::from($rules)->validate($data),
        'RuleSet that stops on the first failure' => static fn (): array => RuleSet::from($rules)->stopOnFirstFailure()->validate($data),
        'form request' => static fn () => createFormRequest($rules, $data)->validateResolved(),
        'form request on the full path' => static fn () => createFullPathFormRequest($rules, $data)->validateResolved(),
        'FluentValidator' => static fn (): array => (new class ($data, $rules) extends FluentValidator {})->validate(),
    ];
}

it('replaces an asterisk in a value with the key of the item', function (string $key, string|array $rule, bool $passes): void {
    $data = ['plan' => 'a1', 'items' => [
        ['kind' => 'a0', 'code' => 'x', 'subs' => [['type' => 'a0b0', 'code' => 'x'], ['type' => 'a*b*', 'code' => 'x']]],
        ['kind' => 'a*', 'code' => 'x', 'subs' => []],
        ['kind' => 'b', 'code' => null, 'subs' => []],
    ]];

    assertEntryPointParity(['items' => 'array', $key => $rule], $data, $passes);
})->with([
    'prohibited_if' => ['items.*.code', 'prohibited_if:items.*.kind,a*', false],
    'prohibited_unless' => ['items.*.code', 'prohibited_unless:items.*.kind,a*', false],
    'required_unless' => ['items.*.code', 'nullable|required_unless:items.*.kind,a*', false],
    'required_if on a missing field' => ['items.*.absent', 'required_if:items.*.kind,a*', false],
    'missing_if' => ['items.*.code', 'missing_if:items.*.kind,a*', false],
    'accepted_if' => ['items.*.code', 'accepted_if:items.*.kind,a*', false],
    'exclude_if' => ['items.*.code', 'exclude_if:items.*.kind,a*', true],
    'exclude_unless' => ['items.*.code', 'exclude_unless:items.*.kind,a*', true],
    'exclude_unless before another rule' => ['items.*.code', 'exclude_unless:items.*.kind,a*|integer', false],
    'required_if before an exclude rule' => ['items.*.code', 'nullable|required_if:items.*.kind,a*|exclude_unless:items.*.kind,a*', true],
    'a second value' => ['items.*.code', 'prohibited_if:items.*.kind,z,a*', false],
    'a quoted value' => ['items.*.code', 'prohibited_if:items.*.kind,"a*"', false],
    'a rule list' => ['items.*.code', ['nullable', 'prohibited_if:items.*.kind,a*'], false],
    'a tuple' => ['items.*.code', [['prohibited_if', 'items.*.kind', 'a*']], false],
    'a condition on a top-level field' => ['items.*.code', 'prohibited_if:plan,a*', false],
    'a rule on the item' => ['items.*', 'prohibited_if:items.*.kind,a*', false],
    'a rule on a nested field' => ['items.*.subs.*.code', 'prohibited_if:items.*.subs.*.type,a*b*', false],
    'an exclude rule on a nested field' => ['items.*.subs.*.code', 'exclude_if:items.*.subs.*.type,a*b*', true],
    'a rule on a nested field with a field of the outer item' => ['items.*.subs.*.code', 'prohibited_if:items.*.kind,a*', false],
]);

it('reads two percent signs in a value as one', function (string $rule, bool $passes): void {
    $data = ['items' => [['kind' => '50%', 'code' => 'x'], ['kind' => '50%%', 'code' => 'x']]];

    assertEntryPointParity(['items' => 'array', 'items.*.code' => $rule], $data, $passes);
})->with([
    'prohibited_if' => ['prohibited_if:items.*.kind,50%%', false],
    'exclude_if' => ['exclude_if:items.*.kind,50%%', true],
    'exclude_unless' => ['exclude_unless:items.*.kind,50%%', true],
]);

it('throws as Laravel does for a percent sign in a parameter of a rule on an item field', function (array $rules, string $message): void {
    $rules = stringKeyed($rules);
    $data = ['plan' => 'a', '50%' => 'a', 'items' => [['kind' => '50%', '50%' => 'a', 'code' => 'x', 'subs' => [['type' => 'b', 'code' => 'x']]]]];

    expect(wildcardParameterEntryPoints($rules, $data))->each->toThrow(ValueError::class, $message);
})->with([
    'required_if' => [['items.*.code' => 'required_if:items.*.kind,50%'], 'Missing format specifier at end of string'],
    'required_unless with a string rule' => [['items.*.code' => 'string|required_unless:items.*.kind,50%'], 'Missing format specifier at end of string'],
    'exclude_if' => [['items.*.code' => 'exclude_if:items.*.kind,50%'], 'Missing format specifier at end of string'],
    'exclude_unless' => [['items.*.code' => 'exclude_unless:items.*.kind,50%|string'], 'Missing format specifier at end of string'],
    'required_if before an exclude rule' => [['items.*.code' => 'required_if:items.*.kind,50%|exclude_unless:items.*.kind,a,50%%'], 'Missing format specifier at end of string'],
    'a value that does not match' => [['items.*.code' => 'prohibited_if:items.*.kind,a,50%'], 'Missing format specifier at end of string'],
    'a tuple' => [['items.*.code' => [['prohibited_if', 'items.*.kind', '50%']]], 'Missing format specifier at end of string'],
    'a letter that is no format' => [['items.*.code' => 'prohibited_if:items.*.kind,50%y'], 'Unknown format specifier "y"'],
    'an asterisk too many' => [['items.*.code' => 'prohibited_if:items.*.kind,a*b*'], 'must contain 2 items, 1 given'],
    'a condition on a top-level field' => [['items.*.code' => 'prohibited_if:plan,50%'], 'Missing format specifier at end of string'],
    'a rule on the item' => [['items.*' => 'prohibited_if:items.*.kind,50%'], 'Missing format specifier at end of string'],
    'a rule on a nested field' => [['items.*.subs.*.code' => 'prohibited_if:items.*.subs.*.type,50%'], 'Missing format specifier at end of string'],
    'a missing field' => [['items.*.absent' => 'required_if:items.*.kind,50%'], 'Missing format specifier at end of string'],
    'the name of an item field' => [['items.*.code' => 'same:items.*.50%'], 'must contain 2 items, 1 given'],
    'the name of an item field with a rule' => [['items.*.code' => 'required_with:items.*.50%', 'items.*.50%' => 'string'], 'must contain 2 items, 1 given'],
    'the name of a top-level field' => [['items.*.code' => 'same:50%'], 'Missing format specifier at end of string'],
    'a fluent rule' => [['items.*.code' => FluentRule::string()->requiredIf('items.*.kind', '50%')], 'Missing format specifier at end of string'],
    'a unique rule' => [['items.*.code' => 'unique:codes,code,50%'], 'Missing format specifier at end of string'],
    'a unique rule object' => [['items.*.code' => ['string', Rule::unique('codes', 'code')->where('kind', '50%')]], 'Missing format specifier at end of string'],
    'a unique rule object without a list' => [['items.*.code' => Rule::unique('codes', 'code')->where('kind', '50%')], 'Missing format specifier at end of string'],
]);

it('keeps an asterisk and a percent sign that Laravel does not read', function (array $rules, bool $passes): void {
    $data = ['plan' => '50%', 'code' => 'x', 'items' => [['kind' => '50%', 'code' => 'a*'], ['kind' => 'b', 'code' => '50%']]];

    assertEntryPointParity(['items' => 'array', ...stringKeyed($rules)], $data, $passes);
})->with([
    'a condition of a top-level field' => [['code' => 'prohibited_if:plan,50%', 'items.*.code' => 'string'], false],
    'an exclude rule of a top-level field' => [['code' => 'exclude_if:plan,50%', 'items.*.code' => 'string'], true],
    'the values of an in rule' => [['items.*.code' => 'in:a*,50%'], true],
    'the values of a not_in rule' => [['items.*.code' => 'not_in:a*,60%'], false],
    'a rule after a failed rule with bail' => [['items.*.code' => 'bail|integer|required_if:items.*.kind,60%'], false],
    'a key of one item' => [['items.0.code' => 'prohibited_if:items.0.kind,50%'], false],
]);

it('formats the parameters of a unique rule on an item field', function (string $rule): void {
    Schema::create('codes', static function (Blueprint $table): void {
        $table->id();
        $table->string('code');
        $table->string('kind');
    });
    DB::table('codes')->insert([['code' => 'x', 'kind' => 'a0'], ['code' => 'y', 'kind' => 'a*'], ['code' => 'z', 'kind' => '50%']]);

    assertEntryPointParity(
        ['items' => 'array', 'items.*.code' => ['string', $rule]],
        ['items' => [['code' => 'x'], ['code' => 'y'], ['code' => 'z']]],
        passes: false,
    );
})->with([
    'an asterisk in a where value' => ['unique:codes,code,NULL,id,kind,a*'],
    'two percent signs in a where value' => ['unique:codes,code,NULL,id,kind,50%%'],
    'an asterisk in an exists rule, which Laravel keeps' => ['exists:codes,code,kind,a*'],
]);

it('formats the parameters in prepared rules, for a validator without wildcard patterns', function (string $rule, string $prepared): void {
    $data = ['items' => [['kind' => 'a'], ['kind' => 'b']]];

    expect(RuleSet::from(['items.*.code' => $rule])->prepare($data)->rules['items.1.code'])->toBe($prepared);
})->with([
    'two percent signs' => ['prohibited_if:items.*.kind,50%%', 'prohibited_if:items.1.kind,50%'],
    'two percent signs without an asterisk' => ['prohibited_if:plan,50%%', 'prohibited_if:plan,50%'],
    'an asterisk and two percent signs' => ['prohibited_if:items.*.kind,a*%%', 'prohibited_if:items.1.kind,a1%'],
    'a percent sign that Laravel throws for when it runs the rule' => ['prohibited_if:items.*.kind,50%', 'prohibited_if:items.1.kind,50%'],
    'a rule that is not a dependent rule' => ['in:a*,50%%', 'in:a*,50%%'],
]);

it('prepares the same rule for a field of an item next to other items as for that item alone', function (Closure $rule, array $prepared): void {
    $ruleSet = RuleSet::from(['items.*.code' => $rule()]);
    $items = array_fill_keys([0, 'a,b', 'a"b', 'a|b', 'a%s', "\0001\0", 'a\\b', 7], ['kind' => 'a', 'code' => 'x']);
    $attributes = [];
    $alone = [];

    foreach ($items as $key => $item) {
        $attributes["items.{$key}.code"] = true;
        $alone += $ruleSet->prepare(['items' => [$key => $item]])->rules;
    }

    $rules = $ruleSet->prepare(['items' => $items])->rules;

    expect(array_keys($rules))->toBe(array_keys($attributes))
        ->and($rules)->toEqual($alone)
        ->and($rules['items.7.code'])->toEqual($prepared[0])
        ->and($rules['items.a,b.code'])->toEqual($prepared[1]);
})->with([
    'a string' => [
        static fn (): string => 'string|required_if:items.*.kind,a*|regex:/^a*$/',
        ['string|required_if:items.7.kind,a7|regex:/^a*$/', 'string|required_if:"items.a,b.kind","aa,b"|regex:/^a*$/'],
    ],
    'a percent sign' => [
        static fn (): string => 'required_if:items.*.kind,50%%',
        ['required_if:items.7.kind,50%', 'required_if:"items.a,b.kind",50%'],
    ],
    'a format with a width' => [
        static fn (): string => 'required_if:plan,%05s',
        ['required_if:plan,00007', 'required_if:plan,"00a,b"'],
    ],
    'a rule list with a tuple' => [
        static fn (): array => ['string', ['exclude_unless', 'items.*.kind', 1, null, 'a*'], 'same:items.*.code'],
        [['string', ['exclude_unless', 'items.7.kind', 1, null, 'a7'], 'same:items.7.code'], ['string', ['exclude_unless', 'items.a,b.kind', 1, null, 'aa,b'], 'same:"items.a,b.code"']],
    ],
    'a rule list with a rule object' => [
        static fn (): array => [Rule::in(['a*', 'b']), 'different:items.*.kind'],
        [[Rule::in(['a*', 'b']), 'different:items.7.kind'], [Rule::in(['a*', 'b']), 'different:"items.a,b.kind"']],
    ],
    'a rule list without a wildcard' => [
        static fn (): array => ['string', Rule::in(['a*', 'b'])],
        [['string', Rule::in(['a*', 'b'])], ['string', Rule::in(['a*', 'b'])]],
    ],
]);

it('prepares the rule of a nested field with the keys of both lists', function (): void {
    $items = array_fill(0, 2, ['kind' => 'a', 'subs' => array_fill(0, 3, ['code' => 'x'])]);
    $rules = RuleSet::from(['items.*.subs.*.code' => ['required_if:items.*.kind,a', ['exclude_if', 'items.*.subs.*.type', 'a*b*']]])->prepare(['items' => $items])->rules;

    expect($rules)->toHaveCount(6)
        ->and($rules['items.1.subs.2.code'])->toBe(['required_if:items.1.kind,a', ['exclude_if', 'items.1.subs.2.type', 'a1b2']]);
});

it('prepares the rules of two keys that name one item', function (): void {
    $items = array_fill(0, 6, ['kind' => 'a', 'code' => 'x']);
    $rules = RuleSet::from(['items.2.code' => 'same:items.*.kind', 'items.*.code' => 'required_if:items.*.kind,a'])->prepare(['items' => $items])->rules;

    expect($rules['items.1.code'])->toBe('required_if:items.1.kind,a')
        ->and($rules['items.2.code'])->toBe(['same:items.2.kind', 'required_if:items.2.kind,a'])
        ->and($rules['items.5.code'])->toBe('required_if:items.5.kind,a');
});

it('throws as Laravel does for a fluent rule in a plain validator', function (): void {
    $data = ['50%' => 'b', 'items' => [['code' => 'a']]];

    expect(static fn (): array => validator($data, ['items.*.code' => 'different:50%'])->validate())->toThrow(ValueError::class, 'Missing format specifier at end of string')
        ->and(static fn (): array => validator($data, ['items.*.code' => FluentRule::string()->different('50%')])->validate())->toThrow(ValueError::class, 'Missing format specifier at end of string');
});
