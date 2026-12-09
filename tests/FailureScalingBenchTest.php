<?php declare(strict_types=1);

use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentValidator;

/**
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $rules
 */
function failureScalingMilliseconds(array $data, array $rules): float
{
    $best = INF;

    // The best of three runs, so that one slow run does not fail the ratio.
    for ($run = 0; $run < 3; ++$run) {
        $start = hrtime(true);
        (new class ($data, $rules) extends FluentValidator {})->passes();
        $best = min($best, (hrtime(true) - $start) / 1e6);
    }

    return $best;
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
