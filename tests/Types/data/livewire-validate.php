<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Types\Data;

use SanderMuller\FluentValidation\Tests\Fixtures\FilamentValidateComponent;
use SanderMuller\FluentValidation\Tests\Fixtures\LivewireValidateComponent;

use function PHPStan\Testing\assertType;

function livewire(LivewireValidateComponent $component): void
{
    assertType('array<string, mixed>', $component->validate());
    assertType('array<string, mixed>', $component->validateOnly('phoneNumber'));
}

function filament(FilamentValidateComponent $component): void
{
    assertType('array<string, mixed>', $component->validate());
    assertType('array<string, mixed>', $component->validateOnly('phoneNumber'));
}
