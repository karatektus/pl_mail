<?php

declare(strict_types=1);

namespace App\Command\Test;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Label\LabelResolver;
use App\Service\Label\MailboxLabels;
use App\Service\System\InstanceSwitches;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A shared team mailbox to look at (#597): "Support", support@plmail.test,
 * set up by an administrator for its owner and shared with the members named.
 *
 * Its own name, address and mail, so it cannot be mistaken for anybody's
 * "E2E Mailbox" — a member who has one of those sees two distinct mailboxes
 * in the sidebar, not the same name twice.
 *
 *     app:test:seed-shared-mailbox --email=e2e@plmail.test \
 *         --member=e2e-w3@plmail.test:read --member=e2e-w2@plmail.test:organize+as
 *
 * A member's rights are the mail right (read, organize), optionally followed
 * by `+draft`, `+on-behalf` or `+as`, or `manage` for everything. Team features are
 * switched on, since a share is paused without them.
 *
 * Idempotent: the mailbox's threads and access rows are replaced on every run.
 * Refuses to run in prod.
 */
#[AsCommand(
    name: 'app:test:seed-shared-mailbox',
    description: 'Seed a shared "Support" mailbox and who it is shared with',
)]
final class SeedSharedMailboxCommand extends Command
{
    use TargetsTestUser;

    public const string ADDRESS = 'support@plmail.test';

    /**
     * subject => [sender name, sender address, unread, body]
     *
     * @var array<string, array{string, string, bool, string}>
     */
    private const array THREADS = [
        'Order 4411 never arrived'              => ['Maria Keller', 'maria.keller@example.org', true, 'Hi, my order 4411 was due last Friday and the tracking has not moved since. Could you check?'],
        'Question about invoice INV-2291'       => ['Tom Brandt', 'billing@brandt-gmbh.example', true, 'The invoice lists two licences, we only ordered one. Can you send a corrected copy?'],
        "Can't sign in after changing password" => ['Lena Vogt', 'lena.vogt@example.net', true, 'Since I changed my password this morning the app keeps saying it is wrong.'],
        'Partnership enquiry'                   => ['Daniel Ortiz', 'daniel@northwind.example', false, 'We run a small hosting company and would like to talk about offering plMail to our customers.'],
        'Thanks for the quick fix!'             => ['Sophie Wagner', 'sophie.wagner@example.com', false, 'Just wanted to say the export works again. Thank you!'],
    ];

