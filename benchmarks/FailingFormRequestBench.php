<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Benchmarks;

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\Benchmarks\Support\ProductImportRequest;
use SanderMuller\FluentValidation\Benchmarks\Support\Scenarios;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\Attribute\Linear;
use Tally\Attribute\Warmup;

/**
 * The product import through a HasFluentRules form request, where every 10th
 * item fails. The request first validates with RuleSet's engine, and then on
 * the full path for the errors.
 */
#[Warmup(1)]
final class FailingFormRequestBench
{
    private ProductImportRequest $request;

    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'items-50' => [50];
        yield 'items-200' => [200];
        yield 'items-800' => [800];
    }

    /** @return iterable<string, array{int}> */
    public static function size(): iterable
    {
        yield 'items-500' => [500];
    }

    #[Before]
    public function prepare(int $count): void
    {
        Scenarios::boot();
        // Loads the classes and fills the compile caches, so the counted call measures validation.
        $this->validate($this->makeRequest(10));

        $this->request = $this->makeRequest($count);
    }

    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchGrowth(int $count): void
    {
        $this->validate(clone $this->request);
    }

    #[DataProvider('size')]
    #[ExpectedFor('items-500', instructions: '70.01M', cycles: '82.80M', memory: '1.497MiB')]
    public function benchValidate(int $count): void
    {
        $this->validate(clone $this->request);
    }

    private function validate(ProductImportRequest $request): void
    {
        try {
            $request->validateResolved();
        } catch (ValidationException) {
        }
    }

    private function makeRequest(int $count): ProductImportRequest
    {
        $request = ProductImportRequest::createFrom(Request::create('/import', 'POST', Scenarios::productData($count, 10)));
        $request->setContainer(app());
        $request->setRedirector(resolve(Redirector::class));

        return $request;
    }
}
