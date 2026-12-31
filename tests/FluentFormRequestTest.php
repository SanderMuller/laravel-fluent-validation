<?php declare(strict_types=1);

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\OptimizedValidator;
use SanderMuller\FluentValidation\RuleSet;

// =========================================================================
// Unit: OptimizedValidator fast check compilation
// =========================================================================

it('builds fast checks for simple string rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.name' => 'string|required|max:255',
    ]);

    expect($checks)->toHaveKey('items.*.name')
        ->and($checks['items.*.name']('hello'))->toBeTrue()
        ->and($checks['items.*.name'](''))->toBeFalse()
        ->and($checks['items.*.name'](null))->toBeFalse()
        ->and($checks['items.*.name'](123))->toBeFalse();
});

it('builds fast checks for numeric rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.qty' => 'numeric|required|min:1|max:100',
    ]);

    expect($checks)->toHaveKey('items.*.qty')
        ->and($checks['items.*.qty'](50))->toBeTrue()
        ->and($checks['items.*.qty'](0))->toBeFalse()
        ->and($checks['items.*.qty'](101))->toBeFalse()
        ->and($checks['items.*.qty']('not a number'))->toBeFalse();
});

it('builds fast checks for boolean rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.active' => 'required|boolean',
    ]);

    expect($checks)->toHaveKey('items.*.active')
        ->and($checks['items.*.active'](true))->toBeTrue()
        ->and($checks['items.*.active'](false))->toBeTrue()
        ->and($checks['items.*.active'](1))->toBeTrue()
        ->and($checks['items.*.active'](0))->toBeTrue()
        ->and($checks['items.*.active']('0'))->toBeTrue()
        ->and($checks['items.*.active']('1'))->toBeTrue()
        ->and($checks['items.*.active']('yes'))->toBeFalse();
});

it('builds fast checks for integer rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.count' => 'required|integer|min:0',
    ]);

    expect($checks)->toHaveKey('items.*.count')
        ->and($checks['items.*.count'](5))->toBeTrue()
        ->and($checks['items.*.count'](0))->toBeTrue()
        ->and($checks['items.*.count'](-1))->toBeFalse();
});

it('skips fast checks for object rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.email' => ['string', 'required', new Unique('users')],
    ]);

    expect($checks)->not->toHaveKey('items.*.email');
});

it('fast-checks date comparison rules with literal dates', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.starts_at' => 'required|date|after:today',
    ]);

    expect($checks)->toHaveKey('items.*.starts_at');
});

it('skips fast checks for date comparison rules with field references', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.ends_at' => 'required|date|after:starts_at',
    ]);

    // 'starts_at' is not a date literal — strtotime returns false
    expect($checks)->not->toHaveKey('items.*.ends_at');
});

it('fast-checks size rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.code' => 'required|string|size:6',
    ]);

    expect($checks)->toHaveKey('items.*.code')
        ->and($checks['items.*.code']('abcdef'))->toBeTrue()
        ->and($checks['items.*.code']('abcde'))->toBeFalse();
});

it('fast-checks between with integer and decimal bounds like Laravel', function (string $rule, int|float $value): void {
    $checks = OptimizedValidator::buildFastChecks(['items.*.n' => $rule]);

    expect($checks)->toHaveKey('items.*.n')
        ->and($checks['items.*.n']($value))->toBe(validator(['n' => $value], ['n' => $rule])->passes());
})->with([
    'integer bounds, inside' => ['required|numeric|between:1,10', 5],
    'integer bounds, above' => ['required|numeric|between:1,10', 11],
    'decimal bounds, inside' => ['required|numeric|between:0.5,2', 1.5],
    'decimal bounds, below' => ['required|numeric|between:0.5,2', 0.4],
]);

it('intersects between with min and max in either order', function (string $rule, int $value, bool $passes): void {
    $checks = OptimizedValidator::buildFastChecks(['items.*.n' => $rule]);

    expect($checks['items.*.n']($value))->toBe($passes)
        ->and($passes)->toBe(validator(['n' => $value], ['n' => $rule])->passes());
})->with([
    'later min cannot widen' => ['numeric|between:5,10|min:0', 3, false],
    'earlier min cannot widen' => ['numeric|min:0|between:5,10', 3, false],
    'later max narrows' => ['numeric|between:0,10|max:3', 5, false],
    'inside all bounds' => ['numeric|between:0,10|max:3', 2, true],
]);

it('fast-checks array rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.tags' => 'required|array',
    ]);

    expect($checks)->toHaveKey('items.*.tags');
});

it('skips fast checks for unknown rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.code' => 'required|string|unknown_rule:ABC',
    ]);

    expect($checks)->not->toHaveKey('items.*.code');
});

