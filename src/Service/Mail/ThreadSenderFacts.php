<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\Message;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Repository\Mail\Contact\ContactRepository;
use App\Repository\Mail\MessageDisplayChoice\MessageDisplayChoiceRepository;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The questions a conversation asks once per message, answered once per
 * conversation: two about its sender, and what the reader chose for it.
 *
 * Opening a thread renders every message, and each asked on its own whether
 * its sender is on the image allowlist or the shown-as-sent list
 * (MessageRenderer), what the reader chose for this very message (#1188) and
 * whether they have ever written to the sender (the category report). Point
 * queries per message; a ten-message thread spent thirty queries learning the
 * same few answers. prime() asks them all for the whole thread in one IN()
 * read each.
 *
 * ONLY PRIMED ANSWERS ARE REMEMBERED. An address nobody primed goes straight to
 * the repository every time, exactly as before. That keeps a write path honest:
 * a request that trusts a sender and then re-renders the message is not a
 * thread view, never primed, and so cannot be answered from before its own
 * write.
 *
 * Resettable because FrankenPHP keeps services alive between requests, and one
 * reader's allowlist must never answer for the next.
 */
final class ThreadSenderFacts implements ResetInterface
{
    /** @var array<string, array<string, array<string, ?string>>> user id => purpose => normalised address => the entry matching it, or null */
    private array $trusted = [];

    /** @var array<string, array<string, bool>> user id => lowercased email => correspondent */
    private array $correspondents = [];

    /** @var array<string, array<int, array{imagesShown: ?bool, shownAsSent: ?bool}|null>> user id => message id => their choice, or null */
    private array $choices = [];

    public function __construct(
        private readonly SenderExceptionRepository $trustedSenders,
        private readonly ContactRepository $contacts,
        private readonly MessageDisplayChoiceRepository $displayChoices,
    ) {
    }

    public function reset(): void
    {
        $this->trusted        = [];
        $this->correspondents = [];
        $this->choices        = [];
    }

    /**
     * @param iterable<Message> $messages the conversation about to be rendered
     */
    public function prime(User $user, iterable $messages): void
    {
        $key       = $user->getUserIdentifier();
        $addresses = [];
        $emails    = [];
        $ids       = [];

        foreach ($messages as $message) {
            if (null !== $message->id) {
                $ids[] = $message->id;
            }

            $address = AddressHelper::email($message->fromAddress);

            if ('' !== $address) {
                $addresses[$address] = true;
            }

            $email = mb_strtolower(trim((string) $message->fromAddress));

            if ('' !== $email) {
                $emails[$email] = true;
            }
        }

        foreach (SenderExceptionPurpose::cases() as $purpose) {
            $trusted = $this->trustedSenders->findTrustedAmong($user, $purpose, array_keys($addresses));

            foreach (array_keys($addresses) as $address) {
                $this->trusted[$key][$purpose->value][$address] = $trusted[$address] ?? null;
            }
        }

        $correspondents = $this->contacts->findCorrespondentsAmong($user, array_keys($emails));

        foreach (array_keys($emails) as $email) {
            $this->correspondents[$key][$email] = isset($correspondents[$email]);
        }

        $choices = $this->displayChoices->choicesAmong($user, $ids);

        foreach ($ids as $id) {
            $this->choices[$key][$id] = $choices[$id] ?? null;
        }
    }

    /** SenderExceptionRepository::isTrusted(), from the primed set when there is one. */
    public function isTrusted(User $user, SenderExceptionPurpose $purpose, ?string $address): bool
    {
        return null !== $this->entryTrusting($user, $purpose, $address);
    }

    /**
     * SenderExceptionRepository::entryTrusting(), from the primed set when
     * there is one. array_key_exists rather than ??, because a primed null —
     * "asked, and nobody trusts this sender" — is an answer, not a miss.
     */
    public function entryTrusting(User $user, SenderExceptionPurpose $purpose, ?string $address): ?string
    {
        $primed  = $this->trusted[$user->getUserIdentifier()][$purpose->value] ?? [];
        $address = AddressHelper::email($address);

        return array_key_exists($address, $primed)
            ? $primed[$address]
            : $this->trustedSenders->entryTrusting($user, $purpose, $address);
    }

    /**
     * SenderExceptionRepository::hasEntry(), never primed: asked only for a
     * sender some narrower entry already matched, which is rare.
     */
    public function hasEntry(User $user, SenderExceptionPurpose $purpose, string $entry): bool
    {
        return $this->trustedSenders->hasEntry($user, $purpose, $entry);
    }

    /**
     * What this person chose for this message, from the primed set when there
     * is one; null when they chose nothing.
     *
     * @return array{imagesShown: ?bool, shownAsSent: ?bool}|null
     */
    public function displayChoice(User $user, Message $message): ?array
    {
        if (null === $message->id) {
            return null;
        }

        $primed = $this->choices[$user->getUserIdentifier()] ?? [];

        return array_key_exists($message->id, $primed)
            ? $primed[$message->id]
            : $this->displayChoices->choicesAmong($user, [$message->id])[$message->id] ?? null;
    }

    /** ContactRepository::isCorrespondent(), from the primed set when there is one. */
    public function isCorrespondent(User $user, string $email): bool
    {
        return $this->correspondents[$user->getUserIdentifier()][mb_strtolower(trim($email))]
            ?? $this->contacts->isCorrespondent($user, $email);
    }
}
