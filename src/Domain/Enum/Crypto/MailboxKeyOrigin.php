<?php

declare(strict_types=1);

namespace App\Domain\Enum\Crypto;

/**
 * Where a shared mailbox's key came from (#1032): the owner's own key for its
 * address, taken over so correspondents and older mail keep working; or one an
 * admin made or brought in because the owner had none.
 */
enum MailboxKeyOrigin: string
{
    case Adopted   = 'adopted';
    case Generated = 'generated';
    case Imported  = 'imported';
}
