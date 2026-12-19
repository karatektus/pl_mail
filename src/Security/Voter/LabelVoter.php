<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Label\Label;
use App\Entity\User\User;
use App\Service\Mail\MailboxAccess;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * What a person may do with a label (#1014).
 *
 * A person's label is theirs alone, for both questions, as OwnershipVoter
 * has always answered. A shared mailbox's label goes by the reader's rights
 * on that mailbox: anybody who may read it sees its labels; anybody who may
 * organize it puts them on mail and takes them off, files into them, makes
 * new ones and renames, recolours or deletes them.
 */
final class LabelVoter extends Voter
{
    /** Open its list, name it in one's own rule or notification switch. */
    public const string SEE = 'LABEL_SEE';

    /** Put it on mail, file into it, change or delete it. */
    public const string USE = 'LABEL_USE';

    public function __construct(private readonly MailboxAccess $access)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (self::SEE === $attribute || self::USE === $attribute) && $subject instanceof Label;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (false === $user instanceof User || false === $subject instanceof Label) {
            $vote?->addReason('The request is not authenticated as a user.');

            return false;
        }

        $account = $subject->account;

        if (null === $account) {
            return $subject->usr === $user;
        }

        $rights = $this->access->rightsFor($user, $account);

        return self::SEE === $attribute ? $rights->mayRead() : $rights->mayOrganize();
    }
}
