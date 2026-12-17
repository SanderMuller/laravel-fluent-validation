<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Internal;

use RuntimeException;

/**
 * Stops the engine of `RuleSet`: the validator of the expanded rules takes
 * over. Either a custom rule on a wildcard item put an error on a field that
 * it names itself, `$fail('total', 'The total is wrong.')`, which the
 * validator of one item cannot report. Or an item fails, and the caller does
 * not need the errors of the engine.
 *
 * @internal Implementation detail of `RuleSet` and `EnginePass`.
 */
final class ExpandedRulesNeeded extends RuntimeException {}
