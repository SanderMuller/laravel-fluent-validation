<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks;

use SanderMuller\FluentValidation\Benchmarks\Support\Scenarios;
use SanderMuller\FluentValidation\RuleSet;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\Attribute\Linear;
use Tally\Attribute\RelativeTolerance;
use Tally\Attribute\Warmup;

/**
 * Wildcard items with Laravel's enum rule on a string field and on an integer field.
 */
#[Warmup(1)]
final class EnumImportBench
{
    /** @var array<string, mixed> */
    private array $rules = [];

    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array<string, mixed> */
    private array $nativeRules = [];

    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'tickets-100' => [100];
        yield 'tickets-500' => [500];
        yield 'tickets-2000' => [2000];
    }

    /** @return iterable<string, array{int}> */
    public static function size(): iterable
    {
        yield 'tickets-500' => [500];
    }

    #[Before]
    public function prepare(int $count): void
    {
        Scenarios::boot();
        // Loads the classes and fills the compile caches, so the counted call measures validation.
        Scenarios::validate(Scenarios::ticketRules(), Scenarios::ticketData(2));

        $this->rules = Scenarios::ticketRules();
        $this->data = Scenarios::ticketData($count);

        $this->nativeRules = RuleSet::compile(RuleSet::from(Scenarios::ticketRules())->flattenRules());
        Scenarios::validateNative($this->nativeRules, Scenarios::ticketData(2));
    }

    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchGrowth(int $count): void
    {
        Scenarios::validate($this->rules, $this->data);
    }

    #[DataProvider('size')]
    #[ExpectedFor('tickets-500', instructions: '8.373M', cycles: '9.229M', memory: '45.16KiB')]
    public function benchValidate(int $count): void
    {
        Scenarios::validate($this->rules, $this->data);
    }

    /**
     * The same rules through Laravel's own validator. The count follows the Laravel version
     * that CI installs, so it may change by up to 100 % before the case fails.
     */
    #[DataProvider('size')]
    #[RelativeTolerance(1.0)]
    #[ExpectedFor('tickets-500', instructions: '1.595B', cycles: '1.803B', memory: '960.3KiB')]
    public function benchNative(int $count): void
    {
        Scenarios::validateNative($this->nativeRules, $this->data);
    }
}
