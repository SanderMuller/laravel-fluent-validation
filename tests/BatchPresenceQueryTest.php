<?php declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\DatabasePresenceVerifier;
use Illuminate\Validation\Rule;
use SanderMuller\FluentValidation\Internal\BatchPresenceQuery;

// =========================================================================
// A batch of more than 25 values first reads the stored values. The result
// must be that of Laravel, which runs one query per value.
// =========================================================================

/** @return list<string> values that no row has, so that the batch is a large one */
function absentPresenceValues(int $count = 30): array
{
    return array_map(static fn (int $number): string => 'absent-' . $number, range(1, $count));
}

function createPresenceTable(string $type): void
{
    Schema::create('things', static function (Blueprint $table) use ($type): void {
        $table->id();
        $table->boolean('active')->default(true);

        match ($type) {
            'nocase' => $table->string('value')->collation('nocase'),
            'integer' => $table->integer('value'),
            'float' => $table->float('value'),
            default => $table->string('value'),
        };
    });
}

/**
 * @param  array<mixed>  $values
 * @return list<string>
 */
function presenceMatchesOfLaravel(array $values): array
{
    $verifier = resolve(DatabasePresenceVerifier::class);

    return sortedAsText(array_filter($values, static fn (mixed $value): bool => is_string($value) && $verifier->getCount('things', 'value', $value) > 0));
}

/**
 * @param  array<mixed>  $values
 * @return list<string>
 */
function presenceMatchesOfBatch(array $values): array
{
    return sortedAsText(BatchPresenceQuery::run(null, 'things', 'value', array_values($values), []));
}

/**
 * @param  array<mixed>  $values
 * @return list<string>
 */
function sortedAsText(array $values): array
{
    $texts = array_values(array_filter($values, is_string(...)));
    sort($texts, SORT_STRING);

    return $texts;
}

it('matches the values that Laravel matches', function (string $type, array $stored, array $values): void {
    createPresenceTable($type);
    DB::table('things')->insert(array_map(static fn (mixed $value): array => ['value' => $value], $stored));

    $values = [...$values, ...absentPresenceValues()];
    expect(presenceMatchesOfBatch($values))->toBe(presenceMatchesOfLaravel($values))->not->toBeEmpty();
})->with([
    'equal strings' => ['string', ['ann', 'bob', '05', '5'], ['ann', '05', 'Bob', '5 ', ' 5']],
    'a case-insensitive column' => ['nocase', ['ann', 'BOB'], ['ann', 'ANN', 'bob']],
    'an integer column' => ['integer', [5, 7, -3, 0], ['5', '05', '7.0', '-3', '-0', '0', '6', '1e1', '9007199254740993']],
    'a float column' => ['float', [1.5, 2, 0.1], ['1.5', '1.50', '2', '0.1', '0.10', '3']],
]);

it('compares a fraction in the database, because its text can be rounded', function (): void {
    createPresenceTable('float');
    DB::table('things')->insert(['value' => '0.12345678901234567']);

    $matched = BatchPresenceQuery::run(null, 'things', 'value', ['0.12345678901235', '0.12345678901234567', ...absentPresenceValues()], []);

    expect($matched)->toBe(['0.12345678901234567']);
});

it('replays the conditions and the ignored id in each query', function (): void {
    createPresenceTable('nocase');
    DB::table('things')->insert([['value' => 'ann', 'active' => true], ['value' => 'bob', 'active' => false], ['value' => 'eve', 'active' => true]]);

    $wheres = [['column' => 'active', 'operator' => '=', 'value' => '1']];

    expect(BatchPresenceQuery::run(null, 'things', 'value', ['ann', 'ANN', 'bob', 'BOB', 'eve', 'EVE', ...absentPresenceValues()], $wheres, '3'))->toBe(['ann', 'ANN']);
});

it('runs no more queries than the values need', function (array $values, int $queries): void {
    createPresenceTable('string');
    DB::table('things')->insert(array_map(static fn (int $number): array => ['value' => 'v' . $number], range(1, 60)));

    DB::flushQueryLog();
    DB::enableQueryLog();
    presenceMatchesOfBatch($values);

    expect(DB::getQueryLog())->toHaveCount($queries);
})->with([
    'a small batch' => [['v1', 'x'], 1],
    'all values are stored' => [array_map(static fn (int $number): string => 'v' . $number, range(1, 60)), 1],
    'no value is stored' => [absentPresenceValues(60), 1],
    'one value is not stored' => [['x', ...array_map(static fn (int $number): string => 'v' . $number, range(1, 60))], 2],
    'one value is stored' => [['v1', ...absentPresenceValues(60)], 2],
]);

