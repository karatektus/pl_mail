<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The routes that keep a one-off choice for its message: "Show images" and
 * "Show as sent" / "Show dark", and the line that blocks the images again.
 */
final class KeptPerMessageControllerTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container = static::getContainer();

        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testShowImagesIsKeptForTheMessage(): void
    {
        $message = $this->message();

        $this->post(sprintf('/mail/images/keep/%d', $message->id));

        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->reloaded($message)->imagesShown);
    }

    public function testShowAsSentAndShowDarkAreKeptForTheMessage(): void
    {
        $message = $this->message();

        $this->post(sprintf('/mail/as-sent/message/%d', $message->id), ['on' => '1']);
        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->reloaded($message)->shownAsSent);

        $this->post(sprintf('/mail/as-sent/message/%d', $message->id), ['on' => '0']);
        self::assertFalse($this->reloaded($message)->shownAsSent);
    }

    public function testWithoutTheTokenNothingIsKept(): void
    {
        $message = $this->message();

        $this->client->request('POST', sprintf('/mail/images/keep/%d', $message->id));

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->reloaded($message)->imagesShown);
    }

    public function testSomebodyElsesMessageIsNotTouched(): void
    {
        $message = $this->message();
        $token   = $this->token();

        $this->client->loginUser($this->seedUser());
        $this->client->request('POST', sprintf('/mail/images/keep/%d', $message->id), [], [], ['HTTP_X_CSRF_TOKEN' => $token]);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->reloaded($message)->imagesShown);
    }

    private function message(): Message
    {
        $message = $this->thread('Kept per message')->messages->first();

        $message->bodyHtmlSafe = '<p>Hello</p><img src="https://cdn.example.test/pixel.png" alt="">';
        $message->addLabel($this->inbox);
        $this->em->flush();

        return $message;
    }

    private function reloaded(Message $message): Message
    {
        $this->em->clear();

        return $this->em->find(Message::class, $message->id);
    }

    /** @param array<string, string> $fields */
    private function post(string $url, array $fields = []): void
    {
        $this->client->request('POST', $url, $fields, [], ['HTTP_X_CSRF_TOKEN' => $this->token()]);
    }

    /** The `ajax` token, read off the layout's meta tag as the page reads it. */
    private function token(): string
    {
        return (string) $this->client->request('GET', '/mail/inbox')
            ->filter('meta[name="csrf-token"]')
            ->attr('content');
    }
}