it('handles nullable values in fast checks', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.notes' => 'nullable|string|max:1000',
    ]);

    expect($checks)->toHaveKey('items.*.notes')
        ->and($checks['items.*.notes'](null))->toBeTrue()
        ->and($checks['items.*.notes']('some note'))->toBeTrue()
        ->and($checks['items.*.notes'](str_repeat('x', 1001)))->toBeFalse();
});

it('handles in: values in fast checks', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.role' => 'required|string|in:admin,editor,viewer',
    ]);

    expect($checks)->toHaveKey('items.*.role')
        ->and($checks['items.*.role']('admin'))->toBeTrue()
        ->and($checks['items.*.role']('editor'))->toBeTrue()
        ->and($checks['items.*.role']('superadmin'))->toBeFalse();
});

it('builds fast checks for multiple patterns independently', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.name' => 'string|required|max:255',
        'items.*.qty' => 'numeric|required|min:1',
        'items.*.email' => 'required|string|email', // not fast-checkable
    ]);

    expect($checks)->toHaveKeys(['items.*.name', 'items.*.qty', 'items.*.email']);
});

// =========================================================================
// Regression: isset() with false values (the core bug we found)
// =========================================================================

it('does not skip validation for attributes that fail the fast check', function (): void {
    // This regression test covers the bug where isset($array['key']) returns
    // true for false values in PHP, causing all rules after the first to be
    // skipped for attributes that failed the fast check.
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->min(5),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Jo'], // Should fail min:5
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // The fast check correctly identifies 'Jo' as failing (len 2 < min 5).
    // The bug was: after the fast check stored false, isset(false) returned true,
    // causing the required and min:5 rules to be skipped entirely.
    expect($validator->fails())->toBeTrue();
    expect($validator->errors()->has('items.0.name'))->toBeTrue();
});

// =========================================================================
// Unit: FluentFormRequest createDefaultValidator
// =========================================================================

it('creates an OptimizedValidator from FluentFormRequest', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->min(2),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'John'],
                ['name' => 'Jane'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    /** @var Validator $validator */
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator)->toBeInstanceOf(OptimizedValidator::class)
        ->and($validator->passes())->toBeTrue()
        ->and($validator->validated())->toHaveKeys(['items']);
});

it('validates correctly with fast-checkable wildcard rules', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string('Name')->required()->max(255),
                'qty' => FluentRule::numeric('Quantity')->required()->min(1),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Widget', 'qty' => 5],
                ['name' => 'Gadget', 'qty' => 10],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeFalse()
        ->and($validator->validated()['items'])->toHaveCount(2);
});

it('reports errors correctly for invalid wildcard data', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->min(5),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Jo'],
                ['name' => 'Valid Name'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toContain('items.0.name')->not->toContain('items.1.name');
});

it('handles mixed fluent and string rules', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'title' => 'required|string|max:255',
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->min(2),
            ]),
        ],
        data: [
            'title' => 'My Import',
            'items' => [
                ['name' => 'John'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeFalse()
        ->and($validator->validated())->toHaveKeys(['title', 'items']);
});

it('works with non-fast-checkable rules falling through to Laravel', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'email' => FluentRule::email()->required(),
            ]),
        ],
        data: [
            'items' => [
                ['email' => 'valid@example.com'],
                ['email' => 'not-an-email'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('items.1.email'))->toBeTrue();
    // Valid email should not produce a false positive.
    expect($validator->errors()->has('items.0.email'))->toBeFalse();
});

it('extracts labels and messages correctly', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string('Full Name')->required()->message('Name is required'),
            ]),
        ],
        data: [
            'items' => [
                ['name' => ''],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('items.0.name'))->toBe('Name is required');
});

it('validated() returns all wildcard data even when fast-checked', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
                'qty' => FluentRule::numeric()->required()->min(1),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'A', 'qty' => 1],
                ['name' => 'B', 'qty' => 2],
                ['name' => 'C', 'qty' => 3],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeFalse();

    $validated = $validator->validated();
    expect($validated['items'])->toHaveCount(3)
        ->and($validated['items'][0]['name'])->toBe('A')
        ->and($validated['items'][2]['qty'])->toBe(3);
});

it('works with after() hooks on passing validation', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Valid'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    $afterCalled = false;
    $validator->after(function () use (&$afterCalled): void {
        $afterCalled = true;
    });

    expect($validator->fails())->toBeFalse()
        ->and($afterCalled)->toBeTrue();
});

it('after() hooks can add errors that cause validation to fail', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Valid'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    $validator->after(function (Validator $v): void {
        $v->errors()->add('items', 'Custom cross-field error from after hook');
    });

    // All rules pass, but after() added an error.
    expect($validator->fails())->toBeTrue();
    expect($validator->errors()->first('items'))->toBe('Custom cross-field error from after hook');
});

