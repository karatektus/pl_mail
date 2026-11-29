<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Service\Gmail\GmailAddressFilter;
use PHPUnit\Framework\TestCase;

/**
 * Which addresses are an account's own, and which are another's (#823).
 *
 * An account is matched by more than the address it was connected as: a
 * Google account's primary address can change, and mail then arrives at the
 * new one. But an alias is a weaker claim than an account's own address — a
 * Gmail account that sends as the user's work address must not take the work
 * account's mail.
 */
final class GmailAddressFilterTest extends TestCase
{
    private GmailAddressFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new GmailAddressFilter();
    }

    public function testAnAccountWithoutAliasesIsItsAddress(): void
    {
        $account = $this->account('First.Last@gmail.com');

        self::assertSame(['firstlast@gmail.com'], $this->filter->ownAddresses($account));
    }

    /** The case in the report: connected as one address, receiving at another. */
    public function testTheNewPrimaryAddressIsTheAccountsOwnAndSoIsTheOneItWasConnectedAs(): void
    {
        $account = $this->account('old@custom.test');
        $this->alias($account, 'old@custom.test', EmailAliasStatus::Inactive);
        $this->alias($account, 'new@custom.test', EmailAliasStatus::Primary);

        $own = $this->filter->ownAddresses($account);

        self::assertContains('new@custom.test', $own);
        self::assertContains('old@custom.test', $own, 'still what Gmail\'s own notifications name it by');

        self::assertTrue($this->filter->isAddressedToAccount(['delivered-to' => 'new@custom.test'], $account));
        self::assertTrue($this->filter->isSentByAccount(['from' => 'Me <new@custom.test>'], $account));
    }

    public function testASendAsAliasIsTheAccountsOwnWhileNoOtherAccountHasIt(): void
    {
        $account = $this->account('me@gmail.com');
        $this->alias($account, 'me@gmail.com', EmailAliasStatus::Primary);
        $this->alias($account, 'me@work.test');

        self::assertContains('me@work.test', $this->filter->ownAddresses($account));
    }

    /** …and another account's, once that account is connected here. */
    public function testASendAsAliasForAnotherAccountsAddressIsThatAccounts(): void
    {
        $carrier = $this->account('me@gmail.com');
        $this->alias($carrier, 'me@gmail.com', EmailAliasStatus::Primary);
        $this->alias($carrier, 'me@work.test');

        $work     = $this->account('me@work.test');
        $siblings = $this->filter->siblingMap($carrier, [$work]);

        self::assertSame($work, $siblings['me@work.test']);
        self::assertNotContains('me@work.test', $this->filter->ownAddresses($carrier, $siblings));

        self::assertSame(
            $work,
            $this->filter->resolveReceivedAccount(['to' => 'me@work.test', 'delivered-to' => 'me@gmail.com'], $carrier, $siblings),
            'mail Gmail collected for the work address is the work account\'s',
        );
    }

    /** The other way round: a sibling's alias does not take the carrier's own address. */
    public function testAnotherAccountsAliasForThisAccountsAddressStaysThisAccounts(): void
    {
        $carrier = $this->account('old@custom.test');
        $this->alias($carrier, 'new@custom.test', EmailAliasStatus::Primary);

        $other = $this->account('other@gmail.com');
        $this->alias($other, 'other@gmail.com', EmailAliasStatus::Primary);
        $this->alias($other, 'new@custom.test');

        $siblings = $this->filter->siblingMap($carrier, [$other]);

        self::assertArrayNotHasKey('new@custom.test', $siblings);
        self::assertSame($other, $siblings['other@gmail.com']);

        self::assertSame(
            $carrier,
            $this->filter->resolveReceivedAccount(['to' => 'new@custom.test', 'delivered-to' => 'new@custom.test'], $carrier, $siblings),
        );
    }

    /** A switched-off alias is nobody's: that is what switching it off is for. */
    public function testAnInactiveAliasIsNotClaimed(): void
    {
        $carrier = $this->account('me@gmail.com');
        $this->alias($carrier, 'me@gmail.com', EmailAliasStatus::Primary);
        $this->alias($carrier, 'gone@old.test', EmailAliasStatus::Inactive);

        self::assertNotContains('gone@old.test', $this->filter->ownAddresses($carrier));
    }

    private function account(string $email): Account
    {
        $account        = new Account();
        $account->email = $email;

        return $account;
    }

    private function alias(Account $account, string $address, EmailAliasStatus $status = EmailAliasStatus::Active): void
    {
        $account->addAlias(new EmailAlias($account, $address, EmailAliasSource::Provider, $status));
    }
}
