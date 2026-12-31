<?php

declare(strict_types=1);

namespace App\Tests\Security\AccessSweep;

use App\Domain\Enum\Integration\Provider;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\AddressBook\AddressBook;
use App\Entity\Calendar\BookingPage;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Calendar\CalendarShareLink;
use App\Entity\Contacts\Contact;
use App\Entity\Contacts\ContactMergeRecord;
use App\Entity\Integration\Integration;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Entity\Mail\SenderException;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\Rule\MailRule;
use App\Entity\Task\Task;
use App\Entity\Task\TaskAttachment;
use App\Entity\Task\TaskList;
use App\Entity\Template\MailTemplate;
use App\Entity\Template\TemplateFolder;
use App\Entity\User\ApiToken;
use App\Entity\User\PushSubscription;
use App\Entity\User\TrustedDevice;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Alice and one of everything she can own (#1091): a mailbox with mail, a
 * folder, labels, an attachment, an alias, calendars, tasks, templates, rules,
 * contacts, keys, devices, links. The access sweeps ask for each of these by
 * id as people who may not have it.
 *
 * Expects $em and $connection.
 */
trait SeedsAlice
{
    /** @var array<string, int> Alice's things by key: their ids */
    private array $things = [];

    /** @var array<string, string> the table behind each thing, for fingerprints() */
    private array $tables = [];

    /**
     * Each of Alice's rows, whole, by thing: a refused request changes none.
     *
     * @return array<string, string>
     */
    private function fingerprints(): array
    {
        $out = [];

        foreach ($this->things as $key => $id) {
            $table = $this->tables[$key] ?? null;

            if (null !== $table) {
                $out[$key] = (string) $this->connection->fetchOne(sprintf('SELECT md5(t::text) FROM %s t WHERE t.id = ?', $this->connection->quoteSingleIdentifier($table)), [$id]);
            }
        }

        return $out;
    }

    private function seedAlice(): void
    {
        $alice = $this->person('alice', ['ROLE_USER']);
        $now   = new DateTimeImmutable();

        $account                 = new Account();
        $account->usr            = $alice;
        $account->name           = 'Alice';
        $account->email          = uniqid('alice-', true) . '@example.test';
        $account->username       = $account->email;
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $account->managed        = true;
        $this->em->persist($account);

        $inbox            = new Label();
        $inbox->usr       = $alice;
        $inbox->name      = 'Inbox';
        $inbox->role      = LabelRole::Inbox;
        $inbox->isVisible = true;
        $this->em->persist($inbox);

        $label            = new Label();
        $label->usr       = $alice;
        $label->name      = 'Orders';
        $label->isVisible = true;
        $this->em->persist($label);

        foreach ([$inbox, $label] as $bound) {
            $binding          = new \App\Entity\Label\LabelBinding();
            $binding->label   = $bound;
            $binding->account = $account;
            $this->em->persist($binding);
        }

        $mailbox          = new Mailbox();
        $mailbox->account = $account;
        $mailbox->name     = 'INBOX';
        $mailbox->fullPath = 'INBOX';
        $mailbox->delimiter     = '/';
        $mailbox->isSyncEnabled = true;
        $this->em->persist($mailbox);

        $thread                    = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = 'Alice only';
        $thread->normalizedSubject = 'alice only';
        $thread->threadingMethod   = \App\Domain\Enum\Mail\ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = $now;
        $thread->messageCount      = 1;
        $thread->addLabel($inbox);
        $this->em->persist($thread);

        $message                 = new Message();
        $message->account        = $account;
        $message->thread         = $thread;
        $message->subject        = 'Alice only';
        $message->fromAddress    = 'sender@example.test';
        $message->bodyText       = 'secret';
        $message->receivedAt     = $now;
        $message->sentAt         = $now;
        $message->flags          = [];
        $message->hasAttachments = true;
        $message->addLabel($inbox);
        $thread->addMessage($message);
        $this->em->persist($message);

        $part              = new MessagePart();
        $part->message     = $message;
        $part->contentType = 'application/pdf';
        $part->filename    = 'secret.pdf';
        $part->disposition = 'attachment';
        $this->em->persist($part);

        $alias = new EmailAlias($account, 'alias-' . $account->email, \App\Domain\Enum\Account\EmailAliasSource::cases()[0]);
        $this->em->persist($alias);

        $calendar       = new Calendar();
        $calendar->usr     = $alice;
        $calendar->account = $account;
        $calendar->name = 'Alice';
        $this->em->persist($calendar);

        $event           = new CalendarEvent();
        $event->calendar = $calendar;
        $event->usr      = $alice;
        $event->uid      = uniqid('event-', true);
        $event->title    = 'Alice only';
        $event->startsAt = $now;
        $event->endsAt   = $now->modify('+1 hour');
        $this->em->persist($event);

        $list      = new TaskList();
        $list->usr     = $alice;
        $list->account = $account;
        $list->name = 'Alice only';
        $this->em->persist($list);

        $task           = new Task();
        $task->taskList = $list;
        $task->usr      = $alice;
        $task->uid      = uniqid('task-', true);
        $task->title    = 'Alice only';
        $this->em->persist($task);

        $attachment       = new TaskAttachment();
        $attachment->task = $task;
        $attachment->usr      = $alice;
        $attachment->filename = 'secret.txt';
        $this->em->persist($attachment);

        $folder      = new TemplateFolder();
        $folder->usr  = $alice;
        $folder->name = 'Alice only';
        $this->em->persist($folder);

        $template       = new MailTemplate();
        $template->usr  = $alice;
        $template->name = 'Alice only';
        $template->body = 'secret';
        $this->em->persist($template);

        $rule       = new MailRule();
        $rule->usr  = $alice;
        $rule->name = 'Alice only';
        $this->em->persist($rule);

        $category       = new InboxCategory();
        $category->usr  = $alice;
        $category->name = 'Alice only';
        $this->em->persist($category);

        $integration = new Integration($alice, Provider::Nextcloud, 'Alice');
        $this->em->persist($integration);
        $calDav = new Integration($alice, Provider::CalDav, 'Alice');
        $this->em->persist($calDav);
        $cardDav = new Integration($alice, Provider::CardDav, 'Alice');
        $this->em->persist($cardDav);

        $book = new AddressBook($alice, $account, 'book-1', 'Alice');
        $this->em->persist($book);

        $contact = Contact::create($alice, 'Alice only');
        $this->em->persist($contact);

        $merge = ContactMergeRecord::create($alice, $contact, [], []);
        $this->em->persist($merge);

        $insight          = new \App\Entity\Insight\MailInsight();
        $insight->account = $account;
        $insight->kind    = \App\Domain\Enum\Insight\InsightKind::cases()[0];
        $this->em->persist($insight);

        $unified = new UnifiedInbox($alice, 'Alice only');
        $this->em->persist($unified);

        $apiToken = ApiToken::create($alice, 'Alice only', \App\Domain\Enum\User\ApiTokenScope::all())['token'];
        $this->em->persist($apiToken);

        $device = PushSubscription::webPush($alice, uniqid('device-', true), 'https://push.example.test/' . uniqid());
        $this->em->persist($device);

        $trusted = TrustedDevice::create($alice, 'main', 'Alice only', $now->modify('+1 day'))['device'];
        $this->em->persist($trusted);

        $sender          = new SenderException();
        $sender->usr     = $alice;
        $sender->address = 'sender@example.test';
        $this->em->persist($sender);

        $asSent          = new SenderException();
        $asSent->usr     = $alice;
        $asSent->purpose = SenderExceptionPurpose::AsSent;
        $asSent->address = 'sender@example.test';
        $this->em->persist($asSent);

        $link       = new CalendarShareLink();
        $link->usr  = $alice;
        $link->name        = 'Alice only';
        $link->tokenDigest = hash('sha256', uniqid('', true));
        $this->em->persist($link);

        $page           = new BookingPage();
        $page->usr      = $alice;
        $page->calendar = $calendar;
        $page->name        = 'Alice only';
        $page->tokenDigest = hash('sha256', uniqid('', true));
        $this->em->persist($page);

        $userKey = new \App\Entity\Crypto\UserKey($alice, 'wrapped');
        $this->em->persist($userKey);

        $addressKey = new \App\Entity\Crypto\AddressKey($alice, $userKey, str_repeat('A', 40), 'public', 'private', 'token', \App\Domain\Enum\Crypto\AddressKeyOrigin::cases()[0], null, null);
        $this->em->persist($addressKey);

        $copy = new \App\Entity\Crypto\UserKeyCopy($userKey, \App\Domain\Enum\Crypto\UserKeyCopyKind::cases()[0], 'wrapped');
        $this->em->persist($copy);

        $smime = new \App\Entity\Crypto\SmimeCertificate($alice, $userKey, str_repeat('B', 40), 'cert', '', 'private', [$account->email], 'CN=Alice', 'CN=CA', $now->modify('-1 day'), $now->modify('+1 year'));
        $this->em->persist($smime);

        $contactKey = new \App\Entity\Crypto\ContactKey($alice, 'bob@example.test', str_repeat('C', 40), 'public', \App\Domain\Enum\Crypto\ContactKeyOrigin::cases()[0], \App\Domain\Enum\Crypto\ContactKeyStatus::cases()[0], null, $now);
        $this->em->persist($contactKey);

        $certificate = new \App\Entity\Crypto\ContactCertificate($alice, 'bob@example.test', str_repeat('D', 40), 'cert', false, \App\Domain\Enum\Crypto\ContactKeyStatus::cases()[0], 'CN=Bob', 'CN=CA', $now->modify('-1 day'), $now->modify('+1 year'), $now);
        $this->em->persist($certificate);

        $this->em->flush();

        $objects = [
            'userKey'        => $userKey,
            'addressKey'     => $addressKey,
            'keyCopy'        => $copy,
            'smime'          => $smime,
            'contactKey'     => $contactKey,
            'certificate'    => $certificate,
            'alice'          => $alice,
            'account'        => $account,
            'label'          => $label,
            'mailbox'        => $mailbox,
            'thread'         => $thread,
            'message'        => $message,
            'part'           => $part,
            'alias'          => $alias,
            'calendar'       => $calendar,
            'event'          => $event,
            'taskList'       => $list,
            'task'           => $task,
            'taskAttachment' => $attachment,
            'templateFolder' => $folder,
            'template'       => $template,
            'rule'           => $rule,
            'category'       => $category,
            'integration'    => $integration,
            'calDav'         => $calDav,
            'cardDav'        => $cardDav,
            'addressBook'    => $book,
            'contact'        => $contact,
            'merge'          => $merge,
            'unifiedInbox'   => $unified,
            'insight'        => $insight,
            'apiToken'       => $apiToken,
            'pushDevice'     => $device,
            'trustedDevice'  => $trusted,
            'trustedSender'  => $sender,
            'asSentSender'   => $asSent,
            'shareLink'      => $link,
            'bookingPage'    => $page,
        ];

        foreach ($objects as $key => $object) {
            $this->things[$key] = (int) $object->id;
            $this->tables[$key] = $this->em->getClassMetadata($object::class)->getTableName();
        }

        $this->alice   = $alice;
        $this->account = $account;
    }

    private User $alice;
    private Account $account;

    /** @param list<string> $roles */
    private function person(string $tag, array $roles): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Sweep';
        $user->roles     = $roles;
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function share(User $member, MailRight $mail): void
    {
        $row            = AccountAccess::forUser($this->em->find(Account::class, $this->things['account']), $member);
        $row->mailRight = $mail;
        $row->sendRight = SendRight::None;

        $this->em->persist($row);
        $this->em->flush();

        $this->things['accessRow'] = (int) $row->id;
    }
}
