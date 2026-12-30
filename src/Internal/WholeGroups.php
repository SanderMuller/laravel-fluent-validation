<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * The groups whose items hold no key without a rule, as {@see ItemColumns}
 * found them. The validated data of such a group is its input, unless a
 * top-level rule excludes a part of it.
 *
 * @internal Implementation detail of `RuleSet` and `EnginePass`.
 */
final class WholeGroups
{
    /** @var list<string> */
    public array $parents = [];
}
