<?php

declare(strict_types=1);

namespace App\Tests\Service\Label;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Service\Label\LabelForMailbox;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Each mailbox's own label for a path picked from the merged list (#1347):
 * found whatever its case, made with its parents where it is missing, and
 * never made for a move.
 */
final class LabelForMailboxTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private Connection $connection;
    private Account $shop;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->shop    = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->account->ownsLabels = true;
        $this->shop->ownsLabels    = true;
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheMailboxsOwnLabelIsFoundWhateverItsCase(): void
    {
        $gmail = $this->owned($this->account, 'Invoices');
        $shop  = $this->owned($this->shop, 'INVOICES');

        self::assertSame($shop, $this->resolver()->forLabelling($gmail, $this->shop));
        self::assertSame($gmail, $this->resolver()->forLabelling($gmail, $this->account), 'a label that fits is its own answer');
    }

    public function testAMissingLabelIsMadeInTheMailboxWithItsParents(): void
    {
        $parent = $this->owned($this->account, 'Work');
        $child  = $this->owned($this->account, 'Invoices', $parent);
        $child->color = 'teal';
        $this->em->flush();

        $made = $this->resolver()->forLabelling($child, $this->shop);

        self::assertSame($this->shop, $made->account);
        self::assertSame('Work/Invoices', $made->fullName);
        self::assertSame('teal', $made->color);
        self::assertSame($this->shop, $made->parent?->account, 'the parent was not made in the mailbox as well');
    }

    public function testNothingIsMadeForAMove(): void
    {
        $gmail = $this->owned($this->account, 'Invoices');

        self::assertNull($this->resolver()->existing($gmail, $this->shop));
        self::assertSame([], $this->em->getRepository(Label::class)->findBy(['account' => $this->shop->id, 'name' => 'Invoices']));
    }

    private function resolver(): LabelForMailbox
    {
        return self::getContainer()->get(LabelForMailbox::class);
    }

    private function owned(Account $mailbox, string $name, ?Label $parent = null): Label
    {
        $label            = new Label();
        $label->owner     = $mailbox;
        $label->name      = $name;
        $label->parent    = $parent;
        $label->isVisible = true;
        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }
}
