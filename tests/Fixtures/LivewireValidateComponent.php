<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Livewire\Component;
use SanderMuller\FluentValidation\HasFluentValidation;

final class LivewireValidateComponent extends Component
{
    use HasFluentValidation;

    public string $phoneNumber = '';
}
