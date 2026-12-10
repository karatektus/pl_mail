<?php

declare(strict_types=1);

namespace App\Jmap\Method\Contact;

use App\Domain\Enum\Policy\PolicyKey;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Security\Policy\RequiresFeature;
use App\Service\Contacts\DuplicateFinder;

/**
 * "Contact/duplicates": the candidate duplicate pairs DuplicateFinder sees
 * in the user's address book, for the client to offer a keep-picker on.
 *
 * Read-only — merging is Contact/merge's job, and the finder decides what
 * "autoMergeable" means, not this method.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final class ContactDuplicatesMethod implements JmapMethod
{
    /**
     * @var list<string>
     */
    private const array ACCEPTED_ARGUMENTS = ['accountId'];

    public function __construct(
        private readonly JmapAccounts $accounts,
        private readonly DuplicateFinder $finder,
    ) {
    }

    public function name(): string
    {
        return 'Contact/duplicates';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        // Any of the user's accounts: duplicates, merges and the mail exchanged
        // with a contact span every address book the user has, and since #923
        // a client finds its cards under `local` or a connection's account.
        $owner = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);

        // Duplicates, merges and the mail about a contact are for a person's
        // own contacts, as on the web: a shared mailbox's book is its owner's
        // to tidy (#1079).
        if (true === $owner->isShared()) {
            throw new MethodException('forbidden', 'This works on your own contacts; use one of your own accounts.');
        }

        $this->rejectUnknownArguments($arguments);

        $pairs = [];

        foreach ($this->finder->findCandidates($context->user) as $pair) {
            $pairs[] = [
                'ids' => [(string) $pair->a->id, (string) $pair->b->id],
                'confidence' => $pair->confidence,
                'reasons' => array_values($pair->reasons),
                'autoMergeable' => $pair->autoMergeable,
            ];
        }

        return [
            'accountId' => $owner->id(),
            'pairs' => $pairs,
        ];
    }

    /**
     * @param array<string,mixed> $arguments
     */
    private function rejectUnknownArguments(array $arguments): void
    {
        foreach (array_keys($arguments) as $argument) {
            if (true === in_array((string) $argument, self::ACCEPTED_ARGUMENTS, true)) {
                continue;
            }

            throw new MethodException('invalidArguments', sprintf(
                '"%s" is not an argument of Contact/duplicates. It takes: %s.',
                $argument,
                implode(', ', self::ACCEPTED_ARGUMENTS),
            ));
        }
    }
}
