<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Service\Mail\MessageRenderer;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A rendered message sits on the page colour its sender gave it.
 *
 * Through the real renderer, because the colour comes from bodyHtml and the
 * content from bodyHtmlSafe: the part worth pinning is that the two meet, and
 * that a message whose sender set nothing is rendered exactly as before.
 */
final class MessagePageBackgroundTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheBodyIsWrappedInTheSendersPageColour(): void
    {
        $html = $this->render(
            '<html><head><style>body { background-color: #fff }</style></head><body><p>Hello there</p></body></html>',
            '<p>Hello there</p>',
        );

        self::assertStringStartsWith('<div data-plmail-page style="display: flow-root; background-color: #fff">', $html);
        self::assertStringContainsString('<p>Hello there</p>', $html);
    }

    public function testABodyWithNoPageColourIsRenderedAsBefore(): void
    {
        $html = $this->render('<p>Plain</p>', '<p>Plain</p>');

        self::assertStringNotContainsString('data-plmail-page', $html);
    }

    private function render(string $raw, string $safe): string
    {
        /** @var Message $message */
        $message = $this->thread('Page colour')->messages->first();

        $message->bodyHtml     = $raw;
        $message->bodyHtmlSafe = $safe;
        $message->addLabel($this->inbox);

        return static::getContainer()->get(MessageRenderer::class)->render($message)->content->html;
    }
}
