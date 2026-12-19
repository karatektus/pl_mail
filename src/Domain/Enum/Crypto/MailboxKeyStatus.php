<?php

declare(strict_types=1);

namespace App\Domain\Enum\Crypto;

/**
 * Active signs and is encrypted to; Replaced is kept for decrypting mail sent
 * to it before (#1032).
 */
enum MailboxKeyStatus: string
{
    case Active   = 'active';
    case Replaced = 'replaced';
}
