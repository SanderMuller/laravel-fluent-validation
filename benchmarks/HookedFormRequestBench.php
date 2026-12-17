<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks;

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use SanderMuller\FluentValidation\Benchmarks\Support\HookedOrderRequest;
use SanderMuller\FluentValidation\Benchmarks\Support\Scenarios;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\Attribute\Linear;
use Tally\Attribute\Warmup;

/**
 * Nested orders through a HasFluentRules form request with an after() method
 * that reads the data and can add an error.
 */
#[Warmup(1)]
final class HookedFormRequestBench
{
    private HookedOrderRequest $request;

    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'orders-25' => [25];
        yield 'orders-100' => [100];
        yield 'orders-400' => [400];
    }

    /** @return iterable<string, array{int}> */
    public static function size(): iterable
    {
        yield 'orders-200' => [200];
    }

    #[Before]
    public function prepare(int $count): void
    {
        Scenarios::boot();
        // Loads the classes and fills the compile caches, so the counted call measures validation.
        $this->makeRequest(10)->validateResolved();

        $this->request = $this->makeRequest($count);
    }

    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchGrowth(int $count): void
    {
        (clone $this->request)->validateResolved();
    }

    #[DataProvider('size')]
    #[ExpectedFor('orders-200', instructions: '14.81M', cycles: '15.85M', memory: '43.36KiB')]
    public function benchValidate(int $count): void
    {
        (clone $this->request)->validateResolved();
    }

    private function makeRequest(int $count): HookedOrderRequest
    {
        $request = HookedOrderRequest::createFrom(Request::create('/import', 'POST', Scenarios::orderData($count)));
        $request->setContainer(app());
        $request->setRedirector(resolve(Redirector::class));

        return $request;
    }
}
