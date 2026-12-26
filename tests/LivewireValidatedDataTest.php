<?php declare(strict_types=1);

use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\Tests\Fixtures\FilamentValidateComponent;
use SanderMuller\FluentValidation\Tests\Fixtures\LivewireValidateComponent;

// The traits declare `@return array<string, mixed>` over Livewire's untyped
// methods, so these tests run the real Livewire parent to prove that claim.

dataset('livewire components', [
    'HasFluentValidation' => [new LivewireValidateComponent()],
    'HasFluentValidationForFilament' => [new FilamentValidateComponent()],
]);

it('returns the validated data from validate()', function (LivewireValidateComponent|FilamentValidateComponent $component): void {
    expect($component->validate())
        ->toBe(['phoneNumber' => '0612345678', 'contacts' => [['email' => 'jane@example.com']]]);
})->with('livewire components');

it('returns the validated data from validate() with inline rules', function (LivewireValidateComponent|FilamentValidateComponent $component): void {
    expect($component->validate(['phoneNumber' => FluentRule::string()->required()]))
        ->toBe(['phoneNumber' => '0612345678']);
})->with('livewire components');

it('returns only the validated field from validateOnly()', function (LivewireValidateComponent|FilamentValidateComponent $component, string $field, array $validated): void {
    expect($component->validateOnly($field))->toBe($validated);
})->with('livewire components')->with([
    'a top-level field' => ['phoneNumber', ['phoneNumber' => '0612345678']],
    'a field of an item' => ['contacts.0.email', ['contacts' => [['email' => 'jane@example.com']]]],
]);

it('returns the validated field from validateOnly() with inline rules', function (LivewireValidateComponent|FilamentValidateComponent $component): void {
    expect($component->validateOnly('phoneNumber', ['phoneNumber' => FluentRule::string()->required()]))
        ->toBe(['phoneNumber' => '0612345678']);
})->with('livewire components');
