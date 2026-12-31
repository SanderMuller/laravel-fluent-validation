<?php declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Internal\ItemRuleCompiler;
use SanderMuller\FluentValidation\Internal\TopLevelValidation;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Fields without a wildcard pass on their fast checks: also with a rule
// list, a nested key or a conditional rule. The result is Laravel's.
// =========================================================================

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 */
function passesOnFastChecks(array $rules, array $data): bool
{
    return TopLevelValidation::fastValidated(new ItemRuleCompiler(), $data, RuleSet::compile($rules))[0] !== null;
}

it('passes a valid form on its fast checks', function (array $rules, array $data): void {
    [$rules, $data] = [stringKeyed($rules), stringKeyed($data)];

    expect(passesOnFastChecks($rules, $data))->toBeTrue();

    assertEntryPointParity($rules, $data, passes: true);
})->with([
    'rule lists' => [['name' => ['required', 'string', 'max:9'], 'role' => ['required', Rule::in(['a', 'b'])], 'age' => ['nullable', 'integer']], ['name' => 'Ann', 'role' => 'a', 'extra' => 1]],
    'nested fields' => [['address' => 'required|array', 'address.city' => 'required|string', 'address.geo.lat' => 'nullable|numeric'], ['address' => ['zip' => '1', 'city' => 'A', 'geo' => ['lng' => 1, 'lat' => 2]]]],
    'nested fields without the parent' => [['address.city' => 'string', 'name' => 'string'], ['name' => 'Ann', 'address' => ['city' => 'A', 'zip' => '1']]],
    'nested field that is absent' => [['address.city' => 'nullable|string', 'name' => 'string'], ['name' => 'Ann']],
    'inactive condition' => [['type' => 'required|string', 'vat' => 'nullable|string|required_if:type,company'], ['type' => 'person']],
    'active condition' => [['type' => 'required|string', 'vat' => 'nullable|string|required_if:type,company'], ['type' => 'company', 'vat' => 'NL1']],
    'presence condition' => [['company' => 'nullable|string', 'vat' => 'nullable|string|required_with:company'], ['company' => 'ACME', 'vat' => 'NL1']],
    'prohibited condition' => [['type' => 'required|string', 'vat' => 'prohibited_unless:type,company|string'], ['type' => 'company', 'vat' => 'NL1']],
]);

it('leaves a form to Laravel that it cannot decide', function (array $rules, array $data): void {
    [$rules, $data] = [stringKeyed($rules), stringKeyed($data)];

    expect(passesOnFastChecks($rules, $data))->toBeFalse();

    assertColumnParity($rules, $data);
})->with([
    'escaped dot' => [['a\.b' => 'string'], ['a.b' => 'x']],
    'condition on a nested field' => [['a.b' => 'string', 'c' => 'nullable|required_if:a.b,x'], ['a' => ['b' => 'y']]],
    'second condition on a nested field' => [['a.b' => 'string', 'c' => 'nullable|required_with:d|required_if:a.b,x'], ['a' => ['b' => 'y']]],
    'data key with a dot' => [['a' => 'string', 'c' => 'nullable|required_if:a,x'], ['a' => 'y', 'c.d' => 1]],
    'object that can equal the value' => [['c' => 'nullable|required_if:a,x'], ['a' => Str::of('x')]],
    'placeholder in a key' => [['a.{first}' => 'nullable|string', 'b' => 'string'], ['a' => ['x'], 'b' => 'y']],
    'nested field below an object' => [['a.b' => 'nullable|string', 'c' => 'string'], ['a' => (object) ['b' => 'x'], 'c' => 'y']],
    'exclude rule' => [['a' => 'string', 'c' => 'exclude_if:a,x|string'], ['a' => 'x', 'c' => 'y']],
]);

it('gives the errors of native for a condition that holds', function (string $rule): void {
    foreach (['x', 'y', '', null, 1, '1', true, 'true', [], ['x']] as $other) {
        foreach ([['a' => $other], ['a' => $other, 'c' => 'text'], ['a' => $other, 'c' => ''], ['a' => $other, 'c' => null], ['c' => 'text'], ['c' => null], []] as $data) {
            assertColumnParity(['a' => 'nullable', 'c' => $rule . '|string'], $data);
            assertColumnParity(['a' => 'nullable', 'c' => ['nullable', 'string', $rule]], $data);
            assertColumnParity(['a' => ['nullable', 'boolean'], 'c' => ['nullable', $rule]], $data);
        }
    }
})->with([
    'required_if:a,x', 'required_if:a,1', 'required_if:a,true', 'required_if:a,null', 'required_unless:a,x,y', 'required_unless:a,null', 'required_with:a', 'required_without:a', 'required_with_all:a,b', 'required_without_all:a,b',
    'prohibited_if:a,x', 'prohibited_if:a,true', 'prohibited_unless:a,x', 'required_if_accepted:a', 'prohibited_if_accepted:a',
]);

