<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Internal;

use Illuminate\Validation\Rules\In;
use SanderMuller\FluentValidation\Internal\ItemRuleCompiler;

it('analyzeConditionals extracts exclude_unless tuples', function (): void {
    $compiler = new ItemRuleCompiler();

    $result = $compiler->analyzeConditionals([
        'price' => [['exclude_unless', 'type', 'product'], 'required', 'numeric'],
        'title' => 'required|string',
    ]);

    // analyzeConditionals returns a LIST of conditions per field.
    expect($result)->toHaveKey('price')
        ->and($result['price'][0]['action'])->toBe('exclude_unless')
        ->and($result['price'][0]['field'])->toBe('type')
        ->and($result['price'][0]['values'])->toBe(['product'])
        ->and($result)->not->toHaveKey('title');
});

it('analyzeConditionals extracts ALL exclude conditions on a field', function (): void {
    $compiler = new ItemRuleCompiler();

    $result = $compiler->analyzeConditionals([
        'x' => [['exclude_unless', 'type', 'a'], ['exclude_if', 'other', 'z'], 'string'],
    ]);

    expect($result['x'])->toHaveCount(2)
        ->and($result['x'][0]['action'])->toBe('exclude_unless')
        ->and($result['x'][1]['action'])->toBe('exclude_if')
        ->and($result['x'][1]['field'])->toBe('other');
});

it('analyzeConditionals extracts exclude_if with multiple values', function (): void {
    $compiler = new ItemRuleCompiler();

    $result = $compiler->analyzeConditionals([
        'sku' => [['exclude_if', 'type', 'draft', 'template'], 'required'],
    ]);

    expect($result['sku'][0]['action'])->toBe('exclude_if')
        ->and($result['sku'][0]['values'])->toBe(['draft', 'template']);
});

it('analyzeConditionals skips rules that are not arrays or have no conditional tuple', function (): void {
    $compiler = new ItemRuleCompiler();

    expect($compiler->analyzeConditionals(['name' => 'required|string']))->toBeEmpty()
        ->and($compiler->analyzeConditionals(['name' => ['required', 'string']]))->toBeEmpty();
});

it('findCommonDispatchField returns shared field when all conditionals reference it', function (): void {
    $compiler = new ItemRuleCompiler();

    $field = $compiler->findCommonDispatchField([
        'a' => [['action' => 'exclude_unless', 'field' => 'type', 'values' => ['x']]],
        'b' => [['action' => 'exclude_if', 'field' => 'type', 'values' => ['y']]],
    ]);

    expect($field)->toBe('type');
});

it('findCommonDispatchField returns null when fields differ', function (): void {
    $compiler = new ItemRuleCompiler();

    $field = $compiler->findCommonDispatchField([
        'a' => [['action' => 'exclude_unless', 'field' => 'type', 'values' => ['x']]],
        'b' => [['action' => 'exclude_if', 'field' => 'status', 'values' => ['y']]],
    ]);

    expect($field)->toBeNull();
});

it('findCommonDispatchField returns null for empty input', function (): void {
    expect((new ItemRuleCompiler())->findCommonDispatchField([]))->toBeNull();
});

it('reduceRulesForItem strips excluded fields when action matches', function (): void {
    $compiler = new ItemRuleCompiler();
    $conditionals = [
        'price' => [['action' => 'exclude_unless', 'field' => 'type', 'values' => ['product']]],
    ];

    $reduced = $compiler->reduceRulesForItem(
        ['price' => [['exclude_unless', 'type', 'product'], 'required'], 'name' => 'required|string'],
        ['type' => 'draft', 'name' => 'foo'],
        $conditionals,
    );

    expect($reduced)->not->toHaveKey('price')
        ->and($reduced['name'])->toBe('required|string');
});

it('reduceRulesForItem keeps field and strips conditional tuple when active', function (): void {
    $compiler = new ItemRuleCompiler();
    $conditionals = [
        'price' => [['action' => 'exclude_unless', 'field' => 'type', 'values' => ['product']]],
    ];

    $reduced = $compiler->reduceRulesForItem(
        ['price' => [['exclude_unless', 'type', 'product'], 'required', 'numeric']],
        ['type' => 'product'],
        $conditionals,
    );

    expect($reduced['price'])->toBe('required|numeric');
});

it('ruleCacheKey encodes field name + rule content to distinguish items with varying reduced rules', function (): void {
    $compiler = new ItemRuleCompiler();

    // Keys with different string content must produce different cache keys —
    // this is what prevents a cached validator from being reused across
    // items whose conditionals reduced to different rule chains.
    $keyA = $compiler->ruleCacheKey(['a' => 'required', 'b' => 'string']);
    $keyB = $compiler->ruleCacheKey(['a' => 'required|exists:users,id', 'b' => 'string']);
    expect($keyA)->not->toBe($keyB);

    // Identical rules produce identical keys (cache reuse still works).
    expect($compiler->ruleCacheKey(['a' => 'required', 'b' => 'string']))->toBe($keyA);

    expect($compiler->ruleCacheKey([]))->toBeEmpty();
});

