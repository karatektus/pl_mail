<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Repository\Mail\MessageDisplayChoice\MessageDisplayChoiceRepository;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use App\Service\Mail\MessageRender;
use App\Service\Mail\MessageRenderer;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * "Show images" and "Show as sent" pressed on one message, kept for that
 * message: the next render starts from them.
 */
final class KeptPerMessageTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private const string BODY = '<p>Newsletter</p><img src="https://cdn.example.test/pixel.png" alt="">';

    private Connection $connection;
    private MessageDisplayChoiceRepository $choices;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);

        $this->choices    = static::getContainer()->get(MessageDisplayChoiceRepository::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        // MessageRenderer asks Security for the reader, as it does on a page.
        static::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($this->user, 'main', $this->user->getRoles()),
        );
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testImagesShownOnAMessageLoadEveryTimeItOpens(): void
    {
        $message = $this->message();
        $this->choices->keepImages($this->user, $message, true);

        $render = $this->render($message);

        self::assertTrue($render->imagesAllowed);
        self::assertTrue($render->imagesShownHere);
        self::assertFalse($render->senderTrusted, 'one message, not the sender');
        self::assertFalse($render->offersImages);
    }

    public function testImagesShownOnAMessageStopAtSpam(): void
    {
        $message = $this->message();
        $this->choices->keepImages($this->user, $message, true);
        $message->addLabel($this->seedLabel('Spam', LabelRole::Spam));

        $render = $this->render($message);

        self::assertFalse($render->imagesAllowed);
        self::assertFalse($render->imagesShownHere);
        self::assertTrue($render->offersImages);
    }

    public function testAMessageShownAsSentStartsAsSentWithoutASenderEntry(): void
    {
        $message = $this->message();
        $this->choices->keepAsSent($this->user, $message, true);

        $render = $this->render($message);

        self::assertTrue($render->startsAsSent);
        self::assertNull($render->shownAsSentBy, 'no "Always shown as sent for …" line: nothing is on the list');
    }

    public function testAMessageNotTurnedStartsAsTheSheetWants(): void
    {
        $render = $this->render($this->message());

        self::assertFalse($render->startsAsSent);
        self::assertFalse($render->imagesShownHere);
    }

    /** The message's own choice is the later and narrower one, both ways. */
    public function testShowDarkOnAMessageWinsOverTheSendersList(): void
    {
        $message = $this->message();
        static::getContainer()->get(SenderExceptionRepository::class)->trust($this->user, SenderExceptionPurpose::AsSent, $message->fromAddress);

        self::assertTrue($this->render($message)->startsAsSent);

        $this->choices->keepAsSent($this->user, $message, false);

        $render = $this->render($message);

        self::assertFalse($render->startsAsSent);
        self::assertNotNull($render->shownAsSentBy, 'still on the list, so the menu still offers Stop');
    }

    /** The same for images: blocked on this message, the sender still trusted. */
    public function testBlockImagesOnAMessageWinsOverTheAllowlist(): void
    {
        $message = $this->message();
        static::getContainer()->get(SenderExceptionRepository::class)->trust($this->user, SenderExceptionPurpose::Images, $message->fromAddress);

        self::assertTrue($this->render($message)->offersBlocking);

        $this->choices->keepImages($this->user, $message, false);

        $render = $this->render($message);

        self::assertFalse($render->imagesAllowed);
        self::assertTrue($render->offersImages);
        self::assertTrue($render->senderTrusted, 'still on the list, so the menu still offers Stop');
    }

    /** The two are columns of one row: keeping one leaves the other. */
    public function testTheTwoChoicesDoNotOverwriteEachOther(): void
    {
        $message = $this->message();
        $this->choices->keepImages($this->user, $message, true);
        $this->choices->keepAsSent($this->user, $message, true);
        $this->choices->keepImages($this->user, $message, false);

        self::assertSame(['imagesShown' => false, 'shownAsSent' => true], $this->choices->choicesAmong($this->user, [(int) $message->id])[$message->id]);
    }

    private function render(Message $message): MessageRender
    {
        return static::getContainer()->get(MessageRenderer::class)->render($message);
    }

    private function message(): Message
    {
        /** @var Message $message */
        $message = $this->thread('Mit Bild')->messages->first();

        $message->bodyHtmlSafe = self::BODY;
        $message->addLabel($this->inbox);

        return $message;
    }
}
