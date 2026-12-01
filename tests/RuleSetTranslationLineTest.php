<?php declare(strict_types=1);

use Illuminate\Support\Facades\Lang;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// RuleSet validates a wildcard item with a validator of the item. Laravel
// looks up the translation lines of a field by its full path, such as
// `addresses.0.postcode`, so RuleSet must too.
// =========================================================================

/**
 * @return array<string, array<string, mixed>>
 */
function translationLineRuleVariants(): array
{
    return [
        'flat rules' => ['addresses' => 'array', 'addresses.*.postcode' => 'required_if:addresses.*.flag,admin|string', 'addresses.*.flag' => 'string'],
        'each()' => ['addresses' => FluentRule::array()->each([
            'postcode' => FluentRule::field()->requiredIf('addresses.*.flag', 'admin')->rule('string'),
            'flag' => FluentRule::string(),
        ])],
    ];
}

it('uses the translation lines of an item field as Laravel does', function (array $lines): void {
    Lang::addLines(['validation.required_if' => ':attribute is needed when :other is :value.', 'validation.string' => ':attribute must be text.'] + $lines, 'en');
    $data = ['addresses' => [['flag' => 'admin'], ['flag' => 'admin', 'postcode' => 5]]];
    $native = validator($data, translationLineRuleVariants()['flat rules'])->errors()->toArray();

    foreach (translationLineRuleVariants() as $rules) {
        expect(RuleSet::from($rules)->check($data)->errors()->toArray())->toBe($native);
    }
})->with([
    'custom line for the bare field name' => [['validation.custom.postcode.required_if' => 'Bare line', 'validation.custom.postcode.string' => 'Bare string line']],
    'custom line for the wildcard path' => [['validation.custom.addresses.*.postcode.required_if' => 'Wildcard line', 'validation.custom.addresses.*.postcode.string' => 'Wildcard string line']],
    'custom line for one item' => [['validation.custom.addresses.1.postcode.string' => 'Item 1 line']],
    'custom line with a leading wildcard' => [['validation.custom.*.postcode.string' => 'Leading wildcard line']],
    'attribute name for the bare field name' => [['validation.attributes.postcode' => 'Bare postcode', 'validation.attributes.flag' => 'Bare flag']],
    'attribute name for the wildcard path' => [['validation.attributes.addresses.*.postcode' => 'Postcode', 'validation.attributes.addresses.*.flag' => 'Flag']],
    'attribute name for one item' => [['validation.attributes.addresses.1.postcode' => 'Second postcode']],
]);

it('uses the attribute name of a top-level field that a bare name in an item rule names', function (): void {
    Lang::addLines(['validation.required_without' => ':attribute is needed without :values.', 'validation.attributes.mode' => 'Top mode'], 'en');
    $data = ['items' => [['f' => null]]];
    $rules = ['items' => FluentRule::array()->each(['f' => FluentRule::string()->requiredWithout('mode')])];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())
        ->toBe(validator($data, ['items' => 'array', 'items.*.f' => 'required_without:mode|string'])->errors()->toArray())
        ->toBe(['items.0.f' => ['items.0.f is needed without Top mode.']]);
});

it('uses the custom line of each item for a failure in many items', function (): void {
    Lang::addLines(['validation.string' => ':attribute must be text.', 'validation.custom.tags.2.string' => 'The third tag must be text.'], 'en');
    $data = ['tags' => [1, 2, 3, 4]];
    $rules = ['tags' => FluentRule::array()->each(FluentRule::string())];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())
        ->toBe(validator($data, ['tags' => 'array', 'tags.*' => 'string'])->errors()->toArray());
});

it('uses the custom line of an item with a string key', function (): void {
    Lang::addLines(['validation.required' => ':attribute is required.', 'validation.custom.items.b.name.required' => 'Item b needs a name.'], 'en');
    $data = ['items' => ['a' => ['x' => 1], 'b' => ['x' => 1]]];
    $rules = ['items' => 'array', 'items.*.name' => 'required'];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())
        ->toBe(validator($data, $rules)->errors()->toArray());
});