it('handles cross-field wildcard references correctly', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'start' => FluentRule::numeric()->required(),
                'end' => FluentRule::numeric()->required()->greaterThanOrEqualTo('items.*.start'),
            ]),
        ],
        data: [
            'items' => [
                ['start' => 1, 'end' => 5],
                ['start' => 10, 'end' => 3],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('items.1.end'))->toBeTrue();
    // The valid pair (start=1, end=5) should not error.
    expect($validator->errors()->has('items.0.end'))->toBeFalse();
    expect($validator->errors()->has('items.0.start'))->toBeFalse();
});

it('handles rules without wildcards', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'name' => FluentRule::string('Name')->required()->max(255),
            'email' => FluentRule::email('Email')->required(),
        ],
        data: [
            'name' => 'John',
            'email' => 'john@example.com',
        ],
    );

    $factory = resolve(Factory::class);
    /** @var Validator $validator */
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // Flat rules get fast checks too, so the form request uses OptimizedValidator.
    expect($validator)->toBeInstanceOf(OptimizedValidator::class);
    expect($validator->passes())->toBeTrue()
        ->and($validator->validated())->toHaveKeys(['name', 'email']);
});

// =========================================================================
// Edge cases: empty/missing data
// =========================================================================

it('handles empty wildcard arrays gracefully', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->each([
                'name' => FluentRule::string()->required(),
            ]),
        ],
        data: [
            'items' => [],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // Empty array with no 'required' on parent — passes. No fast checks invoked.
    expect($validator->fails())->toBeFalse();
});

it('fails required on empty wildcard arrays', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required(),
            ]),
        ],
        data: [
            'items' => [],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // Laravel's required rule fails on empty arrays (count < 1).
    expect($validator->fails())->toBeTrue();
    expect($validator->errors()->has('items'))->toBeTrue();
});

it('handles missing wildcard parent gracefully', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'title' => FluentRule::string()->required(),
            'items' => FluentRule::array()->each([
                'name' => FluentRule::string()->required(),
            ]),
        ],
        data: [
            'title' => 'Hello',
            // 'items' is missing entirely
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // Items is not required, so missing is fine. No fast checks invoked.
    expect($validator->fails())->toBeFalse();
    // validated() should include title but not items.
    $validated = $validator->validated();
    expect($validated)->toHaveKey('title')->not->toHaveKey('items');
});

// =========================================================================
// Edge cases: passes() called multiple times
// =========================================================================

it('resets fast check caches when passes() is called multiple times', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Valid'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // First call — should pass.
    expect($validator->fails())->toBeFalse();

    // Second call — should still pass (caches are reset).
    expect($validator->fails())->toBeFalse();
});

it('resets caches correctly when passes() transitions from pass to fail', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->min(3),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Valid'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    /** @var OptimizedValidator $validator */
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->passes())->toBeTrue();

    // Change data to invalid — passes() must re-evaluate fast checks.
    $validator->setData(['items' => [['name' => 'No']]]);
    expect($validator->passes())->toBeFalse()
        ->and($validator->errors()->has('items.0.name'))->toBeTrue();
});

it('resets caches correctly when passes() transitions from fail to pass', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->min(3),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'No'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    /** @var OptimizedValidator $validator */
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->passes())->toBeFalse()
        ->and($validator->errors()->has('items.0.name'))->toBeTrue();

    // Change data to valid — errors must clear and fast checks re-evaluate.
    $validator->setData(['items' => [['name' => 'Valid']]]);
    expect($validator->passes())->toBeTrue()
        ->and($validator->errors()->isEmpty())->toBeTrue();
});

// =========================================================================
// Edge cases: bail rule interaction
// =========================================================================

it('respects bail rule when fast check fails and falls through to Laravel', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->bail()->required()->min(3)->max(255),
            ]),
        ],
        data: [
            'items' => [
                ['name' => ''], // Fails required — bail should stop at first error
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue();
    // With bail, only one error should be reported (not both required and min:3).
    expect($validator->errors()->get('items.0.name'))->toHaveCount(1);
});

it('bail prevents closure from running when earlier rule fails', function (): void {
    $closureCalled = false;

    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
                'user_id' => FluentRule::numeric()->bail()->required()->integer()
                    ->rule(function (string $attribute, mixed $value, Closure $fail) use (&$closureCalled): void {
                        $closureCalled = true;
                    }),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Valid', 'user_id' => 'not-a-number'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('items.0.user_id'))->toBeTrue();
    // Closure added via ->rule() compiles after string constraints, so bail +
    // numeric stops validation before the closure runs.
    expect($closureCalled)->toBeFalse();
    // The fast-checkable name field should have no errors.
    expect($validator->errors()->has('items.0.name'))->toBeFalse();
});

