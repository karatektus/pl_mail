<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * What somebody is doing with a shared mailbox's conversation right now
 * (#1052): reading it, or writing a reply to it.
 */
enum PresenceState: string
{
    case Reading  = 'reading';
    case Replying = 'replying';
}
