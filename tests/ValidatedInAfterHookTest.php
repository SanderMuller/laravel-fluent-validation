<?php declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use SanderMuller\FluentValidation\Tests\Fixtures\AfterHookFluentFormRequest;
use SanderMuller\FluentValidation\Tests\Fixtures\AfterHookFluentValidator;
use SanderMuller\FluentValidation\Tests\Fixtures\AfterMethodAfterHookFluentFormRequest;
use SanderMuller\FluentValidation\Tests\Fixtures\WithValidatorAfterHookFluentFormRequest;

// =========================================================================
// The optimized validator removes the rules of the fields that pass a fast
// check before Laravel's loop. Laravel runs the after hooks inside passes(),
// so validated() and safe() in a hook must already see those rules again.
// =========================================================================

/**
 * @param  class-string<AfterHookFluentFormRequest>  $class
 * @param  array<string, mixed>  $data
 */
function validatedAfterHookRequest(string $class, array $data): AfterHookFluentFormRequest
{
    $request = $class::createFrom(Request::create('/test', 'POST', $data));
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));
    $request->validateResolved();

    return $request;
}

/** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
function afterHookCases(): array
{
    $data = [
        'interactions' => [11, 12, 13],
        'questions' => [],
        'items' => [['n' => 1], ['n' => 2]],
        'timeShift' => 5,
        'note' => 'text',
        'translate_content' => true,
    ];

    // Laravel's validated() puts a key with wildcard children after the others.
    return [
        'an exclude rule that fires' => [
            [...$data, 'mode' => 'skip'],
            [
                'questions' => [],
                'timeShift' => 5,
                'mode' => 'skip',
                'translate_content' => true,
                'interactions' => [11, 12, 13],
                'items' => [['n' => 1], ['n' => 2]],
            ],
        ],
        'an exclude rule that does not fire' => [
            [...$data, 'mode' => 'keep'],
            [
                'questions' => [],
                'timeShift' => 5,
                'note' => 'text',
                'mode' => 'keep',
                'translate_content' => true,
                'interactions' => [11, 12, 13],
                'items' => [['n' => 1], ['n' => 2]],
            ],
        ],
    ];
}

foreach ([
    'withValidator()' => WithValidatorAfterHookFluentFormRequest::class,
    'after()' => AfterMethodAfterHookFluentFormRequest::class,
] as $hook => $class) {
    foreach (afterHookCases() as $name => [$data, $expected]) {
        it("gives the fast-checked fields to safe() and validated() in a form request hook from {$hook}: {$name}", function () use ($class, $data, $expected): void {
            $request = validatedAfterHookRequest($class, $data);

            expect($request->validatedInHook)->toBe($expected)
                ->and($request->safeInHook)->toBe($expected)
                ->and($request->translateInHook)->toBeTrue()
                ->and($request->validated())->toBe($expected);
        });
    }
}

it('gives the fast-checked fields to validated() in a FluentValidator after hook', function (string $mode, array $expected): void {
    $validator = new AfterHookFluentValidator([
        'questions' => [],
        'items' => [['n' => 1], ['n' => 2]],
        'note' => 'text',
        'mode' => $mode,
        'translate_content' => true,
    ]);

    // Not made by the factory, so validated() keeps the rule order.
    expect($validator->passes())->toBeTrue()
        ->and($validator->validatedInHook)->toBe($expected)
        ->and($validator->validated())->toBe($expected);
})->with([
    'an exclude rule that fires' => ['skip', [
        'questions' => [],
        'items' => [['n' => 1], ['n' => 2]],
        'mode' => 'skip',
        'translate_content' => true,
    ]],
    'an exclude rule that does not fire' => ['keep', [
        'questions' => [],
        'items' => [['n' => 1], ['n' => 2]],
        'note' => 'text',
        'mode' => 'keep',
        'translate_content' => true,
    ]],
]);
