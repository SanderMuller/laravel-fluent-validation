<?php declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use SanderMuller\FluentValidation\FluentSchema;
use SanderMuller\FluentValidation\FluentValidator;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\Tests\Fixtures\RejectedBeforeExistsFluentFormRequest;
use SanderMuller\FluentValidation\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

require_once __DIR__ . '/../src/Testing/PestExpectations.php';

/**
 * @param array<string, mixed> $data
 * @param array<string, mixed> $rules
 */
function makeValidator(array $data, array $rules): Validator
{
    return new Validator(
        new Translator(new ArrayLoader(), 'en'),
        $data,
        $rules
    );
}

/**
 * @param array<string, mixed> $rules
 * @param array<array-key, mixed> $data
 */
function createFormRequest(array $rules, array $data): FormRequest
{
    $formRequest = new class extends FormRequest {
        use HasFluentRules;

        /** @var array<string, mixed> */
        public static array $testRules = [];

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return self::$testRules;
        }
    };

    $formRequest::$testRules = $rules;

    return bootFormRequest($formRequest, $data);
}

/** @return array<mixed> */
function validatedFormRequestData(FormRequest $request): array
{
    $request->validateResolved();

    return $request->validated();
}

/**
 * The validated data, or else the errors.
 *
 * @param  Closure(): array<array-key, mixed>  $validate
 * @return array<array-key, mixed>
 */
function validationOutcome(Closure $validate): array
{
    try {
        return $validate();
    } catch (ValidationException $validationException) {
        return $validationException->errors();
    }
}

/**
 * The result without the key order of the data, which can differ.
 *
 * @param  Closure(): mixed  $validate
 */
function columnOutcome(Closure $validate): string
{
    try {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (is_array($value)) {
                ksort($value);

                return array_map($sort, $value);
            }

            return $value;
        };

        return 'validated: ' . serialize($sort($validate()));
    } catch (ValidationException $exception) {
        return 'errors: ' . serialize($exception->errors());
    } catch (Throwable $exception) {
        return $exception::class . ': ' . $exception->getMessage();
    }
}

/**
 * @param  array<string, mixed>  $rules
 * @param  array<string, mixed>  $data
 */
function assertColumnParity(array $rules, array $data): void
{
    expect(columnOutcome(static fn (): mixed => RuleSet::from($rules)->validate($data)))
        ->toBe(columnOutcome(static fn (): mixed => validator($data, $rules)->validate()));
}

/**
 * @param  array<array-key, mixed>  $array
 * @return array<string, mixed>
 */
function stringKeyed(array $array): array
{
    return array_filter($array, is_string(...), ARRAY_FILTER_USE_KEY);
}

/**
 * Laravel's validator, a rule set, a form request, a form request on the full
 * path and a FluentValidator give the same errors, or else the same validated
 * data.
 *
 * @param  array<string, mixed>|Closure(): array<string, mixed>  $rules  a closure makes new rules for each of them, for rules that keep state
 * @param  array<string, mixed>  $data
 */
function assertEntryPointParity(array|Closure $rules, array $data, bool $passes): void
{
    $rules = $rules instanceof Closure ? $rules : static fn (): array => $rules;
    // One run only: Laravel keeps the attributes it excluded, so a second run can give another result.
    $native = validator($data, $rules());
    $nativePasses = $native->passes();
    $expected = $nativePasses ? $native->validated() : $native->errors()->toArray();

    expect($nativePasses)->toBe($passes)
        ->and(validationOutcome(static fn (): array => RuleSet::from($rules())->validate($data)))->toBe($expected)
        ->and(validationOutcome(static function () use ($rules, $data): array {
            $request = createFormRequest($rules(), $data);
            $request->validateResolved();

            return (array) $request->validated();
        }))->toBe($expected)
        ->and(validationOutcome(static function () use ($rules, $data): array {
            $request = createFullPathFormRequest($rules(), $data);
            $request->validateResolved();

            return (array) $request->validated();
        }))->toBe($expected)
        ->and(validationOutcome(static function () use ($rules, $data): array {
            $validator = new class ($data, $rules()) extends FluentValidator {};
            $validator->excludeUnvalidatedArrayKeys = true;

            return $validator->validate();
        }))->toBe($expected);
}

