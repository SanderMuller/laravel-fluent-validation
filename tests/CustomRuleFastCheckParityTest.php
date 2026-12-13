<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Internal\CustomRuleFastCheck;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\TestIntEnum;
use SanderMuller\FluentValidation\Tests\Fixtures\TestStringEnum;

// =========================================================================
// RuleSet fast-checks a field whose rules mix strings with plain
// ValidationRule objects or Laravel's enum rule. It must run an object
// exactly when Laravel would, and report the same errors and messages.
// =========================================================================

final class RejectsBRule implements ValidationRule
{
    public static int $calls = 0;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        ++self::$calls;

        if ($value === 'b') {
            $fail('The :attribute must not be b.')->translate();
        }
    }
}

final class ImplicitRejectsNullRule implements ValidationRule
{
    public bool $implicit = true;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            $fail('The :attribute is needed.');
        }
    }
}

final class DataAwareRejectsBRule implements DataAwareRule, ValidationRule
{
    public static int $dataSets = 0;

    /** @param  array<mixed>  $data */
    public function setData(array $data): static
    {
        ++self::$dataSets;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === 'b') {
            $fail('The :attribute must not be b.');
        }
    }
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<mixed>  $items
 */
function assertCustomRuleParity(array $rules, array $items): void
{
    $data = ['items' => $items];

    expect(RuleSet::from($rules)->check($data)->errors()->keys())
        ->toBe(validator($data, $rules)->errors()->keys());
}

it('runs a custom rule only when Laravel would', function (array $rule, array $item): void {
    assertCustomRuleParity(['items.*.v' => $rule], [$item]);
})->with([
    'value passes' => [['string', new RejectsBRule()], ['v' => 'a']],
    'value fails' => [['string', new RejectsBRule()], ['v' => 'b']],
    'field absent' => [['string', new RejectsBRule()], []],
    'blank string' => [[new RejectsBRule()], ['v' => '  ']],
    'null without nullable' => [[new RejectsBRule()], ['v' => null]],
    'null with nullable' => [['nullable', new RejectsBRule()], ['v' => null]],
    'implicit rule, field absent' => [[new ImplicitRejectsNullRule()], []],
    'data-aware rule, fails' => [['string', new DataAwareRejectsBRule()], ['v' => 'b']],
    'data-aware rule, passes' => [['string', new DataAwareRejectsBRule()], ['v' => 'a']],
]);

it('reports the custom rule message like the per-item validator', function (): void {
    $data = ['items' => [['v' => 'a'], ['v' => 'b']]];

    expect(RuleSet::from(['items.*.v' => ['required', 'string', new RejectsBRule()]])->check($data)->errors()->toArray())
        ->toBe(['items.1.v' => ['The items.1.v must not be b.']]);
});

it('runs a custom rule once per passing item', function (): void {
    RejectsBRule::$calls = 0;

    RuleSet::from(['items.*.v' => ['required', 'string', new RejectsBRule()]])->check(['items' => [['v' => 'a'], ['v' => 'c']]]);

    expect(RejectsBRule::$calls)->toBe(2);
});

it('leaves a data-aware rule to Laravel, which gives it the data', function (): void {
    DataAwareRejectsBRule::$dataSets = 0;

    RuleSet::from(['items.*.v' => ['required', 'string', new DataAwareRejectsBRule()]])->check(['items' => [['v' => 'a']]]);

    expect(DataAwareRejectsBRule::$dataSets)->toBeGreaterThan(0);
});

final class SubclassedEnumRule extends Enum {}

it('gives an enum rule the errors and messages of Laravel', function (array $rule, array $item): void {
    $rules = ['items.*.v' => $rule];
    $data = ['items' => [$item, ['v' => 'inactive']]];

    expect(RuleSet::from($rules)->check($data)->errors()->toArray())
        ->toBe(validator($data, $rules)->errors()->toArray());
})->with([
    'a case value' => [[Rule::enum(TestStringEnum::class)], ['v' => 'active']],
    'no case value' => [[Rule::enum(TestStringEnum::class)], ['v' => 'nope']],
    'an enum instance' => [[Rule::enum(TestStringEnum::class)], ['v' => TestStringEnum::Active]],
    'an instance of another enum' => [[Rule::enum(TestStringEnum::class)], ['v' => TestIntEnum::Low]],
    'field absent' => [[Rule::enum(TestStringEnum::class)], []],
    'blank string' => [[Rule::enum(TestStringEnum::class)], ['v' => ' ']],
    'null without nullable' => [[Rule::enum(TestStringEnum::class)], ['v' => null]],
    'null with nullable' => [['nullable', Rule::enum(TestStringEnum::class)], ['v' => null]],
    'an array' => [[Rule::enum(TestStringEnum::class)], ['v' => ['inactive']]],
    'an integer for a string enum' => [[Rule::enum(TestStringEnum::class)], ['v' => 1]],
    'a numeric string for an int enum' => [[Rule::enum(TestIntEnum::class)], ['v' => '1']],
    'a float for an int enum' => [[Rule::enum(TestIntEnum::class)], ['v' => 1.5]],
    'a case that only() leaves out' => [[Rule::enum(TestStringEnum::class)->only([TestStringEnum::Inactive])], ['v' => 'active']],
    'a case that except() leaves out' => [[Rule::enum(TestStringEnum::class)->except([TestStringEnum::Inactive])], ['v' => 'inactive']],
    'a string rule fails first' => [['integer', Rule::enum(TestStringEnum::class)], ['v' => 'active']],
]);

it('fast-checks an enum rule of Laravel', function (): void {
    [$checks, $rest] = CustomRuleFastCheck::split(['v' => ['required', 'string', Rule::enum(TestStringEnum::class)]]);

    expect($rest)
        ->toBeEmpty()
        ->and($checks['v'](['v' => 'active']))->toBeTrue()
        ->and($checks['v'](['v' => 'nope']))->toBeFalse();
});

it('leaves a subclass of the enum rule to Laravel', function (): void {
    $rule = ['required', new SubclassedEnumRule(TestStringEnum::class)];
    [$checks, $rest] = CustomRuleFastCheck::split(['v' => $rule]);

    expect($checks)
        ->toBeEmpty()
        ->and($rest)->toBe(['v' => $rule]);
});

it('keeps the custom message of a fluent enum rule', function (): void {
    $rules = ['items' => FluentRule::array()->each(['v' => FluentRule::field()->enum(TestStringEnum::class, message: 'Bad status.')])];

    expect(RuleSet::from($rules)->check(['items' => [['v' => 'active'], ['v' => 'nope']]])->errors()->toArray())
        ->toBe(['items.1.v' => ['Bad status.']]);
});
