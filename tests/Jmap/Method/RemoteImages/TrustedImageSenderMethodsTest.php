<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\RemoteImages;

use App\Entity\Mail\SenderExceptionPurpose;
use App\Jmap\Method\RemoteImages\TrustedImageSenderGetMethod;
use App\Jmap\Method\RemoteImages\TrustedImageSenderSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use App\Tests\Jmap\JmapTestCase;

/**
 * The web's trusted image senders over JMAP (pl_mail_android#57), so the phone
 * and the browser load the same senders' images: one list, per user.
 */
final class TrustedImageSenderMethodsTest extends JmapTestCase
{
    private TrustedImageSenderGetMethod $get;
    private TrustedImageSenderSetMethod $set;
    private SenderExceptionRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $container        = self::getContainer();
        $this->get        = $container->get(TrustedImageSenderGetMethod::class);
        $this->set        = $container->get(TrustedImageSenderSetMethod::class);
        $this->repository = $container->get(SenderExceptionRepository::class);
    }

    public function testTheSessionCarriesTheAlwaysShowSwitch(): void
    {
        $this->user->alwaysShowImages = true;
        $this->em->flush();

        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertTrue($session['capabilities'][Capability::REMOTE_IMAGES]['alwaysShowImages']);
        self::assertContains(Capability::REMOTE_IMAGES, Capability::SUPPORTED);
    }

    public function testGetListsWhatTheWebTrustedWithItsKind(): void
    {
        $this->repository->add($this->user, SenderExceptionPurpose::Images, 'News@Shop.example');
        $this->repository->add($this->user, SenderExceptionPurpose::Images, 'stripe.com');
        $this->repository->add($this->user, SenderExceptionPurpose::Images, 'alerts*@bank.example');

        $kinds = array_column($this->get->handle([], $this->context())['list'], 'kind', 'address');

        self::assertSame(
            ['*@stripe.com' => 'domain', 'alerts*@bank.example' => 'pattern', 'news@shop.example' => 'address'],
            $kinds,
        );
    }

    public function testCreateTrustsAndIsHarmlessTwice(): void
    {
        $first  = $this->set->handle(['create' => ['t' => ['address' => 'news@shop.example']]], $this->context());
        $second = $this->set->handle(['create' => ['t' => ['address' => 'NEWS@shop.example']]], $this->context());

        self::assertSame(((array) $first['created'])['t']['id'], ((array) $second['created'])['t']['id']);
        self::assertTrue($this->repository->isTrusted($this->user, SenderExceptionPurpose::Images, 'news@shop.example'));
        self::assertNotSame($first['oldState'], $first['newState']);
    }

    public function testAnAddressThatIsNoneIsRefused(): void
    {
        $result = $this->set->handle(['create' => ['t' => ['address' => 'foo@*.de']]], $this->context());

        self::assertSame('invalidProperties', ((array) $result['notCreated'])['t']['type']);
    }

    public function testDestroyRemovesOneEntry(): void
    {
        $this->repository->add($this->user, SenderExceptionPurpose::Images, 'news@shop.example');
        $id = $this->get->handle([], $this->context())['list'][0]['id'];

        $result = $this->set->handle(['destroy' => [$id, '999999']], $this->context());

        self::assertSame([$id], $result['destroyed']);
        self::assertArrayHasKey('999999', (array) $result['notDestroyed']);
        self::assertFalse($this->repository->isTrusted($this->user, SenderExceptionPurpose::Images, 'news@shop.example'));
    }

    /** "Stop showing" takes away whatever trusts the sender, not only its own entry. */
    public function testDistrustRemovesEveryEntryTrustingTheSender(): void
    {
        $this->repository->add($this->user, SenderExceptionPurpose::Images, 'news@shop.example');
        $this->repository->add($this->user, SenderExceptionPurpose::Images, '*@shop.example');
        $this->repository->add($this->user, SenderExceptionPurpose::Images, 'n*@shop.example');
        $this->repository->add($this->user, SenderExceptionPurpose::Images, 'other@else.example');

        $result = $this->set->handle(['distrust' => ['News@Shop.example']], $this->context());

        self::assertCount(3, $result['destroyed']);
        self::assertFalse($this->repository->isTrusted($this->user, SenderExceptionPurpose::Images, 'news@shop.example'));
        self::assertTrue($this->repository->isTrusted($this->user, SenderExceptionPurpose::Images, 'other@else.example'));
    }

    public function testAnEntryIsNotUpdated(): void
    {
        $result = $this->set->handle(['update' => ['1' => ['address' => 'x@y.z']]], $this->context());

        self::assertSame('invalidPatch', ((array) $result['notUpdated'])['1']['type']);
    }

    public function testAnAccountIdIsRefused(): void
    {
        $this->expectException(MethodException::class);

        $this->get->handle(['accountId' => $this->accountId()], $this->context());
    }
}