it('closure runs when bail rules pass and value is valid', function (): void {
    $closureCalled = false;
    $closureValue = null;

    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
                'user_id' => FluentRule::numeric()->bail()->required()->integer()
                    ->rule(function (string $attribute, mixed $value, Closure $fail) use (&$closureCalled, &$closureValue): void {
                        $closureCalled = true;
                        $closureValue = $value;
                    }),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Valid', 'user_id' => 42],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeFalse();
    // All bail rules passed — closure should be called with the value.
    expect($closureCalled)->toBeTrue();
    expect($closureValue)->toBe(42);
});

it('fast check does not interfere with non-fast-checkable fields in same group', function (): void {
    $closureCalled = false;

    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),  // fast-checkable
                'score' => FluentRule::numeric()->required()->rule(function (string $attribute, mixed $value, Closure $fail) use (&$closureCalled): void {
                    $closureCalled = true;
                    if ($value > 100) {
                        $fail('Score must be 100 or less.');
                    }
                }),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Alice', 'score' => 150],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue();
    // Closure ran and added a custom error.
    expect($closureCalled)->toBeTrue();
    expect($validator->errors()->has('items.0.score'))->toBeTrue();
    // Fast-checked name field should pass without interference.
    expect($validator->errors()->has('items.0.name'))->toBeFalse();
});

// =========================================================================
// Edge cases: multiple wildcard groups
// =========================================================================

it('handles multiple independent wildcard groups', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'users' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
            ]),
            'products' => FluentRule::array()->required()->each([
                'title' => FluentRule::string()->required()->max(255),
                'price' => FluentRule::numeric()->required()->min(0),
            ]),
        ],
        data: [
            'users' => [
                ['name' => 'Alice'],
                ['name' => 'Bob'],
            ],
            'products' => [
                ['title' => 'Widget', 'price' => 9.99],
                ['title' => '', 'price' => -1], // Both fields invalid
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->not->toContain('users.0.name')->not->toContain('users.1.name')
        ->toContain('products.1.title')
        ->toContain('products.1.price');
});

// =========================================================================
// Edge cases: scalar each() rules
// =========================================================================

it('handles scalar each() rules', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'tags' => FluentRule::array()->required()->each(
                FluentRule::string()->required()->max(50),
            ),
        ],
        data: [
            'tags' => ['php', 'laravel', 'validation'],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeFalse()
        ->and($validator->validated()['tags'])->toHaveCount(3);
});

it('reports errors for invalid scalar each() items', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'tags' => FluentRule::array()->required()->each(
                FluentRule::string()->required()->min(3),
            ),
        ],
        data: [
            'tags' => ['php', 'ok', 'hi'], // 'ok' and 'hi' fail min:3
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('tags.1'))->toBeTrue()
        ->and($validator->errors()->has('tags.2'))->toBeTrue()
        ->and($validator->errors()->has('tags.0'))->toBeFalse();
});

// =========================================================================
// Edge cases: nested wildcards
// =========================================================================

it('handles nested each() rules', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'orders' => FluentRule::array()->required()->each([
                'items' => FluentRule::array()->required()->each([
                    'qty' => FluentRule::numeric()->required()->integer()->min(1),
                ]),
            ]),
        ],
        data: [
            'orders' => [
                ['items' => [['qty' => 2], ['qty' => 5]]],
                ['items' => [['qty' => 1]]],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeFalse();
});

it('reports errors in nested each() rules', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'orders' => FluentRule::array()->required()->each([
                'items' => FluentRule::array()->required()->each([
                    'qty' => FluentRule::numeric()->required()->integer()->min(1),
                ]),
            ]),
        ],
        data: [
            'orders' => [
                ['items' => [['qty' => 2], ['qty' => 0]]], // qty=0 fails min:1
                ['items' => [['qty' => 1]]],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('orders.0.items.1.qty'))->toBeTrue();
});

// =========================================================================
// Edge cases: mix of fast-checkable and non-fast-checkable in same group
// =========================================================================

it('fast-checks eligible fields while falling through for ineligible ones in the same group', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),  // fast-checkable
                'email' => FluentRule::email()->required(),             // NOT fast-checkable (email rule)
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'Alice', 'email' => 'alice@example.com'],
                ['name' => 'Bob', 'email' => 'not-an-email'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue();
    // names are valid (fast-checked), email on item 1 fails (Laravel fallback)
    expect($validator->errors()->keys())->toContain('items.1.email');
    expect($validator->errors()->keys())->not->toContain('items.0.name')->not->toContain('items.1.name');
});

// =========================================================================
// Edge cases: stopOnFirstFailure
// =========================================================================

