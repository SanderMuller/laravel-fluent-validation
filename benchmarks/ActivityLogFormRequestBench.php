<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks;

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use SanderMuller\FluentValidation\Benchmarks\Support\ActivityLogRequest;
use SanderMuller\FluentValidation\Benchmarks\Support\Scenarios;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\Attribute\Linear;
use Tally\Attribute\Warmup;

/**
 * The activity log through a HasFluentRules form request, where most fields
 * pair requiredIf with excludeUnless on the same sibling action field.
 */
#[Warmup(1)]
final class ActivityLogFormRequestBench
{
    private ActivityLogRequest $request;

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
        yield 'entries-250' => [250];
    }

    #[Before]
    public function prepare(int $count): void
    {
        Scenarios::boot();
        // Loads the classes and fills the compile caches, so the counted call measures validation.
        $this->makeRequest(25)->validateResolved();

        $this->request = $this->makeRequest($count);
    }

    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchGrowth(int $count): void
    {
        (clone $this->request)->validateResolved();
    }

    #[DataProvider('size')]
    #[ExpectedFor('entries-250', instructions: '11.56M', cycles: '12.61M', memory: '171.2KiB')]
    public function benchValidate(int $count): void
    {
        (clone $this->request)->validateResolved();
    }

    private function makeRequest(int $count): ActivityLogRequest
    {
        $request = ActivityLogRequest::createFrom(Request::create('/import', 'POST', Scenarios::activityLogData($count)));
        $request->setContainer(app());
        $request->setRedirector(resolve(Redirector::class));

        return $request;
    }
}
