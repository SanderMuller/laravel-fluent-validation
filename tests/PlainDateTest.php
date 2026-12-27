<?php declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\FastCheck\PlainDate;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;

afterEach(fn () => date_default_timezone_set(config()->string('app.timezone')));

it('finds the same calendar dates as the parser of PHP', function (): void {
    $wrong = [];

    foreach (['1000', '1900', '2000', '2023', '2024', '9999', '0000', '0099'] as $year) {
        for ($month = 0; $month <= 13; $month++) {
            for ($day = 0; $day <= 32; $day++) {
                foreach (['', ' 10:30', 'T23:59:59'] as $time) {
                    $text = sprintf('%s-%02d-%02d%s', $year, $month, $day, $time);
                    $date = date_parse($text);
                    $expected = $date['error_count'] === 0 && is_int($date['month']) && is_int($date['day']) && is_int($date['year']) && checkdate($date['month'], $date['day'], $date['year']);

                    if ((PlainDate::isCalendarDate($text) ?? $expected) !== $expected) {
                        $wrong[] = $text;
                    }
                }
            }
        }
    }

    expect($wrong)
        ->toBeEmpty();
});

it('leaves other texts to the parser of PHP', function (string $text): void {
    expect(PlainDate::isCalendarDate($text))->toBeNull()
        ->and(PlainDate::roughTimestamp($text))->toBeNull();
})->with(['', 'today', '2025-6-1', '2025-13-01', '2025-01-00', '0099-01-01', '2025-01-01 24:00', '2025-01-01 10:60', '2025-01-01T10:00Z', "2025-01-01\n", '2025-01-01 +1 day']);

it('gives a rough timestamp less than two days from the real one', function (string $timezone): void {
    date_default_timezone_set($timezone);

    foreach (['1844-12-31', '1892-07-04', '1994-12-31 23:59:59', '2011-12-30', '2025-02-31', '2025-03-30 02:30', '2025-06-14T23:59'] as $date) {
        // Two rough timestamps that are far apart then keep their order.
        expect(PlainDate::roughTimestamp($date))->toBeBetween(strtotime($date) - 40 * 3600, strtotime($date) + 16 * 3600);
    }

    expect(PlainDate::areFarApart(0, 3 * 86400))->toBeFalse()
        ->and(PlainDate::areFarApart(3 * 86400 + 1, 0))->toBeTrue();
})->with(['UTC', 'Europe/Amsterdam', 'Pacific/Apia', 'Pacific/Kiritimati', 'Asia/Manila', 'America/Juneau', 'Pacific/Pago_Pago']);

it('compares dates of an item as Laravel does', function (string $timezone, string $rule): void {
    date_default_timezone_set($timezone);

    $dates = ['2011-12-28', '2011-12-29', '2011-12-29 23:59:59', '2011-12-30', '2011-12-30 10:00', '2011-12-31', '2011-12-31T00:00', '2012-01-02', '2012-01-03', '2012-02-31', '2012-03-02', '2013-01-01', 'nothing', null];
    $items = [];

    foreach ($dates as $start) {
        foreach ($dates as $end) {
            $items[] = ['start_date' => $start, 'end_date' => $end];
        }
    }

    $toField = RuleSet::from(['items' => FluentRule::array()->each([
        'start_date' => FluentRule::field(),
        'end_date' => FluentRule::date()->required()->rule("{$rule}:items.*.start_date"),
    ])]);
    $toDate = RuleSet::from(['items' => FluentRule::array()->each(['end_date' => FluentRule::date()->required()->rule("{$rule}:2011-12-31")])]);
    $laravel = static fn (string $parameter): array => Validator::make(['items' => $items], ['items.*.end_date' => ['required', 'date', "{$rule}:{$parameter}"]])->errors()->keys();

    expect($toField->check(['items' => $items])->errors()->keys())->toBe($laravel('items.*.start_date'))
        ->and($toDate->check(['items' => $items])->errors()->keys())->toBe($laravel('2011-12-31'));
})->with(['UTC', 'Pacific/Apia', 'America/New_York'])
    ->with(['after', 'after_or_equal', 'before', 'before_or_equal']);
