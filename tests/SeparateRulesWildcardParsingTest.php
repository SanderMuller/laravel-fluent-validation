<?php declare(strict_types=1);

use SanderMuller\FluentValidation\RuleSet;

// RuleSet splits the rules by the list that holds the items.

// --- Valid shapes: validate, and match native Laravel ------------------------

it('validates nested wildcard fields (addresses.*.postcode) like native Laravel', function (): void {
    $data = ['addresses' => [['postcode' => '']]];
    $rules = 'required|string|min:5';

    $fluent = RuleSet::from(['addresses.*.postcode' => $rules])->check($data)->errors()->toArray();

    expect($fluent)->toHaveKey('addresses.0.postcode')
        ->and(validator($data, ['addresses.*.postcode' => $rules])->fails())->toBeTrue();
});

it('validates scalar-each (items.*) like native Laravel', function (): void {
    $data = ['items' => ['']];
    $rules = 'required|string|min:5';

    $fluent = RuleSet::from(['items.*' => $rules])->check($data)->fails();

    expect($fluent)->toBeTrue()
        ->and($fluent)->toBe(validator($data, ['items.*' => $rules])->fails());
});

it('does not throw on wildcard keys', function (): void {
    expect(fn () => RuleSet::from(['items.*.name' => 'string'])->check(['items' => [['name' => 'x']]]))
        ->not->toThrow(InvalidArgumentException::class)
        ->and(fn () => RuleSet::from(['items.*' => 'string'])->check(['items' => ['x']]))
        ->not->toThrow(InvalidArgumentException::class);
});

// --- A wildcard in a name, before any list ------------------------------------
// Laravel applies such a rule to no field, so an exception shows the mistake.

it('throws for a wildcard in a name before any list', function (string $key, string $hint): void {
    expect(validator(['foo_a' => 'x', 'meta' => ['foo_a' => 'x']], [$key => 'integer'])->passes())->toBeTrue()
        ->and(fn () => RuleSet::from([$key => 'integer'])->check([]))->toThrow(InvalidArgumentException::class, $hint);
})->with([
    'a list without its dot' => ['items*', "Did you mean 'items.*'?"],
    'a part of a name' => ['foo_*', 'Malformed wildcard rule key'],
    'a part of a nested name' => ['meta.foo_*', 'Malformed wildcard rule key'],
]);