it('respects stopOnFirstFailure with fast-checked attributes', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
                'qty' => FluentRule::numeric()->required()->min(1),
            ]),
        ],
        data: [
            'items' => [
                ['name' => '', 'qty' => 0],   // Both fields invalid
                ['name' => '', 'qty' => -1],   // Both fields invalid
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);
    $validator->stopOnFirstFailure();

    expect($validator->fails())->toBeTrue();
    // With stopOnFirstFailure, should have errors for only the first failing attribute.
    expect($validator->errors()->count())->toBeLessThanOrEqual(2);
});

// =========================================================================
// Edge cases: children() rules (non-wildcard nesting)
// =========================================================================

it('handles children() rules without wildcards', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'address' => FluentRule::field()->children([
                'street' => FluentRule::string()->required()->max(255),
                'city' => FluentRule::string()->required()->max(100),
            ]),
        ],
        data: [
            'address' => [
                'street' => '123 Main St',
                'city' => 'Springfield',
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeFalse()
        ->and($validator->validated()['address']['street'])->toBe('123 Main St');
});

it('reports errors in children() rules', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'address' => FluentRule::field()->children([
                'street' => FluentRule::string()->required()->max(255),
                'city' => FluentRule::string()->required()->max(100),
            ]),
        ],
        data: [
            'address' => [
                'street' => '',
                'city' => 'Springfield',
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('address.street'))->toBeTrue();
    // Valid sibling should not have errors.
    expect($validator->errors()->has('address.city'))->toBeFalse();
});

// =========================================================================
// Edge cases: sometimes() dynamic rules
// =========================================================================

it('works with sometimes() rules added after validator creation', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
                'type' => FluentRule::string()->required()->in(['book', 'dvd']),
            ]),
        ],
        data: [
            'items' => [
                ['name' => 'The Matrix', 'type' => 'dvd', 'isbn' => '1234'],
                ['name' => 'Dune', 'type' => 'book', 'isbn' => '5678'],
            ],
        ],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // Add a dynamic rule via sometimes().
    $validator->sometimes('items.*.isbn', 'required|string|min:10', fn (Fluent $input, Fluent $item): bool => $item->type === 'book');

    expect($validator->fails())->toBeTrue();
    // isbn '5678' is too short (min:10) for the book item.
    expect($validator->errors()->has('items.1.isbn'))->toBeTrue();
    // The dvd item's isbn should not be checked (sometimes() condition is false for dvd).
    expect($validator->errors()->has('items.0.isbn'))->toBeFalse();
    // No errors on fields unrelated to the sometimes() rule.
    expect($validator->errors()->has('items.0.name'))->toBeFalse();
    expect($validator->errors()->has('items.1.name'))->toBeFalse();
});

// =========================================================================
// Edge cases: date fast check (fast-checkable without comparisons)
// =========================================================================

it('fast-checks date rules', function (): void {
    $checks = OptimizedValidator::buildFastChecks([
        'items.*.created_at' => 'required|date',
    ]);

    expect($checks)->toHaveKey('items.*.created_at');
});

// =========================================================================
// Edge cases: accepted/declined fast check
// =========================================================================

it('fast checks accepted and declined rules', function (): void {
    $acceptedCheck = OptimizedValidator::buildFastChecks([
        'items.*.agreed' => 'required|accepted',
    ]);
    expect($acceptedCheck)->toHaveKey('items.*.agreed')
        ->and($acceptedCheck['items.*.agreed'](true))->toBeTrue()
        ->and($acceptedCheck['items.*.agreed']('yes'))->toBeTrue()
        ->and($acceptedCheck['items.*.agreed']('on'))->toBeTrue()
        ->and($acceptedCheck['items.*.agreed'](false))->toBeFalse()
        ->and($acceptedCheck['items.*.agreed']('no'))->toBeFalse();

    $declinedCheck = OptimizedValidator::buildFastChecks([
        'items.*.declined' => 'required|declined',
    ]);
    expect($declinedCheck)->toHaveKey('items.*.declined')
        ->and($declinedCheck['items.*.declined'](false))->toBeTrue()
        ->and($declinedCheck['items.*.declined']('no'))->toBeTrue()
        ->and($declinedCheck['items.*.declined']('off'))->toBeTrue()
        ->and($declinedCheck['items.*.declined'](true))->toBeFalse()
        ->and($declinedCheck['items.*.declined']('yes'))->toBeFalse();
});

// =========================================================================
// Edge cases: many items with sparse errors
// =========================================================================

it('correctly identifies the specific invalid item among many valid ones', function (): void {
    $items = [];
    for ($i = 0; $i < 50; ++$i) {
        $items[] = ['name' => 'Valid Name ' . $i, 'qty' => $i + 1];
    }

    // Make item 37 invalid.
    $items[37] = ['name' => '', 'qty' => 0];

    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
                'qty' => FluentRule::numeric()->required()->min(1),
            ]),
        ],
        data: ['items' => $items],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('items.37.name'))->toBeTrue()
        ->and($validator->errors()->has('items.37.qty'))->toBeTrue();
    // Ensure no false positives on valid items.
    expect($validator->errors()->has('items.0.name'))->toBeFalse();
    expect($validator->errors()->has('items.36.name'))->toBeFalse()
        ->and($validator->errors()->has('items.38.name'))->toBeFalse();
});

