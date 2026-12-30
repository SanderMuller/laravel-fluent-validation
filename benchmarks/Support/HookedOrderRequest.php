<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks\Support;

use Closure;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;

final class HookedOrderRequest extends FluentFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return Scenarios::orderRules();
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [static function (Validator $validator): void {
            $numbers = array_filter(array_column((array) $validator->getValue('orders'), 'order_number'), is_string(...));

            if (\count($numbers) !== \count(array_unique($numbers))) {
                $validator->errors()->add('orders', 'Two orders have the same number.');
            }
        }];
    }
}
