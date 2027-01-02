<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Label;

use App\Entity\Label\Label;
use App\Entity\Label\LabelBinding;
use App\Entity\Mail\Account;
use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Jmap\Method\Label\LabelGroupApplyMethod;
use App\Jmap\Method\Label\LabelGroupChangesMethod;
use App\Jmap\Method\Label\LabelGroupGetMethod;
use App\Jmap\Method\Label\LabelGroupSetMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Tests\Jmap\JmapTestCase;

/**
 * LabelGroup/get, /changes and /set (#1347): the web's merged label rows,
 * sent to the apps with the Mailboxes each is made of, and the reader's own
 * look for a row set from an app as from the web.
 */
final class LabelGroupMethodsTest extends JmapTestCase
{
    public function testTwoMailboxesInvoicesAreOneRowWithBothMailboxes(): void
    {
        $second = $this->secondAccount();
        $mine   = $this->invoices($this->account);
        $theirs = $this->invoices($second);

        $rows = $this->get()['list'];

        self::assertCount(1, $rows);
        self::assertSame('invoices', $rows[0]['id']);
        self::assertSame('Invoices', $rows[0]['name']);
        self::assertNull($rows[0]['parentId']);
        self::assertEqualsCanonicalizing([
            ['accountId' => (string) $this->account->id, 'mailboxId' => (string) $mine->bindingFor($this->account)?->id],
            ['accountId' => (string) $second->id, 'mailboxId' => (string) $theirs->bindingFor($second)?->id],
        ], $rows[0]['mailboxes']);
    }

    public function testTheReadersOwnLookIsSetAndComesBack(): void
    {
        $this->invoices($this->account);
        $state = $this->get()['state'];

        $result = self::getContainer()->get(LabelGroupSetMethod::class)->handle([
            'accountId' => $this->accountId(),
            'update'    => ['invoices' => ['myColor' => 'teal', 'isHidden' => true]],
        ], $this->context());

        self::assertArrayHasKey('invoices', (array) $result['updated']);
        self::assertNotSame($state, $result['newState']);

        $row = $this->get()['list'][0];

        self::assertSame('teal', $row['myColor']);
        self::assertSame('teal', $row['color']);
        self::assertTrue($row['isHidden']);
    }

    public function testAColourThatIsNoLabelColourIsRefused(): void
    {
        $this->invoices($this->account);

        $result = self::getContainer()->get(LabelGroupSetMethod::class)->handle([
            'accountId' => $this->accountId(),
            'update'    => ['invoices' => ['myColor' => 'chartreuse']],
        ], $this->context());

        self::assertSame('invalidProperties', ((array) $result['notUpdated'])['invoices']['type'] ?? null);
    }

    public function testChangesSinceTheCurrentStateAreNoneAndSinceAnOlderOneCannotBeCalculated(): void
    {
        $this->invoices($this->account);
        $state   = $this->get()['state'];
        $changes = self::getContainer()->get(LabelGroupChangesMethod::class);

        self::assertSame([], $changes->handle(['accountId' => $this->accountId(), 'sinceState' => $state], $this->context())['updated']);

        $this->expectException(MethodException::class);

        $changes->handle(['accountId' => $this->accountId(), 'sinceState' => 'older'], $this->context());
    }

    /** @return array{state: string, list: list<array<string, mixed>>} */
    /** Label as a row: the account's own label of the path, made for it. */
    public function testAddingMakesTheAccountsOwnLabelAndPutsItOn(): void
    {
        $this->account->ownsLabels = true;
        $this->invoices($this->secondAccount());
        $message = $this->receivedMessage();

        $result = $this->apply(['action' => 'add', 'emailIds' => [(string) $message->id, '999999999']]);

        self::assertSame([(string) $message->id], $result['applied']);
        self::assertSame('notFound', $result['notApplied']['999999999']['type']);

        $own = $this->ownInvoices();
        self::assertInstanceOf(Label::class, $own, 'the account was not given its own Invoices');
        self::assertContains($own->id, $this->labelIdsOn($message));

        $this->apply(['action' => 'remove', 'emailIds' => [(string) $message->id]]);
        self::assertNotContains($own->id, $this->labelIdsOn($message));
    }

    /** Move to a row on a plain IMAP account asks before making a folder. */
    public function testMovingAsksBeforeMakingAFolderAndNoMovesNothing(): void
    {
        $this->account->ownsLabels = true;
        $this->invoices($this->secondAccount());
        $message = $this->receivedMessage();

        $asked = $this->apply(['action' => 'move', 'emailIds' => [(string) $message->id]]);
        self::assertTrue($asked['folderNeeded']);
        self::assertSame([], $asked['applied']);
        self::assertNull($this->ownInvoices(), 'a label was made before anybody said yes');

        $declined = $this->apply(['action' => 'move', 'emailIds' => [(string) $message->id], 'makeFolder' => false]);
        self::assertFalse($declined['folderNeeded']);
        self::assertSame([], $declined['applied']);
        self::assertContains('inbox', $this->rolesOn($message), 'the mail moved anyway');
    }

    /** Where the account has the label, the move takes it there and out of the inbox. */
    public function testMovingWhereTheLabelIsFilesItAndTakesItOutOfTheInbox(): void
    {
        $this->account->ownsLabels = true;
        $own     = $this->invoices($this->account);
        $message = $this->receivedMessage();

        $result = $this->apply(['action' => 'move', 'emailIds' => [(string) $message->id], 'fromMailboxId' => $this->mailboxIdFor(LabelRole::Inbox)]);

        self::assertSame([(string) $message->id], $result['applied']);
        self::assertContains($own->id, $this->labelIdsOn($message));
        self::assertNotContains('inbox', $this->rolesOn($message));
    }

    /** An account that does not own its labels yet gets none made. */
    public function testAnAccountThatCannotHaveTheLabelIsRefused(): void
    {
        $this->invoices($this->secondAccount());
        $message = $this->receivedMessage();

        $this->expectException(MethodException::class);
        $this->apply(['action' => 'add', 'emailIds' => [(string) $message->id]]);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function apply(array $arguments): array
    {
        $this->em->flush();

        $json = json_encode(self::getContainer()->get(LabelGroupApplyMethod::class)->handle(
            ['accountId' => $this->accountId(), 'groupId' => 'invoices'] + $arguments,
            $this->context(),
        ), JSON_THROW_ON_ERROR);

        return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    private function ownInvoices(): ?Label
    {
        return $this->em->getRepository(Label::class)->findOneBy(['account' => $this->account->id, 'name' => 'Invoices']);
    }

    /** @return list<int|null> */
    private function labelIdsOn(Message $message): array
    {
        $this->em->refresh($message);

        return array_map(static fn (Label $label): ?int => $label->id, $message->labels->toArray());
    }

    private function get(): array
    {
        /** @var array{state: string, list: list<array<string, mixed>>} $result */
        $result = self::getContainer()->get(LabelGroupGetMethod::class)->handle(['accountId' => $this->accountId(), 'ids' => null], $this->context());

        return $result;
    }

    /** The mailbox's own "Invoices", on that mailbox. */
    private function invoices(Account $mailbox): Label
    {
        $label            = new Label();
        $label->owner     = $mailbox;
        $label->name      = 'Invoices';
        $label->isVisible = true;
        $this->em->persist($label);

        $binding          = new LabelBinding();
        $binding->label   = $label;
        $binding->account = $mailbox;
        $label->addBinding($binding);
        $this->em->persist($binding);
        $this->em->flush();

        return $label;
    }
}