// =========================================================================
// Octane safety: factory resolver is never mutated
// =========================================================================

it('does not mutate the shared factory resolver (Octane-safe)', function (): void {
    $factory = resolve(Factory::class);
    $resolverProp = new ReflectionProperty(Illuminate\Validation\Factory::class, 'resolver');
    $resolverBefore = $resolverProp->getValue($factory);

    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required(),
            ]),
        ],
        data: ['items' => [['name' => 'Test']]],
    );

    (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // The factory's resolver must be untouched — no swap happened.
    $resolverAfter = $resolverProp->getValue($factory);
    expect($resolverAfter)->toBe($resolverBefore);

    // Factory still creates standard Validators for non-FluentRule code.
    $standardValidator = $factory->make(['x' => 'y'], ['x' => 'required']);
    expect($standardValidator)->not->toBeInstanceOf(OptimizedValidator::class);
});

it('OptimizedValidator inherits factory extensions from base validator', function (): void {
    $factory = resolve(Factory::class);

    // Register a custom extension on the factory.
    $factory->extend('test_custom_rule', fn () => true, 'Custom rule failed.');

    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
            ]),
        ],
        data: ['items' => [['name' => 'Test']]],
    );

    /** @var OptimizedValidator $validator */
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->passes())->toBeTrue();
});

it('OptimizedValidator copies container and excludeUnvalidatedArrayKeys from factory', function (): void {
    $factory = resolve(Factory::class);

    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
            ]),
        ],
        data: ['items' => [['name' => 'Test']]],
    );

    /** @var OptimizedValidator $validator */
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // Container should be set (needed for class-based rule extensions).
    $containerProp = new ReflectionProperty(Validator::class, 'container');
    expect($containerProp->getValue($validator))->not->toBeNull();

    // excludeUnvalidatedArrayKeys should be set on the OptimizedValidator.
    $excludeProp = new ReflectionProperty(Validator::class, 'excludeUnvalidatedArrayKeys');
    expect($excludeProp->getValue($validator))->toBeBool();
});