    public function __construct(
        private readonly EntityManagerInterface  $entityManager,
        private readonly UserRepository          $users,
        private readonly AccountRepository       $accounts,
        private readonly AccountAccessRepository $access,
        private readonly MailboxLabels           $mailboxLabels,
        private readonly MessageThreadRepository $threads,
        private readonly LabelResolver           $labelResolver,
        private readonly InstanceSwitches        $switches,
        #[Autowire('%kernel.environment%')]
        private readonly string                  $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->configureUserOption();
        $this->addOption('member', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'EMAIL:RIGHTS, e.g. someone@plmail.test:organize+as');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ('prod' === $this->environment) {
            $io->error('app:test:seed-shared-mailbox must not run in the prod environment.');

            return Command::FAILURE;
        }

        $ownerEmail = $this->resolveUserEmail($input);
        $owner      = $this->users->findOneBy(['email' => $ownerEmail]);

        if (null === $owner) {
            $io->error(sprintf('User "%s" not found.', $ownerEmail));

            return Command::FAILURE;
        }

        /** @var list<string> $memberOptions */
        $memberOptions = $input->getOption('member');
        $members       = [];

        foreach ($memberOptions as $option) {
            [$email, $rights] = array_pad(explode(':', $option, 2), 2, 'read');
            $member           = $this->users->findOneBy(['email' => $email]);
            $parsed           = self::parseRights($rights);

            if (null === $member || null === $parsed) {
                $io->error(sprintf('Cannot share with "%s": unknown user or rights.', $option));

                return Command::FAILURE;
            }

            $members[] = [$member, ...$parsed];
        }

        $account = $this->accounts->findOneBy(['usr' => $owner, 'username' => self::ADDRESS]);

        if (null === $account) {
            $account                 = new Account();
            $account->usr            = $owner;
            $account->name           = 'Support';
            $account->nickname       = 'Support';
            $account->email          = self::ADDRESS;
            $account->username       = self::ADDRESS;
            $account->imapHost       = 'imap.plmail.test';
            $account->imapPort       = 993;
            $account->imapEncryption = 'ssl';
            $account->authType       = 'password';
            $account->mailEnabled    = true;
            $account->sortOrder      = 100;

            $this->entityManager->persist($account);
        }

        $account->managed = true;
        $this->entityManager->flush();

        foreach ($this->threads->findBy(['account' => $account]) as $thread) {
            $this->entityManager->remove($thread);
        }

        foreach ($this->access->findForAccount($account) as $row) {
            $this->entityManager->remove($row);
        }

        $this->entityManager->flush();

        $inbox  = $this->labelResolver->systemLabel(LabelRole::Inbox, $account);
        $now    = new DateTimeImmutable();
        $offset = 0;

        foreach (self::THREADS as $subject => [$name, $address, $unread, $body]) {
            $at = $now->modify(sprintf('-%d minutes', 7 + 53 * $offset++));

            $message               = new Message();
            $message->account      = $account;
            $message->subject      = $subject;
            $message->fromName     = $name;
            $message->fromAddress  = $address;
            $message->toAddresses  = [['name' => 'Support', 'address' => self::ADDRESS]];
            $message->bodyText     = $body;
            $message->headers      = [
                'Message-ID'   => sprintf('<%s@plmail.test>', md5('support' . $subject)),
                'From'         => sprintf('%s <%s>', $name, $address),
                'To'           => 'Support <' . self::ADDRESS . '>',
                'Subject'      => $subject,
                'Date'         => $at->format(DATE_RFC2822),
                'Content-Type' => 'text/plain; charset=utf-8',
            ];
            $message->receivedAt     = $at;
            $message->sentAt         = $at;
            $message->hasAttachments = false;
            $message->flags          = [];
            $message->syncedAt       = $now;
            $message->addLabel($inbox);

            if (false === $unread) {
                $message->seenAt = $now;
            }

            $thread                    = new MessageThread();
            $thread->account           = $account;
            $thread->subject           = $subject;
            $thread->normalizedSubject = mb_strtolower($subject);
            $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
            $thread->messageCount      = 1;
            $thread->unreadCount       = true === $unread ? 1 : 0;
            $thread->category          = MessageCategory::Primary;
            $thread->attachmentCount   = 0;
            $thread->lastMessageAt     = $at;
            $thread->addLabel($inbox);

            $message->thread = $thread;

            $this->entityManager->persist($thread);
            $this->entityManager->persist($message);
        }

        foreach ($members as [$member, $mail, $send, $manage]) {
            $row            = AccountAccess::forUser($account, $member);
            $row->mailRight = $mail;
            $row->sendRight = $send;
            $row->manage    = $manage;

            $this->entityManager->persist($row);
        }

        $this->entityManager->flush();
        $this->mailboxLabels->adopt($account);
        $this->switches->setTeamFeatures(true);

        $io->success(sprintf(
            'Seeded "Support" <%s> for %s with %d conversations, shared with %d.',
            self::ADDRESS,
            $ownerEmail,
            count(self::THREADS),
            count($members),
        ));

        return Command::SUCCESS;
    }

    /**
     * `read`, `organize`, either with `+draft`, `+on-behalf` or `+as`, or `manage`.
     *
     * @return array{MailRight, SendRight, bool}|null
     */
    private static function parseRights(string $rights): ?array
    {
        if ('manage' === $rights) {
            return [MailRight::Organize, SendRight::As, true];
        }

        [$mail, $send] = array_pad(explode('+', $rights, 2), 2, null);

        $mailRight = MailRight::tryFrom($mail);
        $sendRight = match ($send) {
            null        => SendRight::None,
            'draft'     => SendRight::Draft,
            'on-behalf' => SendRight::OnBehalf,
            'as'        => SendRight::As,
            default     => null,
        };

        return null === $mailRight || null === $sendRight ? null : [$mailRight, $sendRight, false];
    }
}
