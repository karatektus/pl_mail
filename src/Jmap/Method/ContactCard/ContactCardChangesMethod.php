<?php

declare(strict_types=1);

namespace App\Jmap\Method\ContactCard;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Exception\ContactStateTokenException;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Account\OwnedChanges;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Contacts\Contact\ContactRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Contacts\Change\ContactChangeReader;

/**
 * "ContactCard/changes" (RFC 9610 §3.2), from contact_change_log. A contact
 * binned reads as destroyed, one restored as created; see
 * ContactChangeLogListener.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final class ContactCardChangesMethod implements JmapMethod
{
    public function __construct(
        private readonly JmapAccounts        $accounts,
        private readonly ContactChangeReader $changes,
        private readonly ContactRepository $contacts,
    ) {
    }

    public function name(): string
    {
        return 'ContactCard/changes';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $owner = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);

        try {
            $delta = $this->changes->cardsSince((int) $owner->actingUser($context->user)->id, ChangesArguments::sinceState($arguments), ChangesArguments::maxChanges($arguments));
        } catch (ContactStateTokenException $e) {
            throw new MethodException('cannotCalculateChanges', $e->getMessage());
        }

        $ownerOf = $this->contacts->ownerAccountIdsOf($owner->actingUser($context->user), OwnedChanges::idsToPlace($delta->created, $delta->updated));

        return ChangesArguments::response($owner, $delta, $ownerOf);
    }
}
