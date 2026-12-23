<?php

declare(strict_types=1);

namespace App\Tests\Repository\Mail;

use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which entry trusts a sender, and what undoing it removes (#807), for each
 * purpose apart (#1181).
 *
 * The narrowest entry is the one named under the message: the address, then
 * a pattern, then the domain. "Stop showing" removes all of them, because
 * removing only the named one would leave the images loading.
 */
final class SenderExceptionRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private SenderExceptionRepository $senders;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->senders    = $container->get(SenderExceptionRepository::class);

        $this->connection->beginTransaction();

        $this->user = $this->seedUser('images-owner');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheNarrowestEntryIsTheOneThatTrusts(): void
    {
        $this->senders->add($this->user, SenderExceptionPurpose::Images, '*@stripe.com');
        $this->senders->add($this->user, SenderExceptionPurpose::Images, 'invoice+*@stripe.com');
        $this->senders->add($this->user, SenderExceptionPurpose::Images, 'invoice+one@stripe.com');

        self::assertSame(
            [
                'invoice+one@stripe.com' => 'invoice+one@stripe.com',
                'invoice+two@stripe.com' => 'invoice+*@stripe.com',
                'support@stripe.com'     => '*@stripe.com',
            ],
            $this->senders->findTrustedAmong($this->user, SenderExceptionPurpose::Images, [
                'invoice+one@stripe.com',
                'invoice+two@stripe.com',
                'support@stripe.com',
                'someone@elsewhere.test',
            ]),
        );
    }

    public function testAPatternTrustsOnlyWhatItMatches(): void
    {
        $this->senders->add($this->user, SenderExceptionPurpose::Images, 'invoice+*@stripe.com');

        self::assertTrue($this->senders->isTrusted($this->user, SenderExceptionPurpose::Images, 'invoice+statements+acct_134@stripe.com'));
        self::assertFalse($this->senders->isTrusted($this->user, SenderExceptionPurpose::Images, 'marketing@stripe.com'));
        self::assertFalse($this->senders->isTrusted($this->user, SenderExceptionPurpose::Images, 'invoice+x@mail.stripe.com'));
    }

    public function testTheDomainButtonTrustsTheExactDomain(): void
    {
        $this->senders->trustDomain($this->user, SenderExceptionPurpose::Images, 'Receipts <billing@Example.com>');

        self::assertSame('*@example.com', $this->senders->entryTrusting($this->user, SenderExceptionPurpose::Images, 'anyone@example.com'));
        self::assertNull($this->senders->entryTrusting($this->user, SenderExceptionPurpose::Images, 'anyone@sub.example.com'));
    }

    public function testStopShowingRemovesEveryEntryThatTrustsTheSender(): void
    {
        $this->senders->add($this->user, SenderExceptionPurpose::Images, 'invoice+one@stripe.com');
        $this->senders->add($this->user, SenderExceptionPurpose::Images, 'invoice+*@stripe.com');
        $this->senders->add($this->user, SenderExceptionPurpose::Images, '*@stripe.com');
        $this->senders->add($this->user, SenderExceptionPurpose::Images, 'news@heise.de');

        $this->senders->distrust($this->user, SenderExceptionPurpose::Images, 'invoice+one@stripe.com');

        self::assertFalse($this->senders->isTrusted($this->user, SenderExceptionPurpose::Images, 'invoice+one@stripe.com'));
        self::assertSame(['news@heise.de'], $this->addresses());
    }

    public function testTheListPutsDomainsFirstThenPatternsThenAddresses(): void
    {
        foreach (['b@example.com', 'a*@example.com', '*@zeta.test', 'a@example.com', '*@alpha.test'] as $entry) {
            $this->senders->add($this->user, SenderExceptionPurpose::Images, $entry);
        }

        self::assertSame(
            ['*@alpha.test', '*@zeta.test', 'a*@example.com', 'a@example.com', 'b@example.com'],
            $this->addresses(),
        );
    }

    public function testAddingTwiceIsOneEntryAndNonsenseIsNone(): void
    {
        self::assertTrue($this->senders->add($this->user, SenderExceptionPurpose::Images, 'stripe.com'));
        self::assertTrue($this->senders->add($this->user, SenderExceptionPurpose::Images, '*@Stripe.com'));
        self::assertFalse($this->senders->add($this->user, SenderExceptionPurpose::Images, '*.stripe.com'));

        self::assertSame(['*@stripe.com'], $this->addresses());
    }

    public function testSomebodyElsesEntryCannotBeRemovedOrSeen(): void
    {
        $other = $this->seedUser('images-other');
        $this->senders->add($other, SenderExceptionPurpose::Images, '*@stripe.com');
        $theirs = $this->senders->findForUser($other, SenderExceptionPurpose::Images)[0];

        $this->senders->removeEntry($this->user, SenderExceptionPurpose::Images, (int) $theirs->id);

        self::assertCount(1, $this->senders->findForUser($other, SenderExceptionPurpose::Images));
        self::assertSame([], $this->senders->findForUser($this->user, SenderExceptionPurpose::Images));
        self::assertFalse($this->senders->isTrusted($this->user, SenderExceptionPurpose::Images, 'anyone@stripe.com'));
    }

    public function testTheTwoListsAreApart(): void
    {
        $this->senders->add($this->user, SenderExceptionPurpose::Images, 'news@shop.example');
        $this->senders->trustDomain($this->user, SenderExceptionPurpose::AsSent, 'letters@paper.example');

        self::assertTrue($this->senders->isTrusted($this->user, SenderExceptionPurpose::Images, 'news@shop.example'));
        self::assertFalse($this->senders->isTrusted($this->user, SenderExceptionPurpose::AsSent, 'news@shop.example'));
        self::assertSame('*@paper.example', $this->senders->entryTrusting($this->user, SenderExceptionPurpose::AsSent, 'anyone@paper.example'));
        self::assertFalse($this->senders->isTrusted($this->user, SenderExceptionPurpose::Images, 'anyone@paper.example'));
    }

    public function testOneSenderCanBeOnBothListsAndLeaveOneOfThem(): void
    {
        $this->senders->add($this->user, SenderExceptionPurpose::Images, 'news@shop.example');
        $this->senders->add($this->user, SenderExceptionPurpose::AsSent, 'news@shop.example');

        self::assertCount(1, $this->senders->findForUser($this->user, SenderExceptionPurpose::AsSent));

        $this->senders->distrust($this->user, SenderExceptionPurpose::AsSent, 'news@shop.example');

        self::assertFalse($this->senders->isTrusted($this->user, SenderExceptionPurpose::AsSent, 'news@shop.example'));
        self::assertTrue($this->senders->isTrusted($this->user, SenderExceptionPurpose::Images, 'news@shop.example'));
    }

    public function testAPatternOnOneListMatchesNothingOnTheOther(): void
    {
        $this->senders->add($this->user, SenderExceptionPurpose::AsSent, 'invoice+*@stripe.com');

        self::assertSame(
            ['invoice+x@stripe.com' => 'invoice+*@stripe.com'],
            $this->senders->findTrustedAmong($this->user, SenderExceptionPurpose::AsSent, ['invoice+x@stripe.com']),
        );
        self::assertSame([], $this->senders->findTrustedAmong($this->user, SenderExceptionPurpose::Images, ['invoice+x@stripe.com']));
    }

    public function testRemovingAnEntryNeedsItsOwnList(): void
    {
        $this->senders->add($this->user, SenderExceptionPurpose::AsSent, '*@paper.example');
        $entry = $this->senders->findForUser($this->user, SenderExceptionPurpose::AsSent)[0];

        $this->senders->removeEntry($this->user, SenderExceptionPurpose::Images, (int) $entry->id);
        self::assertCount(1, $this->senders->findForUser($this->user, SenderExceptionPurpose::AsSent));

        $this->senders->deleteForUser($this->user, SenderExceptionPurpose::Images);
        self::assertCount(1, $this->senders->findForUser($this->user, SenderExceptionPurpose::AsSent));

        $this->senders->removeEntry($this->user, SenderExceptionPurpose::AsSent, (int) $entry->id);
        self::assertSame([], $this->senders->findForUser($this->user, SenderExceptionPurpose::AsSent));
    }

    /** @return list<string> */
    private function addresses(): array
    {
        return array_map(static fn ($entry): string => $entry->address, $this->senders->findForUser($this->user, SenderExceptionPurpose::Images));
    }

    private function seedUser(string $name): User
    {
        $user            = new User();
        $user->email     = $name . '-' . uniqid('', true) . '@plmail.test';
        $user->nameFirst = 'Images';
        $user->nameLast  = 'Owner';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
