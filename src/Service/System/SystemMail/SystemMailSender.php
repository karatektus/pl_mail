<?php

declare(strict_types=1);

namespace App\Service\System\SystemMail;

use App\Entity\Mail\Account;

/** The mailbox and address plMail's own mail goes out from (#97). */
final readonly class SystemMailSender
{
    public function __construct(
        public Account $account,
        public string  $address,
    ) {
    }
}
