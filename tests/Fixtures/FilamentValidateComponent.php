<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Livewire\Component;
use SanderMuller\FluentValidation\HasFluentValidationForFilament;

final class FilamentValidateComponent extends Component
{
    use HasFluentValidationForFilament;

    public string $phoneNumber = '';
}
