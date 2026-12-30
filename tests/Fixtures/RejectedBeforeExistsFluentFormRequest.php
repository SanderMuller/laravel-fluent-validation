<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Fixtures;

use Closure;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentRule;

/**
 * Fields where a rule before a batched `exists` or `unique` rejects a value
 * that a strict database cannot compare with the column. The batch can check
 * each of those rules, except the closure of `reference`.
 *
 * Depends on the `strict_products` table.
 *
 * @internal
 */
final class RejectedBeforeExistsFluentFormRequest extends FluentFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'items' => FluentRule::array()->required()->each([
                'id' => FluentRule::string()->regex('/^\d+$/')->exists('strict_products', 'id'),
                'new_id' => FluentRule::field()->rule('digits:1')->unique('strict_products', 'id'),
                'level' => FluentRule::integer()->max(100)->exists('strict_products', 'level'),
                'released_on' => FluentRule::date()->format('Y-m-d')->exists('strict_products', 'released_on'),
                'reference' => FluentRule::field()->rule($this->digitsOnly())->exists('strict_products', 'id'),
            ]),
        ];
    }

    private function digitsOnly(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! \is_string($value) || ! ctype_digit($value)) {
                $fail('The reference must have only digits.');
            }
        };
    }
}
