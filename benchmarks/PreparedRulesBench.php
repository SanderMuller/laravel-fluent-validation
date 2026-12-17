<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks;

use SanderMuller\FluentValidation\Benchmarks\Support\Scenarios;
use SanderMuller\FluentValidation\RuleSet;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\Attribute\Linear;
use Tally\Attribute\Warmup;

/**
 * `RuleSet::prepare()`, which the Livewire and Filament traits call. It puts
 * the index of each entry in the rules that name another field of the entry.
 */
#[Warmup(1)]
final class PreparedRulesBench
{
    /** @var array<string, mixed> */
    private array $rules = [];

    /** @var array<string, mixed> */
    private array $data = [];

    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'entries-25' => [25];
        yield 'entries-100' => [100];
        yield 'entries-400' => [400];
    }

    /** @return iterable<string, array{int}> */
    public static function size(): iterable
    {
        yield 'entries-100' => [100];
    }

    #[Before]
    public function prepare(int $count): void
    {
        Scenarios::boot();
        // Loads the classes and fills the compile caches, so the counted call measures prepare() only.
        RuleSet::from(Scenarios::activityLogRules())->prepare(Scenarios::activityLogData(25));

        $this->rules = Scenarios::activityLogRules();
        $this->data = Scenarios::activityLogData($count);
    }

    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchGrowth(int $count): void
    {
        RuleSet::from($this->rules)->prepare($this->data);
    }

    #[DataProvider('size')]
    #[ExpectedFor('entries-100', instructions: '9.756M', cycles: '11.05M', memory: '488.4KiB')]
    public function benchPrepare(int $count): void
    {
        RuleSet::from($this->rules)->prepare($this->data);
    }
}
