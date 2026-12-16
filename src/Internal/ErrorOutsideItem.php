<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use RuntimeException;

/**
 * A custom rule on a wildcard item put an error on a field that it names
 * itself: `$fail('total', 'The total is wrong.')`. The validator of one item
 * cannot report it, so {@see ContinuedValidator} takes over with the expanded
 * rules.
 *
 * @internal Implementation detail of `RuleSet`.
 */
final class ErrorOutsideItem extends RuntimeException {}
