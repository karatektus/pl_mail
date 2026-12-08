<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use RuntimeException;

/**
 * A person tried to add a mailbox their policy does not allow (#596): none
 * at all, one outside the allowed domains, one through OAuth, or one past
 * their limit.
 *
 * Carries the translation key of the sentence to show, and its parameters,
 * because every caller — the settings form, the setup wizard, the OAuth
 * callback — shows the same sentence and has nothing else to decide.
 */
final class MailboxRefused extends RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(
        public readonly string $messageKey,
        public readonly array  $parameters = [],
    ) {
        parent::__construct(sprintf('Adding this mailbox is not allowed (%s).', $messageKey));
    }
}
