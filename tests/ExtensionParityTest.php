<?php declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\Tests\Fixtures\ClassBasedExtension;

// =========================================================================
// Laravel's factory gives each validator its extensions, their messages and
// replacers, and the container. FluentValidator is made without the factory.
// =========================================================================

it('runs an extension on every entry point', function (array $rules, array $data, bool $passes): void {
    Validator::extend('is_code', static fn (string $attribute, mixed $value): bool => $value === 'accepted', 'The :attribute is not a code.');

    assertEntryPointParity(stringKeyed($rules), stringKeyed($data), $passes);
})->with([
    'a rule string that passes' => [['code' => 'required|is_code'], ['code' => 'accepted'], true],
    'a rule string that fails' => [['code' => 'required|is_code'], ['code' => 'other'], false],
    'a fluent rule that passes' => [['code' => FluentRule::string()->required()->rule('is_code')], ['code' => 'accepted'], true],
    'a fluent rule that fails' => [['code' => FluentRule::string()->required()->rule('is_code')], ['code' => 'other'], false],
    'an absent field' => [['code' => 'is_code'], [], true],
]);

it('runs an implicit extension on an absent field', function (): void {
    Validator::extendImplicit('must_exist', static fn (string $attribute, mixed $value): bool => $value !== null, 'The :attribute must exist.');

    assertEntryPointParity(['code' => 'must_exist', 'items' => 'array', 'items.*.code' => 'must_exist'], ['items' => [['code' => 'a'], []]], passes: false);
});

it('runs an extension that is a class name, with its replacer', function (string $value, bool $passes): void {
    Validator::extend('class_based', ClassBasedExtension::class, 'The :attribute is wrong.');
    Validator::replacer('class_based', ClassBasedExtension::class . '@replace');

    assertEntryPointParity(['code' => 'class_based'], ['code' => $value], $passes);
})->with([
    'accepted' => ['accepted', true],
    'rejected' => ['other', false],
]);

it('runs a rule of Laravel that needs the container', function (string $password, bool $passes): void {
    $user = new User();
    $user->forceFill(['password' => Hash::make('secret')]);
    $this->actingAs($user);

    assertEntryPointParity(['password' => 'current_password'], ['password' => $password], $passes);
})->with([
    'the current password' => ['secret', true],
    'another password' => ['other', false],
]);

it('keeps the rules and messages that a FluentValidator class declares over those of the factory', function (): void {
    Validator::extend('own_method', static fn (): bool => true, 'The factory message.');
    Validator::extend('own_extension', static fn (): bool => true, 'The factory message.');
    Validator::extend('factory_rule', static fn (): bool => false, 'The factory message.');

    $validator = new class (['a' => 1, 'b' => 1, 'c' => 1], ['a' => 'own_method', 'b' => 'own_extension', 'c' => 'factory_rule']) extends FluentValidator {
        /** @var array<mixed> */
        public $extensions = ['own_extension' => ClassBasedExtension::class];

        /** @var array<mixed> */
        public $fallbackMessages = ['own_method' => 'The message of the class.'];

        protected function validateOwnMethod(): bool
        {
            return false;
        }
    };

    expect($validator->errors()->toArray())->toBe([
        'a' => ['The message of the class.'],
        'b' => ['The factory message.'],
        'c' => ['The factory message.'],
    ]);
});
