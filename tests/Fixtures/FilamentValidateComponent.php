<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Livewire\Component;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\HasFluentValidationForFilament;

final class FilamentValidateComponent extends Component
{
    use HasFluentValidationForFilament;

    public string $phoneNumber = '0612345678';

    public string $withoutRule = 'ignored';

    /** @var list<array<string, mixed>> */
    public array $contacts = [['email' => 'jane@example.com', 'unknown' => 'ignored']];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phoneNumber' => FluentRule::string()->required(),
            'contacts' => FluentRule::array()->each([
                'email' => FluentRule::email()->required(),
            ]),
        ];
    }
}
