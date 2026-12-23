<?php declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Redirector;
use SanderMuller\FluentValidation\FluentFormRequest;
use SanderMuller\FluentValidation\FluentRule;
use SanderMuller\FluentValidation\RuleSet;
use SanderMuller\FluentValidation\ValidatedInput;

it('returns a validated file from safe()->file()', function (): void {
    $avatar = UploadedFile::fake()->create('avatar.png', 10);

    $safe = RuleSet::from([
        'avatar' => FluentRule::file()->required(),
        'name' => FluentRule::string()->required(),
    ])->check(['avatar' => $avatar, 'name' => 'John'])->safe();

    expect($safe->file('avatar'))->toBe($avatar)
        ->and($safe->file('name'))->toBeNull()
        ->and($safe->file('name', $avatar))->toBe($avatar)
        ->and($safe->file('missing'))->toBeNull();
});

it('returns the validated files under a key from safe()->files()', function (): void {
    $first = UploadedFile::fake()->create('a.pdf', 10);
    $second = UploadedFile::fake()->create('b.pdf', 10);
    $avatar = UploadedFile::fake()->create('avatar.png', 10);

    $safe = RuleSet::from([
        'avatar' => FluentRule::file()->required(),
        'documents' => FluentRule::array()->required()->each(FluentRule::file()),
        'name' => FluentRule::string()->required(),
    ])->check(['avatar' => $avatar, 'documents' => [$first, $second], 'name' => 'John'])->safe();

    expect($safe->files('documents'))->toBe([$first, $second])
        ->and($safe->files('avatar'))->toBe([$avatar])
        ->and($safe->files('name'))
        ->toBeEmpty()
        ->and($safe->files('missing'))
        ->toBeEmpty();
});

it('leaves values that are not files out of safe()->files()', function (): void {
    $file = UploadedFile::fake()->create('a.pdf', 10);

    $safe = RuleSet::from([
        'items' => FluentRule::array()->required(),
    ])->check(['items' => ['skip' => 'text', 'keep' => $file]])->safe();

    expect($safe->files('items'))->toBe([$file]);
});

it('returns validated files from a form request safe()', function (): void {
    $avatar = UploadedFile::fake()->create('avatar.png', 10);
    $first = UploadedFile::fake()->create('a.pdf', 10);
    $second = UploadedFile::fake()->create('b.pdf', 10);

    $formRequest = new class extends FluentFormRequest {
        /** @return array<string, mixed> */
        public function rules(): array
        {
            return [
                'name' => FluentRule::string()->required(),
                'avatar' => FluentRule::file()->required(),
                'documents' => FluentRule::array()->required()->each(FluentRule::file()),
            ];
        }
    };

    $request = $formRequest::createFrom(Request::create('/test', 'POST', ['name' => 'John'], [], ['avatar' => $avatar, 'documents' => [$first, $second]]));
    $request->setContainer(app());
    $request->setRedirector(resolve(Redirector::class));
    $request->validateResolved();

    $safe = $request->safe();

    expect($safe)->toBeInstanceOf(ValidatedInput::class)
        ->and($safe->file('avatar'))->toBe($avatar)
        ->and($safe->files('documents'))->toBe([$first, $second])
        ->and($safe->nullableString('name'))->toBe('John')
        ->and($request->safe(['name']))->toBe(['name' => 'John']);
});

it('returns a validated string from safe()->nullableString()', function (): void {
    $safe = RuleSet::from([
        'name' => FluentRule::string()->required(),
        'nickname' => FluentRule::string()->nullable(),
        'bio' => FluentRule::string(),
    ])->check(['name' => 'John', 'nickname' => null, 'bio' => ''])->safe();

    expect($safe->nullableString('name'))->toBe('John')
        ->and($safe->nullableString('nickname'))->toBeNull()
        ->and($safe->nullableString('bio'))->toBeNull()
        ->and($safe->nullableString('missing'))->toBeNull()
        ->and($safe->nullableString('missing', 'fallback'))->toBe('fallback');
});

it('treats the values that filled() rejects as no value in safe()->nullableString()', function (mixed $value): void {
    $safe = new ValidatedInput(['value' => $value]);

    expect($safe->nullableString('value'))->toBeNull()
        ->and($safe->nullableString('value', 'fallback'))->toBe('fallback');
})->with([
    'null' => [null],
    'empty string' => [''],
    'whitespace' => ['  '],
]);

