<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Enum\Mail\ReactionRefusal;
use RuntimeException;

/**
 * A reaction that was not sent (#1151), and why — see ReactionPolicy. Thrown
 * before anything is written, so a refused reaction leaves nothing behind.
 */
final class ReactionRefused extends RuntimeException
{
    public function __construct(public readonly ReactionRefusal $refusal)
    {
        parent::__construct($refusal->description());
    }
}
