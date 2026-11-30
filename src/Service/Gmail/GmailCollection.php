<?php

declare(strict_types=1);

namespace App\Service\Gmail;

use App\Domain\Enum\Job\JobKind;
use App\Domain\Enum\Job\JobState;
use App\Entity\Job\BackgroundJob;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\MergeGmailTwinsMessage;
use App\Infrastructure\Messaging\Message\ReturnGmailMailMessage;
use App\Infrastructure\Messaging\Message\SeverGmailifyLinksMessage;
use App\Repository\Job\BackgroundJob\BackgroundJobRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Message\MessageGmailTwinRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Saying that a Gmail account collects another account's mail (Gmailify), and
 * what follows from saying or unsaying it (#842).
 *
 * The account form and the Aliases page both change it, and both
 * through here: clearing it has to take Gmail's links off the other account's
 * copies, and a column written past this would leave Gmail changing mail it no
 * longer has anything to do with.
 *
 * Linking two accounts changes nothing stored. Mail both already list stays
 * listed twice until the person asks for the merge, because the merge erases a
 * row per message and a switch that did that on its own would be a surprise.
 */
readonly class GmailCollection
{
    public function __construct(
        private AccountRepository          $accounts,
        private BackgroundJobRepository    $jobs,
        private MessageGmailTwinRepository $mail,
        private GmailAddressFilter         $addresses,
        private EntityManagerInterface     $em,
        private MessageBusInterface        $bus,
    ) {}

    /**
     * The Gmail accounts that could collect this account's mail: the owner's
     * others, short of one this account collects for itself. Two accounts that
     * each collect for the other would hand every message back and forth.
     *
     * A new account has no id and no owner yet, so the owner is passed.
     *
     * @return list<Account>
     */
    public function carriersFor(Account $account, User $owner): array
    {
        return array_values(array_filter(
            $this->accounts->findForUserOrdered($owner),
            static fn (Account $candidate): bool => true === $candidate->isGmail()
                && $candidate !== $account
                && (null === $account->id || $candidate->gmailCollectedBy?->id !== $account->id),
        ));
    }

    /** Whether the account has the same address as this Gmail account. */
    public function sharesAddress(Account $account, Account $carrier): bool
    {
        return $this->addresses->sharesAddress($account, $carrier);
    }

    /**
     * @return bool false when $carrier is not one of carriersFor(), and nothing changed
     */
    public function set(Account $account, ?Account $carrier): bool
    {
        $before = $account->gmailCollectedBy;

        if ($before === $carrier) {
            return true;
        }

        if (null !== $carrier && false === in_array($carrier, $this->carriersFor($account, $account->usr), true)) {
            return false;
        }

        $account->gmailCollectedBy = $carrier;
        $this->em->flush();

        // Queued: tens of thousands of copies is minutes of work, not a
        // request's. See SeverGmailifyLinksMessage.
        if (null !== $before) {
            $this->bus->dispatch(new SeverGmailifyLinksMessage((int) $before->id, (int) $account->id));
        }

        return true;
    }

    /**
     * Queue the merge of what this account and its Gmail account both list, as
     * a job the indicator shows.
     *
     * @return bool false when the account is not linked, or a merge of it is
     *              already running
     */
    public function queueMerge(Account $account): bool
    {
        if (null === $account->gmailCollectedBy || true === $this->isWaiting($account, JobKind::MergeGmailTwins)) {
            return false;
        }

        $job = $this->job($account, JobKind::MergeGmailTwins);

        $this->bus->dispatch(new MergeGmailTwinsMessage(
            (int) $job->id,
            (int) $account->gmailCollectedBy->id,
            (int) $account->id,
        ));

        return true;
    }

    /** How many messages here came from Gmail alone, and could go back. None while the two are linked. */
    public function countReturnable(Account $account): int
    {
        return null === $account->gmailCollectedBy ? $this->mail->countFiledByGmail((int) $account->id) : 0;
    }

    /**
     * Queue giving the mail Gmail filed under this account back to the Gmail
     * account it came from.
     *
     * @return bool false when there is none, or it is being given back already
     */
    public function queueReturn(Account $account): bool
    {
        if (0 === $this->countReturnable($account) || true === $this->isWaiting($account, JobKind::ReturnGmailMail)) {
            return false;
        }

        $job = $this->job($account, JobKind::ReturnGmailMail);

        $this->bus->dispatch(new ReturnGmailMailMessage((int) $job->id, (int) $account->id));

        return true;
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function job(Account $account, JobKind $kind): BackgroundJob
    {
        $job       = new BackgroundJob($account->usr, $kind);
        $job->view = [
            'scope'      => 'account',
            'value'      => (string) $account->id,
            'unreadOnly' => false,
        ];

        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    private function isWaiting(Account $account, JobKind $kind): bool
    {
        $running = $this->jobs->findBy([
            'usr'   => $account->usr,
            'kind'  => $kind,
            'state' => [JobState::Queued, JobState::Running],
        ]);

        foreach ($running as $job) {
            if ((string) $account->id === $job->view['value']) {
                return true;
            }
        }

        return false;
    }
}
