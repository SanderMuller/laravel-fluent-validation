<?php declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Enum;
use SanderMuller\FluentValidation\Tests\Fixtures\TestStringEnum;

// =========================================================================
// PHP turns a rule key such as `'7'` into an integer, and the item of a row
// has integer keys for `rows.*.0`. The result is Laravel's.
// =========================================================================

function rejectsBadValue(): ValidationRule
{
    return new class implements ValidationRule {
        public function validate(string $attribute, mixed $value, Closure $fail): void
        {
            if ($value === 'bad') {
                $fail('The :attribute field is ' . $attribute . '.');
            }
        }
    };
}

it('validates a field with an integer key as Laravel does', function (Closure $rules, array $fields, bool $passes): void {
    assertEntryPointParity($rules, ['items' => [['name' => 'a', 'extra' => 1]]] + $fields, $passes);
})->with([
    'exclude rule' => [static fn (): array => ['items.*.name' => 'string', 7 => 'exclude_with:other'], [7 => 'x'], true],
    'comparison that passes' => [static fn (): array => ['items.*.name' => 'string', 7 => 'same:other'], [7 => 'x', 'other' => 'x'], true],
    'comparison that fails' => [static fn (): array => ['items.*.name' => 'string', 7 => 'same:other'], [7 => 'x', 'other' => 'y'], false],
    'presence condition' => [static fn (): array => ['items.*.name' => 'string', 7 => 'required_with:other'], ['other' => 1], false],
    'field that an exclude rule reads' => [static fn (): array => ['items.*.name' => 'string', 7 => ['required', new Enum(TestStringEnum::class), 'max:9'], 'note' => 'exclude_if:7,active|string'], [7 => 'active', 'note' => 'x'], true],
    'rule object that passes' => [static fn (): array => ['items.*.name' => 'string', 7 => ['string', rejectsBadValue()]], [7 => 'x'], true],
    'rule object that fails' => [static fn (): array => ['items.*.name' => 'string', 7 => ['string', rejectsBadValue()]], [7 => 'bad'], false],
    'closure' => [static fn (): array => ['items.*.name' => 'string', 7 => ['string', static function (string $attribute, mixed $value, Closure $fail): void {}]], [7 => 'x'], true],
]);

it('validates an integer field of an item as Laravel does', function (Closure $rules, array $rows, bool $passes): void {
    assertEntryPointParity($rules, ['rows' => $rows], $passes);
})->with([
    'rule object that passes' => [static fn (): array => ['rows.*.0' => ['required', rejectsBadValue()]], [['a', 'extra'], ['b']], true],
    'rule object that fails' => [static fn (): array => ['rows.*.0' => ['required', rejectsBadValue()]], [['a'], ['bad']], false],
    'comparison that passes' => [static fn (): array => ['rows.*.0' => 'string', 'rows.*.1' => 'nullable|same:rows.*.0'], [['a', 'a'], ['b']], true],
    'comparison that fails' => [static fn (): array => ['rows.*.0' => 'string', 'rows.*.1' => 'nullable|same:rows.*.0'], [['a', 'a'], ['b', 'a']], false],
    'size comparison that passes' => [static fn (): array => ['rows.*.0' => 'numeric', 'rows.*.1' => 'numeric|gt:rows.*.0'], [[1, 2], [5, 9]], true],
    'size comparison that fails' => [static fn (): array => ['rows.*.0' => 'numeric', 'rows.*.1' => 'numeric|gt:rows.*.0'], [[1, 2], [5, 3]], false],
    'size comparison with a field that is absent' => [static fn (): array => ['rows.*.0' => 'numeric|lte:rows.*.5'], [[1]], false],
    'size comparison below a wildcard' => [static fn (): array => ['rows.*.1.*' => 'numeric|lte:rows.*.0.*'], [[[], [0]]], false],
]);
