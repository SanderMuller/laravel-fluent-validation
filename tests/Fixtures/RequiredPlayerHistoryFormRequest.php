<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use SanderMuller\FluentValidation\FluentSchema;
use SanderMuller\FluentValidation\Rules\ArrayRule;

final class RequiredPlayerHistoryFormRequest extends PlayerHistoryFormRequest
{
    protected function history(FluentSchema $rules): ArrayRule
    {
        return $rules->array()->required();
    }
}
