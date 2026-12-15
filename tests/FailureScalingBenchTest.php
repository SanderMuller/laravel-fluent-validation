<?php declare(strict_types=1);

use Illuminate\Validation\Rule;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\RuleSet;

/**
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $rules
 */
function failureScalingMilliseconds(array $data, array $rules): float
{
    return bestCpuMilliseconds(static fn (): bool => (new class ($data, $rules) extends FluentValidator {})->passes());
}

/**
 * The best of three runs, so that one slow run does not fail the ratio. CPU
 * time does not count the time that other processes take.
 */
function bestCpuMilliseconds(Closure $run): float
{
    $best = INF;

    for ($attempt = 0; $attempt < 3; ++$attempt) {
        $start = cpuMilliseconds();
        $run();
        $best = min($best, cpuMilliseconds() - $start);
    }

    return $best;
}

function cpuMilliseconds(): float
{
    $usage = getrusage();

    if (! is_array($usage) || ! is_int($usage['ru_utime.tv_sec'] ?? null) || ! is_int($usage['ru_utime.tv_usec'] ?? null)) {
        throw new RuntimeException('getrusage() gives no user CPU time.');
    }

    return $usage['ru_utime.tv_sec'] * 1e3 + $usage['ru_utime.tv_usec'] / 1e3;
}

/**
 * The CPU time of `$run` with 800 and with 3,200 items. A linear path takes
 * about 4 times as long with 4 times the items, a quadratic one 16 times.
 *
 * @param  Closure(int): Closure  $run  makes the run for a number of items
 * @return array{float, float}
 */
function scalingMilliseconds(Closure $run): array
{
    bestCpuMilliseconds($run(50)); // warmup

    return [bestCpuMilliseconds($run(800)), bestCpuMilliseconds($run(3200))];
}

/**
 * @return array<string, string>
 */
function perItemKeys(int $n, string $format): array
{
    $keys = [];

    for ($index = 0; $index < $n; ++$index) {
        $keys[sprintf($format, $index)] = 'item ' . $index;
    }

    return $keys;
}

it('benchmarks a message for each item: linear in the number of failing items', function (): void {
    $run = static fn (int $n): float => failureScalingMilliseconds(
        ['items' => array_fill(0, $n, ['child' => ['n' => 'x']])],
        ['items.*.child' => FluentRule::array()->children(['n' => FluentRule::numeric()->message('Give a number.')])],
    );

    $run(50); // warmup
    $small = $run(800);
    $large = $run(1600);

    fprintf(STDERR, "\n  message for each item: N=800 %.0fms | N=1600 %.0fms\n", $small, $large);

    expect($large)->toBeLessThan($small * 3);
})->group('benchmark');

it('benchmarks excluded attributes: linear in the number of excluded items', function (): void {
    $run = static fn (int $n): float => failureScalingMilliseconds(
        ['items' => array_fill(0, $n, ['type' => 'y', 'flag' => true])],
        ['items.*.type' => 'required|string', 'items.*.flag' => 'exclude_unless:items.*.type,x|boolean', 'items.*.other' => 'required_if:items.*.flag,true'],
    );

    $run(50); // warmup
    $small = $run(800);
    $large = $run(1600);

    fprintf(STDERR, "\n  excluded attributes: N=800 %.0fms | N=1600 %.0fms\n", $small, $large);

    expect($large)->toBeLessThan($small * 3);
})->group('benchmark');

it('benchmarks a caller message for each item of a rule set: linear in the number of failing items', function (): void {
    [$small, $large] = scalingMilliseconds(static fn (int $n): Closure => static fn (): bool => RuleSet::from(['items.*.name' => 'required|string'])
        ->check(['items' => array_fill(0, $n, ['name' => ''])], perItemKeys($n, 'items.%d.name.required'))
        ->fails());

    fprintf(STDERR, "\n  rule set, caller message for each item: N=800 %.0fms | N=3200 %.0fms\n", $small, $large);

    expect($large)->toBeLessThan($small * 8);
})->group('benchmark');

