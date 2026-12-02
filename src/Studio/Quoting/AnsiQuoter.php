<?php

declare(strict_types=1);

namespace Zara\Studio\Quoting;

/**
 * ANSI double-quote identifier quoting. Concrete so it can be used for any
 * dialect without its own nominal subclass.
 */
class AnsiQuoter extends AbstractSqlQuoter
{
    public function __construct()
    {
        parent::__construct('"', '"');
    }
}
