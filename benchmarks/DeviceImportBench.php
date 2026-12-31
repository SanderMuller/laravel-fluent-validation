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
 * A list with formats that Laravel's own methods check, and with a `distinct` field.
 */
#[Warmup(1)]
final class DeviceImportBench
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
        yield 'devices-100' => [100];
        yield 'devices-500' => [500];
        yield 'devices-1000' => [1000];
    }

    /** @return iterable<string, array{int}> */
    public static function size(): iterable
    {
        yield 'devices-500' => [500];
    }

    #[Before]
    public function prepare(int $count): void
    {
        Scenarios::boot();
        // Loads the classes and fills the compile caches, so the counted call measures validation.
        Scenarios::validate(Scenarios::deviceRules(), Scenarios::deviceData(2));

        $this->rules = Scenarios::deviceRules();
        $this->data = Scenarios::deviceData($count);

        $this->nativeRules = RuleSet::compile(RuleSet::from(Scenarios::deviceRules())->flattenRules());
        Scenarios::validateNative($this->nativeRules, Scenarios::deviceData(2));
    }

    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchGrowth(int $count): void
    {
        Scenarios::validate($this->rules, $this->data);
    }

    #[DataProvider('size')]
    #[ExpectedFor('devices-500', instructions: '15.44M', cycles: '16.87M', memory: '36.98KiB')]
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
    #[ExpectedFor('devices-500', instructions: '533.2M', cycles: '655.2M', memory: '5.128MiB')]
    public function benchNative(int $count): void
    {
        Scenarios::validateNative($this->nativeRules, $this->data);
    }
}
