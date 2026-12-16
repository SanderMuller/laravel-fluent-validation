<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

/**
 * The full path of the wildcard item under validation, such as `items.0`, for
 * the fast checks that run a custom rule. A check gets only the item.
 *
 * @internal Implementation detail of `ItemRulePlan`, `ItemValidator` and `CustomRuleFastCheck`.
 */
final class ItemPath
{
    public string $parent = '';

    public int|string $index = '';

    public function __construct(private readonly bool $isScalar) {}

    /** The full path of a field of the item, or of the item itself when it is a scalar. */
    public function of(string $field): string
    {
        $item = $this->parent . '.' . $this->index;

        return $this->isScalar ? $item : $item . '.' . $field;
    }
}
