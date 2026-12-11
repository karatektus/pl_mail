<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\LabelLinks;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

/** @see LabelLinksMiddleware */
final class LabelLinksDriver extends AbstractDriverMiddleware
{
    public function connect(#[SensitiveParameter] array $params): Connection
    {
        return new LabelLinksConnection(parent::connect($params));
    }
}
