<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

/**
 * Result of a destructive-operation analysis performed by {@see DestructiveQueryDetector}.
 *
 * Describes the nature of a SQL statement so the Query Manager can decide
 * whether a server-side confirmation is required before execution.
 */
final readonly class DestructiveQueryAssessment
{
    public const RISK_NONE = 'none';
    public const RISK_LOW = 'low';
    public const RISK_HIGH = 'high';
    public const RISK_CRITICAL = 'critical';

    public const OP_SELECT = 'SELECT';
    public const OP_INSERT = 'INSERT';
    public const OP_UPDATE = 'UPDATE';
    public const OP_DELETE = 'DELETE';
    public const OP_TRUNCATE = 'TRUNCATE';
    public const OP_DROP = 'DROP';
    public const OP_ALTER = 'ALTER';
    public const OP_CREATE = 'CREATE';
    public const OP_OTHER = 'OTHER';

    /**
     * @param string $operation Detected operation type (SELECT, INSERT, UPDATE, DELETE, ...)
     * @param string $risk Risk level: none, low, high, critical
     * @param string|null $targetObject Table, database or object name when identifiable
     * @param string $targetKind Kind of target object (table, database, index, ...)
     * @param bool $hasWhere Whether a WHERE clause was detected at statement level
     * @param bool $requiresConfirmation Whether a confirmation is mandatory before execution
     * @param bool $requiresReinforcedConfirmation Whether reinforced confirmation (typed challenge) is required
     * @param string $description Human-readable description of the detected operation and risk
     */
    public function __construct(
        public string $operation,
        public string $risk,
        public ?string $targetObject = null,
        public string $targetKind = '',
        public bool $hasWhere = false,
        public bool $requiresConfirmation = false,
        public bool $requiresReinforcedConfirmation = false,
        public string $description = '',
    ) {
    }

    public function isReadOnly(): bool
    {
        return $this->risk === self::RISK_NONE;
    }

    public function isDestructive(): bool
    {
        return $this->risk !== self::RISK_NONE;
    }

    public function isCritical(): bool
    {
        return $this->risk === self::RISK_CRITICAL;
    }
}