it('returns strings unchanged and numbers as strings from safe()->nullableString()', function (mixed $value, string $expected): void {
    expect((new ValidatedInput(['value' => $value]))->nullableString('value'))->toBe($expected);
})->with([
    'string with padding' => [' John ', ' John '],
    'zero string' => ['0', '0'],
    'int' => [42, '42'],
    'zero' => [0, '0'],
    'float' => [1.5, '1.5'],
]);

it('returns the default for values that are not strings in safe()->nullableString()', function (mixed $value): void {
    $safe = new ValidatedInput(['value' => $value]);

    expect($safe->nullableString('value'))->toBeNull()
        ->and($safe->nullableString('value', 'fallback'))->toBe('fallback');
})->with([
    'true' => [true],
    'false' => [false],
    'array' => [['John']],
    'Stringable' => [str('John')],
    'file' => [fn (): UploadedFile => UploadedFile::fake()->create('a.pdf', 10)],
]);

it('reads a nested key with dot notation in safe()->nullableString()', function (): void {
    $safe = new ValidatedInput(['user' => ['name' => 'John', 'tags' => ['a', 'b']]]);

    expect($safe->nullableString('user.name'))->toBe('John')
        ->and($safe->nullableString('user.tags'))->toBeNull();
});

it('returns a validated integer from safe()->nullableInteger()', function (): void {
    $safe = RuleSet::from([
        'age' => FluentRule::integer()->required(),
        'rank' => FluentRule::integer()->nullable(),
    ])->check(['age' => '42', 'rank' => null])->safe();

    expect($safe->nullableInteger('age'))->toBe(42)
        ->and($safe->nullableInteger('rank'))->toBeNull()
        ->and($safe->nullableInteger('missing'))->toBeNull()
        ->and($safe->nullableInteger('missing', 7))->toBe(7);
});

it('gives the same result as a filled() check around integer() in safe()->nullableInteger()', function (mixed $value): void {
    $safe = new ValidatedInput(['value' => $value]);

    foreach ([null, 7] as $default) {
        expect($safe->nullableInteger('value', $default))
            ->toBe($safe->filled('value') ? $safe->integer('value') : $default);
    }
})->with([
    'null' => [null],
    'empty string' => [''],
    'whitespace' => ['  '],
    'numeric string' => ['42'],
    'zero string' => ['0'],
    'negative' => ['-3'],
    'int' => [42],
    'zero' => [0],
    'float' => [1.9],
    'text' => ['abc'],
    'number with text' => ['12abc'],
    'true' => [true],
    'false' => [false],
    'array' => [['1']],
]);

it('returns a validated boolean from safe()->nullableBoolean()', function (): void {
    $safe = RuleSet::from([
        'active' => FluentRule::boolean()->required(),
        'public' => FluentRule::boolean()->required(),
        'featured' => FluentRule::boolean()->nullable(),
    ])->check(['active' => '1', 'public' => false, 'featured' => null])->safe();

    expect($safe->nullableBoolean('active'))->toBeTrue()
        ->and($safe->nullableBoolean('public'))->toBeFalse()
        ->and($safe->nullableBoolean('featured'))->toBeNull()
        ->and($safe->nullableBoolean('missing'))->toBeNull()
        ->and($safe->nullableBoolean('missing', true))->toBeTrue();
});

it('returns the default for a blank value in safe()->nullableBoolean()', function (mixed $value): void {
    $safe = new ValidatedInput(['value' => $value]);

    expect($safe->nullableBoolean('value'))->toBeNull()
        ->and($safe->nullableBoolean('value', true))->toBeTrue()
        ->and($safe->nullableBoolean('value', false))->toBeFalse();
})->with([
    'null' => [null],
    'empty string' => [''],
    'whitespace' => ['  '],
]);

it('returns what boolean() returns for a filled value in safe()->nullableBoolean()', function (mixed $value, bool $expected): void {
    $safe = new ValidatedInput(['value' => $value]);

    expect($safe->boolean('value'))->toBe($expected)
        ->and($safe->nullableBoolean('value'))->toBe($expected)
        ->and($safe->nullableBoolean('value', ! $expected))->toBe($expected);
})->with([
    'true' => [true, true],
    'one' => [1, true],
    'one string' => ['1', true],
    'true string' => ['true', true],
    'on' => ['on', true],
    'false' => [false, false],
    'zero' => [0, false],
    'zero string' => ['0', false],
    'false string' => ['false', false],
    'text' => ['abc', false],
    'array' => [['1'], false],
]);
