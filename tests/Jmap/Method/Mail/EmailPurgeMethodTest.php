<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Jmap\Method\Mail\EmailPurgeMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Tests\Jmap\JmapTestCase;

/**
 * Email/purge deletes for good what the web's delete-now buttons would, and
 * nothing else (#1401).
 *
 * The two refusals are the subject: the user's switch, which the web enforces
 * on the POST and not only by hiding the button, and mail that is not in the
 * bin or in spam, which a purge must never reach. A purge that slipped past
 * either would be the only mistake in plMail that cannot be undone.
 */
final class EmailPurgeMethodTest extends JmapTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->user->deleteNowButtons = true;
        $this->em->flush();
    }

    public function testMailInTheBinIsDeletedForGood(): void
    {
        $binned = $this->receivedMessage([LabelRole::Trash]);
        $id     = (string) $binned->id;

        $result = $this->purge([$id]);

        self::assertSame([$id], $result['purged']);
        self::assertEquals(new \stdClass(), $result['notPurged']);
        self::assertNull($this->em->getRepository(Message::class)->find((int) $id), 'the row should be gone');
    }

    public function testSpamIsDeletedForGoodAsWell(): void
    {
        $id = (string) $this->receivedMessage([LabelRole::Spam])->id;

        self::assertSame([$id], $this->purge([$id])['purged']);
    }

    public function testMailOutsideTheBinIsLeftWhereItIsRatherThanDeleted(): void
    {
        $inbox = $this->receivedMessage([LabelRole::Inbox]);
        $id    = (string) $inbox->id;

        $result = $this->purge([$id]);

        self::assertSame([], $result['purged']);
        self::assertSame('notDiscarded', $result['notPurged']->{$id}['type']);
        self::assertNotNull($this->em->getRepository(Message::class)->find((int) $id), 'an Inbox mail must survive a purge');
    }

    public function testAnUnknownIdIsNotFoundAndTheRestStillGoes(): void
    {
        $id = (string) $this->receivedMessage([LabelRole::Trash])->id;

        $result = $this->purge(['999999999', $id]);

        self::assertSame([$id], $result['purged']);
        self::assertSame('notFound', $result['notPurged']->{'999999999'}['type']);
    }

    public function testWithDeleteNowOffNothingIsDeletedRatherThanTheSwitchBeingOnlyCosmetic(): void
    {
        $this->user->deleteNowButtons = false;
        $this->em->flush();

        $binned = $this->receivedMessage([LabelRole::Trash]);

        try {
            $this->purge([(string) $binned->id]);
            self::fail('Email/purge should refuse while Delete now is off.');
        } catch (MethodException $e) {
            self::assertSame('forbidden', $e->errorType);
        }

        self::assertNotNull($this->em->getRepository(Message::class)->find((int) $binned->id));
    }

    public function testTooManyIdsAreRefusedWhole(): void
    {
        $this->expectException(MethodException::class);

        $this->purge(array_map('strval', range(1, 501)));
    }

    public function testTheSessionSaysWhetherDeleteNowIsOn(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertContains(Capability::DISPOSAL, Capability::SUPPORTED);
        self::assertSame(['deleteNow' => true], $session['capabilities'][Capability::DISPOSAL]);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, mixed>
     */
    private function purge(array $ids): array
    {
        return self::getContainer()->get(EmailPurgeMethod::class)->handle(
            ['accountId' => $this->accountId(), 'ids' => $ids],
            $this->context(),
        );
    }
}
