<?php

declare(strict_types=1);

namespace App\Service\Mail\SendSize;

use App\Domain\Helper\MimeSize;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whether a draft is too large for the account it leaves from, said in words
 * the compose window can show as they are (#1205).
 *
 * Asked when Send or Send later is pressed, before the mail is queued: a
 * refusal ten seconds later, after the undo window, from a worker, about a mail
 * whose window is closed, is the worst time to learn it — and for a scheduled
 * send, it is learnt with nobody watching. The send itself is checked again,
 * exactly, once it is built (MessageSendService), because this is an estimate.
 *
 * A Microsoft account sending through Graph is told about Send over SMTP: the
 * 4 MB is Graph's, not the mailbox's, and that switch is how to get past it.
 */
final readonly class SendSizeCheck
{
    public function __construct(
        private SendSizeLimit       $limits,
        private TranslatorInterface $translator,
    ) {
    }

    public function refusal(Message $draft, Account $account): ?string
    {
        $limit = $this->limits->limitFor($account);

        if (null === $limit) {
            return null;
        }

        $size = MimeSize::estimate($draft);

        if ($size <= $limit) {
            return null;
        }

        $key = true === $account->isMicrosoft() && false === $account->sendsOverOutlookSmtp
            ? 'compose.size.too_large_graph'
            : 'compose.size.too_large';

        return $this->translator->trans($key, [
            '%size%'    => self::megabytes($size),
            '%limit%'   => self::megabytes($limit),
            '%account%' => $account->name ?? $account->email ?? '',
        ]);
    }

    /**
     * Megabytes as a person reads them: whole above ten, one decimal below,
     * and never "0" for something that is not nothing. Binary megabytes, as
     * the providers mean them when they say 25 MB.
     */
    public static function megabytes(int $bytes): string
    {
        $mb = $bytes / (1024 * 1024);

        if ($mb >= 10) {
            return (string) (int) round($mb);
        }

        return number_format(max(0.1, round($mb, 1)), 1);
    }
}
