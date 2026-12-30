<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Tests\Types\Data;

use SanderMuller\FluentValidation\ValidatedInput;

use function PHPStan\Testing\assertType;

function nullableString(ValidatedInput $safe, string $fallback, ?string $maybe): void
{
    assertType('string|null', $safe->nullableString('name'));
    assertType('string|null', $safe->nullableString('name', $maybe));
    assertType('string', $safe->nullableString('name', 'guest'));
    assertType('string', $safe->nullableString('name', $fallback));
}

function nullableInteger(ValidatedInput $safe, int $fallback, ?int $maybe): void
{
    assertType('int|null', $safe->nullableInteger('age'));
    assertType('int|null', $safe->nullableInteger('age', $maybe));
    assertType('int', $safe->nullableInteger('age', 0));
    assertType('int', $safe->nullableInteger('age', $fallback));
}

function nullableBoolean(ValidatedInput $safe, bool $fallback, ?bool $maybe): void
{
    assertType('bool|null', $safe->nullableBoolean('active'));
    assertType('bool|null', $safe->nullableBoolean('active', $maybe));
    assertType('bool', $safe->nullableBoolean('active', false));
    assertType('bool', $safe->nullableBoolean('active', $fallback));
}

/**
 * @param  ValidatedInput<array{limit: int}>  $safe
 */
function validatedShape(ValidatedInput $safe): void
{
    assertType('SanderMuller\FluentValidation\ValidatedInput<array{limit: int}>', $safe);
}

/**
 * merge() can replace a value, so the shape does not hold for the result.
 *
 * @param  ValidatedInput<array{limit: int}>  $safe
 */
function mergedShape(ValidatedInput $safe): void
{
    assertType('SanderMuller\FluentValidation\ValidatedInput<array<string, mixed>>', $safe->merge(['limit' => 'none']));
}

/**
 * A known shape fits a signature that does not name one.
 *
 * @param  ValidatedInput<array{limit: int}>  $safe
 */
function shapeFitsBareName(ValidatedInput $safe): ValidatedInput
{
    return $safe;
}
