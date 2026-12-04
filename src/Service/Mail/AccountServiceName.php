<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Account;

/**
 * What to call the service an account is at, and the account itself where its
 * address does not tell it apart: "iCloud Mail · me@gmail.com" beside
 * "Gmail · me@gmail.com" (#842).
 *
 * By server and not by address. The address is what two such accounts share,
 * and its domain names the wrong service for one of them.
 */
readonly class AccountServiceName
{
    public function __construct(
        private MailPresetProvider $presets,
    ) {}

    public function of(Account $account): string
    {
        if (true === $account->isGmail()) {
            return 'Gmail';
        }

        if (true === $account->isMicrosoft()) {
            return 'Outlook';
        }

        $host = strtolower(trim((string) $account->imapHost));

        foreach ($this->presets->all() as $preset) {
            if ('' !== $host && true === in_array($host, [$preset->imapHost, $preset->pop3Host, $preset->jmapHost], true)) {
                return $preset->name;
            }
        }

        return '' !== $host ? $host : strtoupper($account->incomingProtocol->value);
    }

    public function title(Account $account): string
    {
        return sprintf('%s · %s', $this->of($account), (string) $account->label);
    }
}
