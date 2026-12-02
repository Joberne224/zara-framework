<?php

declare(strict_types=1);

namespace Zara\Studio\Quoting;

/**
 * MySQL backtick quoting. Backticks inside a name are doubled, which is
 * MySQL's documented escaping regardless of the identifier quoting mode.
 */
final class MysqlQuoter extends AbstractSqlQuoter
{
    public function __construct()
    {
        parent::__construct('`', '`');
    }
}
