<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Mail\MailboxAccess;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * What a person may do with a mailbox and the mail in it (#597).
 *
 * OwnershipVoter::OWN answers "is it theirs"; these answer "may they, here",
 * and are the same for the owner (who may do everything) and for a member
 * (who may do what their rights say). A route converted to one of these is
 * open to members; a route still on OWN stays the owner's alone.
 *
 * The subject is the mailbox or anything reached through it. A null link
 * anywhere on the way is denied, as in OwnershipVoter.
 */
final class MailboxVoter extends Voter
{
    public const string READ     = 'MAIL_READ';
    public const string ORGANIZE = 'MAIL_ORGANIZE';
    public const string FLAG     = 'MAIL_FLAG';
    public const string DRAFT    = 'MAIL_DRAFT';
    public const string SEND     = 'MAIL_SEND';
    public const string MANAGE   = 'MAILBOX_MANAGE';

    private const array ATTRIBUTES = [self::READ, self::ORGANIZE, self::FLAG, self::DRAFT, self::SEND, self::MANAGE];

    public function __construct(private readonly MailboxAccess $access)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, self::ATTRIBUTES, true)
            && ($subject instanceof Account
                || $subject instanceof MessageThread
                || $subject instanceof Message
                || $subject instanceof MessagePart);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (false === $user instanceof User) {
            $vote?->addReason('The request is not authenticated as a user.');

            return false;
        }

        $account = self::accountOf($subject);

        if (null === $account) {
            $vote?->addReason(sprintf('%s has no mailbox.', get_debug_type($subject)));

            return false;
        }

        $rights = $this->access->rightsFor($user, $account);

        return match ($attribute) {
            self::READ     => $rights->mayRead(),
            self::ORGANIZE => $rights->mayOrganize(),
            self::FLAG     => $rights->mayFlag(),
            self::DRAFT    => $rights->mayDraft(),
            self::SEND     => $rights->maySend(),
            self::MANAGE   => $rights->mayManage(),
            default        => false,
        };
    }

    private static function accountOf(mixed $subject): ?Account
    {
        return match (true) {
            $subject instanceof Account       => $subject,
            $subject instanceof MessageThread => $subject->account,
            $subject instanceof Message       => $subject->account,
            $subject instanceof MessagePart   => $subject->message?->account,
            default                           => null,
        };
    }
}
