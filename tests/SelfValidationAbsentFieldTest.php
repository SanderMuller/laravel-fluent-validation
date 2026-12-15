<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\Contracts\FluentRuleContract;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

/**
 * A fluent rule in Laravel's own validator gives the same errors as the rules
 * it compiles to.
 *
 * @param  Closure(): FluentRuleContract  $rule
 * @param  array<string, mixed>  $data
 */
function assertSelfValidationParity(string $key, Closure $rule, array $data, bool $passes): void
{
    $native = validator($data, RuleSet::compile(RuleSet::from([$key => $rule()])->flattenRules()))->errors()->toArray();

    expect($native === [])->toBe($passes)
        ->and(validator($data, [$key => $rule()])->errors()->toArray())->toBe($native);
}

function implicitRuleObject(): ValidationRule
{
    return new class implements ValidationRule {
        public bool $implicit = true;

        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            if ($value !== 'x') {
                $fail('The :attribute must be x.');
            }
        }
    };
}

it('runs an implicit rule on an absent field in a plain validator, as Laravel does', function (Closure $rule, bool $passes): void {
    Validator::extendImplicit('needs_x', static fn (string $attribute, mixed $value): bool => $value === 'x', 'The :attribute needs x.');

    assertSelfValidationParity('field', $rule, ['role' => 'admin'], $passes);
})->with([
    'accepted' => [fn (): FluentRuleContract => FluentRule::accepted(), false],
    'declined' => [fn (): FluentRuleContract => FluentRule::declined(), false],
    'boolean accepted' => [fn (): FluentRuleContract => FluentRule::boolean()->accepted(), false],
    'boolean declined' => [fn (): FluentRuleContract => FluentRule::boolean()->declined(), false],
    'acceptedIf, condition met' => [fn (): FluentRuleContract => FluentRule::accepted()->acceptedIf('role', 'admin'), false],
    'acceptedIf, condition not met' => [fn (): FluentRuleContract => FluentRule::accepted()->acceptedIf('role', 'guest'), true],
    'declinedIf, condition met' => [fn (): FluentRuleContract => FluentRule::declined()->declinedIf('role', 'admin'), false],
    'accepted with sometimes' => [fn (): FluentRuleContract => FluentRule::accepted()->sometimes(), true],
    'accepted with nullable' => [fn (): FluentRuleContract => FluentRule::accepted()->nullable(), false],
    'a rule string' => [fn (): FluentRuleContract => FluentRule::field()->rule('accepted'), false],
    'a custom implicit rule' => [fn (): FluentRuleContract => FluentRule::string()->rule('needs_x'), false],
    'an implicit rule object' => [fn (): FluentRuleContract => FluentRule::string()->rule(implicitRuleObject()), false],
    'a closure rule' => [fn (): FluentRuleContract => FluentRule::string()->rule(static fn (string $attribute, mixed $value, Closure $fail): mixed => $fail('Never runs.')), true],
    'whenInput that adds required' => [fn (): FluentRuleContract => FluentRule::string()->whenInput(static fn (): bool => true, 'required'), false],
    'filled' => [fn (): FluentRuleContract => FluentRule::string()->filled(), true],
]);

it('runs an implicit rule on an absent item field in a plain validator, as Laravel does', function (): void {
    assertSelfValidationParity('items.*.terms', fn (): FluentRuleContract => FluentRule::accepted(), ['items' => [['terms' => 'yes'], ['name' => 'x']]], false);
});

it('runs an implicit rule on a nullable field that is null, as Laravel does', function (Closure $rule, bool $passes): void {
    assertSelfValidationParity('field', $rule, ['role' => 'admin', 'field' => null], $passes);
})->with([
    'accepted' => [fn (): FluentRuleContract => FluentRule::accepted()->nullable(), false],
    'boolean declined' => [fn (): FluentRuleContract => FluentRule::boolean()->nullable()->declined(), false],
    'acceptedIf, condition met' => [fn (): FluentRuleContract => FluentRule::accepted()->acceptedIf('role', 'admin')->nullable(), false],
    'acceptedIf, condition not met' => [fn (): FluentRuleContract => FluentRule::accepted()->acceptedIf('role', 'guest')->nullable(), true],
    'an implicit rule object' => [fn (): FluentRuleContract => FluentRule::string()->nullable()->rule(implicitRuleObject()), false],
    'a plain rule' => [fn (): FluentRuleContract => FluentRule::string()->nullable()->min(3), true],
]);

it('runs the rules of a fixed child field when the parent is absent, as Laravel does', function (Closure $rule, bool $passes): void {
    assertSelfValidationParity('field', $rule, ['role' => 'admin'], $passes);
})->with([
    'accepted child' => [fn (): FluentRuleContract => FluentRule::array()->children(['terms' => FluentRule::accepted()]), false],
    'required child' => [fn (): FluentRuleContract => FluentRule::array()->children(['name' => FluentRule::string()->required()]), false],
    'required child of an untyped field' => [fn (): FluentRuleContract => FluentRule::field()->children(['name' => FluentRule::string()->required()]), false],
    'optional child' => [fn (): FluentRuleContract => FluentRule::array()->children(['name' => FluentRule::string()]), true],
    'each() with a required field' => [fn (): FluentRuleContract => FluentRule::array()->each(['name' => FluentRule::string()->required()]), true],
]);
