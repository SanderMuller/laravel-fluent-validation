<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * The groups whose items hold no key without a rule, as {@see ItemColumns}
 * found them. The validated data of such a group is its input.
 *
 * @internal Implementation detail of `EngineRules`.
 */
final class WholeGroups
{
    /** @var list<string> */
    public array $parents = [];
}
