<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Entity\Mail\Account;
use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Label\Label;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\Message;
use App\Service\Mail\ReplyFromResolver;
use PHPUnit\Framework\TestCase;

/**
 * A reply goes out from the address the mail was sent to.
 *
 * Every case is the same question — which of this account's addresses does the
 * original name — asked of a different place in the message, in the order the
 * resolver looks.
 */
final class ReplyFromResolverTest extends TestCase
{
    private ReplyFromResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new ReplyFromResolver();
    }

    public function testMailSentToAnAliasIsAnsweredFromThatAlias(): void
    {
        $original = $this->original(to: ['Sales@Example.test']);

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $original->account));
    }

    public function testAnAliasInCcCounts(): void
    {
        $original = $this->original(to: ['someone@elsewhere.test'], cc: ['sales@example.test']);

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $original->account));
    }

    /** What the sender typed first is who they thought they were writing to. */
    public function testToIsPreferredOverCc(): void
    {
        $original = $this->original(to: ['sales@example.test'], cc: ['me@example.test']);

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $original->account));
    }

    public function testMailToADisabledAliasIsNotAnsweredFromIt(): void
    {
        $original = $this->original(to: ['old@example.test']);

        self::assertNull($this->resolver->addressFor($original, $original->account));
    }

    public function testMailThatNamesNoneOfTheAccountsAddressesHasNoAnswer(): void
    {
        $original = $this->original(to: ['list@elsewhere.test']);

        self::assertNull($this->resolver->addressFor($original, $original->account));
    }

    /** Bcc and list mail: the address is only in what the server recorded. */
    public function testTheDeliveryHeadersAreReadWhenToAndCcNameNobody(): void
    {
        $original          = $this->original(to: ['list@elsewhere.test']);
        $original->headers = ['Delivered-To' => 'sales@example.test'];

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $original->account));

        // webklex spells header names lowercase with underscores.
        $original->headers = ['x_original_to' => '<Sales@example.test>'];

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $original->account));
    }

    /** A forwarding hop rewrites Delivered-To; what the sender typed still wins. */
    public function testTheVisibleRecipientsWinOverTheDeliveryHeaders(): void
    {
        $original          = $this->original(to: ['sales@example.test']);
        $original->headers = ['Delivered-To' => 'me@example.test'];

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $original->account));
    }

    public function testMailToACatchAllAddressIsAnsweredFromThatAddress(): void
    {
        $account  = $this->catchAllAccount();
        $original = $this->original(to: ['Yo@Shop.test'], account: $account);

        self::assertSame('yo@shop.test', $this->resolver->addressFor($original, $account));
    }

    /** An alias the sender typed is a surer answer than anything at a catch-all domain. */
    public function testAnAliasInToWinsOverACatchAllAddressBesideIt(): void
    {
        $account  = $this->catchAllAccount();
        $original = $this->original(to: ['yo@shop.test', 'sales@example.test'], account: $account);

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $account));
    }

    /**
     * anna@shop.test has a mailbox of her own; the catch-all only catches what
     * has none. The delivery header says which of the two was this mailbox.
     */
    public function testAmongCatchAllAddressesTheOneTheMailWasDeliveredToIsUsed(): void
    {
        $account           = $this->catchAllAccount();
        $original          = $this->original(to: ['anna@shop.test', 'yo@shop.test'], account: $account);
        $original->headers = ['Delivered-To' => 'yo@shop.test'];

        self::assertSame('yo@shop.test', $this->resolver->addressFor($original, $account));
    }

    /**
     * #631, Purelymail: catch-all mail for test@ is delivered to the mailbox
     * user@, Delivered-To is rewritten to user@, and the original recipient
     * is kept in X-Pm-Original-To.
     */
    public function testAProviderThatRewritesDeliveredToIsAnsweredFromTheOriginalRecipient(): void
    {
        $account           = $this->mailboxAtTheCatchAllDomain();
        $original          = $this->original(to: ['test@shop.test'], account: $account);
        $original->headers = [
            'Delivered-To'      => 'user@shop.test',
            'X-Pm-Original-To'  => 'test@shop.test',
            'X-Pm-Known-Alias'  => 'test@shop.test',
        ];

        self::assertSame('test@shop.test', $this->resolver->addressFor($original, $account));
    }

    /**
     * #631, Soverin: the original recipient is only in To and in a Received
     * hop; Delivered-To and the newest hop name the mailbox.
     */
    public function testTheOriginalRecipientIsReadOffAReceivedHop(): void
    {
        $account           = $this->mailboxAtTheCatchAllDomain();
        $original          = $this->original(to: ['test@shop.test'], account: $account);
        $original->headers = [
            'Delivered-To' => 'user@shop.test',
            'Received'     => [
                "from mx.provider.test by store.provider.test with LMTP\n\tfor <user@shop.test>; Tue, 24 Nov 2026 10:00:02 +0100",
                "from mail.elsewhere.test by mx.provider.test with ESMTPS\n\tfor <test@shop.test>; Tue, 24 Nov 2026 10:00:01 +0100",
            ],
        ];

        self::assertSame('test@shop.test', $this->resolver->addressFor($original, $account));
    }

    /**
     * A delivery header that only names the mailbox says nothing about the
     * catch-all, so To answers, as with no delivery header at all.
     */
    public function testADeliveredToNamingOnlyTheMailboxLeavesToToAnswer(): void
    {
        $account           = $this->mailboxAtTheCatchAllDomain();
        $original          = $this->original(to: ['test@shop.test'], account: $account);
        $original->headers = ['Delivered-To' => 'user@shop.test'];

        self::assertSame('test@shop.test', $this->resolver->addressFor($original, $account));
    }

    /** Mail really sent to the mailbox's own address is still answered from it. */
    public function testMailToTheMailboxItselfIsAnsweredFromIt(): void
    {
        $account           = $this->mailboxAtTheCatchAllDomain();
        $original          = $this->original(to: ['user@shop.test'], account: $account);
        $original->headers = ['Delivered-To' => 'user@shop.test'];

        self::assertSame('user@shop.test', $this->resolver->addressFor($original, $account));
    }

    /** Mail FROM the catch-all domain is a colleague's, not the user's own: never answered as them. */
    public function testMailFromSomebodyElseAtTheCatchAllDomainIsNotAnsweredAsThem(): void
    {
        $account               = $this->catchAllAccount();
        $original              = $this->original(to: ['me@example.test'], account: $account);
        $original->fromAddress = 'anna@shop.test';

        self::assertSame('me@example.test', $this->resolver->addressFor($original, $account));
    }

    /** Filed under Sent, a From at the catch-all domain is the user's own after all. */
    public function testAReplyToMailSentFromACatchAllAddressKeepsThatAddress(): void
    {
        $account               = $this->catchAllAccount();
        $original              = $this->original(to: ['customer@elsewhere.test'], account: $account);
        $original->fromAddress = 'yo@shop.test';

        $sent       = new Label();
        $sent->role = LabelRole::Sent;
        $original->addLabel($sent);

        self::assertSame('yo@shop.test', $this->resolver->addressFor($original, $account));
    }

    /** Answering your own sent mail continues it as whoever you were then. */
    public function testAReplyToYourOwnMailKeepsTheAddressItWasSentFrom(): void
    {
        $original              = $this->original(to: ['customer@elsewhere.test']);
        $original->fromAddress = 'sales@example.test';

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $original->account));
    }

    /**
     * Reply from the default address (#700): mail to an alias, at a catch-all
     * domain or found only in the delivery headers all leave the window on the
     * primary address.
     */
    public function testAnAccountThatRepliesFromItsDefaultAddressIgnoresWhereTheMailWent(): void
    {
        $toAlias                                = $this->original(to: ['sales@example.test']);
        $toAlias->account->repliesFromDefault = true;

        self::assertNull($this->resolver->addressFor($toAlias, $toAlias->account));

        $caught                                = $this->original(to: ['anything@shop.test'], account: $this->catchAllAccount());
        $caught->account->repliesFromDefault = true;

        self::assertNull($this->resolver->addressFor($caught, $caught->account));

        $delivered                                = $this->original(to: ['list@elsewhere.test']);
        $delivered->headers                       = ['Delivered-To' => 'sales@example.test'];
        $delivered->account->repliesFromDefault = true;

        self::assertNull($this->resolver->addressFor($delivered, $delivered->account));
    }

    /** The one exception: your own mail was sent as somebody you chose to be. */
    public function testRepliesFromTheDefaultAddressStillKeepTheAddressYourOwnMailWentFrom(): void
    {
        $original                                = $this->original(to: ['customer@elsewhere.test']);
        $original->fromAddress                   = 'sales@example.test';
        $original->account->repliesFromDefault = true;

        self::assertSame('sales@example.test', $this->resolver->addressFor($original, $original->account));
    }

    /** A mailbox whose own address is at its catch-all domain, as with Purelymail and Soverin. */
    private function mailboxAtTheCatchAllDomain(): Account
    {
        $account                  = new Account();
        $account->email           = 'user@shop.test';
        $account->catchAllDomains = ['shop.test'];

        $account->addAlias(new EmailAlias($account, 'user@shop.test', EmailAliasSource::Manual, EmailAliasStatus::Primary));

        return $account;
    }

    private function catchAllAccount(): Account
    {
        $account                  = $this->account();
        $account->catchAllDomains = ['shop.test'];

        return $account;
    }

    /**
     * @param list<string> $to
     * @param list<string> $cc
     */
    private function original(array $to, array $cc = [], ?Account $account = null): Message
    {
        $wrap = static fn (string $address): array => ['name' => '', 'address' => $address];

        $message              = new Message();
        $message->account     = $account ?? $this->account();
        $message->fromAddress = 'k@elsewhere.test';
        $message->toAddresses = array_map($wrap, $to);
        $message->ccAddresses = array_map($wrap, $cc);

        return $message;
    }

    private function account(): Account
    {
        $account        = new Account();
        $account->email = 'me@example.test';

        $account->addAlias(new EmailAlias($account, 'me@example.test', EmailAliasSource::Manual, EmailAliasStatus::Primary));
        $account->addAlias(new EmailAlias($account, 'sales@example.test', EmailAliasSource::Manual, EmailAliasStatus::Active));
        $account->addAlias(new EmailAlias($account, 'old@example.test', EmailAliasSource::Manual, EmailAliasStatus::Inactive));

        return $account;
    }
}
