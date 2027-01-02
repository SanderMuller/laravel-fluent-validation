<?php declare(strict_types=1);

use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use SanderMuller\FluentValidation\FastCheck\DateFormatComparison;
use SanderMuller\FluentValidation\FluentRule;

// =========================================================================
// With `date_format`, Laravel parses both dates of a comparison in the
// format of their fields. The fast check must not pass where Laravel fails.
// =========================================================================

/** @return array<string, array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: bool}> the rules, the items and whether they pass */
function dateFormatComparisonCases(): array
{
    $starts = ['items.*.starts' => 'required|date_format:d/m/Y'];

    return [
        'after the other field' => [$starts + ['items.*.ends' => 'date_format:d/m/Y|after:items.*.starts'], [['starts' => '31/01/2025', 'ends' => '01/02/2025']], true],
        'not after the other field' => [$starts + ['items.*.ends' => 'date_format:d/m/Y|after:items.*.starts'], [['starts' => '31/01/2025', 'ends' => '31/01/2025']], false],
        'after_or_equal' => [$starts + ['items.*.ends' => 'date_format:d/m/Y|after_or_equal:items.*.starts'], [['starts' => '31/01/2025', 'ends' => '31/01/2025']], true],
        'before' => [$starts + ['items.*.ends' => 'date_format:d/m/Y|before:items.*.starts'], [['starts' => '01/02/2025', 'ends' => '31/01/2025']], true],
        'before_or_equal' => [$starts + ['items.*.ends' => 'date_format:d/m/Y|before_or_equal:items.*.starts'], [['starts' => '31/01/2025', 'ends' => '01/02/2025']], false],
        'date_equals' => [$starts + ['items.*.ends' => 'date_format:d/m/Y|date_equals:items.*.starts'], [['starts' => '31/01/2025', 'ends' => '31/01/2025']], true],
        'two comparisons' => [$starts + ['items.*.ends' => 'date_format:d/m/Y|after:items.*.starts|before:01/01/2026'], [['starts' => '31/01/2025', 'ends' => '01/02/2025'], ['starts' => '31/01/2025', 'ends' => '01/02/2026']], false],
        'the other field has another format' => [['items.*.starts' => 'date_format:m/d/Y', 'items.*.ends' => 'date_format:d/m/Y|after:items.*.starts'], [['starts' => '03/02/2025', 'ends' => '01/03/2025'], ['starts' => '02/03/2025', 'ends' => '01/03/2025']], false],
        'the other field has no format' => [['items.*.starts' => 'string', 'items.*.ends' => 'date_format:d/m/Y|after:items.*.starts'], [['starts' => '31/01/2025', 'ends' => '01/02/2025']], true],
        'the other field is no date' => [['items.*.starts' => 'string', 'items.*.ends' => 'date_format:d/m/Y|after:items.*.starts'], [['starts' => 'x', 'ends' => '01/02/2025']], false],
        'the other field is a date in another text' => [['items.*.starts' => 'string', 'items.*.ends' => 'date_format:d/m/Y|after:items.*.starts'], [['starts' => '2025-01-31', 'ends' => '01/02/2025']], true],
        'the other field is null or absent' => [['items.*.starts' => 'nullable|date_format:d/m/Y', 'items.*.ends' => 'date_format:d/m/Y|after:items.*.starts'], [['starts' => null, 'ends' => '01/02/2025'], ['ends' => '01/02/2025']], true],
        'the field is empty or absent' => [$starts + ['items.*.ends' => 'nullable|date_format:d/m/Y|after:items.*.starts'], [['starts' => '31/01/2025', 'ends' => null], ['starts' => '31/01/2025', 'ends' => ''], ['starts' => '31/01/2025']], true],
        'a null without nullable' => [$starts + ['items.*.ends' => 'date_format:d/m/Y|after:items.*.starts'], [['starts' => '31/01/2025', 'ends' => null]], false],
        'a literal in the format' => [['items.*.ends' => 'date_format:d/m/Y|after:31/01/2025'], [['ends' => '01/02/2025'], ['ends' => '31/01/2025']], false],
        'a literal in another format' => [['items.*.ends' => 'date_format:d/m/Y|after:2025-01-31'], [['ends' => '01/02/2025']], true],
        'a relative date' => [['items.*.ends' => 'date_format:Y-m-d|after_or_equal:today'], [['ends' => '2025-03-15'], ['ends' => '2025-03-14']], false],
        'a time' => [['items.*.opens' => 'date_format:H:i', 'items.*.closes' => 'date_format:H:i|after:items.*.opens'], [['opens' => '09:30', 'closes' => '17:00']], true],
        'a field name that is a date in the format' => [['items.*.mon' => 'date_format:D', 'items.*.day' => 'date_format:D|after:items.*.mon'], [['mon' => 'Fri', 'day' => 'Sat'], ['mon' => 'Sat', 'day' => 'Fri']], false],
        'the format depends on a list of rules' => [['items.*.starts' => ['required', Rule::in(['31/01/2025']), 'date_format:d/m/Y'], 'items.*.ends' => ['date_format:d/m/Y', 'after:items.*.starts']], [['starts' => '31/01/2025', 'ends' => '01/02/2025']], true],
        'fluent rules' => [['items' => FluentRule::array()->each(['starts' => FluentRule::date()->format('d/m/Y')->required(), 'ends' => FluentRule::date()->format('d/m/Y')->after('items.*.starts')])], [['starts' => '31/01/2025', 'ends' => '01/02/2025']], true],
    ];
}