function createStrictProductsTable(): void
{
    Schema::create('strict_products', static function (Blueprint $table): void {
        $table->temporary();
        $table->id();
        $table->smallInteger('level');
        $table->date('released_on');
    });

    DB::table('strict_products')->insert(['id' => 1, 'level' => 5, 'released_on' => '2024-01-01']);
}

/**
 * The fixture request and each entry point give Laravel's errors when a rule
 * before `exists` or `unique` rejects a value in every field. Needs
 * createStrictProductsTable().
 */
function assertRejectedBeforeExistsParity(): void
{
    $good = ['id' => '1', 'new_id' => '2', 'level' => 5, 'released_on' => '2024-01-01', 'reference' => '1'];
    $bad = ['id' => 'abc', 'new_id' => 'abc', 'level' => 70000, 'released_on' => 'abc', 'reference' => 'abc'];
    $data = ['items' => [$good, $bad]];

    $request = new RejectedBeforeExistsFluentFormRequest();
    $rules = RuleSet::compile(RuleSet::from($request->rules())->flattenRules());
    $errors = validationOutcome(static function () use ($request, $data): array {
        bootFormRequest($request, $data)->validateResolved();

        return [];
    });

    expect($errors)->toBe(validator($data, $rules)->errors()->toArray())
        ->and(array_keys($errors))->toBe(array_map(static fn (string $field): string => 'items.1.' . $field, array_keys($bad)));

    assertEntryPointParity($rules, $data, passes: false);
}

/**
 * createFormRequest() for a request that never validates with RuleSet's engine
 * first, as when `RuleSetFirstGate` does not allow it.
 *
 * @param array<string, mixed> $rules
 * @param array<array-key, mixed> $data
 */
function createFullPathFormRequest(array $rules, array $data): FormRequest
{
    $formRequest = new class extends FormRequest {
        use HasFluentRules;

        /** @var array<string, mixed> */
        public static array $testRules = [];

        /** @return array<string, mixed> */
        public function rules(): array
        {
            return self::$testRules;
        }

        protected function prevalidatedValidator(mixed ...$arguments): null
        {
            return null;
        }
    };

    $formRequest::$testRules = $rules;

    return bootFormRequest($formRequest, $data);
}

/**
 * Build a FormRequest that defines its rules through the FluentSchema
 * builder via a schema() method, mirroring createFormRequest().
 *
 * @param  Closure(FluentSchema): array<string, mixed>  $schema
 * @param  array<array-key, mixed>  $data
 */
function createSchemaFormRequest(Closure $schema, array $data): FormRequest
{
    $formRequest = new class extends FormRequest {
        use HasFluentRules;

        /** @var Closure(FluentSchema): array<string, mixed> */
        public static Closure $testSchema;

        /** @return array<string, mixed> */
        public function schema(FluentSchema $rules): array
        {
            return (self::$testSchema)($rules);
        }
    };

    $formRequest::$testSchema = $schema;

    return bootFormRequest($formRequest, $data);
}

/**
 * Resolve a configured FormRequest instance against a fake POST request,
 * wiring the container and redirector the way the framework would.
 *
 * @template T of FormRequest
 *
 * @param  T  $formRequest
 * @param  array<array-key, mixed>  $data
 * @return T
 */
function bootFormRequest(FormRequest $formRequest, array $data): FormRequest
{
    $request = Request::create('/test', 'POST', $data);
    $instance = $formRequest::createFrom($request);
    $instance->setContainer(app());
    $instance->setRedirector(resolve(Redirector::class));

    return $instance;
}
