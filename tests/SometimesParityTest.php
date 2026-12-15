<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as LaravelValidator;
use SanderMuller\FluentValidation\Contracts\FluentRuleContract;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// `sometimes`: Laravel runs no rule on an absent field, and every rule on a
// field that is in the data, also with a null value.
// =========================================================================

it('validates a field with sometimes like Laravel', function (string $rule, array $fields, bool $passes): void {
    /** @var array<string, mixed> $fields */
    $rules = ['name' => $rule, 'items.*.name' => $rule, 'items.*.rows.*.name' => $rule];

    assertEntryPointParity($rules, $fields + ['items' => [$fields + ['rows' => [$fields]]]], $passes);
})->with([
    'absent' => ['sometimes|required|string|max:3', [], true],
    'valid' => ['sometimes|required|string|max:3', ['name' => 'abc'], true],
    'too long' => ['sometimes|required|string|max:3', ['name' => 'abcd'], false],
    'null' => ['sometimes|string', ['name' => null], false],
    'null with nullable' => ['sometimes|nullable|string', ['name' => null], true],
    'null with no other rule' => ['sometimes', ['name' => null], true],
    'an empty string that is required' => ['sometimes|required', ['name' => ''], false],
    'an array' => ['sometimes|array|min:2', ['name' => ['a']], false],
    'absent with accepted' => ['sometimes|accepted', [], true],
    'null with accepted' => ['sometimes|accepted', ['name' => null], false],
    'absent with a condition that is met' => ['sometimes|required_without:other', [], true],
    'empty with a condition that is met' => ['sometimes|required_without:other', ['name' => ''], false],
    'absent with a condition on a value' => ['sometimes|required_if:mode,a', ['mode' => 'a'], true],
    'absent with prohibited' => ['sometimes|prohibited', [], true],
    'present with prohibited' => ['sometimes|prohibited', ['name' => 'a'], false],
    'absent with exclude' => ['sometimes|exclude_if:mode,a|required', ['mode' => 'a'], true],
    'present with an exclusion that is met' => ['sometimes|exclude_if:mode,a|integer', ['mode' => 'a', 'name' => 'x'], true],
]);

it('validates a fluent rule with sometimes in a plain validator like Laravel', function (array $data, bool $passes): void {
    $rule = static fn (): array => ['name' => FluentRule::string()->sometimes()->required()->max(3)];
    $native = validator($data, RuleSet::compile($rule()))->errors()->toArray();

    expect($native === [])->toBe($passes)
        ->and(validator($data, $rule())->errors()->toArray())->toBe($native);
})->with([
    'absent' => [[], true],
    'valid' => [['name' => 'abc'], true],
    'null' => [['name' => null], false],
    'too long' => [['name' => 'abcd'], false],
]);

it('makes no inner validator for a fluent rule that cannot fail', function (Closure $rule, Closure $sameWithoutInner, array $data): void {
    $made = 0;
    Validator::resolver(static function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use (&$made): LaravelValidator {
        $made++;

        return new LaravelValidator($translator, $data, $rules, $messages, $attributes);
    });

    $count = static function (Closure $rule) use ($data, &$made): int {
        $made = 0;

        expect(validator($data, ['name' => $rule()])->passes())->toBeTrue();

        return $made;
    };

    expect($count($rule))->toBe($count($sameWithoutInner));
})->with([
    'sometimes with a valid value' => [static fn (): FluentRuleContract => FluentRule::string()->sometimes()->max(3), static fn (): FluentRuleContract => FluentRule::string()->max(3), ['name' => 'abc']],
    'sometimes with a valid value and a rule that names another field' => [static fn (): FluentRuleContract => FluentRule::string()->sometimes()->same('copy'), static fn (): FluentRuleContract => FluentRule::string()->same('copy'), ['name' => 'abc', 'copy' => 'abc']],
    'filled on an absent field' => [static fn (): FluentRuleContract => FluentRule::string()->filled(), static fn (): FluentRuleContract => FluentRule::string(), []],
]);
