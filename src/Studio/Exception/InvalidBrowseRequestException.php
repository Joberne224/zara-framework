<?php

declare(strict_types=1);

namespace Zara\Studio\Exception;

final class InvalidBrowseRequestException extends StudioException
{
    public static function create(string $reason): self
    {
        return new self($reason);
    }
}
