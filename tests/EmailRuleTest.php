<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\ExcludeIf;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Rules\EmailRule;
use SanderMuller\FluentValidation\Rules\StringRule;

// =========================================================================
// EmailRule
// =========================================================================

it('validates email with EmailRule', function (): void {
    $v = makeValidator(['email' => 'user@example.com'], ['email' => FluentRule::email()->required()]);
    expect($v->passes())->toBeTrue();

    $v = makeValidator(['email' => 'not-an-email'], ['email' => FluentRule::email()->required()]);
    expect($v->passes())->toBeFalse();
});

it('compiles EmailRule with modes', function (): void {
    expect(FluentRule::email()->compiledRules())->toBe('string|email')
        ->and(FluentRule::email()->rfcCompliant()->compiledRules())->toBe('string|email:rfc')
        ->and(FluentRule::email()->strict()->compiledRules())->toBe('string|email:strict')
        ->and(FluentRule::email()->rfcCompliant()->preventSpoofing()->compiledRules())->toBe('string|email:rfc,spoof')
        ->and(FluentRule::email()->validateMxRecord()->compiledRules())->toBe('string|email:dns')
        ->and(FluentRule::email()->withNativeValidation()->compiledRules())->toBe('string|email:filter')
        ->and(FluentRule::email()->withNativeValidation(allowUnicode: true)->compiledRules())->toBe('string|email:filter_unicode');
});

it('compiles EmailRule with field modifiers', function (): void {
    expect(FluentRule::email()->required()->max(255)->compiledRules())->toBe('required|string|email|max:255');
});

it('checks the email format before the length, like native Laravel', function (bool $defaults): void {
    $data = ['email' => 'not-an-address-' . str_repeat('a', 250)];

    expect(validator($data, ['email' => FluentRule::email(defaults: $defaults)->required()->max(255)])->errors()->get('email'))
        ->toBe(validator($data, ['email' => 'required|string|email|max:255'])->errors()->get('email'))
        ->toHaveCount(2);
})->with([
    'with defaults' => [true],
    'without defaults' => [false],
]);

it('validates EmailRule rejects non-string', function (): void {
    $validator = makeValidator(['email' => 123], ['email' => FluentRule::email()->required()]);
    expect($validator->passes())->toBeFalse();
});

it('EmailRule compiles unique', function (): void {
    $compiled = FluentRule::email()->required()->unique('users', 'email')->compiledRules();
    expect($compiled)->toBeString()
        ->toStartWith('required|string|email|')
        ->toContain('unique:');
});

it('EmailRule compiles exists', function (): void {
    $compiled = FluentRule::email()->required()->exists('users', 'email')->compiledRules();
    expect($compiled)->toBeString()
        ->toStartWith('required|string|email|')
        ->toContain('exists:');
});

it('EmailRule compiles confirmed', function (): void {
    expect(FluentRule::email()->confirmed()->compiledRules())->toBe('string|email|confirmed');
});

it('EmailRule compiles same and different', function (): void {
    expect(FluentRule::email()->same('backup_email')->compiledRules())->toBe('string|email|same:backup_email')
        ->and(FluentRule::email()->different('old_email')->compiledRules())->toBe('string|email|different:old_email');
});

it('EmailRule compiledRules returns array for non-Stringable rule', function (): void {
    $nonStringable = new class implements ValidationRule {
        public function validate(string $attribute, mixed $value, Closure $fail): void {}
    };

    $compiled = FluentRule::email()->rule($nonStringable)->compiledRules();
    expect($compiled)->toBeArray()
        ->toMatchArray([0 => 'string', 1 => 'email', 2 => $nonStringable]);
});

it('EmailRule with modes validates and compiles correctly', function (): void {
    $emailRule = FluentRule::email()->rfcCompliant()->preventSpoofing()->required();

    // Modes are included in compiled output
    expect($emailRule->compiledRules())->toBe('required|string|email:rfc,spoof');

    // Basic validation still works with modes active
    $v = makeValidator(['email' => 'user@example.com'], ['email' => $emailRule]);
    expect($v->passes())->toBeTrue();

    $v = makeValidator(['email' => 'not-an-email'], ['email' => $emailRule]);
    expect($v->passes())->toBeFalse();
});

// =========================================================================
// Email::default() integration
// =========================================================================

it('uses Email::default() when app defaults are configured', function (): void {
    Email::defaults(fn () => (new Email())->rfcCompliant());

    try {
        $compiled = FluentRule::email()->compiledRules();
        expect($compiled)->toBeArray()
            ->and($compiled[0])->toBe('string')
            ->and($compiled[1])->toBeInstanceOf(Email::class);
    } finally {
        Email::$defaultCallback = null;
    }
});

it('uses basic email when no app defaults configured', function (): void {
    expect(FluentRule::email()->compiledRules())->toBe('string|email');
});

it('defaults: false ignores app defaults', function (): void {
    Email::defaults(fn () => (new Email())->rfcCompliant()->validateMxRecord());

    try {
        expect(FluentRule::email(defaults: false)->compiledRules())->toBe('string|email');
    } finally {
        Email::$defaultCallback = null;
    }
});

