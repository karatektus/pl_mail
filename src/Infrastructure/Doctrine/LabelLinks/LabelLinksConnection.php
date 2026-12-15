<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\LabelLinks;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * @see LabelLinksMiddleware
 *
 * All three ways in. The persister prepares its insert, but a statement sent
 * without parameters goes through query() or exec() instead.
 */
final class LabelLinksConnection extends AbstractConnectionMiddleware
{
    public function prepare(string $sql): Statement
    {
        return parent::prepare(LabelLinksMiddleware::rewrite($sql));
    }

    public function query(string $sql): Result
    {
        return parent::query(LabelLinksMiddleware::rewrite($sql));
    }

    public function exec(string $sql): int|string
    {
        return parent::exec(LabelLinksMiddleware::rewrite($sql));
    }
}