it('buildFastChecks separates fast-checkable fields from slow rules', function (): void {
    $compiler = new ItemRuleCompiler();

    [$checks, $slowRules] = $compiler->buildFastChecks([
        'name' => 'required|string',
        'email' => 'required|email',
        'meta' => ['required', new In(['a', 'b'])],
    ]);

    expect($checks)->toHaveCount(2)
        ->and($slowRules)->toHaveKey('meta')
        ->and($slowRules)->not->toHaveKey('name')
        ->and($slowRules)->not->toHaveKey('email');
});

it('fast-checks a nested field whose rule names fields of the item or fields next to it, but not both', function (string $rule, bool $isFast): void {
    [$checks, $slowRules] = (new ItemRuleCompiler())->buildFastChecks(['rows.*.end' => $rule]);

    expect(array_keys($checks))->toBe($isFast ? ['rows.*.end'] : [])
        ->and(array_keys($slowRules))->toBe($isFast ? [] : ['rows.*.end']);
})->with([
    'a field of the item' => ['required|date|after:start', true],
    'a field next to it' => ['required|date|after:rows.*.start', true],
    'a condition on a field next to it' => ['nullable|string|required_if:rows.*.type,a|required_with:rows.*.start', true],
    'its confirmation' => ['required|string|confirmed', true],
    'fields of both' => ['same:kind|different:rows.*.start', false],
    'a condition with a rule that Laravel runs' => ['required_if:rows.*.type,a|uploaded', false],
]);

/**
 * @param  list<array<string, mixed>>  $passing
 * @param  list<array<string, mixed>>  $failing
 */
function assertFastCheck(string $field, string $rule, array $passing, array $failing): void
{
    [$checks, $slowRules] = (new ItemRuleCompiler())->buildFastChecks([$field => $rule]);

    expect(array_keys($checks))->toBe([$field])
        ->and($slowRules)
        ->toBeEmpty()
        ->and(array_map($checks[$field], $passing))->toBe(array_fill(0, \count($passing), true))
        ->and(array_map($checks[$field], $failing))->toBe(array_fill(0, \count($failing), false));
}

it('fast-checks a field with sometimes, which passes when the item does not have it', function (string $field, string $rule, array $passing, array $failing): void {
    /** @var list<array<string, mixed>> $passing */
    /** @var list<array<string, mixed>> $failing */
    assertFastCheck($field, $rule, $passing, $failing);
})->with([
    'a value rule' => ['name', 'sometimes|required|string|max:3', [[], ['name' => 'abc']], [['name' => null], ['name' => ''], ['name' => 'abcd']]],
    'sometimes in another place' => ['name', 'string|sometimes', [[], ['name' => 'a']], [['name' => null]]],
    'a rule that names another field' => ['end', 'sometimes|date|after:start', [[], ['start' => '2024-01-01', 'end' => '2024-01-02']], [['start' => '2024-01-02', 'end' => '2024-01-01']]],
    'no other rule' => ['name', 'sometimes', [[], ['name' => null]], []],
    'a field of a nested item' => ['rows.*.name', 'sometimes|string', [[], ['rows' => [[], ['name' => 'a']]]], [['rows' => [['name' => null]]], ['rows' => ['x']]]],
]);

it('leaves a field with sometimes to Laravel when the check cannot tell whether the item has it', function (string $field, string $rule): void {
    [$checks, $slowRules] = (new ItemRuleCompiler())->buildFastChecks([$field => $rule]);

    expect($checks)
        ->toBeEmpty()
        ->and($slowRules)->toBe([$field => $rule]);
})->with([
    'a nested path' => ['meta.name', 'sometimes|string'],
    'a rule of a nested item that names another field' => ['rows.*.end', 'sometimes|date|after:rows.*.start'],
    'a rule that Laravel runs' => ['file', 'sometimes|uploaded'],
]);

it('leaves a list of plain values to Laravel only when its rule has no fast check', function (string $field, string $rule, bool $isFast): void {
    [$checks, $slowRules] = (new ItemRuleCompiler())->buildFastChecks([$field => $rule]);

    expect(array_keys($checks))->toBe($isFast ? [$field] : [])
        ->and(array_keys($slowRules))->toBe($isFast ? [] : [$field]);
})->with([
    'a list' => ['tags.*', 'required|string', true],
    'with sometimes' => ['tags.*', 'sometimes|string', true],
    'a list below another field' => ['meta.tags.*', 'string', true],
    'a rule without a fast check' => ['tags.*', 'exists:tags,name', false],
    'a list in a nested item' => ['rows.*.tags.*', 'string', false],
    'an escaped dot' => ['a\\.b.*', 'string', false],
]);