it('preserves a preconfigured custom factory resolver', function (): void {
    $factory = resolve(Factory::class);

    // Set a custom resolver on the factory (simulates app-level customization).
    // Wrap the flag in a tiny class so PHPStan tracks the mutation through
    // the closure — raw `use (&$bool)` loses the write in static analysis,
    // and stdClass + @var narrowing hits "property not writable".
    $state = new class {
        public bool $customCalled = false;
    };
    $factory->resolver(function (Translator $translator, array $data, array $rules, array $messages, array $attributes) use ($state): Validator {
        $state->customCalled = true;

        return new Validator($translator, $data, $rules, $messages, $attributes);
    });

    $formRequest = createFluentFormRequest(
        rules: [
            'items' => FluentRule::array()->required()->each([
                'name' => FluentRule::string()->required()->max(255),
            ]),
        ],
        data: ['items' => [['name' => 'Test']]],
    );

    (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    // The custom resolver must still be active — not replaced or cleared.
    $resolverProp = new ReflectionProperty(Illuminate\Validation\Factory::class, 'resolver');
    expect($resolverProp->getValue($factory))->not->toBeNull();

    // Creating a standard validator should still use the custom resolver.
    // Reset the flag and prove the resolver survived FluentFormRequest's setup.
    $state->customCalled = false;
    $factory->make(['x' => 'y'], ['x' => 'required']);

    // At runtime the resolver closure sets customCalled=true — proving the
    // custom resolver survived FluentFormRequest's setup.
    expect($state->customCalled)->toBeTrue();
});

// =========================================================================
// Integration: full HTTP request through the framework
// =========================================================================

it('validates a POST request through FluentFormRequest', function (): void {
    Route::post('/test-fluent-form-request', function (Request $request) {
        $formRequest = createFluentFormRequest(
            rules: [
                'items' => FluentRule::array()->required()->each([
                    'name' => FluentRule::string()->required()->min(2),
                ]),
            ],
            data: $request->all(),
        );

        $factory = resolve(Factory::class);
        $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

        return response()->json($validator->validated());
    });

    $response = $this->postJson('/test-fluent-form-request', [
        'items' => [
            ['name' => 'John'],
            ['name' => 'Jane'],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonCount(2, 'items');
});

it('returns 422 for invalid data through FluentFormRequest', function (): void {
    Route::post('/test-fluent-form-request-fail', function (Request $request) {
        $formRequest = createFluentFormRequest(
            rules: [
                'items' => FluentRule::array()->required()->each([
                    'name' => FluentRule::string()->required()->min(5),
                ]),
            ],
            data: $request->all(),
        );

        $factory = resolve(Factory::class);
        $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return response()->json($validator->validated());
    });

    $response = $this->postJson('/test-fluent-form-request-fail', [
        'items' => [
            ['name' => 'Jo'],
        ],
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['items.0.name']);
});

// =========================================================================
// stopOnFirstFailure and precognitive support
// =========================================================================

it('respects stopOnFirstFailure on the FormRequest', function (): void {
    $formRequest = new class extends FluentFormRequest {
        protected $stopOnFirstFailure = true;

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return [
                'name' => FluentRule::string()->required()->max(255),
                'email' => FluentRule::email()->required(),
            ];
        }
    };

    $request = Request::create('/test', 'POST', []);
    $instance = $formRequest::createFrom($request);
    $instance->setContainer(app());
    $instance->setRedirector(resolve(Redirector::class));

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($instance);

    expect($validator->passes())->toBeFalse();
    // With stopOnFirstFailure, only the first failing field should have errors
    expect($validator->errors()->keys())->toHaveCount(1);
});

it('does not stop on first failure by default', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'name' => FluentRule::string()->required()->max(255),
            'email' => FluentRule::email()->required(),
        ],
        data: [],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeTrue();
    // Without stopOnFirstFailure, both fields should have errors
    expect($validator->errors()->keys())->toHaveCount(2);
});

it('validates only the requested fields of a precognitive FormRequest', function (): void {
    $formRequest = createFluentFormRequest(
        rules: [
            'name' => FluentRule::string()->required()->min(2),
            'email' => FluentRule::email()->required(),
        ],
        data: ['name' => 'J', 'email' => 'jane'],
    );
    $formRequest->attributes->set('precognitive', true);
    $formRequest->headers->set('Precognition-Validate-Only', 'name');

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator)->toBeInstanceOf(OptimizedValidator::class)
        ->and($validator->fails())->toBeTrue()
        ->and($validator->errors()->keys())->toBe(['name']);
});

// =========================================================================
// Helper
// =========================================================================

// =========================================================================
// HasFluentRules — auto-unwrap RuleSet returned from rules()
// =========================================================================

it('auto-unwraps a RuleSet returned from rules()', function (): void {
    $formRequest = new class extends FluentFormRequest {
        public static RuleSet $testRuleSet;

        public function rules(): RuleSet
        {
            return self::$testRuleSet;
        }
    };

    $formRequest::$testRuleSet = RuleSet::from([
        'name' => FluentRule::string()->required()->min(2),
    ]);

    $request = Request::create('/test', 'POST', ['name' => 'Ada']);
    $instance = $formRequest::createFrom($request);
    $instance->setContainer(app());
    $instance->setRedirector(resolve(Redirector::class));

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($instance);

    expect($validator->passes())->toBeTrue()
        ->and($validator->validated())->toBe(['name' => 'Ada']);
});

it('still accepts a plain array from rules() (no regression)', function (): void {
    $formRequest = createFluentFormRequest(
        rules: ['name' => FluentRule::string()->required()],
        data: ['name' => 'Ada'],
    );

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($formRequest);

    expect($validator->fails())->toBeFalse();
});

it('auto-unwraps a RuleSet built via fluent chain in rules()', function (): void {
    $formRequest = new class extends FluentFormRequest {
        public function rules(): RuleSet
        {
            return RuleSet::make()
                ->field('name', FluentRule::string()->required())
                ->merge(['email' => FluentRule::email()->required()]);
        }
    };

    $request = Request::create('/test', 'POST', ['name' => 'Ada', 'email' => 'a@b.test']);
    $instance = $formRequest::createFrom($request);
    $instance->setContainer(app());
    $instance->setRedirector(resolve(Redirector::class));

    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($instance);

    expect($validator->passes())->toBeTrue();
});

/**
 * @param array<string, mixed> $rules
 * @param array<array-key, mixed> $data
 */
function createFluentFormRequest(array $rules, array $data): FormRequest
{
    $formRequest = new class extends FluentFormRequest {
        /** @var array<string, mixed> */
        public static array $testRules = [];

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return self::$testRules;
        }
    };

    $formRequest::$testRules = $rules;

    $request = Request::create('/test', 'POST', $data);
    $instance = $formRequest::createFrom($request);
    $instance->setContainer(app());
    $instance->setRedirector(resolve(Redirector::class));

    return $instance;
}

