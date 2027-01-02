<?php

declare(strict_types=1);

namespace App\Tests\Service\Label;

use App\Domain\DTO\Label\LabelGroup;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use App\Service\Label\LabelGroups;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The merged label list (#1347): the labels of the mailboxes in a person's
 * inbox, one row per path, whoever owns each.
 *
 * The example is the issue's: me@gmail.com with Invoices and Bank,
 * info@shop.com with Invoices and Orders. Shared or not, each mailbox owns
 * its labels, and the person still sees Invoices once. Against the real
 * database, because which mailboxes count is the inbox's own query.
 */
final class LabelGroupsTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;
    private Account $gmail;
    private Account $shop;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user  = $this->person();
        $this->gmail = $this->mailbox($this->user, 0);
        $this->shop  = $this->mailbox($this->user, 1);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** Invoices in both mailboxes is one row holding both labels. */
    public function testTheSameNameInTwoMailboxesIsOneRow(): void
    {
        $gmailInvoices = $this->label($this->gmail, 'Invoices');
        $shopInvoices  = $this->label($this->shop, 'Invoices');
        $this->label($this->gmail, 'Bank');
        $this->label($this->shop, 'Orders');

        $roots = $this->labelGroups()->roots($this->user);

        self::assertSame(['Bank', 'Invoices', 'Orders'], array_map(static fn (LabelGroup $group): string => $group->name, $roots));

        $invoices = $this->labelGroups()->byPath($this->user, 'invoices');
        self::assertInstanceOf(LabelGroup::class, $invoices);
        self::assertSame([$gmailInvoices->id, $shopInvoices->id], $invoices->ids, 'the row does not hold both mailboxes\' labels, in the reader\'s order');
    }

    /** The whole path decides: Work/Invoices and Home/Invoices are two rows, nested. */
    public function testTheWholePathDecides(): void
    {
        $work = $this->label($this->gmail, 'Work');
        $home = $this->label($this->shop, 'Home');
        $this->label($this->gmail, 'Invoices', $work);
        $this->label($this->shop, 'Invoices', $home);
        $this->label($this->shop, 'Work');

        $roots = $this->labelGroups()->roots($this->user);

        self::assertSame(['Home', 'Work'], array_map(static fn (LabelGroup $group): string => $group->name, $roots));
        self::assertCount(2, $this->labelGroups()->byPath($this->user, 'Work')->members ?? []);
        self::assertCount(1, $this->labelGroups()->byPath($this->user, 'Work/Invoices')->members ?? []);
        self::assertSame('Work', $this->labelGroups()->byPath($this->user, 'Work/Invoices')?->parent?->name);
    }

    /**
     * One mailbox with both "work" and "Work" keeps two rows: plMail could not
     * say which of them the other mailbox's label is, so that one joins the
     * row spelled like it.
     */
    public function testTwoSpellingsInOneMailboxStayApart(): void
    {
        $lower = $this->label($this->gmail, 'work');
        $upper = $this->label($this->gmail, 'Work');
        $shop  = $this->label($this->shop, 'Work');

        $groups   = $this->labelGroups();
        $lowerRow = $groups->of($this->user, $lower);
        $upperRow = $groups->of($this->user, $upper);

        self::assertNotSame($lowerRow, $upperRow);
        self::assertSame($upperRow, $groups->of($this->user, $shop));
        self::assertCount(2, $groups->roots($this->user));
    }

    /** A mailbox whose mail is not in the reader's inbox shows no labels there. */
    public function testAMailboxOutsideTheInboxShowsNoLabels(): void
    {
        $stranger = $this->person();
        $theirs   = $this->mailbox($stranger, 0);
        $this->label($theirs, 'Secret');

        $this->shop->hidden = true;
        $this->em->flush();
        $this->label($this->shop, 'Orders');

        self::assertSame([], $this->labelGroups()->roots($this->user));
    }

    /** The person's own label, on no mail yet, is in the list and named first. */
    public function testThePersonsOwnLabelIsInTheListAndNamesTheRow(): void
    {
        $this->label($this->gmail, 'INVOICES');
        $own = $this->label($this->user, 'Invoices');

        $row = $this->labelGroups()->byPath($this->user, 'Invoices');

        self::assertSame($own, $row?->members[0]);
        self::assertSame('Invoices', $row->name);
    }

    /** A label under a hidden one is not shown, as it never was. */
    public function testALabelUnderAHiddenOneIsLeftOut(): void
    {
        $work            = $this->label($this->gmail, 'Work');
        $work->isVisible = false;
        $this->label($this->gmail, 'Invoices', $work);

        self::assertSame([], $this->labelGroups()->roots($this->user));
        self::assertNull($this->labelGroups()->byPath($this->user, 'Work/Invoices'));
    }

    // ---------------------------------------------------------------- helpers

    private function labelGroups(): LabelGroups
    {
        // Built here rather than taken from the container, which removes a
        // service nothing injects yet; a new one each time is also a new
        // per-request memo.
        return new LabelGroups(self::getContainer()->get(LabelRepository::class));
    }

    private function person(): User
    {
        $user            = new User();
        $user->email     = uniqid('groups-', true) . '@example.test';
        $user->nameFirst = 'Groups';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function mailbox(User $owner, int $sortOrder): Account
    {
        $account                 = new Account();
        $account->usr            = $owner;
        $account->name           = 'Mailbox';
        $account->email          = uniqid('mailbox-', true) . '@example.test';
        $account->username       = $account->email;
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $account->ownsLabels     = true;
        $account->sortOrder      = $sortOrder;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function label(Account|User $owner, string $name, ?Label $parent = null): Label
    {
        $label            = new Label();
        $label->owner     = $owner;
        $label->name      = $name;
        $label->isVisible = true;

        if (null !== $parent) {
            $parent->addChild($label);
            $label->parent = $parent;
        }

        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }
}
