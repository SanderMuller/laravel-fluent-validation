<?php declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Validator;
use SanderMuller\FluentValidation\Tests\Fixtures\AfterHookFluentFormRequest;
use SanderMuller\FluentValidation\Tests\Fixtures\AfterHookFluentValidator;
use SanderMuller\FluentValidation\Tests\Fixtures\AfterMethodAfterHookFluentFormRequest;
use SanderMuller\FluentValidation\Tests\Fixtures\ExcludedItemAfterHookFluentFormRequest;
use SanderMuller\FluentValidation\Tests\Fixtures\WithValidatorAfterHookFluentFormRequest;

// =========================================================================
// The optimized validator removes the rules of the fields that pass a fast
// check before Laravel's loop. Laravel runs the after hooks inside passes(),
// so validated() and safe() in a hook must already see those rules again.
// =========================================================================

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

    // Laravel's validated() puts a key with wildcard children after the others,
    // the form request test asserts this against Laravel's own validator.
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

/** @param  class-string<AfterHookFluentFormRequest>  $class */
it('gives the fast-checked fields to safe() and validated() in a form request hook', function (string $class, array $data, array $expected): void {
    $request = $class::createFrom(Request::create('/test', 'POST', $data));
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));
    $request->validateResolved();

    $native = Validator::make($data, [
        'interactions' => ['array', 'max:400'],
        'interactions.*' => ['filled'],
        'questions' => ['array', 'max:400'],
        'questions.*' => ['filled'],
        'items' => ['array'],
        'items.*.n' => ['required', 'integer'],
        'timeShift' => ['nullable', 'numeric'],
        'note' => ['string', 'exclude_if:mode,skip'],
        'mode' => ['nullable', 'string'],
        'translate_content' => ['nullable', 'boolean'],
    ]);

    expect($request->validatedInHook)->toBe($expected)
        ->and($request->safeInHook)->toBe($expected)
        ->and($request->validated())->toBe($expected)
        ->and($native->validated())->toBe($expected);
})->with([
    'withValidator()' => WithValidatorAfterHookFluentFormRequest::class,
    'after()' => AfterMethodAfterHookFluentFormRequest::class,
])->with(afterHookCases());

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

// The expected arrays match Laravel, see FixtureFormRequestParityTest.
it('leaves the rules below an item that Laravel excludes out of validated() in a hook', function (array $data, array $expected): void {
    $request = ExcludedItemAfterHookFluentFormRequest::createFrom(Request::create('/test', 'POST', $data));
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));
    $request->validateResolved();

    expect($request->validatedInHook)->toBe($expected)
        ->and($request->safeInHook)->toBe($expected)
        ->and($request->validated())->toBe($expected);
})->with([
    'every item excluded' => [['items' => [['status' => 'drop', 'note' => 'n'], ['status' => 'drop']]], ['items' => []]],
    'the item with the key kept' => [['items' => [['status' => 'keep', 'note' => 'n'], ['status' => 'drop']]], ['items' => [['note' => 'n']]]],
]);
