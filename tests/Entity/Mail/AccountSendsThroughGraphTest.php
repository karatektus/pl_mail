<?php

declare(strict_types=1);

namespace App\Tests\Entity\Mail;

use App\Entity\Mail\Account;
use PHPUnit\Framework\TestCase;

/**
 * Which accounts the warning after connecting a Microsoft account is for
 * (#1045): mail that leaves through Graph, which Microsoft has been accepting
 * and not delivering.
 */
final class AccountSendsThroughGraphTest extends TestCase
{
    public function testAMicrosoftAccountThatSendsDoesSoThroughGraphByDefault(): void
    {
        self::assertTrue($this->microsoft()->sendsThroughGraph());
    }

    public function testNotOnceItSendsOverSmtp(): void
    {
        $account = $this->microsoft();
        $account->sendsOverOutlookSmtp = true;

        self::assertFalse($account->sendsThroughGraph());
    }

    public function testNotWhenItDoesNotSendAtAll(): void
    {
        $account = $this->microsoft();
        $account->sendEnabled = false;

        self::assertFalse($account->sendsThroughGraph());
    }

    public function testNeverForAnotherProvider(): void
    {
        $account = $this->microsoft();
        $account->oauthProvider = 'google';

        self::assertFalse($account->sendsThroughGraph());
    }

    private function microsoft(): Account
    {
        $account                = new Account();
        $account->authType      = 'oauth2';
        $account->oauthProvider = 'microsoft';

        return $account;
    }
}