it('compares dates in a format like Laravel', function (string $case): void {
    Date::setTestNow('2025-03-15 12:00:00');
    [$rules, $items, $passes] = dateFormatComparisonCases()[$case];

    assertEntryPointParity($rules, ['items' => $items], $passes);
})->with(array_keys(dateFormatComparisonCases()));

it('reads the format of a field that an exclude rule removes', function (array $rules): void {
    $items = [
        ['type' => 'a', 'starts' => '20/01/2025', 'ends' => '01/15/2025'],
        ['type' => 'b', 'starts' => '12/01/2025', 'ends' => '01/15/2025'],
        ['type' => 'b', 'starts' => '20/01/2025', 'ends' => '01/15/2025'],
    ];

    // In the format of `ends`, 12/01/2025 is the first of December.
    assertEntryPointParity(['items' => 'required|array'] + $rules, ['items' => $items], passes: false);
    assertEntryPointParity(['items' => 'required|array'] + $rules, ['items' => [$items[0], $items[2]]], passes: true);
})->with([
    'a string rule' => [['items.*.starts' => 'exclude_unless:items.*.type,a|date_format:d/m/Y', 'items.*.ends' => 'date_format:m/d/Y|before_or_equal:items.*.starts']],
    'the comparison comes first' => [['items.*.ends' => 'date_format:m/d/Y|before_or_equal:items.*.starts', 'items.*.starts' => 'exclude_unless:items.*.type,a|date_format:d/m/Y']],
    'a tuple' => [['items.*.starts' => ['exclude_unless:items.*.type,a', ['date_format', 'd/m/Y']], 'items.*.ends' => 'date_format:m/d/Y|before_or_equal:items.*.starts']],
    'a date rule object' => [['items.*.starts' => ['exclude_unless:items.*.type,a', Rule::date()->format('d/m/Y')], 'items.*.ends' => 'date_format:m/d/Y|before_or_equal:items.*.starts']],
]);

it('has a fast check only when it reads the dates as Laravel does', function (string $rule, mixed $other, bool $compiles): void {
    expect(DateFormatComparison::compile($rule, ['starts' => $other]) instanceof Closure)->toBe($compiles);
})->with([
    'another field' => ['date_format:Y-m-d|after:starts', 'date_format:Y-m-d', true],
    'a list of plain rules' => ['date_format:Y-m-d|after:starts', ['required', 'date_format:Y-m-d'], true],
    'a list with an object' => ['date_format:Y-m-d|after:starts', ['required', new stdClass()], false],
    'two formats' => ['date_format:Y-m-d,Y|after:starts', 'date', false],
    'two formats of the other field' => ['date_format:Y-m-d|after:starts', 'date_format:Y-m-d,Y', false],
    'a field without rules' => ['date_format:Y-m-d|after:unknown', 'date', false],
    'a nested field' => ['date_format:Y-m-d|after:range.starts', 'date', false],
    'a rule without a fast check' => ['date_format:Y-m-d|after:starts|distinct', 'date', false],
    'a field name that is a date in the format' => ['date_format:\\s\\t\\a\\r\\t\\s|after:starts', 'date', false],
    'no comparison' => ['date_format:Y-m-d', 'date', false],
]);
