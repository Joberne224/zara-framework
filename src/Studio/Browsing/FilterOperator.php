<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

/**
 * Filter operators exposed by the data browser UI. Each maps onto the
 * framework's ComparisonOperator allowlist (or IS NULL / IN which are
 * compiled by Studio itself, never interpolated from user input).
 */
enum FilterOperator: string
{
    case Equals = 'equals';
    case NotEquals = 'not_equals';
    case LessThan = 'lt';
    case LessThanOrEqual = 'lte';
    case GreaterThan = 'gt';
    case GreaterThanOrEqual = 'gte';
    case Contains = 'contains';
    case StartsWith = 'starts_with';
    case EndsWith = 'ends_with';
    case IsNull = 'is_null';
    case IsNotNull = 'is_not_null';
    case In = 'in';

    /** SQL operator for comparisons compiled through the shared allowlist. */
    public function sqlOperator(): string
    {
        return match ($this) {
            self::Equals => '=',
            self::NotEquals => '!=',
            self::LessThan => '<',
            self::LessThanOrEqual => '<=',
            self::GreaterThan => '>',
            self::GreaterThanOrEqual => '>=',
            self::Contains, self::StartsWith, self::EndsWith => 'LIKE',
            default => throw new \LogicException(sprintf('Operator "%s" is not a simple comparison.', $this->value)),
        };
    }

    public function isLike(): bool
    {
        return match ($this) {
            self::Contains, self::StartsWith, self::EndsWith => true,
            default => false,
        };
    }

    public function isNullCheck(): bool
    {
        return $this === self::IsNull || $this === self::IsNotNull;
    }

    /** True when the operator requires one (or many, for In) bound value(s). */
    public function needsValue(): bool
    {
        return !$this->isNullCheck();
    }

    public function label(): string
    {
        return match ($this) {
            self::Equals => '=',
            self::NotEquals => '≠',
            self::LessThan => '<',
            self::LessThanOrEqual => '≤',
            self::GreaterThan => '>',
            self::GreaterThanOrEqual => '≥',
            self::Contains => 'contains',
            self::StartsWith => 'starts with',
            self::EndsWith => 'ends with',
            self::IsNull => 'is NULL',
            self::IsNotNull => 'is NOT NULL',
            self::In => 'in list',
        };
    }
}
