<?php declare(strict_types=1);

use PHPStan\Testing\TypeInferenceTestCase;

dataset('livewire validate type asserts', static fn (): array => iterator_to_array(
    TypeInferenceTestCase::gatherAssertTypes(__DIR__ . '/data/livewire-validate.php'),
));

it('infers the validated data returned by validate() and validateOnly()', function (string $assertType, string $file, mixed ...$args): void {
    (new class ('typeInference') extends TypeInferenceTestCase {})->assertFileAsserts($assertType, $file, ...$args);
})->with('livewire validate type asserts');