it('matches native for dependent and conditional rules in a form request', function (): void {
    $cases = [
        'boolean read by required_if' => [
            ['items.*.flag' => 'boolean', 'items.*.x' => 'required_if:items.*.flag,true'],
            ['items' => [['flag' => '1']]],
        ],
        'date_format read by after' => [
            ['items.*.start' => 'date_format:d/m/Y', 'items.*.end' => 'date_format:Y-m-d|after:items.*.start'],
            ['items' => [['start' => '01/12/2025', 'end' => '2025-06-01']]],
        ],
        'numeric read by gt' => [
            ['items.*.n' => 'numeric', 'items.*.m' => 'string|gt:items.*.n'],
            ['items' => [['n' => '10', 'm' => 'abc']]],
        ],
        'date field without a read rule' => [
            ['items.*.start' => 'required|date', 'items.*.end' => 'required|date|after:items.*.start'],
            ['items' => [['start' => '2025-01-01', 'end' => '2024-01-01'], ['start' => 'x', 'end' => '2026-01-01']]],
        ],
        'required_if tuple after an exclude tuple' => [
            ['items.*.name' => 'string', 'items.*.type' => 'required|string', 'items.*.x' => [['exclude_unless', 'items.*.type', 'a', 'b'], ['required_if', 'items.*.type', 'a'], 'nullable', 'string']],
            ['items' => [['name' => 'n', 'type' => 'a']]],
        ],
        'conditional field read by required_if' => [
            ['items.*.type' => 'required|string', 'items.*.flag' => ['exclude_unless:items.*.type,a', 'boolean'], 'items.*.x' => 'required_if:items.*.flag,true'],
            ['items' => [['type' => 'a', 'flag' => '1']]],
        ],
    ];

    foreach ($cases as $case => [$rules, $data]) {
        $instance = createFluentFormRequest($rules, $data);
        $factory = resolve(Factory::class);
        $validator = (fn () => $this->createDefaultValidator($factory))->call($instance);

        expect($validator->errors()->keys())->toBe(validator($data, $rules)->errors()->keys(), $case);
    }
});

it('parses plain string rules in a form request like the factory', function (): void {
    $rules = [
        'items' => 'required|array',
        'items.*.name' => 'required|string|max:5',
        'items.*.qty' => 'required|integer|min:1',
        'items.*.code' => 'required|string',
    ];
    $data = ['items' => [['name' => 'a', 'qty' => 1, 'code' => 'x'], ['name' => 'toolong', 'qty' => 0, 'code' => 'y']]];

    $instance = createFluentFormRequest($rules, $data);
    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($instance);
    $native = validator($data, $rules);

    expect($validator)->toBeInstanceOf(OptimizedValidator::class);
    assert($validator instanceof OptimizedValidator);
    expect($validator->getRules())
        ->toBe($native->getRules())
        ->and($validator->errors()->toArray())->toBe($native->errors()->toArray());
});

it('returns validated data in rule order after conditional fast checks', function (): void {
    $rules = [
        'items.*.type' => ['required', 'string'],
        'items.*.size' => [['exclude_unless', 'items.*.type', 'a'], 'integer'],
        'items.*.title' => ['nullable', 'string'],
    ];
    $data = ['items' => [['type' => 'a', 'size' => 2, 'title' => 't'], ['type' => 'b', 'size' => 3, 'title' => 'u']]];

    $instance = createFluentFormRequest($rules, $data);
    $instance->validateResolved();

    expect(json_encode($instance->validated()))->toBe(json_encode(validator($data, $rules)->validated()));
});

it('fast-checks array values in a form request like native', function (): void {
    $rules = [
        'orders' => 'required|array',
        'orders.*.lines' => 'required|array|min:2',
        'orders.*.lines.*.qty' => 'required|integer',
    ];
    $data = ['orders' => [['lines' => [['qty' => 1], ['qty' => 2]]], ['lines' => [['qty' => 1]]], ['lines' => []]]];

    $instance = createFluentFormRequest($rules, $data);
    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($instance);

    expect($validator->errors()->toArray())->toBe(validator($data, $rules)->errors()->toArray());
});

it('fast-checks array rules in a form request like native', function (): void {
    $rules = [
        'items.*.kind' => ['required', 'string', Rule::in(['a', 'b|c'])],
        'items.*.code' => ['nullable', 'string', 'regex:/^(x|y)$/'],
        'items.*.qty' => ['nullable', 'integer', 'min:1'],
    ];
    $data = ['items' => [['kind' => 'a', 'code' => 'x', 'qty' => 2], ['kind' => 'b|c', 'code' => 'z', 'qty' => 0], ['kind' => 'b', 'code' => 'y']]];

    $instance = createFluentFormRequest($rules, $data);
    $factory = resolve(Factory::class);
    $validator = (fn () => $this->createDefaultValidator($factory))->call($instance);

    expect($validator->errors()->toArray())->toBe(validator($data, $rules)->errors()->toArray());
});
