<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * A `warning` flash is shown, and stays until it is closed.
 *
 * The OAuth callback set warnings — a calendar declined on Google's consent
 * screen, and since #1045 the note about Graph sending after a Microsoft
 * account is added — while the layout rendered only success, error and info,
 * so they were dropped without a word.
 */
final class WarningFlashToastTest extends WebTestCase
{
    public function testAWarningFlashIsAToastThatDoesNotHideItself(): void
    {
        $client = static::createClient();
        $user   = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'e2e-admin@plmail.test']);

        if (false === $user instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $client->loginUser($user);
        $client->request('GET', '/settings/accounts');

        $session = $client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $session->getFlashBag()->add('warning', 'Check that your mail arrives.');
        $session->save();

        $crawler = $client->request('GET', '/settings/accounts');
        $toast   = $crawler->filter('#toast-region [data-flash-toast="warning"] [data-controller="ui--toast"]');

        self::assertCount(1, $toast);
        self::assertStringContainsString('Check that your mail arrives.', $toast->text());
        self::assertSame('0', $toast->attr('data-ui--toast-duration-value'), 'stays until it is closed');
        self::assertCount(1, $toast->filter('.text-warning'), 'the icon and its ring carry the tone');
        self::assertCount(0, $toast->filter('[data-ui--toast-target="left"]'), 'no time to show, so no ring that empties');
    }
}