it('benchmarks a caller attribute name for each item of another field: linear in the number of failing items', function (): void {
    [$small, $large] = scalingMilliseconds(static fn (int $n): Closure => static fn (): bool => (new class (
        ['items' => array_fill(0, $n, ['name' => '', 'title' => '', 'note' => '', 'code' => 'x'])],
        ['items.*.name' => 'required|string', 'items.*.title' => 'required|string', 'items.*.note' => 'required|string', 'items.*.code' => 'string'],
        [],
        perItemKeys($n, 'items.%d.code'),
    ) extends FluentValidator {})->passes());

    fprintf(STDERR, "\n  attribute name for each item of another field: N=800 %.0fms | N=3200 %.0fms\n", $small, $large);

    expect($large)->toBeLessThan($small * 8);
})->group('benchmark');

it('benchmarks a caller attribute name for each item of another field in a rule set: linear in the number of failing items', function (): void {
    [$small, $large] = scalingMilliseconds(static fn (int $n): Closure => static fn (): bool => RuleSet::from(['items.*.name' => 'required|string', 'items.*.title' => 'required|string', 'items.*.note' => 'required|string', 'items.*.code' => 'string'])
        ->check(['items' => array_fill(0, $n, ['name' => '', 'title' => '', 'note' => '', 'code' => 'x'])], [], perItemKeys($n, 'items.%d.code'))
        ->fails());

    fprintf(STDERR, "\n  rule set, attribute name for each item of another field: N=800 %.0fms | N=3200 %.0fms\n", $small, $large);

    expect($large)->toBeLessThan($small * 8);
})->group('benchmark');

it('benchmarks excluded attributes in a rule set that validates the expanded rules: linear in the number of excluded items', function (): void {
    // `exclude_unless` with a reference to the item makes the rule set validate the expanded rules in one validator.
    [$small, $large] = scalingMilliseconds(static fn (int $n): Closure => static fn (): bool => RuleSet::from(['items.*.type' => 'required|string', 'items.*.flag' => 'exclude_unless:items.*.type,x|boolean', 'items.*.other' => 'required_if:items.*.flag,true'])
        ->check(['items' => array_fill(0, $n, ['type' => 'y', 'flag' => true])])
        ->fails());

    fprintf(STDERR, "\n  rule set, excluded attributes: N=800 %.0fms | N=3200 %.0fms\n", $small, $large);

    expect($large)->toBeLessThan($small * 8);
})->group('benchmark');

it('benchmarks in_array over a list in the data: the items do not read the list again', function (string $entryPoint): void {
    $run = static function (int $n) use ($entryPoint): Closure {
        $values = array_values(perItemKeys($n, '%d'));
        $data = ['allowed' => $values, 'items' => array_map(static fn (string $value): array => ['pick' => $value], $values)];
        $rules = ['allowed' => 'array', 'allowed.*' => 'string', 'items' => 'array', 'items.*.pick' => 'required|in_array:allowed.*'];

        return $entryPoint === 'rule set'
            ? static fn (): bool => RuleSet::from($rules)->check($data)->passes()
            : static fn (): bool => (new class ($data, $rules) extends FluentValidator {})->passes();
    };

    [$small, $large] = scalingMilliseconds($run);

    fprintf(STDERR, "\n  in_array, %s: N=800 %.0fms | N=3200 %.0fms\n", $entryPoint, $small, $large);

    expect($large)->toBeLessThan($small * 10);
})->with(['rule set', 'fluent validator'])->group('benchmark');

it('benchmarks Rule::forEach() in a rule set: linear in the number of items', function (): void {
    [$small, $large] = scalingMilliseconds(static fn (int $n): Closure => static fn (): bool => RuleSet::from(['items.*' => Rule::forEach(static fn (): array => ['name' => 'required|string', 'qty' => 'integer'])])
        ->check(['items' => array_fill(0, $n, ['name' => 'a', 'qty' => 1])])
        ->passes());

    fprintf(STDERR, "\n  rule set, Rule::forEach(): N=800 %.0fms | N=3200 %.0fms\n", $small, $large);

    expect($large)->toBeLessThan($small * 8);
})->group('benchmark');