it('reads a parent that is no array like native', function (mixed $parent): void {
    foreach (['string', 'nullable|string', 'required|string', 'sometimes|string', 'nullable'] as $rule) {
        assertColumnParity(['a.b' => $rule], ['a' => $parent]);
        assertColumnParity(['a' => 'nullable', 'a.b' => [...explode('|', $rule)], 'a.c.d' => 'nullable|string'], ['a' => $parent, 'a.b' => 'dotted']);
        assertColumnParity(['a.b' => $rule, 'items' => 'array', 'items.*.name' => 'string'], ['a' => $parent, 'items' => [['name' => 'x']]]);
    }
})->with([
    'text' => ['x'],
    'null' => [null],
    'empty' => [[]],
    'list' => [['x', 'y']],
    'field is null' => [['b' => null]],
    'object' => [(object) ['b' => 'x']],
    'nested object' => [['b' => 'x', 'c' => (object) ['d' => 'x']]],
]);

it('keeps the unvalidated keys when the factory keeps them', function (): void {
    resolve(Factory::class)->includeUnvalidatedArrayKeys();
    $rules = ['a' => 'array', 'a.b' => 'string'];
    $data = ['a' => ['b' => 'x', 'c' => 1]];

    expect(RuleSet::from($rules)->validate($data))->toBe(validator($data, $rules)->validate())->toBe($data);
});

it('gives the messages of a nested field and a condition', function (): void {
    $rules = [
        'type' => FluentRule::string()->required(),
        'vat' => FluentRule::string('VAT number')->nullable()->requiredIf('type', 'company'),
        'address' => FluentRule::array()->required()->children(['city' => FluentRule::string('City')->required()]),
    ];

    expect(validationOutcome(static fn (): array => RuleSet::from($rules)->validate(['type' => 'company', 'address' => ['zip' => 1]])))->toBe([
        'vat' => ['The VAT number field is required when type is company.'],
        'address.city' => ['The City field is required.'],
    ]);
});

it('compares numbers in a condition like native', function (string $rule): void {
    foreach ([9_007_199_254_740_993, '9007199254740993', '9007199254740992', 9_007_199_254_740_992, '1e3', '1000.0', NAN, INF, 0.1, '-0'] as $other) {
        foreach (['9007199254740993', '9007199254740992', '1000', 'NAN', 'INF', '0.10', '0'] as $value) {
            foreach ([['a' => $other], ['a' => $other, 'c' => 'text']] as $data) {
                assertColumnParity(['a' => 'nullable', 'c' => "{$rule}:a,{$value}|string"], $data);
                assertColumnParity(['items.*.a' => 'nullable', 'items.*.c' => "{$rule}:items.*.a,{$value}|string"], ['items' => [$data]]);
            }
        }
    }
})->with(['required_if', 'required_unless', 'prohibited_if', 'prohibited_unless', 'exclude_if', 'exclude_unless']);

it('rejects a file that failed to upload', function (string $rule): void {
    $file = new UploadedFile(__FILE__, 'a.txt', 'text/plain', UPLOAD_ERR_PARTIAL, true);

    assertEntryPointParity(['file' => $rule], ['file' => $file], passes: false);
    assertEntryPointParity(['form.file' => $rule], ['form' => ['file' => $file]], passes: false);
    assertEntryPointParity(['items.*.file' => $rule], ['items' => [['file' => $file]]], passes: false);
})->with(['required', 'required|encoding:UTF-8', 'nullable|encoding:UTF-8']);

it('runs a closure once when a nested field is below an object', function (): void {
    $runs = 0;
    $rules = ['a.b' => 'nullable|string', 'c' => ['string', static function () use (&$runs): void {
        $runs++;
    }]];

    RuleSet::from($rules)->validate(['a' => (object) ['b' => 'x'], 'c' => 'y']);

    expect($runs)->toBe(1);
});

it('does not read an enum class that does not exist for an empty value', function (): void {
    /** @var class-string<UnitEnum> $missing */
    $missing = 'App\\MissingEnum';
    $rule = ['nullable', new Enum($missing)];

    if (str_contains(columnOutcome(static fn (): mixed => validator(['a' => ''], ['a' => $rule])->validate()), 'not found')) {
        $this->markTestSkipped('This Laravel version reads the enum class when it makes the validator.');
    }

    assertEntryPointParity(['a' => $rule, 'items.*.a' => $rule], ['a' => '', 'items' => [['a' => null]]], passes: true);
});
