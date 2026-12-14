<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use RuntimeException;
use Throwable;

/**
 * Microsoft would not hand out a token for Outlook's SMTP submission, because
 * the account never agreed to it or no longer does (#1067).
 *
 * Its own type, and not OAuthGrantRevokedException, because the grant itself
 * is fine: Graph goes on working with it, and marking the account as needing
 * a new sign-in would put a red card on the health page for a mailbox that
 * syncs perfectly. Only sending over SMTP is affected, and the repair is the
 * switch's own consent step, not a reconnect of the whole account.
 */
final class OutlookSmtpGrantMissing extends RuntimeException
{
    public function __construct(int $accountId, ?Throwable $previous = null)
    {
        parent::__construct(sprintf(
            'Account %d has not allowed sending over Outlook SMTP (SMTP.Send); switch "Send over SMTP" off and on again to grant it.',
            $accountId,
        ), 0, $previous);
    }
}