it('runs one query for plain integers in an integer column', function (): void {
    createPresenceTable('integer');
    DB::table('things')->insert(array_map(static fn (int $number): array => ['value' => $number], range(1, 30)));

    DB::flushQueryLog();
    DB::enableQueryLog();
    $matched = BatchPresenceQuery::run(null, 'things', 'value', array_map(strval(...), range(1, 60)), []);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and($matched)->toBe(array_map(strval(...), range(1, 30)));
});

/** @return array<string, array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: bool}> the rules, the items and whether they pass */
function presenceItemCases(): array
{
    return [
        'stored values' => [['items.*.v' => 'required|string|exists:things,value'], [['v' => 'ann'], ['v' => 'bob']], true],
        'free values' => [['items.*.v' => 'required|string|unique:things,value'], [['v' => 'x'], ['v' => 'y']], true],
        'a missing value' => [['items.*.v' => 'required|string|exists:things,value'], [['v' => 'ann'], ['v' => 'x']], false],
        'a taken value' => [['items.*.v' => 'required|string|unique:things,value'], [['v' => 'x'], ['v' => 'ann']], false],
        'a null with nullable' => [['items.*.v' => 'nullable|exists:things,value'], [['v' => 'ann'], ['v' => null], [], ['v' => '']], true],
        'a null without nullable' => [['items.*.v' => 'exists:things,value'], [['v' => 'ann'], ['v' => null]], false],
        'absent and blank values' => [['items.*.v' => 'exists:things,value'], [['v' => 'ann'], [], ['v' => ''], ['v' => '  ']], true],
        'an optional value' => [['items.*.v' => 'sometimes|required|exists:things,value'], [['v' => 'ann'], []], true],
        'a list of values' => [['items.*.v' => 'array|exists:things,value'], [['v' => ['ann', 'bob']], ['v' => ['ann', 'x']]], false],
        'a boolean and a number' => [['items.*.v' => 'exists:things,id'], [['v' => true], ['v' => 2], ['v' => 1.0]], true],
        'exists and unique' => [['items.*.v' => 'exists:things,value|unique:things,value,1'], [['v' => 'ann'], ['v' => 'bob']], false],
        'a failing rule after exists' => [['items.*.v' => 'exists:things,value|max:2'], [['v' => 'ann']], false],
        'an ignored id' => [['items.*.v' => [Rule::unique('things', 'value')->ignore(1)]], [['v' => 'ann'], ['v' => 'x']], true],
        'an ignored text id' => [['items.*.v' => [Rule::unique('things', 'value')->ignore('ann', 'value')]], [['v' => 'ann'], ['v' => 'x']], true],
        'an ignored id with a quote' => [['items.*.v' => [Rule::unique('things', 'value')->ignore('o"neil', 'value')]], [['v' => 'o"neil'], ['v' => 'x']], true],
        'a condition with a space' => [['items.*.v' => [Rule::exists('things', 'id')->where('value', 'a b')]], [['v' => 4], ['v' => 4]], true],
        'the ignored text null, which Laravel reads as no id' => [['items.*.v' => [Rule::unique('things', 'value')->ignore('null', 'value')]], [['v' => 'null'], ['v' => 'x']], false],
        'a rule without a fast check' => [['items.*.v' => 'exists:things,value|prohibits:items.*.w', 'items.*.w' => 'string'], [['v' => 'ann'], ['v' => 'bob', 'w' => 'x']], false],
        'another field fails' => [['items.*.v' => 'exists:things,value', 'items.*.w' => 'integer'], [['v' => 'ann', 'w' => 'x'], ['v' => 'x', 'w' => 1]], false],
    ];
}

it('validates database rules on the items like Laravel', function (string $case): void {
    createPresenceTable('string');
    DB::table('things')->insert([['value' => 'ann'], ['value' => 'bob'], ['value' => 'o"neil'], ['value' => 'a b'], ['value' => 'null']]);
    [, $items, $passes] = presenceItemCases()[$case];

    assertEntryPointParity(static fn (): array => presenceItemCases()[$case][0], ['items' => $items], $passes);
})->with(array_keys(presenceItemCases()));

it('reads the ignored id of a unique rule from the whole data', function (mixed $rule): void {
    createPresenceTable('string');
    DB::table('things')->insert([['value' => 'ann'], ['value' => 'bob']]);
    $rules = ['items.*.v' => [$rule]];

    // The ids of the items must not count: one of them is no string, as in JSON.
    assertEntryPointParity($rules, ['items' => [['id' => 1, 'v' => 'ann'], ['id' => [1], 'v' => 'x']]], passes: false);
    assertEntryPointParity($rules, ['id' => '1', 'items' => [['id' => 2, 'v' => 'ann'], ['v' => 'x']]], passes: true);
})->with([
    'a string rule' => 'unique:things,value,[id]',
    'a rule object' => fn (): mixed => Rule::unique('things', 'value')->ignore('[id]'),
]);
