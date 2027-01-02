<?php declare(strict_types=1);

use SanderMuller\FluentValidation\Internal\ItemRuleCompiler;

// =========================================================================
// `filled`, `present` and `missing` tell an absent field from a null, and
// `array:a,b` limits the keys.
// =========================================================================

it('validates a presence rule like Laravel', function (string $rule, array $item): void {
    $data = ['items' => [$item, ['a' => 'ok']]];
    $passes = validator($data, ['items.*.v' => $rule])->passes();

    assertEntryPointParity(['items.*.v' => $rule, 'items.*.a' => 'string'], $data, $passes);

    $check = (new ItemRuleCompiler())->buildFastChecks(['v' => $rule])[0]['v'] ?? null;

    if ($check instanceof Closure && $check($item)) {
        expect(validator($item, ['v' => $rule])->passes())->toBeTrue();
    }
})->with([
    'filled', 'filled|string', 'nullable|filled|string', 'string|filled|max:2', 'sometimes|filled|integer', 'filled|required', 'filled|same:a',
    'present', 'present|string', 'present|nullable|string', 'present|array', 'present|filled', 'sometimes|present|string',
    'missing', 'missing|string', 'missing|required', 'missing|accepted',
    'array:a,b', 'nullable|array:a,b|max:1', 'required|array:a,0', 'filled|array:"a,b",c', 'array:a|array:b',
])->with([
    'absent' => [[]], 'null' => [['v' => null]], 'an empty string' => [['v' => '']], 'a blank string' => [['v' => ' ']], 'a string' => [['v' => 'ok', 'a' => 'ok']], 'a long string' => [['v' => 'long']],
    'an integer' => [['v' => 5]], 'true' => [['v' => true]], 'an empty list' => [['v' => []]], 'a list' => [['v' => ['x']]], 'an allowed key' => [['v' => ['a' => 1]]], 'two keys' => [['v' => ['a' => 1, 'b' => 2]]],
    'another key' => [['v' => ['c' => 1]]], 'a key with a comma' => [['v' => ['a,b' => 1]]],
]);

it('has a fast check for a presence rule', function (string $rule): void {
    expect((new ItemRuleCompiler())->buildFastChecks(['v' => $rule])[1])
        ->toBeEmpty();
})->with(['filled', 'filled|string', 'present', 'present|nullable|string', 'missing', 'sometimes|filled|integer', 'array:a,b', 'required|array:a|min:1']);

it('leaves a presence rule to Laravel next to a rule that runs on an absent field', function (string $rule): void {
    expect((new ItemRuleCompiler())->buildFastChecks(['v' => $rule])[0])
        ->toBeEmpty();
})->with(['filled|required', 'missing|accepted', 'present|filled', 'filled|prohibited']);
