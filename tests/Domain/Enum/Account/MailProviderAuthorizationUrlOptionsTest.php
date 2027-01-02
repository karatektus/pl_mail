<?php

declare(strict_types=1);

namespace App\Tests\Domain\Enum\Account;

use App\Domain\Enum\Account\MailProvider;
use PHPUnit\Framework\TestCase;

final class MailProviderAuthorizationUrlOptionsTest extends TestCase
{
    public function testMicrosoftPromptsForAccountSelection(): void
    {
        self::assertSame(['prompt' => 'select_account'], MailProvider::Microsoft->authorizationUrlOptions());
    }

    public function testGooglePromptsForConsent(): void
    {
        self::assertSame(['prompt' => 'consent'], MailProvider::Google->authorizationUrlOptions());
    }
}
