<?php

declare(strict_types=1);

namespace App\Service\Mail\Reaction;

use App\Domain\DTO\Mail\Reaction\ConversationReactions;
use App\Domain\Enum\Mail\ReactionRefusal;
use App\Domain\Helper\OwnAddressHelper;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Service\Mail\HeaderNormalizer;

/**
 * Whether a person may react to a message (#1151), and if not, why.
 *
 * One answer for every place that asks: the web hides the button by it, the
 * controller refuses by it, Email/get publishes it as `canReact` and
 * Email/react refuses by it. The apps hold no copy of the rules — they show
 * the button where the server said `canReact` and nowhere else.
 *
 * What this does not ask is whether the person may send from the mailbox at
 * all. That is the mailbox's right, answered by MailboxVoter on the web and
 * AccountNeed::Send over JMAP, which every caller already asks of any send;
 * a second copy here would be a second place for it to go wrong.
 *
 * Mail the account sent itself can be reacted to like any other — Gmail lets
 * people react to their own mail, and a conversation is the same thread
 * whichever side of it a message came from. Google's two recipient rules are
 * about mail somebody else sent, and only asked of that.
 */
final readonly class ReactionPolicy
{
    /** Google's limit on To and Cc together, past which no reaction is offered. */
    public const int MAX_RECIPIENTS = 20;

    /** Google's limit on one person's reactions to one message. */
    public const int MAX_OWN = 20;

    public function __construct(
        private HeaderNormalizer $headers,
    ) {}

    /**
     * Why this person may not react to this message, or null when they may.
     *
     * @param ConversationReactions $reactions the message's conversation as
     *                                         ConversationReactionResolver read
     *                                         it, for the limit on one person's
     *                                         reactions
     */
    public function refusal(User $user, Message $message, ConversationReactions $reactions): ?ReactionRefusal
    {
        if (false === $user->sendReactions) {
            return ReactionRefusal::SettingOff;
        }

        if (false === $message->account->sendEnabled) {
            return ReactionRefusal::SendingOff;
        }

        return $this->messageRefusal($message, $reactions);
    }

    /**
     * The half of refusal() that is about the message, not the person — what
     * the apps are told whatever the setting says, should it be switched on.
     */
    public function messageRefusal(Message $message, ConversationReactions $reactions): ?ReactionRefusal
    {
        if (null !== $message->reaction) {
            return ReactionRefusal::IsReaction;
        }

        if (true === $message->isDraft() || (null === $message->sentAt && null === $message->receivedAt)) {
            return ReactionRefusal::NotSent;
        }

        if ('' === trim((string) $message->messageId)) {
            return ReactionRefusal::NoMessageId;
        }

        if (true === $message->crypto?->isEncrypted()) {
            return ReactionRefusal::Encrypted;
        }

        if (null !== $this->headers->first($message->headers, 'list-id')) {
            return ReactionRefusal::MailingList;
        }

        $recipients = $this->recipients($message);

        if (count($recipients) > self::MAX_RECIPIENTS) {
            return ReactionRefusal::TooManyRecipients;
        }

        if (false === OwnAddressHelper::sentByAccount($message) && [] === array_intersect(OwnAddressHelper::forMessage($message), $recipients)) {
            return ReactionRefusal::NotAddressed;
        }

        if ($reactions->ownCountOf($message) >= self::MAX_OWN) {
            return ReactionRefusal::TooManyReactions;
        }

        return null;
    }

    /**
     * Every distinct address in To and Cc, lowercased.
     *
     * @return list<string>
     */
    private function recipients(Message $message): array
    {
        $addresses = array_map(
            static fn (array $entry): string => strtolower(trim((string) ($entry['address'] ?? ''))),
            array_merge($message->toAddresses ?? [], $message->ccAddresses ?? []),
        );

        return array_values(array_unique(array_filter($addresses, static fn (string $address): bool => '' !== $address)));
    }
}
