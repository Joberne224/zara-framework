<?php

declare(strict_types=1);

namespace Zara\Studio\Exception;

final class UnknownTableException extends StudioException
{
    public static function forTable(string $table): self
    {
        return new self(sprintf('Unknown table "%s".', self::safeLabel($table)));
    }
}
