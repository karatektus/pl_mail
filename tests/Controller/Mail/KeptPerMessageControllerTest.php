<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\Message;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Repository\Mail\MessageDisplayChoice\MessageDisplayChoiceRepository;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use App\Service\System\InstanceSwitches;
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
        self::assertTrue($this->choice($message)['imagesShown']);
    }

    public function testShowAsSentAndShowDarkAreKeptForTheMessage(): void
    {
        $message = $this->message();

        $this->post(sprintf('/mail/as-sent/message/%d', $message->id), ['on' => '1']);
        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->choice($message)['shownAsSent']);

        $this->post(sprintf('/mail/as-sent/message/%d', $message->id), ['on' => '0']);
        self::assertFalse($this->choice($message)['shownAsSent']);
    }

    public function testWithoutTheTokenNothingIsKept(): void
    {
        $message = $this->message();

        $this->client->request('POST', sprintf('/mail/images/keep/%d', $message->id));

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->choice($message));
    }

    public function testSomebodyElsesMessageIsNotTouched(): void
    {
        $message = $this->message();
        $token   = $this->token();

        $this->client->loginUser($this->seedUser());
        $this->client->request('POST', sprintf('/mail/images/keep/%d', $message->id), [], [], ['HTTP_X_CSRF_TOKEN' => $token]);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->choice($message));
    }

    /** The mail being read turns with the button, not only the list (found on #1189). */
    public function testStopAndAlwaysForgetTheMessagesOwnChoice(): void
    {
        $message = $this->message();

        $this->post(sprintf('/mail/as-sent/message/%d', $message->id), ['on' => '0']);
        $this->press($message, 'dark-reading-always');
        self::assertNull($this->choice($message)['shownAsSent'], 'Always, after Show dark, shows it as sent');
        self::assertTrue($this->isListed($this->user, SenderExceptionPurpose::AsSent, $message));

        $this->post(sprintf('/mail/as-sent/message/%d', $message->id), ['on' => '1']);
        $this->press($message, 'dark-reading-forget');
        self::assertNull($this->choice($message)['shownAsSent'], 'Stop, after Show as sent, shows it dark');
        self::assertFalse($this->isListed($this->user, SenderExceptionPurpose::AsSent, $message));
    }

    public function testTheImagesMenuForgetsTheMessagesOwnChoiceToo(): void
    {
        $message = $this->message();

        $this->post(sprintf('/mail/images/keep/%d', $message->id));
        $this->press($message, 'images-block');
        self::assertFalse($this->choice($message)['imagesShown']);

        $this->press($message, 'always-show-images');
        self::assertNull($this->choice($message)['imagesShown'], 'Always, after Block images, shows them');
        self::assertTrue($this->isListed($this->user, SenderExceptionPurpose::Images, $message));

        $this->press($message, 'images-block');
        self::assertTrue($this->isListed($this->user, SenderExceptionPurpose::Images, $message), 'one message, not the sender');

        $this->press($message, 'images-forget');
        self::assertNull($this->choice($message)['imagesShown']);
        self::assertFalse($this->isListed($this->user, SenderExceptionPurpose::Images, $message));
    }

    /** One member's choices are theirs: the owner's message stays as it was, and the other way round. */
    public function testInASharedMailboxEachReaderChoosesForThemselves(): void
    {
        $message = $this->message();
        $member  = $this->member();

        $this->post(sprintf('/mail/images/keep/%d', $message->id));
        $this->client->loginUser($member);

        self::assertNull($this->choice($message, $member));
        $page = $this->client->request('GET', '/mail/thread/' . $message->thread->id);
        self::assertCount(1, $page->filter('[data-testid="show-images"][aria-pressed="false"]'), 'the owner\'s images do not load for the member');

        $this->post(sprintf('/mail/images/keep/%d', $message->id));
        self::assertResponseStatusCodeSame(204);
        $this->post(sprintf('/mail/as-sent/message/%d', $message->id), ['on' => '1']);
        self::assertResponseStatusCodeSame(204);
        $this->press($message, 'images-block');

        self::assertSame(['imagesShown' => false, 'shownAsSent' => true], $this->choice($message, $member));
        self::assertSame(['imagesShown' => true, 'shownAsSent' => null], $this->choice($message));
    }

    public function testAMemberKeepsSendersOnTheirOwnLists(): void
    {
        $message = $this->message();
        $member  = $this->member();
        $this->client->loginUser($member);

        $this->press($message, 'always-show-images');
        $this->press($message, 'dark-reading-always');

        foreach (SenderExceptionPurpose::cases() as $purpose) {
            self::assertTrue($this->isListed($member, $purpose, $message));
            self::assertFalse($this->isListed($this->user, $purpose, $message));
        }
    }

    private function member(): User
    {
        $this->account->managed = true;
        $member                 = $this->seedUser();
        $access                 = AccountAccess::forUser($this->account, $member);
        $access->mailRight      = MailRight::Read;
        $access->sendRight      = SendRight::None;
        $this->em->persist($access);
        $this->em->flush();
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);

        return $member;
    }

    private function message(): Message
    {
        $message = $this->thread('Kept per message')->messages->first();

        $message->bodyHtmlSafe = '<p>Hello</p><img src="https://cdn.example.test/pixel.png" alt="">';
        $message->addLabel($this->inbox);
        $this->em->flush();

        return $message;
    }

    /** @return array{imagesShown: ?bool, shownAsSent: ?bool}|null */
    private function choice(Message $message, ?User $user = null): ?array
    {
        return static::getContainer()->get(MessageDisplayChoiceRepository::class)
            ->choicesAmong($user ?? $this->user, [(int) $message->id])[$message->id] ?? null;
    }

    /** Presses a form of the message, as whoever is signed in sees it. */
    private function press(Message $message, string $testId): void
    {
        $button = $this->client->request('GET', '/mail/thread/' . $message->thread->id)
            ->filter(sprintf('[data-testid="%s"]', $testId));
        self::assertCount(1, $button, $testId);

        $this->client->submit($button->form());
        self::assertResponseIsSuccessful();
    }

    private function isListed(User $user, SenderExceptionPurpose $purpose, Message $message): bool
    {
        return static::getContainer()->get(SenderExceptionRepository::class)->isTrusted($user, $purpose, $message->fromAddress);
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
