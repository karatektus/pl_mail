<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Mail;

use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Jmap\Method\Mail\MailboxGetMethod;
use App\Jmap\Method\Mail\MailboxSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Session\SessionBuilder;
use App\Tests\Jmap\JmapTestCase;

/**
 * A rename from under one account (#698): `"plmail:renameScope": "account"` on
 * a Mailbox/set update renames this account's part of the label alone, as the
 * pencil under an account does on the web (#690). Without it a rename is of
 * the label, on every account, which is what a client showing the merged list
 * means.
 */
final class MailboxRenameOnAccountTest extends JmapTestCase
{
    private MailboxSetMethod $method;
    private MailboxGetMethod $get;
    private Account $other;

    protected function setUp(): void
    {
        parent::setUp();

        $container    = self::getContainer();
        $this->method = $container->get(MailboxSetMethod::class);
        $this->get    = $container->get(MailboxGetMethod::class);
        $this->other  = $this->secondAccount();
    }

    public function testARenameForOneAccountLeavesTheOtherAccountsLabelAlone(): void
    {
        $flights = $this->sharedLabel('Flights');
        $id      = $this->mailboxId($flights, $this->account);
        $theirs  = $this->mailboxId($flights, $this->other);

        $result = $this->update($id, ['name' => 'Trips', 'plmail:renameScope' => 'account']);

        self::assertSame([$id => null], (array) $result['updated']);
        self::assertSame('Trips', $this->nameOf($id, $this->account), 'the Mailbox keeps its id');
        self::assertSame('Flights', $this->nameOf($theirs, $this->other));
    }

    public function testWithoutTheScopeARenameIsOfTheLabelEverywhere(): void
    {
        $flights = $this->sharedLabel('Flights');
        $id      = $this->mailboxId($flights, $this->account);
        $theirs  = $this->mailboxId($flights, $this->other);

        $this->update($id, ['name' => 'Trips']);

        self::assertSame('Trips', $this->nameOf($theirs, $this->other));
    }

    /** Renaming "Flights2" back to "Flights": this account's part joins it. */
    public function testANameAnotherAccountsLabelHasJoinsThatLabel(): void
    {
        $flights = $this->labelOn('Flights', $this->other);
        $split   = $this->customLabel('Flights2');
        $id      = $this->mailboxId($split, $this->account);

        $result = $this->update($id, ['name' => 'Flights', 'plmail:renameScope' => 'account']);

        self::assertSame([$id => null], (array) $result['updated']);
        self::assertSame('Flights', $this->nameOf($id, $this->account));
        self::assertSame($id, $this->mailboxId($flights, $this->account), 'joined, with the same Mailbox id');
    }

    public function testANameALabelOnThisAccountHasIsRefused(): void
    {
        $this->customLabel('Trips');
        $flights = $this->sharedLabel('Flights');
        $id      = $this->mailboxId($flights, $this->account);

        $result = $this->update($id, ['name' => 'Trips', 'plmail:renameScope' => 'account']);

        self::assertSame('invalidProperties', ((array) $result['notUpdated'])[$id]['type']);
        self::assertSame('Flights', $this->nameOf($id, $this->account));
    }

    public function testOnALabelOnThisAccountAloneItIsAnOrdinaryRename(): void
    {
        $id = $this->mailboxId($this->customLabel('Recipts'), $this->account);

        $result = $this->update($id, ['name' => 'Receipts', 'plmail:renameScope' => 'account']);

        self::assertSame([$id => null], (array) $result['updated']);
        self::assertSame('Receipts', $this->nameOf($id, $this->account));
    }

    public function testAnUnknownScopeIsRefused(): void
    {
        $id = $this->mailboxId($this->sharedLabel('Flights'), $this->account);

        $result = $this->update($id, ['name' => 'Trips', 'plmail:renameScope' => 'everywhere']);

        self::assertSame('invalidProperties', ((array) $result['notUpdated'])[$id]['type']);
    }

    public function testOtherPropertiesGoInAnUpdateOfTheirOwn(): void
    {
        $id = $this->mailboxId($this->sharedLabel('Flights'), $this->account);

        $result = $this->update($id, ['name' => 'Trips', 'isSubscribed' => false, 'plmail:renameScope' => 'account']);

        self::assertSame('invalidPatch', ((array) $result['notUpdated'])[$id]['type']);
        self::assertSame('Flights', $this->nameOf($id, $this->account));
    }

    public function testTheScopeLabelIsTheOrdinaryRename(): void
    {
        $flights = $this->sharedLabel('Flights');
        $id      = $this->mailboxId($flights, $this->account);

        $this->update($id, ['name' => 'Trips', 'plmail:renameScope' => 'label']);

        self::assertSame('Trips', $this->nameOf($this->mailboxId($flights, $this->other), $this->other));
    }

    /** The view switch itself, so a client lists the labels the way the web does. */
    public function testTheSessionSaysWhetherLabelsAreListedByAccount(): void
    {
        $this->user->labelsByAccount = true;
        $this->em->flush();

        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertTrue($session['capabilities'][Capability::LIST_VIEW]['labelsByAccount']);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function sharedLabel(string $name): Label
    {
        $label = $this->customLabel($name);
        $this->labelResolver->binding($label, $this->other);
        $this->em->flush();

        return $label;
    }

    private function labelOn(string $name, Account $account): Label
    {
        $label       = new Label();
        $label->usr  = $this->user;
        $label->name = $name;
        $this->em->persist($label);
        $this->em->flush();

        $this->labelResolver->binding($label, $account);
        $this->em->flush();

        return $label;
    }

    private function mailboxId(Label $label, Account $account): string
    {
        $this->em->refresh($label);

        return (string) $label->bindingFor($account)?->id;
    }

    /**
     * @param array<string,mixed> $patch
     *
     * @return array<string,mixed>
     */
    private function update(string $id, array $patch): array
    {
        return $this->method->handle(
            ['accountId' => $this->accountId(), 'update' => [$id => $patch]],
            $this->context(),
        );
    }

    private function nameOf(string $id, Account $account): string
    {

        $result = $this->get->handle(['accountId' => (string) $account->id, 'ids' => [$id]], $this->context());

        return (string) $result['list'][0]['name'];
    }
}
