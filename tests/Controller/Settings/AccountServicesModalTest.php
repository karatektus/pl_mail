<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Tests\Command\MailFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The services modal stays open after a switch (#1065).
 *
 * The switch used to answer with the stream every account mutation sends, and
 * that stream starts by emptying the modal — right after the account form or a
 * removal, wrong here, where the switches belong together. What is pinned here
 * is the server half: the answer redraws the modal with the account as it now
 * stands (the switch in its new position, the remove-mail block there exactly
 * while mail is off) and still sends the toast and the lists. The browser half,
 * that the modal does not close on the submit itself, is in
 * account-services.spec.ts.
 *
 * Through the real controllers, in a transaction that is never committed.
 */
final class AccountServicesModalTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user = MailFixtures::user($this->em, 'servicesmodal');
        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testSwitchingMailOffRedrawsTheModalInsteadOfEmptyingIt(): void
    {
        $account = MailFixtures::account($this->em, $this->user);

        $this->post($account, 'service/mail', 'account-service', ['enabled' => '0']);

        $body = $this->modalUpdate();

        self::assertStringContainsString(
            sprintf('action="/account/%d/service/mail"', $account->id),
            $body,
            'the switches are back in the modal',
        );
        self::assertMatchesRegularExpression('/role="switch" aria-checked="false"\s+[^>]*Switch on Receive mail/', $body, 'mail now shows as off');
        self::assertStringContainsString(sprintf('action="/account/%d/purge-mail"', $account->id), $body, 'the remove-mail block appears while mail is off');

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('target="toast-region"', $content, 'the toast stays');
        self::assertStringContainsString('target="settings-account-list"', $content, 'and so do the lists');
    }

    public function testSwitchingMailBackOnTakesTheRemoveMailBlockAway(): void
    {
        $account = MailFixtures::account($this->em, $this->user, mailEnabled: false);

        $this->post($account, 'service/mail', 'account-service', ['enabled' => '1']);

        $body = $this->modalUpdate();

        self::assertMatchesRegularExpression('/role="switch" aria-checked="true"\s+[^>]*Switch off Receive mail/', $body);
        self::assertStringNotContainsString('purge-mail', $body);
    }

    public function testRemovingSyncedMailKeepsTheModalOpenToo(): void
    {
        $account = MailFixtures::account($this->em, $this->user, mailEnabled: false);

        $this->post($account, 'purge-mail', 'account-purge-mail', []);

        $body = $this->modalUpdate();

        self::assertStringContainsString(sprintf('action="/account/%d/service/mail"', $account->id), $body);
    }

    public function testTheModalsFormsDoNotCloseItOnSubmit(): void
    {
        $account = MailFixtures::account($this->em, $this->user, mailEnabled: false);

        $crawler = $this->client->request('GET', sprintf('/account/%d/services', $account->id));

        self::assertResponseIsSuccessful();

        $forms = $crawler->filter('#modal form');

        self::assertGreaterThan(1, $forms->count(), 'the switches and the purge');
        self::assertCount($forms->count(), $crawler->filter('#modal form[data-ui--modal-keep-open]'));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param array<string, string> $fields */
    private function post(Account $account, string $path, string $tokenId, array $fields): void
    {
        $this->client->request('POST', sprintf('/account/%d/%s', $account->id, $path), [
            '_token' => $this->token($tokenId . $account->id),
            ...$fields,
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);

        self::assertResponseIsSuccessful();
    }

    /** What the answer puts into the modal frame; fails if it empties it. */
    private function modalUpdate(): string
    {
        $content = (string) $this->client->getResponse()->getContent();
        $start   = strpos($content, '<turbo-stream action="update" target="modal">');

        self::assertNotFalse($start, $content);

        // Up to the stream's own closing tag, not the first </template>: the
        // frame's title is a <template> of its own inside the update.
        $end  = (int) strpos($content, '</turbo-stream>', $start);
        $body = substr($content, $start, $end - $start);

        self::assertStringContainsString('data-account-services', $body, 'redrawn, not emptied');

        return $body;
    }

    /** A token in the browser's own session, as AccountFolderActionsTest mints them. */
    private function token(string $id): string
    {
        $this->client->request('GET', '/settings/accounts');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $this->client->getRequest()->getSession()->save();
            $stack->pop();
        }
    }
}
