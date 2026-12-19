<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Helper\AvatarStorage;
use App\Domain\Helper\SenderPictureReference;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * An account's own picture (#707): set and removed through the dialog the
 * row's menu opens, and served as a sender picture.
 *
 * SenderPicturesTest pins which picture an address wears; this pins that the
 * file gets there and back, and that only the owner can put one there.
 */
final class AccountPictureTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    /** @var list<int> accounts whose picture folder is removed afterwards */
    private array $folders = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $user instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->user = $user;
        $this->client->loginUser($user);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        // Files are not in the transaction: put the folders back by hand.
        foreach ($this->folders as $id) {
            static::getContainer()->get(AvatarStorage::class)->deleteAllFor(Account::pictureStorageKey($id));
        }

        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheOwnerSetsAPictureItIsServedAndRemovingItTakesItAway(): void
    {
        $account = $this->account($this->user);

        $this->client->request('POST', $this->url($account), ['_token' => $this->token($account)], ['picture' => $this->png()]);

        self::assertLessThan(400, $this->client->getResponse()->getStatusCode());

        $this->em->clear();
        $picture = $this->em->find(Account::class, $account->id)?->picture;

        self::assertNotNull($picture);

        $reference = SenderPictureReference::for(SenderPictureReference::ACCOUNT, (int) $account->id, $picture);

        $this->client->request('GET', '/sender-picture/' . $reference);

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('image/', (string) $this->client->getResponse()->headers->get('Content-Type'));

        $crawler = $this->client->request('GET', $this->url($account));

        self::assertSame(1, $crawler->filter('[data-account-picture-current]')->count(), 'the dialog shows the current picture');

        $this->client->request('POST', $this->url($account), ['_token' => $this->token($account), 'remove' => '1']);

        $this->em->clear();
        self::assertNull($this->em->find(Account::class, $account->id)?->picture);

        $this->client->request('GET', '/sender-picture/' . $reference);

        self::assertResponseStatusCodeSame(404);
    }

    public function testWhatIsNotAPictureIsRefused(): void
    {
        $account = $this->account($this->user);
        $path    = (string) tempnam(sys_get_temp_dir(), 'pic');
        file_put_contents($path, 'not an image');

        $this->client->request('POST', $this->url($account), ['_token' => $this->token($account)], [
            'picture' => new UploadedFile($path, 'me.png', 'image/png', null, true),
        ]);

        self::assertResponseStatusCodeSame(400);

        $this->em->clear();
        self::assertNull($this->em->find(Account::class, $account->id)?->picture);
    }

    public function testSomebodyElsesAccountCannotBeGivenAPicture(): void
    {
        $theirs = $this->account($this->stranger());

        $this->client->request('GET', $this->url($theirs));
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);

        $this->client->request('POST', $this->url($theirs), ['_token' => 'whatever'], ['picture' => $this->png()]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);

        $this->em->clear();
        self::assertNull($this->em->find(Account::class, $theirs->id)?->picture);
    }

    // ── fixture ──────────────────────────────────────────────────────────────

    private function url(Account $account): string
    {
        return '/account/' . $account->id . '/picture';
    }

    /** The dialog's own token, read off the dialog. */
    private function token(Account $account): string
    {
        $crawler = $this->client->request('GET', $this->url($account));

        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('form[data-account-picture-form] input[name="_token"]')->attr('value');
    }

    private function png(): UploadedFile
    {
        $image = imagecreatetruecolor(8, 8);
        $path  = sys_get_temp_dir() . '/account-picture-' . bin2hex(random_bytes(4)) . '.png';

        imagepng($image, $path);

        return new UploadedFile($path, 'me.png', 'image/png', null, true);
    }

    private function stranger(): User
    {
        $user = new User();

        $user->email     = 'stranger-' . bin2hex(random_bytes(4)) . '@joder.dev';
        $user->password  = 'not-a-real-hash';
        $user->nameFirst = 'Stran';
        $user->nameLast  = 'Ger';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function account(User $user): Account
    {
        $email   = 'picture-' . bin2hex(random_bytes(4)) . '@example.test';
        $account = new Account();

        $account->usr         = $user;
        $account->username    = $email;
        $account->email       = $email;
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->imapHost    = 'imap.example.test';

        $this->em->persist($account);
        $this->em->flush();

        $this->folders[] = (int) $account->id;

        return $account;
    }
}
