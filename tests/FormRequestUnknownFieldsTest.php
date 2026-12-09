<?php declare(strict_types=1);

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\FluentSchema;
use SanderMuller\FluentValidation\HasFluentRules;
use SanderMuller\FluentValidation\RuleSet;

/**
 * The errors of a form request with Laravel's check for unknown fields.
 *
 * @return array<array-key, mixed>
 */
function unknownFieldErrors(FormRequest $request): array
{
    FormRequest::failOnUnknownFields();

    try {
        $request->validateResolved();
    } catch (ValidationException $validationException) {
        return $validationException->errors();
    } finally {
        FormRequest::failOnUnknownFields(false);
    }

    return [];
}

/**
 * @return array<string, mixed>
 */
function unknownFieldFluentRules(): array
{
    return [
        'name' => FluentRule::string()->required(),
        'items' => FluentRule::array()->each(['name' => FluentRule::string()]),
        'meta' => FluentRule::array()->children(['a' => FluentRule::string()]),
        'tags' => FluentRule::array()->each(FluentRule::string()),
    ];
}

it('checks unknown fields against the fluent rules of a form request as Laravel does', function (string $source, string $input): void {
    if (version_compare(app()->version(), '13', '<')) {
        $this->markTestSkipped('Laravel 12 has no failOnUnknownFields().');
    }

    $data = ['name' => 'n', 'items' => [['name' => 'a']], 'meta' => ['a' => 'x'], 'tags' => ['t']];

    if ($input === 'unknown fields') {
        $data += ['extra' => 1];
        $data['items'][0]['x'] = 1;
        $data['meta']['b'] = 2;
    }

    $laravel = new class extends FormRequest {
        /** @return array<string, mixed> */
        public function rules(): array
        {
            return ['name' => ['required', 'string'], 'items' => ['array'], 'items.*.name' => ['string'], 'meta' => ['array'], 'meta.a' => ['string'], 'tags' => ['array'], 'tags.*' => ['string']];
        }
    };

    $request = match ($source) {
        'rules()' => createFormRequest(unknownFieldFluentRules(), $data),
        'rules() as a RuleSet' => bootFormRequest(new class extends FormRequest {
            use HasFluentRules;

            public function rules(): RuleSet
            {
                return RuleSet::from(unknownFieldFluentRules());
            }
        }, $data),
        'schema()' => createSchemaFormRequest(static fn (FluentSchema $schema): array => unknownFieldFluentRules(), $data),
        default => throw new InvalidArgumentException($source),
    };

    $expected = unknownFieldErrors(bootFormRequest($laravel, $data));

    expect(array_keys($expected))->toBe($input === 'unknown fields' ? ['items.0.x', 'meta.b', 'extra'] : [])
        ->and(unknownFieldErrors($request))->toBe($expected);
})->with([
    'rules()',
    'rules() as a RuleSet',
    'schema()',
])->with([
    'known fields',
    'unknown fields',
]);
