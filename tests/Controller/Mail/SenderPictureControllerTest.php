<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\SenderPictureKind;
use App\Domain\Helper\SenderPictureReference;
use App\Entity\Contacts\Contact;
use App\Entity\Mail\SenderPicture;
use App\Entity\User\User;
use App\Service\Mail\SenderPicture\SenderPictureStore;
use App\Tests\Support\Mail\SenderPictureFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The sender picture route serves exactly the file a reference names, to
 * whoever may see it (#639).
 *
 * Pinned: a stored picture comes back cached as immutable, which is only safe
 * because a reference with a stale version is refused; an SVG is served under
 * a policy that runs nothing; and a contact's photo is its owner's alone —
 * the reference is a number, and numbers can be guessed.
 */
final class SenderPictureControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    /** @var list<string> files this test wrote, removed afterwards */
    private array $written = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user = $this->user('viewer');
        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        foreach ($this->written as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function testAStoredPictureIsServedAsAnImmutableImage(): void
    {
        $picture = $this->stored(SenderPictureFixtures::png(128, 128), 'png');

        $this->client->request('GET', '/sender-picture/' . SenderPictureReference::for(SenderPictureReference::STORED, (int) $picture->id, (string) $picture->file));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertStringContainsString('immutable', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAReferenceToAnOlderPictureIsRefusedRatherThanServingTheNewOne(): void
    {
        $picture = $this->stored(SenderPictureFixtures::png(128, 128), 'png');

        $this->client->request('GET', '/sender-picture/' . SenderPictureReference::for(SenderPictureReference::STORED, (int) $picture->id, 'an-older-file.png'));

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnSvgIsServedUnderAPolicyThatRunsNothing(): void
    {
        $picture = $this->stored(SenderPictureFixtures::svg(), 'svg');

        $this->client->request('GET', '/sender-picture/' . SenderPictureReference::for(SenderPictureReference::STORED, (int) $picture->id, (string) $picture->file));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('sandbox', (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
    }

    public function testSomebodyElsesContactPhotoIsNotFound(): void
    {
        $contact            = Contact::create($this->user('owner'), 'Private Person');
        $contact->photoPath = 'contacts/1/private.jpg';
        $this->em->persist($contact);
        $this->em->flush();

        $this->client->request('GET', '/sender-picture/' . SenderPictureReference::for(SenderPictureReference::CONTACT, (int) $contact->id, 'contacts/1/private.jpg'));

        self::assertResponseStatusCodeSame(404);
    }

    public function testNobodySignedOutGetsAPicture(): void
    {
        $picture = $this->stored(SenderPictureFixtures::png(128, 128), 'png');

        $this->client->restart();
        $this->client->request('GET', '/sender-picture/' . SenderPictureReference::for(SenderPictureReference::STORED, (int) $picture->id, (string) $picture->file));

        self::assertResponseRedirects();
    }

    private function stored(string $bytes, string $extension): SenderPicture
    {
        $store = static::getContainer()->get(SenderPictureStore::class);
        $file  = $store->store($bytes, $extension);

        $this->written[] = (string) $store->path($file);

        $picture = new SenderPicture(SenderPictureKind::Website, 'brand-' . bin2hex(random_bytes(4)) . '.example');
        $picture->found($file, 'test');
        $this->em->persist($picture);
        $this->em->flush();

        return $picture;
    }

    private function user(string $name): User
    {
        $user            = new User();
        $user->email     = sprintf('%s-%s@plmail.test', $name, bin2hex(random_bytes(4)));
        $user->nameFirst = ucfirst($name);
        $user->nameLast  = 'Test';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    #[IgnoreDeprecations] // A listener for one request: see assertSignOutStands().
    public function testTheCountsCannotUndoASignOut(): void
    {
        $this->assertSignOutStands('/mail/sidebar/counts');
    }

    #[IgnoreDeprecations] // A listener for one request: see assertSignOutStands().
    public function testAPictureCannotUndoASignOut(): void
    {
        $picture = $this->stored(SenderPictureFixtures::png(128, 128), 'png');

        $this->assertSignOutStands(
            '/sender-picture/' . SenderPictureReference::for(
                SenderPictureReference::STORED,
                (int) $picture->id,
                (string) $picture->file,
            ),
        );
    }

    private function assertSignOutStands(string $url): void
    {
        $removed = false;

        // The controller has finished. Another request signed out while
        // it was working. The token this request authenticated with is
        // still in TokenStorage; the session no longer holds it.
        $signOut = static function (ResponseEvent $event) use (&$removed): void {
            if (false === $event->isMainRequest()) {
                return;
            }

            $session = $event->getRequest()->getSession();

            self::assertFalse($session->isStarted(), 'The controller kept the lock.');

            $removed = null !== $session->remove('_security_main');

            // Keep the session identifiable when it is read back.
            $session->set('sign_out_witness', true);
            $session->save();
        };

        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(KernelEvents::RESPONSE, $signOut, 2048);

        try {
            $this->client->request('GET', $url);

            self::assertResponseIsSuccessful();
            self::assertTrue($removed, 'The fixture had no authenticated session.');

            $session = $this->client->getRequest()->getSession();

            foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
                self::assertNotSame($session->getName(), $cookie->getName());
            }

            try {
                self::assertTrue($session->get('sign_out_witness'));
                self::assertFalse(
                    $session->has('_security_main'),
                    'The late response restored the signed-out token.',
                );
            } finally {
                $session->save();
            }
        } finally {
            $dispatcher->removeListener(KernelEvents::RESPONSE, $signOut);
        }
    }
}
