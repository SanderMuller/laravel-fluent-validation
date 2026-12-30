<?php declare(strict_types=1);

namespace SanderMuller\FluentValidation\Exceptions;

use RuntimeException;

/**
 * The package threw this before 1.53.0, when a batched database query went
 * over a parent `max:N` or `BatchDatabaseChecker::$maxValuesPerGroup`.
 *
 * @deprecated Since 1.53.0 the package no longer throws it: validation runs
 *             as Laravel's does, and a group above the cap runs one query per
 *             item. The class stays so that existing catch blocks still load.
 */
final class BatchLimitExceededException extends RuntimeException
{
    public const REASON_PARENT_MAX = 'parent-max';

    public const REASON_HARD_CAP = 'hard-cap';

    public function __construct(
        public readonly string $table,
        public readonly string $column,
        public readonly string $ruleType,
        public readonly string $reason,
        public readonly int $valueCount,
        public readonly int $limit,
        public readonly ?string $attribute = null,
    ) {
        parent::__construct($this->formatMessage());
    }

    private function formatMessage(): string
    {
        return match ($this->reason) {
            self::REASON_PARENT_MAX => \sprintf(
                'Batched database validation refused: parent array "%s" has %d items, exceeding the declared max:%d before any query to %s.%s could run.',
                $this->attribute ?? '(unknown)',
                $this->valueCount,
                $this->limit,
                $this->table,
                $this->column,
            ),
            self::REASON_HARD_CAP => \sprintf(
                'Batched database validation refused: %d values for %s.%s exceed BatchDatabaseChecker::$maxValuesPerGroup (%d). Raise the cap or add a parent max:N.',
                $this->valueCount,
                $this->table,
                $this->column,
                $this->limit,
            ),
            default => \sprintf('Batched database validation refused for %s.%s (reason: %s).', $this->table, $this->column, $this->reason),
        };
    }
}