it('explicit modes override app defaults', function (): void {
    Email::defaults(fn () => (new Email())->validateMxRecord());

    try {
        // Explicit strict() should use modes, not Email::default()
        expect(FluentRule::email()->strict()->compiledRules())->toBe('string|email:strict');
    } finally {
        Email::$defaultCallback = null;
    }
});

it('withoutMxRecord() keeps the app defaults except the MX check', function (Closure $setDefaults): void {
    $setDefaults();

    try {
        $compiled = FluentRule::email()->withoutMxRecord()->compiledRules();
        $email = is_array($compiled) ? $compiled[1] : null;

        if (! $email instanceof Email) {
            throw new RuntimeException('The rule compiled no Email rule object.');
        }

        expect($email->validateMxRecord)->toBeFalse()
            ->and($email->strictRfcCompliant)->toBeTrue()
            ->and($email->preventSpoofing)->toBeTrue()
            ->and(Email::default()->validateMxRecord)->toBeTrue()
            ->and(validator(['email' => 'user@example.invalid'], ['email' => FluentRule::email()->withoutMxRecord()])->passes())->toBeTrue()
            ->and(validator(['email' => 'user@example.invalid'], ['email' => FluentRule::email()])->passes())->toBeFalse()
            ->and(validator(['email' => str_repeat('b', 60) . '@' . implode('.', array_fill(0, 4, str_repeat('c', 60))) . '.nl'], ['email' => FluentRule::email()->withoutMxRecord()])->errors()->get('email'))
            ->toContain('The email field must not be greater than 255 characters.');
    } finally {
        Email::$defaultCallback = null;
    }
})->with([
    'a callback' => [fn () => Email::defaults(fn () => (new Email())->rfcCompliant(strict: true)->preventSpoofing()->validateMxRecord()->rules(['max:255']))],
    'an instance' => [fn () => Email::defaults((new Email())->rfcCompliant(strict: true)->preventSpoofing()->validateMxRecord()->rules(['max:255']))],
]);

it('withoutMxRecord() removes the MX check from explicit modes', function (): void {
    expect(FluentRule::email()->rfcCompliant()->validateMxRecord()->withoutMxRecord()->compiledRules())->toBe('string|email:rfc')
        ->and(FluentRule::email()->withoutMxRecord()->validateMxRecord()->compiledRules())->toBe('string|email:dns');
});

it('withoutMxRecord() keeps the basic email check without app defaults', function (): void {
    Email::defaults(fn () => (new Email())->validateMxRecord());

    try {
        expect(FluentRule::email(defaults: false)->withoutMxRecord()->compiledRules())->toBe('string|email');
    } finally {
        Email::$defaultCallback = null;
    }

    expect(FluentRule::email()->withoutMxRecord()->compiledRules())->toBe('string|email');
});

it('defaults: false with label works', function (): void {
    Email::defaults(fn () => (new Email())->validateMxRecord());

    try {
        $rule = FluentRule::email('Email Address', defaults: false)->required();
        expect($rule->compiledRules())->toBe('required|string|email')
            ->and($rule->getLabel())->toBe('Email Address');
    } finally {
        Email::$defaultCallback = null;
    }
});

// =========================================================================
// Presence rule objects run before the email check
// =========================================================================

it('runs a closure presence rule before the email check without app defaults', function (): void {
    $fluent = FluentRule::email()->excludeIf(fn (): bool => true);
    $string = FluentRule::string()->excludeIf(fn (): bool => true)->email();

    expect($fluent->compiledRules())->toBe('exclude|string|email')
        ->and(validator(['email' => 'nope'], ['email' => $fluent])->errors()->toArray())
        ->toBe(validator(['email' => 'nope'], ['email' => $string])->errors()->toArray())
        ->toBeEmpty();
});

it('runs a closure presence rule before the email check with app defaults', function (): void {
    Email::defaults(fn () => (new Email())->rfcCompliant());

    try {
        $compiled = FluentRule::email()->excludeIf(fn (): bool => true)->compiledRules();

        expect($compiled)->toBeArray()
            ->and($compiled[0])->toBeInstanceOf(ExcludeIf::class)
            ->and(validator(['email' => 'nope'], ['email' => FluentRule::email()->excludeIf(fn (): bool => true)])->errors()->toArray())
            ->toBe(validator(['email' => 'nope'], ['email' => FluentRule::string()->excludeIf(fn (): bool => true)->rule(Email::default())])->errors()->toArray());
    } finally {
        Email::$defaultCallback = null;
    }
});

it('compiles requiredIf and prohibitedIf objects before the email check', function (): void {
    $errors = fn (string $value, EmailRule|StringRule $rule): array => validator(['email' => $value], ['email' => $rule->compiledRules()])->errors()->toArray();

    expect($errors('', FluentRule::email()->requiredIf(true)))
        ->toBe($errors('', FluentRule::string()->requiredIf(true)->email()))
        ->and($errors('nope', FluentRule::email()->prohibitedIf(true)))
        ->toBe($errors('nope', FluentRule::string()->prohibitedIf(true)->email()));
});
